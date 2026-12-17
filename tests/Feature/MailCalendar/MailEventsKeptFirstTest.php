<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Gmail\GmailChangeCheck;
use App\Domain\Gmail\GmailScanner;
use App\Domain\Gmail\NeedsYouLabel;
use App\Domain\Invoices\MailEvents;
use App\Domain\Jobs\JobGatherer;
use App\Domain\Todo\Dismissals;
use App\Domain\Todo\TodoList;
use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentArrival;
use App\Models\GmailMessage;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\MailCheck;
use App\Models\MailEvent;
use App\Models\Setting;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Feature\Invoices\FakeGmail;
use Tests\TestCase;

/**
 * Stage M, M9 (review fixes): which emails are a reply about an invoice or a remittance does not depend on which Gmail
 * search kept them first, mail written before the invoice went out is never "a reply about" it, only the newest reply
 * by date stays open, and "remittance" in a signature or a quoted email doesn't turn a question into "look for the
 * payment". The queue runs jobs at once here (a PO search the check queues runs inside the check).
 */
class MailEventsKeptFirstTest extends TestCase
{
    use RefreshDatabase;

    private FakeGmail $gmail;

    private Client $acme;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        $this->travelTo(CarbonImmutable::parse('2027-03-12 10:05', 'Europe/London'));
        $this->gmail = FakeGmail::install();
        Setting::put('po_found_seeded', true);
        $this->acme = Client::query()->create(['name' => 'Acme Events', 'billing_email' => 'Acme Accounts <accounts@acme-events.example.test>']);
    }

    private function check(string $trigger = 'hourly', int $round = 0): ?MailCheck
    {
        return app(GmailChangeCheck::class)->run($trigger, $round);
    }

    private function startHere(): void
    {
        Setting::put('gmail_history_id', (string) $this->gmail->historyId);
    }

    /** INV-0042 to Acme Events, sent at $sentAt into the Gmail conversation $thread. */
    private function invoice(string $thread, CarbonImmutable $sentAt): Invoice
    {
        $invoice = Invoice::query()->create(['status' => 'issued', 'number' => 'INV-0042', 'client_id' => $this->acme->id, 'currency' => 'GBP', 'total_minor' => 138000,
            'bill_to_name' => 'Acme Events', 'bill_to_email' => 'accounts@acme-events.example.test', 'issue_date' => $sentAt->toDateString(),
            'due_date' => $sentAt->addDays(30)->toDateString(), 'sent_at' => $sentAt, 'message_id' => 'inv-0042@alexsmith.example.test']);
        InvoiceEmail::query()->create(['invoice_id' => $invoice->id, 'kind' => 'invoice', 'route' => 'gmail', 'status' => 'sent', 'gmail_thread_id' => $thread,
            'rfc_message_id' => 'sent-inv-0042@mail.example.test', 'sent_at' => $sentAt]);

        return $invoice;
    }

    /** Another Acme job, coming up, with no PO yet: its PO is looked for in Gmail. */
    private function upcomingJob(): WorkJob
    {
        return WorkJob::query()->create(['title' => 'Spring Gala', 'client_id' => $this->acme->id, 'starts_on' => '2027-04-02', 'ends_on' => '2027-04-02',
            'location' => 'Harrogate Convention Centre', 'status' => 'booked']);
    }

    /** @return list<array> the to-do list's reply items */
    private function replyItems(): array
    {
        return array_values(array_filter(TodoList::build(200)['items'], fn (array $i) => str_starts_with($i['key'], 'inv_reply:')));
    }

    public function test_the_first_look_back_does_not_call_the_clients_booking_email_a_reply_about_the_invoice(): void
    {
        // The invoice went into the booking conversation 3 days ago; the client's booking email there is 10 days old.
        $this->invoice('tBOOK', CarbonImmutable::now()->subDays(3));
        $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Arena load-in booking', ['thread' => 'tBOOK',
            'text' => 'Hi Alex, confirming you for the Arena load-in.', 'at' => now()->subDays(10)->timestamp]);

        $this->check();

        $this->assertSame(1, GmailMessage::query()->where('thread_id', 'tBOOK')->count(), 'Kept (from the client)');
        $this->assertSame(0, MailEvent::query()->count());
        $this->assertSame([], $this->replyItems());
    }

    public function test_older_mail_fetched_with_the_conversation_never_replaces_the_real_reply(): void
    {
        $job = WorkJob::query()->create(['title' => 'Arena load-in', 'client_id' => $this->acme->id, 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-02',
            'location' => 'Leeds Arena', 'po_number' => '4471', 'status' => 'done']);
        // The booking conversation: the client's first email (not kept yet) and the PO (kept and linked by the rules).
        $old = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Arena load-in', ['thread' => 'tBOOK',
            'text' => 'Hi Alex, can you do 1 and 2 March?', 'at' => CarbonImmutable::parse('2027-02-10 09:00')->timestamp]);
        $po = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Re: Arena load-in', ['thread' => 'tBOOK',
            'text' => 'PO 4471 is yours for the Arena load-in.', 'at' => CarbonImmutable::parse('2027-02-20 09:00')->timestamp]);
        app(GmailScanner::class)->store($po['id'], 'job');
        app(JobGatherer::class)->gather($job, false);
        $this->assertSame($job->id, Document::query()->whereNull('parent_id')->sole()->work_job_id);
        // The invoice went into that conversation on 5 March; the client replied about it on 10 March.
        $invoice = $this->invoice('tBOOK', CarbonImmutable::parse('2027-03-05 09:00'));
        $this->startHere();
        $real = $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: Arena load-in', ['thread' => 'tBOOK',
            'text' => 'Thanks Alex, which bank account should we use?', 'at' => CarbonImmutable::parse('2027-03-10 09:00')->timestamp]);

        $this->check();

        $this->assertNotNull(GmailMessage::query()->where('message_id', $old['id'])->value('document_id'), 'The conversation fetch kept the old email');
        $realDoc = GmailMessage::query()->where('message_id', $real['id'])->value('document_id');
        $open = MailEvent::query()->whereNull('resolved_at')->get();
        $this->assertSame([[$realDoc, $invoice->id]], $open->map(fn (MailEvent $e) => [$e->document_id, $e->invoice_id])->all());
        $this->assertSame(1, MailEvent::query()->count(), 'The February emails are from before the invoice: no event at all');
        $this->assertStringStartsWith('10 Mar:', $this->replyItems()[0]['detail']);
    }

    public function test_a_reply_found_after_a_newer_one_is_closed_at_once(): void
    {
        $invoice = $this->invoice('tINV', CarbonImmutable::now()->subDays(20));
        $this->startHere();
        $newer = $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: Invoice INV-0042', ['thread' => 'tINV',
            'text' => 'Paying on Friday.', 'at' => now()->subHours(2)->timestamp]);
        $this->check();
        // An earlier reply in the same conversation, found later (by a job's search).
        $earlier = $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: Invoice INV-0042', ['thread' => 'tINV',
            'text' => 'Could you add the PO number?', 'at' => now()->subDays(5)->timestamp]);
        app(GmailScanner::class)->store($earlier['id'], 'job');

        $byMessage = MailEvent::query()->get()->keyBy('gmail_message_id');
        $this->assertNull($byMessage[$newer['id']]->resolved_at, 'The newest reply stays open');
        $this->assertSame('newer_reply', $byMessage[$earlier['id']]->resolved_why);
        $this->assertSame($invoice->id, $byMessage[$earlier['id']]->invoice_id);
    }

    public function test_a_remittance_a_jobs_po_search_kept_first_is_still_a_remittance_item(): void
    {
        $this->invoice('tINV', CarbonImmutable::now()->subDays(20));
        $job = $this->upcomingJob();
        $this->startHere();
        $remit = $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Remittance advice',
            ['text' => "Acme Events has paid INV-0042 (our PO 4471), £1,380.00 by BACS today.\nAcme Events Accounts"]);

        // Between two hourly checks you edit the other Acme job: its Gmail search runs (as after any job edit).
        app(JobGatherer::class)->gather($job);
        $this->assertSame('po_search', GmailMessage::query()->where('message_id', $remit['id'])->value('search'), 'The job’s PO search kept it first');
        $this->check();

        $event = MailEvent::query()->sole();
        $this->assertSame(['remittance', 138000], [$event->kind, $event->amount_minor]);
        $titles = array_column(TodoList::build(200)['items'], 'title');
        $this->assertContains('Remittance from Acme Events for £1,380: look for the payment', $titles);
    }

    public function test_the_first_look_back_still_finds_a_remittance_the_po_searches_keep_before_the_follow_up(): void
    {
        $this->invoice('tINV', CarbonImmutable::now()->subDays(20));
        $this->upcomingJob();
        // A busy fortnight: 16 crew emails from Acme, and (older) Acme's remittance advice naming a PO.
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Remittance advice',
            ['text' => 'We have paid INV-0042 (PO 4471), £1,380.00.', 'at' => now()->subDays(9)->timestamp]);
        foreach (range(1, 16) as $i) {
            $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Crew update '.$i, ['text' => 'Update '.$i, 'at' => now()->subDays(3)->addMinutes($i)->timestamp]);
        }

        $this->assertSame('partial', $this->check()->status, 'Fifteen kept, the rest wait for the follow-up');
        $this->check('more', 1);

        $this->assertSame(1, MailEvent::query()->where('kind', 'remittance')->count());
    }

    public function test_an_old_remittance_a_po_search_finds_is_not_an_item(): void
    {
        $this->invoice('tINV', CarbonImmutable::now()->subDays(100));
        $job = $this->upcomingJob();
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Remittance advice',
            ['text' => 'We have paid INV-0042 (PO 4471), £1,380.00.', 'at' => now()->subDays(80)->timestamp]);

        app(JobGatherer::class)->gather($job);

        $this->assertSame(0, MailEvent::query()->count(), 'Older than 60 days: no longer worth looking for');
    }

    public function test_remittance_in_the_accounts_teams_signature_leaves_a_question_a_reply(): void
    {
        $this->invoice('tINV', CarbonImmutable::now()->subDays(20));
        $this->startHere();
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: Invoice INV-0042', ['thread' => 'tINV',
            'text' => "Hi Alex,\nWe can't pay this one until it shows our PO number. Could you resend it?\n\nKind regards\nSam\n"
                ."Accounts Payable, Acme Events\nRemittance advice is emailed to suppliers once payment is made."]);

        $this->check();

        $this->assertSame('reply', MailEvent::query()->sole()->kind);
        $this->assertSame('Acme Events replied about INV-0042', $this->replyItems()[0]['title']);
    }

    public function test_a_remittance_written_in_the_body_of_a_reply_is_still_a_remittance(): void
    {
        $this->invoice('tINV', CarbonImmutable::now()->subDays(20));
        $this->startHere();
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: Invoice INV-0042', ['thread' => 'tINV',
            'text' => "Hi Alex,\nWe have paid this today, £1,380.00 by BACS.\n\nThanks,\nSam\n\nOn Mon, 22 Feb 2027 at 09:00, Alex Smith <alex@example.test> wrote:\n> Please find invoice INV-0042 attached."]);

        $this->check();

        $event = MailEvent::query()->sole();
        $this->assertSame(['remittance', 138000], [$event->kind, $event->amount_minor]);
    }

    /** A remittance from Acme for INV-0042, written at $at. */
    private function remittance(CarbonImmutable $at, string $client = 'Acme', string $text = "Acme Events has paid INV-0042, £1,380.00 by BACS today.\nAcme Events Accounts"): string
    {
        $from = $client === 'Acme' ? 'Acme Accounts <accounts@acme-events.example.test>' : 'Riverside Accounts <accounts@riverside.example.test>';

        return $this->gmail->arrive($from, 'Remittance advice', ['text' => $text, 'at' => $at->timestamp])['id'];
    }

    /** What the release before Stage M leaves for an email its job search kept: the rows, and nothing Stage M adds. */
    private function keptByTheReleaseBefore(string $id): void
    {
        app(GmailScanner::class)->store($id, 'job');
        MailEvent::query()->delete();
        DocumentArrival::query()->delete();
        Setting::query()->whereIn('key', ['gmail_history_id', 'gmail_needs_you_label_id'])->delete();
    }

    /** @return list<string> the to-do list's titles */
    private function titles(): array
    {
        TodoList::forget();

        return array_column(TodoList::build(200)['items'], 'title');
    }

    /** The README's way back and forward again: the two Stage M migrations rolled back, then migrated again. */
    private function rollBackAndComeForward(): void
    {
        $paths = ['database/migrations/2026_12_22_000001_mail_check_tables.php', 'database/migrations/2026_12_22_000002_gmail_messages_thread_checked_at.php'];
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => $paths]), Artisan::output());
        $this->assertSame(0, Artisan::call('migrate', ['--path' => $paths]), Artisan::output());
    }

    // Fifth round (deploy day): a remittance and an unanswered reply the release before kept last week (its job searches
    // keep a client's mail) are to-do items after the first check, which skips mail already kept in its look-back.
    public function test_a_remittance_and_a_reply_kept_by_the_release_before_are_items_on_deploy_day(): void
    {
        $invoice = $this->invoice('tINV', CarbonImmutable::now()->subDays(20));
        $this->keptByTheReleaseBefore($this->remittance(CarbonImmutable::now()->subDays(1)));
        $this->keptByTheReleaseBefore($this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: Invoice INV-0042', ['thread' => 'tINV',
            'text' => "Hi Alex,\nWe can't pay this until it shows our PO number. Could you resend it?\nSam", 'at' => now()->subDays(3)->timestamp])['id']);
        // Older than the look-back's 14 days: not looked at again.
        $this->keptByTheReleaseBefore($this->remittance(CarbonImmutable::now()->subDays(20), 'Acme', "We have paid INV-0042, £1,380.00.\nAcme Events Accounts"));

        $row = $this->check();

        $this->assertSame('search', $row->mode);
        $this->assertSame(['remittance', 'reply'], MailEvent::query()->orderBy('kind')->pluck('kind')->all());
        $this->assertContains('Remittance from Acme Events for £1,380: look for the payment', $this->titles());
        $this->assertContains('Acme Events replied about '.$invoice->number, $this->titles());

        // The next check (the change log) doesn't look at them again.
        $this->travel(1)->hours();
        $this->assertSame('history', $this->check()->mode);
        $this->assertSame(2, MailEvent::query()->count());
    }

    // Fifth round: an open remittance comes back after a rollback and redeploy; one you marked not relevant stays hidden
    // (it's keyed by its email), and never hides a different remittance that gets the same event id.
    public function test_after_a_rollback_open_items_come_back_and_a_not_relevant_never_hides_another_email(): void
    {
        $this->invoice('tINV', CarbonImmutable::now()->subDays(20));
        $riverside = Client::query()->create(['name' => 'Riverside Studios', 'billing_email' => 'Riverside Accounts <accounts@riverside.example.test>']);
        Invoice::query()->create(['status' => 'issued', 'number' => 'INV-0050', 'client_id' => $riverside->id, 'currency' => 'GBP', 'total_minor' => 45000,
            'bill_to_name' => 'Riverside Studios', 'bill_to_email' => 'accounts@riverside.example.test', 'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(30)->toDateString(), 'sent_at' => now(), 'message_id' => 'inv-0050@alexsmith.example.test']);
        $this->remittance(CarbonImmutable::now()->subDays(1));
        $this->check();
        $acme = MailEvent::query()->sole();
        $this->assertSame('remit:'.$acme->document_id, $acme->todoKey());

        // Open when going back: it comes back.
        $this->rollBackAndComeForward();
        $this->travel(1)->hours();
        $this->check();
        $this->assertContains('Remittance from Acme Events for £1,380: look for the payment', $this->titles(), 'Nothing was dealt with');

        // Marked not relevant, then back and forward again: still hidden.
        // The event dismissed is the one the first redeploy made again (a fresh table: its id starts again, on MariaDB too).
        $dismissed = MailEvent::query()->sole();
        Dismissals::dismiss($dismissed->todoKey(), null, 'Already sorted');
        $this->rollBackAndComeForward();
        $this->travel(1)->hours();
        $this->check();
        $this->assertSame(1, MailEvent::query()->count());
        $this->assertNotContains('Remittance from Acme Events for £1,380: look for the payment', $this->titles(), 'Still not relevant');

        // Two weeks on (the Acme email is past the look-back, so it isn't made again), back and forward once more: a new
        // remittance from Riverside gets the first event id again, and still shows.
        $this->travel(15)->days();
        $this->rollBackAndComeForward();
        $this->remittance(CarbonImmutable::now()->subMinutes(30), 'Riverside', "We have paid INV-0050, £450.00 by BACS.\nRiverside Studios Accounts");
        $this->check();

        $this->assertSame((int) $dismissed->id, (int) MailEvent::query()->sole()->id, 'The same id as the Acme remittance marked not relevant');
        $this->assertContains('Remittance from Riverside Studios for £450: look for the payment', $this->titles());
    }

    /** What an AI read records: DocumentReader::save sets documents.kind to the kind the model read (an email stays an email by its type). */
    private function readByAiAs(string $id, string $kind): void
    {
        DB::table('documents')->where('id', GmailMessage::query()->where('message_id', $id)->value('document_id'))->update(['kind' => $kind, 'status' => 'extracted']);
    }

    private function hasNeedsYou(string $id): bool
    {
        $label = array_search(NeedsYouLabel::LABEL, $this->gmail->labels, true);

        return $label !== false && in_array($label, $this->gmail->messages[$id]['labels'], true);
    }

    /** @return list<array> the to-do list's reply and remittance items */
    private function mailItems(): array
    {
        TodoList::forget();

        return array_values(array_filter(TodoList::build(200)['items'], fn (array $i) => str_starts_with($i['key'], 'inv_reply:') || str_starts_with($i['key'], 'remit:')));
    }

    // Sixth round (deploy day): mail the release before kept and read with AI has the kind the model read ('invoice',
    // 'other'); it is still an email, so the catch-up still makes its items.
    public function test_mail_the_release_before_read_with_ai_is_caught_up_on_deploy_day(): void
    {
        $this->invoice('tINV', CarbonImmutable::now()->subDays(20));
        $reply = $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: Invoice INV-0042', ['thread' => 'tINV',
            'text' => "Hi Alex,\nThere's a query on INV-0042: the wrong rate is on line 2. Can you send a corrected one?\nSam", 'at' => now()->subDays(2)->timestamp])['id'];
        $this->keptByTheReleaseBefore($reply);
        $remit = $this->remittance(CarbonImmutable::now()->subDays(1));
        $this->keptByTheReleaseBefore($remit);
        $this->readByAiAs($reply, 'invoice');
        $this->readByAiAs($remit, 'other');

        $this->check();

        $this->assertSame(['remittance', 'reply'], MailEvent::query()->orderBy('kind')->pluck('kind')->all());
        $this->assertCount(2, $this->mailItems(), 'Both are about unpaid INV-0042 and need you');
    }

    // Sixth round: after a rollback and redeploy, a reply Expend's own reading had read as 'invoice' is still an item
    // when it's made again, and keeps its Expend/Needs you label.
    public function test_after_a_rollback_a_reply_read_with_ai_is_still_an_item_and_keeps_its_label(): void
    {
        $this->invoice('tINV', CarbonImmutable::now()->subDays(20));
        $this->startHere();
        $id = $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: Invoice INV-0042', ['thread' => 'tINV',
            'text' => "Hi Alex,\nThere's a query on INV-0042: the wrong rate is on line 2. Can you send a corrected one?\nSam"])['id'];
        $this->check();
        $this->assertCount(1, $this->mailItems());
        $this->assertTrue($this->hasNeedsYou($id));
        $this->readByAiAs($id, 'invoice');

        $this->rollBackAndComeForward();
        $this->travel(1)->hours();
        $this->check();

        $this->assertCount(1, $this->mailItems(), 'Nothing was dealt with: it comes back');
        $this->assertTrue($this->hasNeedsYou($id), 'The label stays on an email that still needs you');
    }

    // Sixth round: when Gmail can't say in the catch-up whether you answered a reply (it said "slow down"), the reply
    // waits for the next check instead of being made an item; once Gmail can say, an answered one is no item.
    public function test_a_reply_gmail_cant_check_in_the_catch_up_waits_and_an_answered_one_is_never_an_item(): void
    {
        $this->invoice('tINV', CarbonImmutable::now()->subDays(20));
        foreach ([6, 4] as $days) {
            $this->keptByTheReleaseBefore($this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: Invoice INV-0042', ['thread' => 'tINV',
                'text' => "Hi Alex,\nCould you add our PO number?\nSam", 'at' => now()->subDays($days)->timestamp])['id']);
            $this->gmail->arrive('Alex Smith <'.FakeGmail::ACCOUNT.'>', 'Re: Invoice INV-0042', ['thread' => 'tINV', 'labels' => ['SENT'],
                'text' => 'Added, thanks.', 'at' => now()->subDays($days)->addHour()->timestamp]);
        }
        $this->gmail->failNext(429, 'threads/', 1, 'rateLimitExceeded');

        $this->check();

        $this->assertSame(0, MailEvent::query()->whereNull('resolved_at')->count(), 'Can’t tell yet: no item');
        $this->assertSame([], $this->mailItems());
        $this->assertTrue(Setting::get(MailEvents::CATCH_UP), 'The catch-up isn’t finished');

        $this->travel(1)->hours();
        $this->check();

        $this->assertSame(['answered', 'answered'], MailEvent::query()->orderBy('id')->pluck('resolved_why')->all());
        $this->assertSame([], $this->mailItems());
        $this->assertFalse(Setting::get(MailEvents::CATCH_UP));
    }

    // Sixth round: the catch-up keeps within the run's Gmail units (each reply's conversation is 40) and leaves some for
    // the label after it: what it can't look at waits for the next run (a follow-up), and no answered reply is ever an item.
    public function test_the_catch_up_keeps_within_the_runs_units_and_finishes_in_later_runs(): void
    {
        $new = $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: Invoice INV-0042', ['thread' => 'tINV',
            'text' => "Hi Alex,\nWe can't pay this until it shows our PO number.\nSam", 'at' => now()->subHour()->timestamp])['id'];
        $this->invoice('tINV', CarbonImmutable::now()->subDays(20));
        for ($i = 1; $i <= 30; $i++) {
            $number = sprintf('INV-%04d', 100 + $i);
            $invoice = Invoice::query()->create(['status' => 'issued', 'number' => $number, 'client_id' => $this->acme->id, 'currency' => 'GBP', 'total_minor' => 10000 + $i,
                'bill_to_name' => 'Acme Events', 'bill_to_email' => 'accounts@acme-events.example.test', 'issue_date' => now()->subDays(16)->toDateString(),
                'due_date' => now()->addDays(14)->toDateString(), 'sent_at' => now()->subDays(16), 'message_id' => strtolower($number).'@alexsmith.example.test']);
            InvoiceEmail::query()->create(['invoice_id' => $invoice->id, 'kind' => 'invoice', 'route' => 'gmail', 'status' => 'sent', 'gmail_thread_id' => 't'.$i,
                'rfc_message_id' => 'sent-'.strtolower($number).'@mail.example.test', 'sent_at' => now()->subDays(16)]);
            foreach ([12, 8, 4] as $days) {
                $at = now()->subDays($days)->addMinutes($i);
                $this->keptByTheReleaseBefore($this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: Invoice '.$number, ['thread' => 't'.$i,
                    'text' => "Hi Alex,\nCould you add our PO number?\nSam", 'at' => $at->timestamp])['id']);
                $this->gmail->arrive('Alex Smith <'.FakeGmail::ACCOUNT.'>', 'Re: Invoice '.$number, ['thread' => 't'.$i, 'labels' => ['SENT'],
                    'text' => 'Added, thanks.', 'at' => $at->addHour()->timestamp]);
            }
        }

        $this->check();
        $this->assertTrue(Setting::get(MailEvents::CATCH_UP), 'Not every conversation in one run');
        $this->assertSame(1, MailEvent::query()->whereNull('resolved_at')->count(), 'Only the reply you haven’t answered');
        $this->assertTrue($this->hasNeedsYou($new), 'The label still had units in the same run');

        for ($run = 1; $run <= 4 && Setting::get(MailEvents::CATCH_UP); $run++) {
            $this->travel(1)->hours();
            $this->check();
            $this->assertSame(1, MailEvent::query()->whereNull('resolved_at')->count());
        }

        $this->assertFalse(Setting::get(MailEvents::CATCH_UP), 'Finished within a few runs');
        $this->assertSame(90, MailEvent::query()->where('resolved_why', 'answered')->count());
        $this->assertCount(1, $this->mailItems());
    }
}
