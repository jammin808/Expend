<?php

namespace Tests\Feature\Invoices;

use App\Domain\Invoices\BankRate;
use App\Domain\Invoices\ChaseLadder;
use App\Domain\Invoices\InvoiceClosing;
use App\Domain\Invoices\InvoiceEmails;
use App\Domain\Invoices\InvoiceMailer;
use App\Domain\Invoices\InvoicePayments;
use App\Domain\Invoices\InvoiceService;
use App\Domain\Invoices\LateCharges;
use App\Domain\Telegram\Telegram;
use App\Domain\Todo\ChangedSince;
use App\Domain\Todo\Fingerprints;
use App\Domain\Todo\TodoList;
use App\Jobs\ConfirmBankRate;
use App\Jobs\PrepareInvoiceEmail;
use App\Mail\InvoiceEmail as InvoiceMail;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\Setting;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Stage T1 review fixes (late-payment charges): each test is a scenario the review found, with the behaviour now. Going
 * back marks an open reminder that asks for charges as edited for good; a waiting try works the charges out again
 * before it first writes; money paid back or waiting in the Inbox gives no figures and no tick; a ticked claim is never
 * one-tap and the to-do item says when the draft doesn't carry it; a part payment since the draft is a difference; a
 * recorded Bank Rate difference is checked again daily; the sent day and today are London days; a one-tap Send sends
 * only the row it checked; Expend's email goes only with the charges its sheet showed; payments on a replaced invoice
 * are dated; and under a penny a day reads "less than 1p". Generic names only (Alex Smith, Acme Events,
 * *.example.test).
 */
class LateClaimReviewFixesTest extends TestCase
{
    use InvoiceEmailFixtures;
    use LateChargeFixtures;
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_24_000001_late_payment_claims.php';

    /** @var list<array> the messages sent to Telegram */
    private array $messages = [];

