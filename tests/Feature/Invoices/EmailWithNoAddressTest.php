<?php

namespace Tests\Feature\Invoices;

use App\Domain\Gmail\GmailClient;
use App\Domain\Invoices\InvoiceMailer;
use App\Domain\Telegram\Telegram;
use App\Domain\Todo\TodoList;
use App\Mail\InvoiceEmail as InvoiceMail;
use App\Models\AuditEvent;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

/**
 * Stage 5, item 4: "Email it from Expend" on an issued invoice with no address. The issued view says whether Expend
 * can send email now (as InvoiceMailer tests it, and why not), and gives the addresses known for the client (theirs,
 * then where their earlier invoices went; at most 5) and the client. Sending with save_for_client keeps the address as
 * the client's when they have none (merges resolved), once, audited as their details are; never over one they have,
 * and a refused send keeps nothing. The to-do item and Telegram's nudge link to the invoice's #email, which opens the
 * sheet.
 */
class EmailWithNoAddressTest extends TestCase
{
    use InvoiceEmailFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInvoiceEmails();
        // No Gmail: emailing from Expend is the way it goes.
        Setting::put('gmail_scopes', []);
        $this->travelTo('2026-06-05 10:00:00');
        $this->client(['billing_email' => null]);
    }

    private function props(Invoice $invoice): array
    {
        $page = $this->get("/invoices/{$invoice->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('invoices/show', false))->viewData('page');

        return json_decode(json_encode($page['props']), true);
    }

    /** An earlier invoice of the client's, issued and emailed to $to. */
    private function sentBefore(string $title, string $to): Invoice
    {
        $invoice = $this->issuedInvoice($this->job($title, [], false));
        $invoice->forceFill(['sent_at' => '2026-06-05 09:00:00', 'sent_to' => $to])->save();

        return $invoice;
    }

    private function send(Invoice $invoice, array $body)
    {
        return $this->from("/invoices/{$invoice->id}")->post("/invoices/{$invoice->id}/send", $body);
    }

    /** The to-do item for an unsent invoice: its words, and each button as [code, label, link]. */
    private function todo(Invoice $invoice): array
    {
        $item = collect(TodoList::build(100)['items'])->firstWhere('key', 'unsent:'.$invoice->id);

        return [$item['detail'], array_map(fn (array $a) => [$a['code'], $a['label'], $a['href'] ?? null], $item['actions'])];
    }

    /** Telegram's invoice nudges the day after the invoices were issued: each message's words and buttons. */
    private function nudges(): array
    {
        $messages = [];
        Http::fake(['api.telegram.org/*' => function (Request $r) use (&$messages) {
            if (str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/sendMessage')) {
                $messages[] = $r->data();
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => count($messages) + 1]]);
        }]);
        Setting::put('telegram_bot_token', '123:abc');
        Setting::put('telegram_chat_id', '42');
        Setting::put('telegram_buttons_on', true);
        $this->travelTo(CarbonImmutable::parse('2026-06-06 09:13', 'Europe/London'));
        $this->artisan('ledger:invoice-nudges')->assertSuccessful();

        return array_map(fn (array $m) => [$m['text'], collect($m['reply_markup']['inline_keyboard'] ?? [])->flatten(1)
            ->map(fn ($b) => [$b['text'], $b['callback_data'] ?? $b['url'] ?? null])->all()], $messages);
    }

    private function kept(): array
    {
        return AuditEvent::query()->where('action', 'client.updated')->orderBy('id')->get()
            ->map(fn (AuditEvent $e) => [$e->subject_id, $e->before, $e->after, $e->actor])->all();
    }

    public function test_the_issued_view_gives_the_known_addresses_and_whether_expend_can_email(): void
    {
        $this->sentBefore('Spring show', 'Acme Accounts <office@acme.example.test>');
        $this->sentBefore('Summer show', 'office@acme.example.test');
        foreach (['a', 'b', 'c', 'd', 'e'] as $n) {
            $this->sentBefore('Show '.$n, $n.'@acme.example.test');
        }
        $invoice = $this->issuedInvoice($this->job('Arena load-in', [], false));
        $this->assertNull($invoice->bill_to_email);

        $issued = $this->props($invoice)['issued'];
        $this->assertSame(['office@acme.example.test', 'a@acme.example.test', 'b@acme.example.test', 'c@acme.example.test', 'd@acme.example.test'], $issued['addresses']);
        $this->assertSame(['name' => 'Acme Events', 'has_email' => false], $issued['email_client']);
        $this->assertSame([true, null], [$issued['can_email'], $issued['cant_email']]);

        // The client's own address comes first.
        Client::query()->where('name', 'Acme Events')->update(['billing_email' => 'accounts@acme.example.test']);
        $issued = $this->props($invoice)['issued'];
        $this->assertSame('accounts@acme.example.test', $issued['addresses'][0]);
        $this->assertCount(5, $issued['addresses']);
        $this->assertTrue($issued['email_client']['has_email']);

        // Sending switched off: the page doesn't offer an email that would be refused, and says why.
        Setting::put('mail_method', 'off');
        $issued = $this->props($invoice)['issued'];
        $this->assertSame([false, 'Sending email is switched off in Settings › Integrations.'], [$issued['can_email'], $issued['cant_email']]);
        $this->assertSame($issued['cant_email'], InvoiceMailer::cantSend());
    }

    public function test_keeping_the_address_sets_an_empty_client_address_once_audited_and_never_over_one(): void
    {
        Mail::fake();
        $invoice = $this->issuedInvoice($this->job('Arena load-in', [], false));
        $client = Client::query()->where('name', 'Acme Events')->sole();

        // Refused sends keep nothing: a typo, then sending switched off.
        $this->send($invoice, ['to' => 'office@acme', 'save_for_client' => true])->assertSessionHasErrors('to');
        Setting::put('mail_method', 'off');
        $this->send($invoice, ['to' => 'office@acme.example.test', 'save_for_client' => true])
            ->assertSessionHas('error', 'Sending email is switched off in Settings › Integrations.');
        $this->assertNull($client->fresh()->billing_email);
        $this->assertSame([], $this->kept());
        Mail::assertNothingQueued();
        Setting::put('mail_method', 'server');

        // Sent without keeping it: the client stays without an address.
        $this->send($invoice, ['to' => 'office@acme.example.test'])->assertSessionHas('success', 'Invoice INV-0001 is on its way to office@acme.example.test.');
        $this->assertNull($client->fresh()->billing_email);

        // Sent and kept: it's theirs now, audited as their details are (as you), and the answer says so.
        $this->send($invoice, ['to' => 'office@acme.example.test', 'save_for_client' => true])
            ->assertSessionHas('success', 'Invoice INV-0001 is on its way to office@acme.example.test. It’s now Acme Events’s address for invoices.');
        $this->assertSame('office@acme.example.test', $client->fresh()->billing_email);
        $this->assertSame([[$client->id, ['billing_email' => null], ['billing_email' => 'office@acme.example.test'], 'you']], $this->kept());

        // Never over the one they have: sent to another address, theirs stays.
        $this->send($invoice, ['to' => 'boss@acme.example.test', 'save_for_client' => true])
            ->assertSessionHas('success', 'Invoice INV-0001 is on its way to boss@acme.example.test.');
        $this->assertSame('office@acme.example.test', $client->fresh()->billing_email);
        $this->assertCount(1, $this->kept());
        $this->assertNull(InvoiceMailer::keepAddress($invoice->fresh(), 'boss@acme.example.test'));
        Mail::assertQueued(InvoiceMail::class, 3);
        $this->assertTrue(AuditEvent::query()->where('action', 'client.updated')->exists());
    }

    public function test_only_an_email_that_went_from_expend_gives_an_address_to_keep(): void
    {
        Mail::fake();
        $invoice = $this->issuedInvoice($this->job('Arena load-in', [], false));
        $mailer = app(InvoiceMailer::class);

        $mailer->send($invoice->fresh(), 'office@acme.example.test');
        $this->assertSame('office@acme.example.test', $mailer->sentTo());
        // A refusal sends nothing, so there's nothing to keep.
        $this->assertThrows(fn () => $mailer->send($invoice->fresh(), 'office@acme'), InvalidArgumentException::class);
        $this->assertNull($mailer->sentTo());
        // Nor does an answer that isn't a send (a one-tap press on one already sent).
        $mailer->send($invoice->fresh(), 'office@acme.example.test');
        $this->assertStringContainsString('so it wasn’t sent again', $mailer->send($invoice->fresh(), 'boss@acme.example.test', false, true));
        $this->assertNull($mailer->sentTo());
        Mail::assertQueued(InvoiceMail::class, 2);
    }

    public function test_a_merged_clients_address_is_kept_on_the_client_it_went_into(): void
    {
        Mail::fake();
        $invoice = $this->issuedInvoice($this->job('Arena load-in', [], false));
        $acme = Client::query()->where('name', 'Acme Events')->sole();
        $group = Client::query()->create(['name' => 'Acme Group']);
        $acme->forceFill(['merged_into_id' => $group->id])->save();

        $this->assertSame(['name' => 'Acme Group', 'has_email' => false], $this->props($invoice)['issued']['email_client']);
        $this->send($invoice, ['to' => 'office@acme.example.test', 'save_for_client' => true])
            ->assertSessionHas('success', 'Invoice INV-0001 is on its way to office@acme.example.test. It’s now Acme Group’s address for invoices.');
        $this->assertSame(['office@acme.example.test', null], [$group->fresh()->billing_email, $acme->fresh()->billing_email]);
    }

    public function test_the_to_do_item_and_telegram_link_to_email_it_from_the_invoice(): void
    {
        $invoice = $this->issuedInvoice($this->job('Arena load-in', [], false));
        $item = collect(TodoList::build(100)['items'])->firstWhere('key', 'unsent:'.$invoice->id);
        $this->assertSame('£650.00 to Acme Events: no email address for them yet', $item['detail']);
        $this->assertSame([['code' => 'link', 'id' => '', 'label' => 'Email it…', 'style' => 'default', 'href' => '/invoices/'.$invoice->id.'#email']],
            array_map(fn (array $a) => array_diff_key($a, ['fp' => true]), $item['actions']));

        // Telegram's nudge the day after it was issued: the same link.
        $messages = [];
        Http::fake(['api.telegram.org/*' => function (Request $r) use (&$messages) {
            if (str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/sendMessage')) {
                $messages[] = $r->data();
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => count($messages) + 1]]);
        }]);
        Setting::put('telegram_bot_token', '123:abc');
        Setting::put('telegram_chat_id', '42');
        Setting::put('telegram_buttons_on', true);
        $this->travelTo(CarbonImmutable::parse('2026-06-06 09:13', 'Europe/London'));
        $this->artisan('ledger:invoice-nudges')->assertSuccessful();
        $nudge = collect($messages)->first(fn (array $m) => str_contains($m['text'], 'is issued but not sent'));
        $this->assertNotNull($nudge);
        $this->assertSame('INV-0001 (Arena load-in) is issued but not sent: there’s no email address for them yet.', $nudge['text']);
        $buttons = collect($nudge['reply_markup']['inline_keyboard'])->flatten(1)->map(fn ($b) => [$b['text'], $b['callback_data'] ?? $b['url'] ?? null])->all();
        $this->assertSame(['Email it…', url('/invoices/'.$invoice->id.'#email')], $buttons[0]);
        $this->assertSame(['I sent it myself', Telegram::callbackData('inv_sent_self', (string) $invoice->id)], $buttons[1]);
    }

    public function test_with_an_address_for_the_client_the_to_do_and_telegram_say_only_the_invoice_has_none(): void
    {
        Mail::fake();
        $first = $this->issuedInvoice($this->job('Arena load-in', [], false));
        $second = $this->issuedInvoice($this->job('Arena load-out', [], false));
        $this->assertSame(['£650.00 to Acme Events: no email address for them yet', [['link', 'Email it…', '/invoices/'.$second->id.'#email']]], $this->todo($second));

        // The first is sent and its address kept: Acme Events has one now, only the second invoice hasn't.
        $this->send($first, ['to' => 'office@acme.example.test', 'save_for_client' => true])->assertSessionHas('success');
        $this->assertSame(['£650.00 to Acme Events: no email address on the invoice (theirs is office@acme.example.test)', [['link', 'Email it…', '/invoices/'.$second->id.'#email']]],
            $this->todo($second));
        $this->assertSame('office@acme.example.test', InvoiceMailer::clientEmail($second));

        $nudge = collect($this->nudges())->first(fn (array $m) => str_contains($m[0], 'is issued but not sent'));
        $this->assertSame('INV-0002 (Arena load-out) is issued but not sent: there’s no email address on it. Tap Email it… to pick theirs.', $nudge[0]);
        $this->assertSame(['Email it…', url('/invoices/'.$second->id.'#email')], $nudge[1][0]);
    }

    public function test_a_deleted_or_failed_gmail_draft_with_no_address_offers_email_it(): void
    {
        // The demo's INV-0004: its Gmail draft deleted unsent, no address on it, and Gmail not connected now.
        $invoice = $this->issuedInvoice($this->job('Arena load-in', [], false));
        $row = InvoiceEmail::query()->create(['invoice_id' => $invoice->id, 'kind' => 'invoice', 'route' => 'gmail', 'status' => 'deleted']);
        $email = ['link', 'Email it…', '/invoices/'.$invoice->id.'#email'];
        $self = ['inv_sent_self', 'I sent it another way', null];
        $pick = ['link', 'Pick a date', '/invoices/'.$invoice->id.'#sent'];
        $this->assertSame(['£650.00 to Acme Events: the Gmail draft was deleted without being sent', [$email, $self, $pick]], $this->todo($invoice));

        // With an address on it: emailed from Expend in one press.
        DB::table('invoices')->where('id', $invoice->id)->update(['bill_to_email' => 'accounts@acme.example.test']);
        $this->assertSame([['inv_send', 'Email it from Expend', null], $self, $pick], $this->todo($invoice->fresh())[1]);
        DB::table('invoices')->where('id', $invoice->id)->update(['bill_to_email' => null]);

        // Gmail connected again: back in Gmail (the draft there asks who it's for), not "Email it…".
        Setting::put('gmail_scopes', [GmailClient::SCOPE]);
        $this->assertSame([['inv_to_gmail', 'Put it back in Gmail', null], $self, $pick], $this->todo($invoice->fresh())[1]);

        // Putting it in Gmail failed: try again, or email it from Expend after picking an address.
        $row->forceFill(['status' => 'failed', 'error' => 'timeout'])->save();
        $this->assertSame([['inv_to_gmail', 'Try again', null], $email], $this->todo($invoice->fresh())[1]);
    }

    public function test_a_failure_keeping_the_address_still_says_the_email_went(): void
    {
        Mail::fake();
        $invoice = $this->issuedInvoice($this->job('Arena load-in', [], false));
        Client::saving(function () {
            throw new RuntimeException('Lock wait timeout exceeded');
        });

        $this->send($invoice, ['to' => 'office@acme.example.test', 'save_for_client' => true])->assertRedirect("/invoices/{$invoice->id}")
            ->assertSessionHas('success', 'Invoice INV-0001 is on its way to office@acme.example.test. The address wasn’t kept: add it on the client’s page.');
        Mail::assertQueued(InvoiceMail::class, 1);
        $this->assertNotNull($invoice->fresh()->sent_at);
        $this->assertSame([], $this->kept());
    }

    public function test_the_invoice_page_opens_the_email_sheet_on_email_and_says_why_it_cant(): void
    {
        $page = (string) file_get_contents(resource_path('js/pages/invoices/show.tsx'));
        $this->assertStringContainsString("if (hash === '#email' && emailRoute && issued.can_email) setSheet('email');", $page);
        // No "Email it from Expend" or "Send a reminder" by email while Expend can't send: the reason and the setting.
        $this->assertMatchesRegularExpression('/emailRoute && issued\.can_email && \([\s\S]{0,200}Email it from Expend/', $page);
        $this->assertMatchesRegularExpression('/issued\.can_email && \([\s\S]{0,200}Send a reminder/', $page);
        $this->assertStringContainsString('href="/settings/integrations#sending"', $page);
        $this->assertStringContainsString('id="sending"', (string) file_get_contents(resource_path('js/pages/settings/integrations.tsx')));

        $sheet = (string) file_get_contents(resource_path('js/components/invoice/send-sheet.tsx'));
        $this->assertStringContainsString('There’s no email address for {who} on this invoice yet.', $sheet);
        $this->assertStringContainsString('Keep it as {client.name}’s address for invoices', $sheet);
        $this->assertStringContainsString('save_for_client: offerKeep && keep', $sheet);
        $this->assertStringContainsString("'min-h-11 max-w-full truncate rounded-full border px-3 text-sm'", $sheet);
    }
}
