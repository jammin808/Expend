<?php

namespace Tests\Feature\Invoices;

use App\Domain\Gmail\GmailClient;
use App\Domain\Invoices\InvoiceEmails;
use App\Domain\Invoices\InvoiceMailer;
use App\Domain\Telegram\Telegram;
use App\Domain\Todo\TodoList;
use App\Models\Account;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Stage 6, items F and J. The email sheet's address chips add the To of the client's emails put in Gmail (drafts,
 * deleted ones included): each once whatever its capitals, at most five, never another client's. While sending email
 * from Expend is switched off (InvoiceMailer::cantSend), the to-do list and Telegram never offer an email it would
 * refuse ("Email it", "Send a reminder"): they say it's off, with "Turn on email" (Settings › Integrations, Sending
 * email). Gmail's own options stay as they are, and Telegram never prints an address.
 */
class EmailSwitchedOffTest extends TestCase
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
        $this->client();
    }

    /** The to-do item: its words, and each button as [code, label, link, style]. */
    private function todo(string $key): array
    {
        $item = collect(TodoList::build(100)['items'])->firstWhere('key', $key);
        $this->assertNotNull($item, $key);

        return [$item['detail'], array_map(fn (array $a) => [$a['code'], $a['label'], $a['href'] ?? null, $a['style']], $item['actions'])];
    }

    /** Telegram's invoice nudges at $london: each message's words and buttons. */
    private function nudges(string $london): array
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
        $this->travelTo(CarbonImmutable::parse($london, 'Europe/London'));
        $this->artisan('ledger:invoice-nudges')->assertSuccessful();

        return array_map(fn (array $m) => [$m['text'], collect($m['reply_markup']['inline_keyboard'] ?? [])->flatten(1)
            ->map(fn ($b) => [$b['text'], $b['callback_data'] ?? $b['url'] ?? null])->all()], $messages);
    }

    private function draft(Invoice $invoice, string $to, string $status = 'deleted'): void
    {
        InvoiceEmail::query()->create(['invoice_id' => $invoice->id, 'kind' => 'invoice', 'route' => 'gmail', 'status' => $status, 'to_address' => $to]);
    }

    public function test_the_chips_add_the_clients_gmail_draft_addresses_once_and_at_most_five(): void
    {
        $this->client(['billing_email' => null]);
        $earlier = $this->issuedInvoice($this->job('Spring show', [], false));
        $invoice = $this->issuedInvoice($this->job('Arena load-in', [], false));
        $emails = app(InvoiceEmails::class);
        $this->assertSame([], $emails->addresses($invoice));

        // Its own draft, deleted unsent in Gmail, still says who it was for; and an earlier invoice's draft.
        $this->draft($invoice, 'Harbour Office <office@acme.example.test>');
        $this->draft($earlier, 'bookings@acme.example.test', 'drafted');
        $this->assertSame(['bookings@acme.example.test', 'office@acme.example.test'], $emails->addresses($invoice));

        // Each once, whatever its capitals; where an invoice went comes before a draft's To.
        $earlier->forceFill(['sent_at' => '2026-06-05 09:00:00', 'sent_to' => 'OFFICE@acme.example.test'])->save();
        $this->assertSame(['OFFICE@acme.example.test', 'bookings@acme.example.test'], $emails->addresses($invoice));

        // Another client's drafts are theirs.
        $other = Client::query()->create(['name' => 'Big Prod Co']);
        $theirs = $this->issuedInvoice($this->job('Big show', ['client_id' => $other->id], false));
        $this->draft($theirs, 'accounts@bigprod.example.test');
        $this->assertNotContains('accounts@bigprod.example.test', $emails->addresses($invoice));

        // At most five.
        foreach (['a', 'b', 'c', 'd'] as $n) {
            $this->draft($earlier, $n.'@acme.example.test');
        }
        $this->assertCount(InvoiceEmails::ADDRESS_CHIPS, $emails->addresses($invoice));
        $this->assertSame(5, InvoiceEmails::ADDRESS_CHIPS);

        // The issued page's sheet gets the same list.
        $page = $this->get("/invoices/{$invoice->id}")->assertOk()->viewData('page');
        $this->assertSame($emails->addresses($invoice), json_decode(json_encode($page['props']), true)['issued']['addresses']);
    }

    public function test_a_gmail_draft_with_no_to_given_still_goes_to_a_known_address_only(): void
    {
        $this->client(['billing_email' => null]);
        $invoice = $this->issuedInvoice($this->job('Arena load-in', [], false));
        $this->draft($invoice, 'office@acme.example.test');
        // Offered as a chip to press, never put in a new draft's To on its own: it may be why that draft was deleted.
        $this->assertSame(['office@acme.example.test'], app(InvoiceEmails::class)->addresses($invoice));
        $choose = new ReflectionMethod(InvoiceEmails::class, 'choose');
        $this->assertNull($choose->invoke(app(InvoiceEmails::class), $invoice, 'invoice', ['thread' => 'new'])['to']);
    }

    public function test_the_issue_sheet_starts_with_a_known_address_never_a_gmail_drafts_to(): void
    {
        $this->client(['billing_email' => null]);
        $earlier = $this->issuedInvoice($this->job('Spring show', [], false));
        // Its Gmail draft went to a mistyped address and was deleted unsent; then it was sent another way.
        $this->draft($earlier, 'acounts@acme.example.test');
        $earlier->forceFill(['sent_at' => '2026-06-05 09:00:00', 'sent_to' => null])->save();
        $draft = $this->draftInvoice($this->job('Arena load-in', [], false));
        $sheet = fn () => json_decode(json_encode($this->get('/invoices/'.$draft->id)->assertOk()->viewData('page')['props']), true)['draft'];

        // Offered as a chip to press, but the sheet starts with no To (so no "Issue and send to" it).
        $this->assertSame(['acounts@acme.example.test'], $sheet()['addresses']);
        $this->assertNull($sheet()['default_to']);

        // A known address is where it starts, ahead of the draft's.
        Client::query()->whereKey($draft->client_id)->update(['billing_email' => 'accounts@acme.example.test']);
        $this->assertSame('accounts@acme.example.test', $sheet()['default_to']);
        $this->assertSame(['accounts@acme.example.test', 'acounts@acme.example.test'], $sheet()['addresses']);
    }

    public function test_the_to_do_list_offers_turn_on_email_instead_of_an_email_expend_would_refuse(): void
    {
        $withAddress = $this->issuedInvoice($this->job('Arena load-in', [], false));
        $this->client(['billing_email' => null]);
        $noAddress = $this->issuedInvoice($this->job('Arena load-out', [], false));
        $this->assertSame(['£650.00 to Acme Events at accounts@acme.example.test', [['inv_send', 'Email it', null, 'default']]], $this->todo('unsent:'.$withAddress->id));

        Setting::put('mail_method', 'off');
        $this->assertSame('Sending email is switched off in Settings › Integrations.', InvoiceMailer::cantSend());
        $turnOn = ['link', 'Turn on email', '/settings/integrations#sending', 'default'];
        $this->assertSame(['£650.00 to Acme Events at accounts@acme.example.test · sending email from Expend is switched off', [$turnOn]], $this->todo('unsent:'.$withAddress->id));
        $this->assertSame(['£650.00 to Acme Events: no email address for them yet · sending email from Expend is switched off', [$turnOn]], $this->todo('unsent:'.$noAddress->id));

        // Its Gmail draft deleted unsent: no Email it from Expend either; I sent it another way stays.
        $this->draft($withAddress, 'accounts@acme.example.test');
        [$detail, $actions] = $this->todo('unsent:'.$withAddress->id);
        $this->assertSame('£650.00 to Acme Events: the Gmail draft was deleted without being sent · sending email from Expend is switched off', $detail);
        $this->assertSame([$turnOn, 'inv_sent_self', 'link'], [$actions[0], $actions[1][0], $actions[2][0]]);
        $this->assertNotContains('inv_send', array_column($actions, 0));

        // Gmail's own options stay as they are: with Gmail, it's put back there, and nothing says sending is off.
        Setting::put('gmail_scopes', [GmailClient::SCOPE]);
        [$detail, $actions] = $this->todo('unsent:'.$withAddress->id);
        $this->assertSame(['inv_to_gmail', 'Put it back in Gmail'], [$actions[0][0], $actions[0][1]]);
        $this->assertStringNotContainsString('sending email from Expend is switched off', $detail);
    }

    public function test_with_gmail_an_invoice_not_in_gmail_yet_offers_gmail_only_while_sending_is_off_as_telegram_does(): void
    {
        Setting::put('gmail_scopes', [GmailClient::SCOPE]);
        $invoice = $this->issuedInvoice($this->job('Arena load-in', [], false));
        [$detail, $actions] = $this->todo('unsent:'.$invoice->id);
        $this->assertSame([['inv_to_gmail', 'Put it in Gmail', null, 'default'], ['inv_send', 'Email it from Expend', null, 'ghost']], $actions);

        // Switched off: Put it in Gmail works, so nothing nags to turn email on, and Telegram says the same.
        Setting::put('mail_method', 'off');
        [$detail, $actions] = $this->todo('unsent:'.$invoice->id);
        $this->assertSame([['inv_to_gmail', 'Put it in Gmail', null, 'default']], $actions);
        $this->assertSame('£650.00 to Acme Events: issued but not in Gmail yet', $detail);

        $message = collect($this->nudges('2026-06-06 09:13'))->first(fn (array $m) => str_contains($m[0], 'INV-0001'));
        $this->assertSame('INV-0001 (Arena load-in) is issued but not in Gmail.', $message[0]);
        $this->assertSame([['Put it in Gmail', Telegram::callbackData('inv_to_gmail', (string) $invoice->id)], ['I sent it myself', Telegram::callbackData('inv_sent_self', (string) $invoice->id)],
            ['Open the invoice', url('/invoices/'.$invoice->id)]], $message[1]);
    }

    public function test_the_dashboards_kept_to_do_list_follows_turning_email_off_and_on(): void
    {
        $invoice = $this->issuedInvoice($this->job('Arena load-in', [], false));
        Account::query()->firstOrCreate(['name' => 'Starling'], ['kind' => 'bank', 'provider' => 'starling']);
        // The dashboard's card is the kept list (TodoList::cached): switching email off or on must start it again.
        $card = function () use ($invoice): array {
            $item = collect(json_decode(json_encode($this->get('/dashboard')->assertOk()->viewData('page')['props']), true)['todo']['items'])
                ->firstWhere('key', 'unsent:'.$invoice->id);

            return array_map(fn (array $a) => $a['code'].':'.$a['label'], $item['actions'] ?? []);
        };
        $this->assertSame(['inv_send:Email it'], $card());

        $this->from('/settings/integrations')->put('/settings/integrations/mail', ['method' => 'off'])->assertSessionHas('success');
        $this->assertSame(['link:Turn on email'], $card());

        $this->from('/settings/integrations')->put('/settings/integrations/mail', ['method' => 'server'])->assertSessionHas('success');
        $this->assertSame(['inv_send:Email it'], $card());
    }

    public function test_an_overdue_invoice_offers_turn_on_email_instead_of_a_reminder_expend_would_refuse(): void
    {
        $invoice = $this->issuedInvoice($this->job('Arena load-in', [], false));
        $invoice->forceFill(['sent_at' => '2026-06-05 10:00:00', 'sent_to' => 'accounts@acme.example.test'])->save();
        $this->travelTo(CarbonImmutable::parse('2026-07-08 09:13', 'Europe/London'));
        $this->assertSame([['inv_chase', 'Send a reminder', null, 'default']], $this->todo('invoice_overdue:'.$invoice->id)[1]);

        Setting::put('mail_method', 'off');
        [$detail, $actions] = $this->todo('invoice_overdue:'.$invoice->id);
        $this->assertSame([['link', 'Turn on email', '/settings/integrations#sending', 'default']], $actions);
        $this->assertStringEndsWith('Sending email from Expend is switched off, so a reminder can’t go from here.', $detail);

        $overdue = collect($this->nudges('2026-07-08 09:13'))->first(fn (array $m) => str_contains($m[0], 'overdue'));
        $this->assertSame('Invoice INV-0001 to Acme Events is 3 days overdue (£650.00). Sending email from Expend is switched off: turn it on to send a reminder from here.', $overdue[0]);
        $this->assertSame(['Turn on email', url('/settings/integrations#sending')], $overdue[1][0]);
        $this->assertNotContains(Telegram::callbackData('inv_chase', (string) $invoice->id), array_column($overdue[1], 1));
    }

    public function test_telegram_says_sending_is_off_with_turn_on_email_and_never_prints_an_address(): void
    {
        $withAddress = $this->issuedInvoice($this->job('Arena load-in', [], false));
        $this->client(['billing_email' => null]);
        $noAddress = $this->issuedInvoice($this->job('Arena load-out', [], false));
        Setting::put('mail_method', 'off');

        $messages = collect($this->nudges('2026-06-06 09:13'))->filter(fn (array $m) => str_contains($m[0], 'is issued but not sent'))->values();
        $this->assertCount(2, $messages);
        $turnOn = ['Turn on email', url('/settings/integrations#sending')];
        foreach ([[$withAddress, 'INV-0001 (Arena load-in)'], [$noAddress, 'INV-0002 (Arena load-out)']] as $i => [$invoice, $name]) {
            $this->assertSame($name.' is issued but not sent. Sending email from Expend is switched off: turn it on to email it from here.', $messages[$i][0]);
            $this->assertSame([$turnOn, ['I sent it myself', Telegram::callbackData('inv_sent_self', (string) $invoice->id)], ['Open the invoice', url('/invoices/'.$invoice->id)]],
                $messages[$i][1]);
            $this->assertStringNotContainsString('@', $messages[$i][0]);
        }
    }

    public function test_telegram_offers_turn_on_email_for_a_draft_that_didnt_reach_gmail(): void
    {
        $invoice = $this->issuedInvoice($this->job('Arena load-in', [], false));
        $this->draft($invoice, 'accounts@acme.example.test', 'failed');
        Setting::put('mail_method', 'off');

        $message = collect($this->nudges('2026-06-06 09:13'))->first(fn (array $m) => str_contains($m[0], 'INV-0001'));
        $this->assertStringEndsWith('Sending email from Expend is switched off: turn it on to email it from here.', $message[0]);
        $this->assertSame([['Turn on email', url('/settings/integrations#sending')], ['Open the invoice', url('/invoices/'.$invoice->id)]], $message[1]);
        $this->assertStringNotContainsString('@', $message[0]);
    }
}
