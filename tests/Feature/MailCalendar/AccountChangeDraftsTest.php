<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Gmail\GmailClient;
use App\Domain\Gmail\GmailDrafts;
use App\Domain\Invoices\ChaseLadder;
use App\Domain\Invoices\InvoiceEmails;
use App\Domain\Jobs\JobStage;
use App\Domain\Telegram\Telegram;
use App\Domain\Todo\TodoActions;
use App\Domain\Todo\TodoList;
use App\Events\GoogleAccountChanged;
use App\Listeners\ResetGmailCursors;
use App\Models\AuditEvent;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Feature\Invoices\FakeGmail;
use Tests\Feature\Invoices\InvoiceEmailFixtures;
use Tests\TestCase;

/**
 * Stage M (second round): a different Google account never calls the old account's invoice draft "deleted without
 * being sent". It's in the other account's drafts (elsewhere): nothing is audited, the to-do item, the job's chip and
 * the morning nudge say where it is and offer Put it in Gmail or I sent it myself, and connecting the first account
 * again opens it again when nothing has taken its place.
 */
class AccountChangeDraftsTest extends TestCase
{
    use InvoiceEmailFixtures;
    use RefreshDatabase;

    private const OTHER = 'alex.other@example.test';

    /** @var list<array> */
    private array $messages = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*' => function (Request $r) {
            if (str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/sendMessage')) {
                $this->messages[] = $r->data();
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => count($this->messages) + 1]]);
        }]);
        Sleep::fake();
        $this->setUpInvoiceEmails();
        Setting::put('telegram_bot_token', '123:abc');
        Setting::put('telegram_chat_id', '42');
        Setting::put('telegram_buttons_on', true);
        Setting::put('po_found_seeded', true);
        $this->at('2026-06-05 10:00');
    }

    private function at(string $london): void
    {
        $this->travelTo(CarbonImmutable::parse($london, 'Europe/London'));
    }

    /** INV-0001 for the Gala dinner, issued into account A's Gmail drafts. */
    private function inDrafts(): Invoice
    {
        return app(InvoiceEmails::class)->issueToGmail($this->draftInvoice($this->job('Gala dinner', po: false)), '2026-06-05')['invoice'];
    }

    private function switchTo(string $from, string $to): void
    {
        Setting::put('gmail_account', $to);
        GoogleAccountChanged::dispatch($from, $to);
    }

    private function item(Invoice $invoice): ?array
    {
        TodoList::forget();

        return collect(TodoList::build(100)['items'])->firstWhere('key', 'unsent:'.$invoice->id);
    }

    public function test_the_old_accounts_draft_is_elsewhere_never_deleted_and_nothing_is_audited(): void
    {
        $invoice = $this->inDrafts();
        $draftId = InvoiceEmails::open($invoice)->gmail_draft_id;
        $audits = AuditEvent::query()->count();

        $this->switchTo(FakeGmail::ACCOUNT, self::OTHER);
        unset($this->gmail->drafts[$draftId]); // B's drafts don't have it
        $this->at('2026-06-05 10:23');
        $out = app(InvoiceEmails::class)->checkAll();

        $row = InvoiceEmails::latest($invoice);
        $this->assertSame(['elsewhere', ResetGmailCursors::WHY], [$row->status, $row->error]);
        $this->assertSame(0, $out['deleted']);
        $this->assertSame([], $this->gmail->callsTo('drafts/'.$draftId), 'Not looked for in the new account');
        $this->assertSame($audits, AuditEvent::query()->count(), 'No “deleted without being sent”, nothing audited');
        $this->assertNull($invoice->fresh()->sent_at);

        // The to-do item, the job's chip and the morning nudge say where it is.
        $item = $this->item($invoice);
        $this->assertSame('£650.00 to Acme Events: its Gmail draft is in the Google account you connected before', $item['detail']);
        $this->assertSame(['Put it in Gmail', 'I sent it myself', 'Pick a date'], array_column($item['actions'], 'label'));
        $this->assertSame(['not_sent', 'In the other Google account’s drafts', 'elsewhere'], array_values(array_intersect_key(JobStage::of([$invoice->job])[$invoice->work_job_id], ['stage' => 1, 'chip' => 1, 'email' => 1])));

        $this->at('2026-06-06 09:13');
        $this->artisan('ledger:invoice-nudges')->assertSuccessful();
        $told = array_values(array_filter($this->messages, fn (array $m) => str_contains((string) $m['text'], 'is issued but not sent')));
        $this->assertCount(1, $told);
        $this->assertSame('INV-0001 (Gala dinner) is issued but not sent: its Gmail draft is in the Google account you connected before.', $told[0]['text']);
        $markup = $told[0]['reply_markup'];
        $buttons = (is_array($markup) ? $markup : json_decode((string) $markup, true))['inline_keyboard'];
        $this->assertSame([['Put it in Gmail', Telegram::callbackData('inv_to_gmail', (string) $invoice->id)], ['I sent it myself', Telegram::callbackData('inv_sent_self', (string) $invoice->id)],
            ['Open the invoice', null]], array_map(fn (array $b) => [$b['text'], $b['callback_data'] ?? null], array_merge(...$buttons)));

        // Put it in Gmail from B: a new draft there; the old one stays where it is.
        app(InvoiceEmails::class)->prepare($invoice->fresh(), 'invoice', []);
        $this->assertSame(['elsewhere', 'drafted'], InvoiceEmail::query()->where('invoice_id', $invoice->id)->orderBy('id')->pluck('status')->all());
    }

    public function test_back_in_the_first_account_the_draft_is_open_again_unless_something_took_its_place(): void
    {
        $invoice = $this->inDrafts();
        $first = InvoiceEmails::open($invoice);
        $second = $this->inDrafts();
        $audits = AuditEvent::query()->count();

        $this->switchTo(FakeGmail::ACCOUNT, self::OTHER);
        $this->assertSame(['elsewhere', 'elsewhere'], [$first->fresh()->status, InvoiceEmails::latest($second)->status]);
        // From B: the second invoice is marked as sent by you.
        app(InvoiceEmails::class)->markSentSelf($second->fresh());

        $this->switchTo(self::OTHER, FakeGmail::ACCOUNT);

        $this->assertSame(['drafted', null], [$first->fresh()->status, $first->fresh()->error], 'Still in A’s drafts: open again, as it was');
        $this->assertSame('sent', InvoiceEmails::latest($second)->status, 'Sent by you: its old draft stays closed');
        $this->assertSame([], Setting::get('gmail_drafts_elsewhere'));
        $this->assertSame($audits + 1, AuditEvent::query()->count(), 'Only your “I sent it myself”');

        // And it's checked again from A as before.
        $this->at('2026-06-05 10:23');
        $this->gmail->sendByHand($first->gmail_draft_id);
        app(InvoiceEmails::class)->checkAll();
        $this->assertSame('sent', $first->fresh()->status);
        $this->assertNotNull($invoice->fresh()->sent_at);
    }

    /** Statuses of the invoice's email rows, oldest first. */
    private function statuses(Invoice $invoice): array
    {
        return InvoiceEmail::query()->where('invoice_id', $invoice->id)->orderBy('id')->pluck('status')->all();
    }

    // Third round: A's draft (R1), then Put it in Gmail from B (R2), then A again. R1 is open again (R2 waits in B), so
    // sending R1 from A is recorded, Put it in Gmail in A uses R1 rather than making a second, and back in B the
    // R2 nobody wants any more is taken out (audited), while it's still as Expend made it.
    public function test_a_to_b_to_a_the_first_accounts_draft_speaks_for_the_invoice_again(): void
    {
        $invoice = $this->inDrafts();
        $r1 = InvoiceEmails::open($invoice);
        $aDrafts = $this->gmail->drafts;

        $this->switchTo(FakeGmail::ACCOUNT, self::OTHER);
        $this->gmail->drafts = [];
        app(InvoiceEmails::class)->prepare($invoice->fresh(), 'invoice', []); // Put it in Gmail, in B
        $r2 = InvoiceEmails::open($invoice);
        $bDrafts = $this->gmail->drafts;
        $this->assertSame(['elsewhere', 'drafted'], $this->statuses($invoice));

        $this->switchTo(self::OTHER, FakeGmail::ACCOUNT);
        $this->gmail->drafts = $aDrafts;
        $this->assertSame(['drafted', 'elsewhere'], $this->statuses($invoice), 'R1 open again; R2 waits in B');
        $this->assertSame($r1->id, InvoiceEmails::latest($invoice)->id, 'The open draft speaks for the invoice');
        $this->assertSame('£650.00 to Acme Events: it’s in your Gmail drafts', $this->item($invoice)['detail']);

        // Put it in Gmail in A: R1 is used, no second draft beside it.
        app(InvoiceEmails::class)->prepare($invoice->fresh(), 'invoice', []);
        $this->assertSame([$r1->gmail_draft_id], array_keys($this->gmail->drafts));
        $this->assertSame($r1->id, InvoiceEmails::open($invoice)->id);

        // You send R1 from A's Gmail: recorded, and the to-do item goes.
        $this->at('2026-06-05 10:23');
        $this->gmail->sendByHand($r1->gmail_draft_id);
        app(InvoiceEmails::class)->checkAll();
        $this->assertSame(['sent', 'elsewhere'], $this->statuses($invoice));
        $this->assertNotNull($invoice->fresh()->sent_at);
        $this->assertNull($this->item($invoice));

        // Back in B: R2 isn't opened again (the invoice went), and the next check takes it out of B's drafts.
        $this->switchTo(FakeGmail::ACCOUNT, self::OTHER);
        $this->gmail->drafts = $bDrafts;
        $this->assertSame(['sent', 'elsewhere'], $this->statuses($invoice));
        $this->assertSame([self::OTHER => [$r2->id]], Setting::get(InvoiceEmails::BACK_SETTING), 'Listed under B, the account it’s in');
        $out = app(InvoiceEmails::class)->checkAll();
        $this->assertSame(1, $out['removed']);
        $this->assertSame([], $this->gmail->drafts, 'Not left in B to be sent twice');
        $this->assertSame(['sent', 'replaced'], $this->statuses($invoice));
        $this->assertSame([], Setting::get(InvoiceEmails::BACK_SETTING));
        $this->assertTrue(AuditEvent::query()->where('action', 'like', 'invoice.gmail_draft_%')->where('after->draft', $r2->gmail_draft_id)->exists(), 'Taking it out is audited');
    }

    // Third round: "I sent it myself" while B is connected says the draft is still in A's drafts; on the invoice page
    // too. Connecting A again, the next check takes it out (it's still as Expend made it); one you edited is left.
    public function test_i_sent_it_myself_in_b_says_the_draft_waits_in_a_and_a_takes_it_out(): void
    {
        $this->actingAs(User::factory()->create());
        $invoice = $this->inDrafts();
        $r1 = InvoiceEmails::open($invoice);
        $edited = $this->inDrafts();
        $r3 = InvoiceEmails::open($edited);
        $aDrafts = $this->gmail->drafts;

        $this->switchTo(FakeGmail::ACCOUNT, self::OTHER);
        $this->gmail->drafts = [];
        $said = app(InvoiceEmails::class)->markSentSelf($invoice->fresh());
        app(InvoiceEmails::class)->markSentSelf($edited->fresh());
        $this->assertSame('Invoice INV-0001 is marked as sent. '.InvoiceEmails::AWAY_NOTE, $said);
        $this->assertTrue($this->get('/invoices/'.$invoice->id)->assertOk()->viewData('page')['props']['issued']['away_draft']);

        $this->switchTo(self::OTHER, FakeGmail::ACCOUNT);
        $this->gmail->drafts = $aDrafts;
        $this->gmail->edit($r3->gmail_draft_id, [], 'Hi, with a line of my own');
        $this->assertSame('elsewhere', $r1->fresh()->status, 'Sent: not opened again');
        $this->assertEqualsCanonicalizing([$r1->id, $r3->id], Setting::get(InvoiceEmails::BACK_SETTING)[FakeGmail::ACCOUNT]);

        $this->at('2026-06-05 11:23');
        app(InvoiceEmails::class)->checkAll();
        $this->assertSame([$r3->gmail_draft_id], array_keys($this->gmail->drafts), 'Expend’s own taken out; the edited one left');
        $this->assertSame(['replaced', 'sent'], $this->statuses($invoice));
        $this->assertSame(['replaced', 'You edited it, so it was left in your drafts: it was sent another way.'], [$r3->fresh()->status, $r3->fresh()->error]);
        $this->assertFalse($this->get('/invoices/'.$invoice->id)->assertOk()->viewData('page')['props']['issued']['away_draft']);
        $this->assertSame([], Setting::get(InvoiceEmails::BACK_SETTING));
    }

    // Third round: the invoice page's timeline says a draft or reminder in the other account's drafts is there (not
    // "taken out"), the page warns of a draft left there once the invoice is sent, and Open in Gmail opens the account
    // Expend reads (the server gives the link).
    public function test_the_invoice_page_says_where_a_draft_in_the_other_account_is(): void
    {
        $timeline = (string) file_get_contents(resource_path('js/components/invoice/email-timeline.tsx'));
        $this->assertStringContainsString("? 'A reminder is in the drafts of the Google account you connected before'", $timeline);
        $this->assertStringContainsString("tone: reminder.status === 'drafted' || reminder.status === 'elsewhere' ? 'warn' : undefined,", $timeline);
        $this->assertStringContainsString("text: 'Its Gmail draft is in the Google account you connected before',", $timeline);

        $page = (string) file_get_contents(resource_path('js/pages/invoices/show.tsx'));
        $this->assertStringContainsString('const gmailLink = issued.gmail_link;', $page);
        $this->assertStringContainsString('{issued.away_draft && (', $page);
        $this->assertStringContainsString('is still in the Google account you connected before: delete it there so it isn’t sent twice.', $page);
        $this->assertStringNotContainsString('mail/u/0', $page);
    }

    /** INV-0001 put in A's drafts and sent from there (recorded): ready to be chased. */
    private function sentFromA(): Invoice
    {
        $emails = app(InvoiceEmails::class);
        $invoice = $this->inDrafts();
        $this->gmail->sendByHand(InvoiceEmails::open($invoice)->gmail_draft_id);
        $this->assertSame('sent', $emails->check(InvoiceEmails::open($invoice)));

        return $invoice->fresh();
    }

    // Fourth round: a second reminder in the same stage (days 3 and 10, or 30 and 45) carries the same X-Expend-Ref as
    // the first, already sent. The look-back for a send from the account before never takes that recorded send for
    // the new reminder: it's put in Gmail, counted once, and no second "reminder sent" is audited.
    public function test_a_second_reminder_in_the_same_stage_is_put_in_gmail_not_taken_for_the_first(): void
    {
        $invoice = $this->sentFromA();
        foreach ([['2026-07-08 09:00', '2026-07-15 09:00', 1], ['2026-08-04 09:00', '2026-08-19 09:00', 3]] as $n => [$firstDay, $secondDay, $stage]) {
            $this->at($firstDay);
            $first = app(ChaseLadder::class)->make($invoice->fresh())['email'];
            $this->assertSame(['drafted', $stage], [$first->status, (int) $first->stage]);
            $this->gmail->sendByHand($first->gmail_draft_id);
            $this->at(substr($firstDay, 0, 11).'10:00');
            app(InvoiceEmails::class)->checkAll();
            $this->assertSame('sent', $first->fresh()->status);
            $this->assertSame(2 * $n + 1, (int) $invoice->fresh()->reminder_count);
            $audits = AuditEvent::query()->where('action', 'invoice.reminder_sent')->count();

            $this->at($secondDay);
            $drafts = count($this->gmail->drafts);
            $second = app(ChaseLadder::class)->make($invoice->fresh())['email'];
            $this->assertNotSame($first->id, $second->id);
            $this->assertSame(['drafted', $stage], [$second->status, (int) $second->stage], 'A new reminder in your Gmail drafts');
            $this->assertSame($drafts + 1, count($this->gmail->drafts));
            $this->assertSame(2 * $n + 1, (int) $invoice->fresh()->reminder_count, 'Not counted as sent');
            $this->assertSame($audits, AuditEvent::query()->where('action', 'invoice.reminder_sent')->count(), 'No second “reminder sent”');
            $this->assertNotSame($first->fresh()->gmail_message_id, $second->fresh()->gmail_message_id);

            // Sent too: recorded as its own send.
            $this->gmail->sendByHand($second->gmail_draft_id);
            $this->at(substr($secondDay, 0, 11).'10:00');
            app(InvoiceEmails::class)->checkAll();
            $this->assertSame('sent', $second->fresh()->status);
            $this->assertSame(2 * $n + 2, (int) $invoice->fresh()->reminder_count);
        }
    }

    // Fourth round: A's reminder draft, then a newer reminder made and sent from B. Back in A, the old one isn't opened
    // again (no one-tap "Send the reminder" a day after one went): the check takes it out of A's drafts.
    public function test_a_to_b_to_a_a_reminder_overtaken_by_one_sent_from_b_is_not_opened_again(): void
    {
        $invoice = $this->sentFromA();
        $this->at('2026-07-08 09:00');
        $r1 = app(ChaseLadder::class)->make($invoice->fresh())['email'];
        $aDrafts = $this->gmail->drafts;

        $this->switchTo(FakeGmail::ACCOUNT, self::OTHER);
        $this->gmail->drafts = [];
        $this->at('2026-07-08 11:00');
        $r2 = app(ChaseLadder::class)->make($invoice->fresh())['email'];
        $this->gmail->sendByHand($r2->gmail_draft_id);
        $this->at('2026-07-08 12:00');
        app(InvoiceEmails::class)->checkAll();
        $this->assertSame(['elsewhere', 'sent', 1], [$r1->fresh()->status, $r2->fresh()->status, (int) $invoice->fresh()->reminder_count]);

        $this->at('2026-07-09 09:00');
        $this->switchTo(self::OTHER, FakeGmail::ACCOUNT);
        $this->gmail->drafts = $aDrafts;
        $this->assertSame('elsewhere', $r1->fresh()->status, 'Overtaken: not opened again');
        $this->assertSame([FakeGmail::ACCOUNT => [$r1->id]], Setting::get(InvoiceEmails::BACK_SETTING));
        $this->assertNull(InvoiceEmails::open($invoice->fresh(), 'reminder'));

        $out = app(InvoiceEmails::class)->checkAll();
        $this->assertSame(1, $out['removed']);
        $this->assertSame([], $this->gmail->drafts, 'Taken out of A’s drafts, so it can’t be sent as well');
        $this->assertSame(['replaced', 'A newer reminder was sent since'], [$r1->fresh()->status, $r1->fresh()->error]);
        TodoList::forget();
        $item = collect(TodoList::build(100)['items'])->firstWhere('key', 'invoice_overdue:'.$invoice->id);
        $this->assertNotContains('inv_chase_send', array_column($item['actions'] ?? [], 'code'));
        $this->assertSame(1, (int) $invoice->fresh()->reminder_count);
    }

    // Fourth round: the take-out list belongs to the account its drafts are in. A check while another account is
    // connected never looks for them there (or calls them taken out); they wait until that account is connected again,
    // and its check takes them out then, as the "I sent it myself" note promised.
    public function test_the_take_out_list_waits_for_its_own_account(): void
    {
        $invoice = $this->inDrafts();
        $r1 = InvoiceEmails::open($invoice);
        $aDrafts = $this->gmail->drafts;

        $this->switchTo(FakeGmail::ACCOUNT, self::OTHER);
        $this->gmail->drafts = [];
        app(InvoiceEmails::class)->markSentSelf($invoice->fresh());

        // A again, read only: nothing can be taken out yet.
        $this->switchTo(self::OTHER, FakeGmail::ACCOUNT);
        $this->gmail->drafts = $aDrafts;
        Setting::put('gmail_scopes', [GmailClient::READONLY]);
        Setting::put('google_scopes', [GmailClient::READONLY]);
        app(InvoiceEmails::class)->checkAll();
        $this->assertSame([FakeGmail::ACCOUNT => [$r1->id]], Setting::get(InvoiceEmails::BACK_SETTING));

        // B again, full access: its check leaves A's draft alone.
        $this->switchTo(FakeGmail::ACCOUNT, self::OTHER);
        Setting::put('gmail_scopes', [GmailClient::SCOPE]);
        Setting::put('google_scopes', [GmailClient::SCOPE]);
        $this->gmail->drafts = [];
        $this->at('2026-06-05 11:23');
        $out = app(InvoiceEmails::class)->checkAll();
        $this->assertSame(0, $out['removed']);
        $this->assertSame('elsewhere', $r1->fresh()->status);
        $this->assertSame([], $this->gmail->callsTo('drafts/'.$r1->gmail_draft_id), 'Not looked for in B');
        $this->assertFalse(AuditEvent::query()->whereIn('action', ['invoice.gmail_draft_removed', 'invoice.gmail_draft_gone'])->exists());
        $this->assertTrue($this->get('/invoices/'.$invoice->id)->assertOk()->viewData('page')['props']['issued']['away_draft'], 'Still warned about');

        // A once more: taken out.
        $this->switchTo(self::OTHER, FakeGmail::ACCOUNT);
        $this->gmail->drafts = $aDrafts;
        $this->at('2026-06-05 12:23');
        $this->assertSame(1, app(InvoiceEmails::class)->checkAll()['removed']);
        $this->assertSame([], $this->gmail->drafts);
        $this->assertSame(['replaced', 'It was sent another way'], [$r1->fresh()->status, $r1->fresh()->error]);
        $this->assertSame([], Setting::get(InvoiceEmails::BACK_SETTING));
        $this->assertTrue(AuditEvent::query()->where('action', 'invoice.gmail_draft_removed')->where('after->draft', $r1->gmail_draft_id)->exists());
    }

    // Fourth round: a listed draft no longer in Gmail (you sent or deleted it there) is closed without being called
    // taken out: audited as gone, not removed.
    public function test_a_listed_draft_already_gone_is_not_audited_as_taken_out(): void
    {
        $invoice = $this->inDrafts();
        $r1 = InvoiceEmails::open($invoice);

        $this->switchTo(FakeGmail::ACCOUNT, self::OTHER);
        app(InvoiceEmails::class)->markSentSelf($invoice->fresh());
        $this->switchTo(self::OTHER, FakeGmail::ACCOUNT);
        $this->gmail->drafts = []; // deleted by hand in A meanwhile

        $out = app(InvoiceEmails::class)->checkAll();
        $this->assertSame(0, $out['removed']);
        $this->assertSame(['replaced', 'Not in your drafts any more (it was sent another way)'], [$r1->fresh()->status, $r1->fresh()->error]);
        $this->assertFalse(AuditEvent::query()->where('action', 'invoice.gmail_draft_removed')->exists());
        $gone = AuditEvent::query()->where('action', 'invoice.gmail_draft_gone')->sole();
        $this->assertSame([$r1->gmail_draft_id, 'Not in your drafts any more (it was sent another way)'], [$gone->after['draft'], $gone->reason]);
        $this->assertSame([], Setting::get(InvoiceEmails::BACK_SETTING));
    }

    // Fifth round: a reminder sent from Gmail before They've paid is pressed (before the hourly check saw it) is
    // recorded as sent, not closed as "not in your drafts any more"; a later reminder in the same stage is then a new
    // draft, never that old send taken for it.
    public function test_a_reminder_sent_from_gmail_before_they_ve_paid_is_recorded_and_a_later_one_is_still_made(): void
    {
        $emails = app(InvoiceEmails::class);
        $invoice = $this->inDrafts();
        $this->gmail->sendByHand(InvoiceEmails::open($invoice)->gmail_draft_id);
        $this->assertSame('sent', $emails->check(InvoiceEmails::open($invoice)));

        $this->at('2026-07-08 09:00');
        $r1 = app(ChaseLadder::class)->make($invoice->fresh())['email'];
        $this->assertSame(['drafted', 1], [$r1->status, (int) $r1->stage]);
        $this->at('2026-07-08 09:30');
        $send = $this->gmail->sendByHand($r1->gmail_draft_id);

        $this->at('2026-07-08 09:40');
        $this->actingAs(User::factory()->create());
        $said = $this->postJson('/invoices/'.$invoice->id.'/paid-wait')->assertOk()->json('message');

        $this->assertStringContainsString('The reminder for INV-0001 was already sent from your Gmail.', $said);
        $this->assertSame(['sent', $send['id']], [$r1->fresh()->status, $r1->fresh()->gmail_message_id]);
        $this->assertSame([1, '2026-07-08 08:30:00'], [(int) $invoice->fresh()->reminder_count, $invoice->fresh()->reminded_at->toDateTimeString()]);
        $this->assertSame(['invoice.reminder_sent'], AuditEvent::query()->whereIn('action', ['invoice.reminder_sent', 'invoice.gmail_draft_gone', 'invoice.gmail_draft_removed'])->pluck('action')->all());

        // A week on, still unpaid and in the same stage: you ask for a reminder, and a new draft is made.
        $this->at('2026-07-15 09:00');
        $drafts = count($this->gmail->drafts);
        $r2 = app(ChaseLadder::class)->make($invoice->fresh())['email'];
        $this->assertSame(['drafted', 1], [$r2->status, (int) $r2->stage]);
        $this->assertSame($drafts + 1, count($this->gmail->drafts));
        $this->assertSame([1, '2026-07-08 08:30:00'], [(int) $invoice->fresh()->reminder_count, $invoice->fresh()->reminded_at->toDateTimeString()]);
    }

    // Fifth round: a draft you deleted unsent never widens the look-back, so Put it in Gmail again doesn't take the PDF
    // you emailed to your accountant since for the invoice going.
    public function test_put_it_in_gmail_again_after_deleting_the_draft_does_not_take_the_pdf_sent_to_your_accountant(): void
    {
        $emails = app(InvoiceEmails::class);
        $invoice = $this->inDrafts();
        $row = InvoiceEmails::open($invoice);
        $this->gmail->deleteByHand($row->gmail_draft_id);
        $this->assertSame('deleted', $emails->check($row->fresh()));

        $this->at('2026-06-08 12:00');
        $this->toAccountant($invoice);

        $this->at('2026-06-12 09:00');
        $again = $emails->prepare($invoice->fresh(), 'invoice', []);
        $this->assertSame('drafted', $again->status);
        $this->assertNull($invoice->fresh()->sent_at);
        $this->assertCount(1, $this->gmail->drafts);
    }

    // Fifth round: with a draft waiting in another account, the look-back still reaches back to it, but the invoice's
    // PDF found there only counts as the invoice going when it went to one of the client's addresses.
    public function test_the_look_back_for_a_draft_in_another_account_takes_only_a_send_to_the_client(): void
    {
        $emails = app(InvoiceEmails::class);
        $invoice = $this->inDrafts();
        $this->switchTo(FakeGmail::ACCOUNT, self::OTHER);
        $this->gmail->drafts = [];

        // From B: the PDF to your accountant, then Put it in Gmail.
        $this->at('2026-06-08 12:00');
        $this->toAccountant($invoice);
        $this->at('2026-06-12 09:00');
        $again = $emails->prepare($invoice->fresh(), 'invoice', []);
        $this->assertSame(['elsewhere', 'drafted'], $this->statuses($invoice));
        $this->assertNull($invoice->fresh()->sent_at);

        // Control: the same look-back takes a send to the client's own address (sent from B before Put it in Gmail).
        $other = $this->inDrafts();
        $this->switchTo(self::OTHER, 'alex.third@example.test');
        $this->gmail->drafts = [];
        $this->at('2026-06-13 10:00');
        $client = $this->gmail->arrive('Alex Smith <alex.third@example.test>', 'Invoice '.$other->number, [
            'labels' => ['SENT'], 'at' => now()->timestamp, 'files' => [$other->number.'.pdf' => '%PDF-1.4 copy'],
        ]);
        $this->gmail->messages[$client['id']]['headers']['To'] = 'Acme Accounts <'.InvoiceEmails::latest($other)->to_address.'>';
        $this->at('2026-06-14 09:00');
        $emails->prepare($other->fresh(), 'invoice', []);
        $this->assertSame(['elsewhere', 'sent'], $this->statuses($other));
        $this->assertSame($client['id'], InvoiceEmails::latest($other)->gmail_message_id);
    }

    /** You email the invoice's PDF to your accountant (a sent email of yours, not to the client). */
    private function toAccountant(Invoice $invoice): void
    {
        $id = $this->gmail->arrive('Alex Smith <alex@studio.example.test>', 'June invoices', [
            'labels' => ['SENT'], 'at' => now()->timestamp, 'files' => [$invoice->number.'.pdf' => '%PDF-1.4 copy'],
        ])['id'];
        $this->gmail->messages[$id]['headers']['To'] = 'Books <books@accounts.example.test>';
    }

    /** A sent email of yours (from B) carrying the invoice's PDF, To (and Cc) as given, in $thread when given. */
    private function sentPdf(Invoice $invoice, string $to, ?string $thread = null, string $subject = 'Invoice'): string
    {
        $o = ['labels' => ['SENT'], 'at' => now()->timestamp, 'files' => [$invoice->number.'.pdf' => '%PDF-1.4 copy']] + ($thread !== null ? ['thread' => $thread] : []);
        $id = $this->gmail->arrive('Alex Smith <'.self::OTHER.'>', $subject, $o)['id'];
        $this->gmail->messages[$id]['headers']['To'] = $to;

        return $id;
    }

    // Sixth round: the look-back judges every send of the invoice in its conversation, not only the first: the PDF
    // forwarded to your accountant first doesn't hide the send to the client after it.
    public function test_the_look_back_judges_every_send_in_the_conversation_not_only_the_first(): void
    {
        $emails = app(InvoiceEmails::class);
        $invoice = $emails->issueToGmail($this->draftInvoice($this->job('Gala dinner', po: true)), '2026-06-05')['invoice'];
        $thread = InvoiceEmails::latest($invoice)->gmail_thread_id;
        $this->assertNotNull($thread);
        $this->switchTo(FakeGmail::ACCOUNT, self::OTHER);
        $this->gmail->drafts = [];

        $this->at('2026-06-08 12:00');
        $this->sentPdf($invoice, 'Books <books@accounts.example.test>', $thread, 'Fwd: PO 4471 for Arena load-in');
        $this->at('2026-06-08 12:30');
        $client = $this->sentPdf($invoice, 'Acme Accounts <accounts@acme.example.test>', $thread, 'Re: PO 4471 for Arena load-in');

        $this->at('2026-06-12 09:00');
        $emails->prepare($invoice->fresh(), 'invoice', []);

        $this->assertSame(['elsewhere', 'sent'], $this->statuses($invoice), 'The send to the client was taken, no second draft');
        $this->assertSame($client, InvoiceEmails::latest($invoice)->gmail_message_id);
        $this->assertSame([], $this->gmail->drafts);
    }

    // Sixth round: a send to anyone at the client's own domain (the producer who booked you) is the invoice going, and
    // so is any send of an invoice Expend knew no address for (you added it in Gmail), when it isn't to yourself.
    public function test_the_look_back_takes_a_send_to_anyone_at_the_clients_domain(): void
    {
        $emails = app(InvoiceEmails::class);
        $invoice = $this->inDrafts();
        $this->switchTo(FakeGmail::ACCOUNT, self::OTHER);
        $this->gmail->drafts = [];
        $this->at('2026-06-08 12:00');
        $producer = $this->sentPdf($invoice, 'Acme Producer <producer@acme.example.test>');
        $this->at('2026-06-12 09:00');
        $emails->prepare($invoice->fresh(), 'invoice', []);
        $this->assertSame(['elsewhere', 'sent'], $this->statuses($invoice));
        $this->assertSame($producer, InvoiceEmails::latest($invoice)->gmail_message_id);
    }

    public function test_the_look_back_takes_any_send_of_an_invoice_with_no_address_except_to_yourself(): void
    {
        $emails = app(InvoiceEmails::class);
        $this->client()->forceFill(['billing_email' => null])->save();
        $draft = $this->draftInvoice($this->job('Spring Gala', po: false));
        $draft->forceFill(['bill_to_email' => null])->save();
        $blank = $emails->issueToGmail($draft->fresh(), '2026-06-05', null, '')['invoice'];
        $this->assertSame([], $emails->addresses($blank->fresh()));
        $this->switchTo(FakeGmail::ACCOUNT, self::OTHER);
        $this->gmail->drafts = [];
        $this->at('2026-06-13 12:00');
        $this->sentPdf($blank, 'Alex Smith <'.self::OTHER.'>', null, 'For my records'); // to yourself: not the invoice going
        $this->at('2026-06-13 12:30');
        $sent = $this->sentPdf($blank, 'Acme Accounts <accounts@acme.example.test>');
        $this->at('2026-06-14 09:00');
        $emails->prepare($blank->fresh(), 'invoice', []);
        $this->assertSame(['elsewhere', 'sent'], $this->statuses($blank));
        $this->assertSame($sent, InvoiceEmails::latest($blank)->gmail_message_id);
    }

    /** INV-0001 issued into the PO's conversation and sent from Gmail (recorded by the check). */
    private function sentWithPo(): Invoice
    {
        $emails = app(InvoiceEmails::class);
        $invoice = $emails->issueToGmail($this->draftInvoice($this->job('Gala dinner', po: true)), '2026-06-05')['invoice'];
        $this->gmail->sendByHand(InvoiceEmails::open($invoice)->gmail_draft_id);
        $this->assertSame('sent', $emails->check(InvoiceEmails::open($invoice)));

        return $invoice->fresh();
    }

    // Sixth round: a reminder you deleted, then the invoice forwarded in its conversation to your accountant: They've
    // paid doesn't record the forward as the reminder going (no count, no reminder_sent, no "already sent").
    public function test_they_ve_paid_does_not_take_a_forward_to_your_accountant_for_the_reminder(): void
    {
        $invoice = $this->sentWithPo();
        $this->at('2026-07-08 09:00');
        $r1 = app(ChaseLadder::class)->make($invoice->fresh())['email'];
        $this->gmail->deleteByHand($r1->gmail_draft_id);
        $this->at('2026-07-08 11:00');
        $fwd = $this->gmail->arrive('Alex Smith <'.FakeGmail::ACCOUNT.'>', 'Fwd: PO 4471 for Arena load-in', [
            'thread' => $r1->gmail_thread_id, 'labels' => ['SENT'], 'at' => now()->timestamp, 'files' => [$invoice->number.'.pdf' => '%PDF-1.4 copy'],
        ])['id'];
        $this->gmail->messages[$fwd]['headers']['To'] = 'Books <books@accounts.example.test>';

        $this->at('2026-07-09 09:00');
        $this->actingAs(User::factory()->create());
        $said = $this->postJson('/invoices/'.$invoice->id.'/paid-wait')->assertOk()->json('message');

        $this->assertStringNotContainsString('already sent from your Gmail', $said);
        $this->assertStringContainsString('The reminder for '.$invoice->number.' wasn’t in your drafts any more.', $said);
        $this->assertSame([0, 'removed'], [(int) $invoice->fresh()->reminder_count, $r1->fresh()->status]);
        $this->assertSame(0, AuditEvent::query()->where('action', 'invoice.reminder_sent')->count());
    }

    /** You open the reminder in Gmail and change who it's to and its words: Gmail saves it without X-Expend-Ref. */
    private function editReminderInGmail(string $draftId, string $to): void
    {
        $id = $this->gmail->edit($draftId, ['To' => $to], "Hi,\n\nJust a nudge on this one, could you pass it to whoever pays?\n\nAlex");
        $this->gmail->messages[$id]['headers'] = array_filter($this->gmail->messages[$id]['headers'],
            fn ($k) => strtolower((string) $k) !== strtolower(GmailDrafts::REF_HEADER), ARRAY_FILTER_USE_KEY);
    }

    // Final round: a reminder you edited in Gmail (its X-Expend-Ref dropped) and sent in its conversation to someone
    // Expend doesn't know for the client (their group's payables team) is the reminder going, as in the live release:
    // recorded as sent and counted, never "deleted without being sent" with Make a reminder offered again.
    public function test_an_edited_reminder_sent_to_someone_new_is_recorded_as_sent_by_the_hourly_check(): void
    {
        $invoice = $this->sentWithPo();
        $this->at('2026-07-08 09:00');
        $r1 = app(ChaseLadder::class)->make($invoice->fresh())['email'];
        $this->assertSame(['drafted', 'accounts@acme.example.test'], [$r1->status, $r1->to_address]);

        $this->at('2026-07-08 09:20');
        $this->editReminderInGmail($r1->gmail_draft_id, 'Acme Group Payables <payables@acme-group.example.test>');
        $sent = $this->gmail->sendByHand($r1->gmail_draft_id);
        $this->assertSame($r1->gmail_thread_id, $sent['threadId']);
        $this->assertArrayNotHasKey(GmailDrafts::REF_HEADER, $this->gmail->messages[$sent['id']]['headers']);

        $this->at('2026-07-08 10:00');
        app(InvoiceEmails::class)->checkAll();

        $fresh = $invoice->fresh();
        $this->assertSame(['sent', 'payables@acme-group.example.test', $sent['id']], [$r1->fresh()->status, $r1->fresh()->to_address, $r1->fresh()->gmail_message_id]);
        $this->assertSame(1, (int) $fresh->reminder_count);
        $this->assertNotNull($fresh->reminded_at);
        $this->assertSame(['invoice.reminder_sent'], AuditEvent::query()->whereIn('action', ['invoice.reminder_sent', 'invoice.gmail_draft_deleted'])->pluck('action')->all());
    }

    // Final round: the same through They've paid (takeOut): the edited reminder already sent is recorded, not closed
    // as gone; a forward of the invoice to your accountant in the conversation still isn't (the test above this one).
    public function test_they_ve_paid_records_an_edited_reminder_sent_to_someone_new(): void
    {
        $invoice = $this->sentWithPo();
        $this->at('2026-07-08 09:00');
        $r1 = app(ChaseLadder::class)->make($invoice->fresh())['email'];
        $this->editReminderInGmail($r1->gmail_draft_id, 'Acme Group Payables <payables@acme-group.example.test>');
        $this->gmail->sendByHand($r1->gmail_draft_id);

        $this->at('2026-07-08 09:30');
        $this->actingAs(User::factory()->create());
        $said = $this->postJson('/invoices/'.$invoice->id.'/paid-wait')->assertOk()->json('message');

        $this->assertStringContainsString('The reminder for '.$invoice->number.' was already sent from your Gmail.', $said);
        $this->assertSame([1, 'sent'], [(int) $invoice->fresh()->reminder_count, $r1->fresh()->status]);
        $this->assertSame(0, AuditEvent::query()->where('action', 'invoice.gmail_draft_gone')->count());
    }

    // Sixth round: when the reminder's draft is gone and Gmail then fails before Expend can see whether it was sent, the
    // words don't ask you to delete a draft that isn't there.
    public function test_they_ve_paid_says_it_couldnt_check_when_the_reminder_draft_is_gone_and_gmail_fails(): void
    {
        $invoice = $this->sentWithPo();
        $this->at('2026-07-08 09:00');
        $r1 = app(ChaseLadder::class)->make($invoice->fresh())['email'];
        $this->gmail->deleteByHand($r1->gmail_draft_id);
        $this->gmail->failNext(500, 'threads/', 9);
        $this->gmail->failNext(500, 'messages', 9);

        $this->at('2026-07-09 09:00');
        $this->actingAs(User::factory()->create());
        $said = $this->postJson('/invoices/'.$invoice->id.'/paid-wait')->assertOk()->json('message');

        $this->assertStringContainsString(InvoiceEmails::GONE_UNCHECKED, $said);
        $this->assertStringNotContainsString('may still be in your Gmail drafts', $said);
        $this->assertSame('drafted', $r1->fresh()->status, 'Looked at again within the hour');

        // The same from the to-do list or Telegram.
        $this->gmail->failNext(500, 'threads/', 9);
        $this->gmail->failNext(500, 'messages', 9);
        $told = app(TodoActions::class)->run('inv_paid_wait', (string) $invoice->id);
        $this->assertStringContainsString(InvoiceEmails::GONE_UNCHECKED, $told);
        $this->assertStringNotContainsString('may still be in your Gmail drafts', $told);
    }
}