    /** The Bank of England's answer (CSV), or null for 404. */
    private ?string $boe = null;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        // Telegram's and the Bank of England's answers first: the fake Gmail answers everything else.
        Http::fake([
            'api.telegram.org/*' => function (Request $r) {
                if (str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/sendMessage')) {
                    $this->messages[] = $r->data();
                }

                return Http::response(['ok' => true, 'result' => ['message_id' => count($this->messages) + 1]]);
            },
            BankRate::URL.'*' => fn () => $this->boe === null ? Http::response('', 404) : Http::response($this->boe, 200, ['Content-Type' => 'text/csv']),
        ]);
        $this->setUpInvoiceEmails();
    }

    /** Issued on 5 June (due 5 July) into Gmail, and sent from there the same day: £650.00 to Acme Events, a business. */
    private function gmailSentInvoice(): Invoice
    {
        $this->travelTo('2026-06-05 10:00:00');
        $this->client(['client_type' => 'business']);
        $emails = app(InvoiceEmails::class);
        $invoice = $emails->issueToGmail($this->draftInvoice(), '2026-06-05')['invoice'];
        $this->gmail->sendByHand(InvoiceEmails::open($invoice)->gmail_draft_id);
        $this->assertSame('sent', $emails->check(InvoiceEmails::open($invoice)));

        return $invoice->fresh();
    }

    private function tick(Invoice $invoice, bool $on): string
    {
        return LateCharges::tick($invoice->fresh(), $on, (string) Fingerprints::of(LateCharges::CODE, (string) $invoice->id));
    }

    /** The overdue invoice's to-do item: its words, and each button as [code, label, link]. */
    private function todo(Invoice $invoice): array
    {
        $item = collect(TodoList::build(100)['items'])->firstWhere('key', 'invoice_overdue:'.$invoice->id);
        $this->assertNotNull($item);

        return [$item['detail'], array_map(fn (array $a) => [$a['code'], $a['label'], $a['href'] ?? null], $item['actions'])];
    }

    /** The invoice page's late-payment card (InvoiceController::issuedView late_charges). */
    private function card(Invoice $invoice): ?array
    {
        $page = $this->get("/invoices/{$invoice->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('invoices/show', false))->viewData('page');

        return json_decode(json_encode($page['props']), true)['issued']['late_charges'];
    }

    private function draftText(Invoice $invoice): string
    {
        return (string) $this->gmail->draft(InvoiceEmails::open($invoice, 'reminder')->gmail_draft_id)['text'];
    }

    /** What went from Gmail asking for statutory interest. */
    private function sentWithCharges(): array
    {
        return collect($this->gmail->sent())->map(fn ($m) => (string) ($m['text'] ?? ''))->filter(fn ($t) => str_contains($t, 'statutory interest'))->values()->all();
    }

    /** Finding 1: rolled back, an open reminder asking for charges reads as edited for good; nothing goes in one tap. */
    public function test_after_going_back_a_reminder_asking_for_charges_reads_as_edited_for_good(): void
    {
        $invoice = $this->gmailSentInvoice();
        $this->travelTo('2026-08-14 10:00:00');
        $this->tick($invoice, true);
        $row = app(ChaseLadder::class)->make($invoice->fresh())['email']->fresh();
        $this->assertSame('11.75', $row->late_rate);
        $this->assertStringContainsString('statutory interest', $this->draftText($invoice));
        // One in the drafts of the Google account connected before (opened again when it's connected), and the
        // invoice's own email row: the first is marked too, the second isn't touched.
        $away = $row->replicate();
        $away->forceFill(['status' => 'elsewhere', 'gmail_draft_id' => 'away-1', 'draft_message_id' => 'm-away-1', 'current_message_id' => 'm-away-1'])->save();
        $own = InvoiceEmail::query()->where('invoice_id', $invoice->id)->where('kind', 'invoice')->sole();
        $ownIds = [$own->draft_message_id, $own->current_message_id];

        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => self::MIGRATION]), Artisan::output());

        $back = InvoiceEmail::query()->findOrFail($row->id);
        $this->assertSame('expend-late-charges-rollback', $back->draft_message_id);
        $this->assertSame($row->current_message_id ?? $row->draft_message_id, $back->current_message_id);
        $this->assertSame('expend-late-charges-rollback', InvoiceEmail::query()->findOrFail($away->id)->draft_message_id);
        $this->assertSame($ownIds, [$own->fresh()->draft_message_id, $own->fresh()->current_message_id]);

        // As the release before reads it (Gmail message ids only, no late_* columns, no ticks): edited, and its hourly
        // check (which rewrites current_message_id only) doesn't undo that.
        $emails = app(InvoiceEmails::class);
        foreach ([0, 1] as $hour) {
            $this->travel($hour)->hours();
            $this->assertSame('edited', $emails->check($back->fresh()));
            $this->assertSame('expend-late-charges-rollback', $back->fresh()->draft_message_id);
        }
        $back = $back->fresh();
        $this->assertTrue($back->current_message_id !== null && $back->current_message_id !== $back->draft_message_id, 'The to-do list and Telegram read it as edited');
        $this->assertSame('It was changed in Gmail: send it there.', $emails->oneTapProblem($invoice->fresh(), 'reminder', false, false));
        $this->assertSame('It was changed in Gmail: send it there.', $emails->oneTapProblem($invoice->fresh(), 'reminder', true, false));
        // The release before's one-tap Send sends the open row's draft_message_id as the version: refused.
        try {
            $emails->send($invoice->fresh(), (string) $back->draft_message_id, 'reminder');
            $this->fail('Sent in one tap after going back');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(InvoiceEmails::CHANGED, $e->getCode());
        }
        $this->assertSame([], $this->sentWithCharges());

        // Forward again: still edited, never one tap.
        $this->assertSame(0, Artisan::call('migrate', ['--path' => self::MIGRATION]), Artisan::output());
        try {
            $emails->sendOneTap($invoice->fresh(), 'reminder');
            $this->fail('Sent in one tap after coming forward again');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Not sent: it was changed in Gmail: send it there.', $e->getMessage());
        }
        $this->assertSame([], $this->sentWithCharges());
    }

    /** Finding 2: a try waiting since before you unticked writes the reminder without the charges. */
    public function test_a_waiting_try_writes_no_charges_after_you_untick(): void
    {
        $invoice = $this->gmailSentInvoice();
        $this->travelTo('2026-08-14 10:00:00');
        $this->tick($invoice, true);
        Queue::fake();
        $this->gmail->down = true;
        $row = app(ChaseLadder::class)->make($invoice->fresh())['email'];
        $this->assertSame(['pending', '11.75'], [$row->status, $row->late_rate]);
        $this->assertSame('Taken off. Reminders won’t mention late-payment charges.', $this->tick($invoice, false));

        $this->gmail->down = false;
        (new PrepareInvoiceEmail($invoice->id, 'reminder'))->handle(app(InvoiceEmails::class));
        $open = InvoiceEmails::open($invoice, 'reminder');
        $this->assertSame($row->id, $open->id);
        $this->assertNull($open->late_rate);
        $this->assertNull($open->late_owed_minor);
        $this->assertStringNotContainsString('statutory interest', $this->draftText($invoice));
        $this->assertNull(app(InvoiceEmails::class)->oneTapProblem($invoice->fresh(), 'reminder', live: false), 'As made, without charges: one tap is fine');
    }

    /** Finding 2: ticked while it waits, or a part payment since: the try writes today's figures. */
    public function test_a_waiting_try_writes_todays_charges_when_they_changed(): void
    {
        $invoice = $this->gmailSentInvoice();
        $this->travelTo('2026-08-14 10:00:00');
        $this->tick($invoice, true);
        Queue::fake();
        $this->gmail->down = true;
        $row = app(ChaseLadder::class)->make($invoice->fresh())['email'];
        $this->assertSame(65000, $row->late_owed_minor);

        // £500.00 comes in and is decided while it waits; the next day the try goes through.
        $this->income(50000, WorkJob::query()->findOrFail($invoice->work_job_id), $invoice, on: '2026-08-14');
        $this->travelTo('2026-08-15 10:00:00');
        $this->gmail->down = false;
        (new PrepareInvoiceEmail($invoice->id, 'reminder'))->handle(app(InvoiceEmails::class));
        $open = InvoiceEmails::open($invoice, 'reminder');
        $this->assertSame([15000, '2026-08-15'], [$open->late_owed_minor, $open->late_to->format('Y-m-d')]);
        $this->assertStringContainsString('on top of the £150.00 still due.', $this->draftText($invoice));
        $this->assertStringNotContainsString('£650.00 still due', $this->draftText($invoice));
    }

    /** Finding 2: once Gmail has it (made without answering), the frozen words stay: adopted as made, even unticked. */
    public function test_once_gmail_has_it_the_frozen_words_stay(): void
    {
        $invoice = $this->gmailSentInvoice();
        $this->travelTo('2026-08-14 10:00:00');
        $this->tick($invoice, true);
        Queue::fake();
        $made = count($this->gmail->created);
        $this->gmail->timeoutAfterCreate = true;
        $row = app(ChaseLadder::class)->make($invoice->fresh())['email'];
        $this->assertSame(['pending', '11.75'], [$row->status, $row->late_rate]);
        $this->gmail->timeoutAfterCreate = false;
        $this->tick($invoice, false);

        (new PrepareInvoiceEmail($invoice->id, 'reminder'))->handle(app(InvoiceEmails::class));
        $open = InvoiceEmails::open($invoice, 'reminder');
        $this->assertSame(['11.75', $made + 1], [$open->late_rate, count($this->gmail->created)], 'Not written again');
        $this->assertNotNull($open->draft_message_id, 'Adopted as Expend made it (its words match the frozen ones)');
        $this->assertStringContainsString('statutory interest', $this->draftText($invoice));
        $this->assertSame('It asks for late-payment charges: read it in Gmail before it goes.', app(InvoiceEmails::class)->oneTapProblem($invoice->fresh(), 'reminder', live: false));
    }

    /** Finding 3: a payment reversed (or paid back) after the due date: no figures, no tick. */
    public function test_money_paid_back_gives_no_figures_and_no_tick(): void
    {
        $invoice = $this->lateInvoice(500000, '2026-10-03'); // due 2 November 2026
        $this->income(500000, $this->jobOf($invoice), $invoice, on: '2026-10-20'); // paid on time
        $this->income(-500000, $this->jobOf($invoice), $invoice, on: '2026-11-12'); // paid back
        $this->travelTo('2026-12-12 10:00:00');
        $c = LateCharges::for($invoice->fresh());
        $this->assertSame(['paid_back', 500000, false], [$c['state'], $c['refunded_minor'], $c['on']]);
        foreach (['interest_minor', 'fixed_minor', 'debt_at_start_minor', 'segments'] as $key) {
            $this->assertArrayNotHasKey($key, $c);
        }
        try {
            $this->tick($invoice, true);
            $this->fail('Ticked with money paid back');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('You paid money back against this invoice, so chasing it would ask for money that isn’t owed.', $e->getMessage());
        }
        $this->assertNull(LateCharges::forReminder($invoice->fresh()));

        // Paid back out of the job's income (naming no invoice): the same.
        $other = $this->lateInvoice(500000, '2026-10-03');
        $this->income(500000, $this->jobOf($other), null, on: '2026-10-20');
        $this->income(-500000, $this->jobOf($other), null, on: '2026-11-12');
        $this->travelTo('2026-12-12 10:00:00');
        $this->assertSame(['paid_back', 500000], [LateCharges::for($other->fresh())['state'], LateCharges::for($other->fresh())['refunded_minor']]);
    }

    /** Finding 4: ticked after the reminder was made: no one-tap Send, the item says the draft doesn't ask for them. */
    public function test_the_todo_item_and_telegram_never_send_a_draft_without_the_ticked_charges(): void
    {
        $invoice = $this->gmailSentInvoice();
        $this->travelTo('2026-08-14 10:00:00');
        $plain = app(ChaseLadder::class)->make($invoice->fresh())['email'];
        $this->assertNull($plain->fresh()->late_rate);
        $this->assertContains(['inv_chase_send', 'Send the reminder', null], $this->todo($invoice)[1], 'Before the tick: one tap');

        $this->tick($invoice, true);
        [$detail, $actions] = $this->todo($invoice);
        $this->assertStringEndsWith('. A reminder is in your Gmail drafts, but it doesn’t ask for the late-payment charges you ticked (£48.36 today) yet: write it again on the invoice’s page.', $detail);
        $this->assertStringNotContainsString('Your next reminder will also ask', $detail);
        $this->assertSame([['link', 'Open the invoice', '/invoices/'.$invoice->id.'#remind']], $actions);
        $emails = app(InvoiceEmails::class);
        $this->assertSame('You ticked late-payment charges for this invoice: look at the reminder on the invoice’s page before it goes.', $emails->oneTapProblem($invoice->fresh(), 'reminder', live: false));
        try {
            $emails->sendOneTap($invoice->fresh(), 'reminder');
            $this->fail('A reminder without the ticked charges went in one tap');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Not sent: you ticked late-payment charges for this invoice: look at the reminder on the invoice’s page before it goes.', $e->getMessage());
        }

        // Telegram's overdue nudge: the link to the invoice, not [Send it].
        Setting::put('telegram_bot_token', '123:abc');
        Setting::put('telegram_chat_id', '42');
        Setting::put('telegram_buttons_on', true);
        $this->artisan('ledger:invoice-nudges')->assertSuccessful();
        $nudge = collect($this->messages)->first(fn (array $m) => str_contains($m['text'], 'overdue'));
        $this->assertNotNull($nudge);
        $this->assertStringEndsWith('A reminder is in your Gmail drafts, but it doesn’t ask for the late-payment charges you ticked (£48.36 today) yet: write it again on the invoice’s page.', $nudge['text']);
        $buttons = collect($nudge['reply_markup']['inline_keyboard'] ?? [])->flatten(1)->map(fn ($b) => [$b['text'], $b['callback_data'] ?? $b['url'] ?? null])->all();
        $this->assertSame(['Open the invoice', url('/invoices/'.$invoice->id.'#remind')], $buttons[0]);
        $this->assertNotContains(Telegram::callbackData('inv_chase_send', (string) $invoice->id), array_column($buttons, 1));

        // Written again on the invoice's page: it asks for them, and still no one tap.
        $again = app(ChaseLadder::class)->make($invoice->fresh());
        $this->assertSame('replaced', $plain->fresh()->status);
        $this->assertStringContainsString('It asks for £48.36 in late-payment charges.', $again['message']);
        [$detail, $actions] = $this->todo($invoice);
        $this->assertStringEndsWith(' A reminder is in your Gmail drafts. Your next reminder will also ask for late-payment charges (£48.36 today).', $detail);
        $this->assertSame([['link', 'Open the invoice', '/invoices/'.$invoice->id.'#remind']], $actions);
        $this->assertSame([], $this->sentWithCharges());
    }

    /** Finding 5: a part payment after the draft: the page says write it again, and "Make a reminder" does. */
    public function test_a_part_payment_after_the_draft_is_a_difference(): void
    {
        $invoice = $this->gmailSentInvoice();
        $this->travelTo('2026-08-14 10:00:00');
        $this->tick($invoice, true);
        $row = app(ChaseLadder::class)->make($invoice->fresh())['email'];
        $this->assertStringContainsString('on top of the £650.00 still due', $this->draftText($invoice));
        $this->assertFalse($this->card($invoice)['draft_differs']);

        $this->income(50000, WorkJob::query()->findOrFail($invoice->work_job_id), $invoice, on: '2026-08-15');
        $this->travelTo('2026-08-16 10:00:00');
        $this->assertSame(15000, LateCharges::forReminder($invoice->fresh())['owed_minor']);
        $card = $this->card($invoice);
        $this->assertSame([true, true], [$card['draft_differs'], $card['draft_has']], 'The card shows "Write the reminder again"');
        $this->assertStringContainsString('its late-payment charges no longer match', $this->todo($invoice)[0]);

        $made = app(ChaseLadder::class)->make($invoice->fresh());
        $this->assertSame('replaced', $row->fresh()->status);
        $this->assertStringNotContainsString('already in your Gmail drafts', $made['message']);
        $this->assertStringContainsString('on top of the £150.00 still due', $this->draftText($invoice));
        $this->assertStringNotContainsString('£650.00 still due', $this->draftText($invoice));
        $this->assertFalse($this->card($invoice)['draft_differs']);
    }

    /** Finding 6: a recorded difference is asked about again each day, and clears once the Bank agrees with the file. */
    public function test_a_recorded_difference_is_checked_again_until_it_clears(): void
    {
        $this->travelTo('2027-01-10 10:17:00');
        Setting::put(BankRate::CHECKED, ['2026-12-31' => ['pct' => '4.00', 'row_date' => '2026-12-31', 'checked_at' => '2027-01-05T10:17:00+00:00']]);
        Setting::put(BankRate::LAST_CHECK, ['ok' => true, 'at' => '2027-01-05T10:17:00+00:00', 'mismatch' => [['date' => '2026-06-30', 'file' => '3.75', 'boe' => '3.50']]]);
        $this->assertSame([], BankRate::needed(CarbonImmutable::parse('2027-01-10')));
        $invoice = $this->lateInvoice(135000, '2026-10-03');
        $this->travelTo('2027-01-10 10:17:00');
        $this->assertSame(['no_rate', true], [LateCharges::for($invoice->fresh())['state'], LateCharges::for($invoice->fresh())['held']]);

        Queue::fake();
        $this->artisan('ledger:bank-rate')->expectsOutputToContain('30 Jun 2026')->assertSuccessful();
        Queue::assertPushed(ConfirmBankRate::class);

        // The Bank still says 3.50 on 30 June 2026: still held.
        $csv = function (callable $rate): string {
            $lines = ['DATE,IUDBEDR'];
            for ($d = CarbonImmutable::parse('2026-06-01'); $d->lte(CarbonImmutable::parse('2027-01-08')); $d = $d->addDay()) {
                if (! $d->isWeekend()) {
                    $lines[] = $d->format('d M Y').','.$rate($d);
                }
            }

            return implode("\r\n", $lines)."\r\n";
        };
        $this->boe = $csv(fn (CarbonImmutable $d) => $d->format('Y-m-d') < '2026-11-05' ? '3.5' : '4');
        (new ConfirmBankRate)->handle();
        $this->assertSame(['2026-06-30'], BankRate::mismatched());
        $this->assertTrue(LateCharges::for($invoice->fresh())['held']);

        // The Bank agrees with the file: the difference clears and the charges can be worked out again.
        $this->boe = $csv(fn (CarbonImmutable $d) => $d->format('Y-m-d') < '2026-11-05' ? '3.75' : '4');
        (new ConfirmBankRate)->handle();
        $this->assertSame([], BankRate::mismatched());
        $this->assertSame(['ready', '11.75'], [LateCharges::for($invoice->fresh())['state'], LateCharges::for($invoice->fresh())['rate']]);
        $this->artisan('ledger:bank-rate')->expectsOutput('Nothing to check.')->assertSuccessful();
    }

    /** Finding 7: sent at 00:30 on a summer morning, it went that London day: interest starts from its terms after it. */
    public function test_the_sent_day_is_a_london_day(): void
    {
        $invoice = $this->lateInvoice(135000, '2026-10-01'); // issued 1 October, 30 days' terms: due 31 October
        $sent = CarbonImmutable::parse('2026-10-03 00:30:00', 'Europe/London')->setTimezone('UTC');
        $this->assertSame('2026-10-02 23:30:00', $sent->format('Y-m-d H:i:s'));
        Invoice::query()->whereKey($invoice->id)->update(['sent_at' => $sent->format('Y-m-d H:i:s')]);

        // Sent 3 October + 30 days = 2 November: interest from 3 November (40 days to 12 December).
        $c = LateCharges::for($invoice->fresh(), CarbonImmutable::parse('2026-12-12'));
        $this->assertSame(['2026-11-03', 40], [$c['from'], $c['days']]);
        $this->assertSame(['days' => 40, 'stage' => 3, 'from' => '2026-11-02'], ChaseLadder::overdue($invoice->fresh(), CarbonImmutable::parse('2026-12-12')));
    }

    /** Finding 7: at 00:30 on a summer night in London (still the day before in UTC), the reminder and its paragraph agree. */
    public function test_a_reminder_made_just_after_midnight_counts_londons_today(): void
    {
        $invoice = $this->lateInvoice(135000, '2026-06-05'); // due 5 July
        $this->travelTo(CarbonImmutable::parse('2026-08-14 00:30:00', 'Europe/London'));
        $this->assertSame('2026-08-13', now()->format('Y-m-d'), 'UTC is still on the 13th');
        $this->tick($invoice, true);
        $made = app(ChaseLadder::class)->make($invoice->fresh());
        $this->assertStringStartsWith('A reminder for INV-0001 (40 days overdue) is in your Gmail drafts, ready to send.', $made['message']);
        $this->assertStringContainsString('As this invoice is now 40 days overdue,', $this->draftText($invoice));
        $this->assertSame(['2026-07-06', '2026-08-14'], [$made['email']->late_from->format('Y-m-d'), $made['email']->late_to->format('Y-m-d')]);
    }

    /** Finding 8: a one-tap Send sends only the reminder it checked; one that took its place meanwhile isn't sent. */
    public function test_one_tap_send_sends_only_the_row_it_checked(): void
    {
        $invoice = $this->gmailSentInvoice();
        $this->travelTo('2026-08-14 10:00:00');
        $a = app(ChaseLadder::class)->make($invoice->fresh())['email']->fresh();
        $this->assertNull(app(InvoiceEmails::class)->oneTapProblem($invoice->fresh(), 'reminder', live: false));
        $sentBefore = count($this->gmail->sent());

        // While the press looks at A in Gmail, A is replaced by B, which asks for late-payment charges.
        $done = false;
        $this->gmail->before = function (Request $request, string $path) use ($a, &$done) {
            if ($done || $request->method() !== 'GET' || ! str_starts_with($path, 'drafts/'.$a->gmail_draft_id)) {
                return;
            }
            $done = true;
            InvoiceEmail::query()->whereKey($a->id)->update(['status' => 'replaced']);
            $b = $a->replicate();
            $b->forceFill(['status' => 'drafted'] + LateCharges::columns(['owed_minor' => 65000, 'interest_minor' => 836, 'daily_minor' => 20,
                'fixed_minor' => 4000, 'rate' => '11.75', 'from' => '2026-07-06', 'to' => '2026-08-14']))->save();
        };
        try {
            app(InvoiceEmails::class)->sendOneTap($invoice->fresh(), 'reminder');
            $this->fail('The reminder that took its place went in one tap');
        } catch (ChangedSince $e) {
            $this->assertSame((new ChangedSince)->getMessage(), $e->getMessage());
        }
        $this->assertTrue($done);
        $this->assertSame($sentBefore, count($this->gmail->sent()), 'Nothing went');
    }

    /** Finding 9: Expend's own email goes only with the charges its send sheet showed. */
    public function test_the_emailed_reminder_goes_only_with_the_charges_the_sheet_showed(): void
    {
        Setting::put('gmail_scopes', []);
        Setting::put('mail_method', 'server');
        Mail::fake();
        $invoice = $this->lateInvoice(135000, '2026-10-03');
        $this->travelTo('2026-12-12 10:00:00');
        $send = fn (array $extra) => $this->from("/invoices/{$invoice->id}")
            ->post("/invoices/{$invoice->id}/send", ['to' => 'accounts@acme.example.test', 'reminder' => true] + $extra);

        // Opened before the tick (no paragraph, an empty mark), ticked in another tab, then Send: refused.
        $before = $this->card($invoice);
        $this->assertSame(['', null], [$before['paragraph_fp'], $before['paragraph']]);
        $this->tick($invoice, true);
        $send(['late_fp' => $before['paragraph_fp']])->assertSessionHas('error', InvoiceMailer::LATE_CHANGED);
        // Without the field (a page from before) while a claim would go: refused too.
        $send([])->assertSessionHas('error', InvoiceMailer::LATE_CHANGED);

        // Opened with the tick: its mark is the paragraph it shows. Unticked in another tab since: refused.
        $shown = $this->card($invoice);
        $this->assertSame(LateCharges::fingerprint(LateCharges::forReminder($invoice->fresh()), $invoice->fresh()), $shown['paragraph_fp']);
        $this->assertSame(16, strlen($shown['paragraph_fp']));
        $this->tick($invoice, false);
        $send(['late_fp' => $shown['paragraph_fp']])->assertSessionHas('error', InvoiceMailer::LATE_CHANGED);
        // Ticked again, and a day later the paragraph reads differently (interest up to another day): refused.
        $this->tick($invoice, true);
        $this->travelTo('2026-12-13 10:00:00');
        $send(['late_fp' => $shown['paragraph_fp']])->assertSessionHas('error', InvoiceMailer::LATE_CHANGED);
        Mail::assertNothingQueued();
        $this->assertSame(0, InvoiceEmail::query()->where('kind', 'reminder')->count());

        // As shown: it goes, with the paragraph it showed.
        $shown = $this->card($invoice);
        $send(['late_fp' => $shown['paragraph_fp']])->assertSessionHas('success');
        Mail::assertQueued(InvoiceMail::class, fn (InvoiceMail $m) => $m->reminder && $m->late !== null
            && str_contains((string) $m->content()->htmlString, e((string) $shown['paragraph'])));
    }

    /** Finding 9: with no charges, the sheet's empty mark (or none at all) sends as before. */
    public function test_a_reminder_without_charges_sends_as_before(): void
    {
        Setting::put('gmail_scopes', []);
        Setting::put('mail_method', 'server');
        Mail::fake();
        $invoice = $this->lateInvoice(135000, '2026-10-03');
        $this->travelTo('2026-12-12 10:00:00');
        $this->from("/invoices/{$invoice->id}")->post("/invoices/{$invoice->id}/send", ['to' => 'accounts@acme.example.test', 'reminder' => true, 'late_fp' => ''])
            ->assertSessionHas('success');
        $this->travelTo('2026-12-14 10:00:00');
        $this->from("/invoices/{$invoice->id}")->post("/invoices/{$invoice->id}/send", ['to' => 'accounts@acme.example.test', 'reminder' => true])
            ->assertSessionHas('success');
        Mail::assertQueued(InvoiceMail::class, 2);
    }

    /** Findings 10 and B: the card is told the open draft still asks for the charges, whatever its state. */
    public function test_the_card_says_the_draft_still_asks_for_them_in_every_state(): void
    {
        $invoice = $this->gmailSentInvoice();
        $this->travelTo('2026-08-14 10:00:00');
        $this->tick($invoice, true);
        app(ChaseLadder::class)->make($invoice->fresh());
        $client = Client::query()->where('name', 'Acme Events')->sole();

        $client->forceFill(['own_interest_terms' => true])->save();
        $card = $this->card($invoice);
        $this->assertSame(['own_terms', true, true], [$card['state'], $card['draft_differs'], $card['draft_has']]);
        $client->forceFill(['own_interest_terms' => null, 'client_type' => 'individual'])->save();
        $this->assertSame(['person', true, true], [$this->card($invoice)['state'], $this->card($invoice)['draft_differs'], $this->card($invoice)['draft_has']]);
        $client->forceFill(['client_type' => null])->save();
        $this->assertSame(['ask_type', true], [$this->card($invoice)['state'], $this->card($invoice)['draft_differs']]);
        $client->forceFill(['client_type' => 'business'])->save();
        $this->income(20000, WorkJob::query()->findOrFail($invoice->work_job_id), $invoice, confirmed: false, on: '2026-08-14');
        $this->assertSame(['waiting', true, true], [$this->card($invoice)['state'], $this->card($invoice)['draft_differs'], $this->card($invoice)['draft_has']]);

        // "Write the reminder again" from there: written without them.
        $this->from("/invoices/{$invoice->id}")->post("/invoices/{$invoice->id}/reminder")->assertSessionHas('success');
        $this->assertSame([false, false], [$this->card($invoice)['draft_differs'], $this->card($invoice)['draft_has']]);
        $this->assertStringNotContainsString('statutory interest', $this->draftText($invoice));
    }

    /** Finding 11: money waiting in the Inbox: no figures, no tick, and the reminder leaves them out. */
    public function test_money_waiting_in_the_inbox_gives_no_figures_and_no_tick(): void
    {
        $invoice = $this->lateInvoice(135000, '2026-10-03');
        $this->travelTo('2026-12-12 10:00:00');
        $this->tick($invoice, true);
        $this->assertNotNull(LateCharges::forReminder($invoice->fresh()));
        $this->assertStringContainsString('Your next reminder will also ask for late-payment charges', $this->todo($invoice)[0]);

        $this->income(50000, $this->jobOf($invoice), $invoice, confirmed: false, on: '2026-12-11');
        $c = LateCharges::for($invoice->fresh());
        $this->assertSame(['waiting', 50000, true], [$c['state'], $c['waiting_minor'], $c['on']]);
        $this->assertArrayNotHasKey('interest_minor', $c);
        $this->assertNull(LateCharges::forReminder($invoice->fresh()), 'Ticked, but the next reminder leaves them out');
        $this->assertStringNotContainsString('late-payment', $this->todo($invoice)[0]);

        $this->tick($invoice, false);
        try {
            $this->tick($invoice, true);
            $this->fail('Ticked with money waiting');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('£500.00 that may be for this invoice is waiting in the Inbox: decide it first, then the charges are worked out again.', $e->getMessage());
        }
    }

    /** Finding 12a: a payment against the number a replacement took over is dated, so the charges are worked out. */
    public function test_payments_on_a_replaced_invoice_are_dated(): void
    {
        $old = $this->lateInvoice(135000, '2026-10-03');
        $job = $this->jobOf($old);
        $this->income(50000, $job, $old, on: '2026-10-20'); // paid against the old number, before it was due
        $service = app(InvoiceService::class);
        $service->void($old->fresh(), 'Wrong address');
        // Its replacement, for the same work: issued and sent the same day.
        $draft = $service->draftForJob($job->fresh());
        if ($draft->lines()->count() === 0) {
            $draft->allLines()->create(['description' => 'Hall rig', 'quantity' => 1, 'unit_price_minor' => 135000, 'amount_minor' => 135000, 'sort' => 0, 'included' => true]);
            Invoice::query()->whereKey($draft->id)->update(['total_minor' => 135000]);
        }
        $new = $service->issue($draft->fresh(), '2026-10-03')->fresh();
        $new->forceFill(['sent_at' => '2026-10-03 10:00:00'])->save();
        app(InvoiceClosing::class)->replaceWith($old->fresh(), $new);
        $this->assertSame(135000, (int) $new->total_minor);
        $this->assertSame([50000, 85000], [InvoicePayments::received([$new->fresh()])[$new->id]['paid'], InvoicePayments::received([$new->fresh()])[$new->id]['outstanding']]);

        $dated = InvoicePayments::dated($new->fresh());
        $this->assertSame([['2026-10-20', 50000]], array_map(fn (array $p) => [$p['date']->format('Y-m-d'), $p['amount']], $dated));
        $c = LateCharges::for($new->fresh(), CarbonImmutable::parse('2026-12-12'));
        $this->assertSame(['ready', 85000, 85000, 4000], [$c['state'], $c['owed_minor'], $c['debt_at_start_minor'], $c['fixed_minor']]);
    }

    /** Finding 12d: under a penny a day reads "less than 1p a day". */
    public function test_under_a_penny_a_day_reads_less_than_1p(): void
    {
        $invoice = $this->lateInvoice(2000, '2026-10-03');
        $c = LateCharges::for($invoice->fresh(), CarbonImmutable::parse('2026-12-12'));
        $this->assertSame(['ready', 0], [$c['state'], $c['daily_minor']]);
        $late = ['owed_minor' => $c['owed_minor'], 'interest_minor' => $c['interest_minor'], 'daily_minor' => 0, 'fixed_minor' => $c['fixed_minor'],
            'rate' => $c['rate'], 'from' => $c['from'], 'to' => $c['to']];
        $this->assertStringContainsString('(11.75% a year, simple; less than 1p a day until it’s paid)', LateCharges::paragraph($late, $invoice));
        $this->assertStringContainsString('; 43p a day until', LateCharges::paragraph(['daily_minor' => 43] + $late, $invoice));
    }
}
