<?php

namespace Tests\Feature\Jobs;

use App\Domain\Jobs\JobTimeline;
use App\Domain\Ledger\AllocationWriter;
use App\Domain\Todo\Fingerprints;
use App\Domain\Todo\TodoList;
use App\Http\Controllers\JobFinderController;
use App\Models\Allocation;
use App\Models\CalendarEvent;
use App\Models\CalendarJobLink;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\JobFind;
use App\Models\MileageTrip;
use App\Models\TodoDismissal;
use App\Models\TravelItem;
use App\Models\Vehicle;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Income\HttpFixtures;
use Tests\TestCase;

/**
 * Stage T2 review fixes (the job timeline, docs/mail-and-calendar.md §2G): what the timeline says agrees with the to-do
 * list (a client who pays without an invoice, "Is it done?", an overdue invoice in the to-do list's own words), each
 * payment is listed once and never "towards" an invoice it doesn't name, a hotel Google copied from Gmail is never
 * offered to link, a stale Link press is refused rather than taking an item off another job (from every page that
 * links), rows with buttons are never cut and the cut is counted, and the jumps it makes land on places that exist.
 */
class JobTimelineReviewFixesTest extends TestCase
{
    use HttpFixtures;
    use RefreshDatabase;

    private Client $acme;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-17 10:00:00');
        CarbonImmutable::setTestNow('2026-12-17 10:00:00');
        Http::fake();
        Http::preventStrayRequests();
        Queue::fake();
        $this->signIn();
        $this->acme = $this->client();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @return array{rows: Collection, missing: Collection, cut: int} */
    private function timeline(WorkJob $job): array
    {
        $t = JobTimeline::for($job->fresh());

        return ['rows' => collect($t['rows'])->keyBy('key'), 'missing' => collect($t['missing'])->keyBy('key'), 'cut' => $t['cut']];
    }

    /** The to-do list's items as it works them out now, the ones you hid included (TodoList::everything()). */
    private function todo(): Collection
    {
        return collect(TodoList::everything())->keyBy('key');
    }

    private function entry(string $summary, string $start, string $end, array $extra = []): CalendarEvent
    {
        return CalendarEvent::query()->create($extra + ['uid' => md5($summary.$start).'@calendar.example.test', 'starts_at' => $start, 'ends_at' => $end, 'all_day' => false,
            'summary' => $summary]);
    }

    private function stay(?WorkJob $job, string $from, string $to, array $extra = []): TravelItem
    {
        return TravelItem::query()->create($extra + ['kind' => 'hotel', 'provider' => 'Premier Inn', 'place' => 'London Docklands', 'status' => 'booked', 'starts_on' => $from,
            'ends_on' => $to, 'amount_minor' => 18000, 'currency' => 'GBP', 'payment' => 'paid', 'source' => 'manual', 'evidence' => [], 'work_job_id' => $job?->id,
            'job_linked_by' => $job ? 'you' : null]);
    }

    private function linkedTo(CalendarEvent $e): ?int
    {
        $id = CalendarJobLink::query()->where('event_key', $e->key())->value('work_job_id');

        return $id === null ? null : (int) $id;
    }

    // ---------------------------------------------------------------- 1. the job's own item, as the to-do list has it

    /**
     * A client who pays without an invoice (invoice route none): a booked job finished 14 days ago is "Is it done?" on
     * the to-do list and the timeline alike (never "Not invoiced" with Make the invoice); done, nothing until 45 days
     * after its last day; then "hasn't paid for it yet", as the to-do list's invoice: item.
     */
    public function test_a_client_who_pays_without_an_invoice_is_never_asked_for_one_before_the_to_do_list_asks(): void
    {
        $client = $this->client('Acme Events Ltd', ['invoice_route' => 'none']);
        $job = $this->job('Acme Events conference', $client, '2026-12-02', ['ends_on' => '2026-12-03', 'status' => 'booked', 'po_not_required' => true]);

        $todo = $this->todo();
        $this->assertArrayHasKey('job_done:'.$job->id, $todo->all());
        $this->assertArrayNotHasKey('invoice:'.$job->id, $todo->all());
        $missing = $this->timeline($job)['missing'];
        $this->assertArrayNotHasKey('missing:invoice:'.$job->id, $missing->all(), 'No "Not invoiced" for a client who pays without one');
        $this->assertSame(['Is it done?', 'Last day was Thu 3 Dec 2026. Marking it done gets its invoice ready to check.', 'amber', 'Answer it'],
            [$missing['missing:job_done:'.$job->id]['title'], $missing['missing:job_done:'.$job->id]['detail'], $missing['missing:job_done:'.$job->id]['level'],
                $missing['missing:job_done:'.$job->id]['actions'][0]['label']]);
        $this->assertNotContains('Make the invoice', $missing->pluck('actions')->flatten(1)->pluck('label')->all());

        // Marked done: nothing on either, until 45 days after its last day.
        $job->update(['status' => 'done']);
        $this->assertSame([], array_values(array_intersect(['job_done:'.$job->id, 'invoice:'.$job->id], $this->todo()->keys()->all())));
        $this->assertSame([], $this->timeline($job)['missing']->keys()->filter(fn ($k) => in_array($k, ['missing:job_done:'.$job->id, 'missing:invoice:'.$job->id], true))->values()->all());

        Carbon::setTestNow('2027-01-18 10:00:00');
        CarbonImmutable::setTestNow('2027-01-18 10:00:00');
        $item = $this->todo()['invoice:'.$job->id] ?? $this->fail('The to-do list asks after 45 days');
        $this->assertSame('Acme Events Ltd hasn’t paid for Acme Events conference yet', $item['title']);
        $row = $this->timeline($job)['missing']['missing:invoice:'.$job->id];
        $this->assertSame(['Acme Events Ltd hasn’t paid for it yet', 'They pay without an invoice from you. Finished 3 Dec 2026.', 'amber'], [$row['title'], $row['detail'], $row['level']]);
        $this->assertSame([['kind' => 'todo', 'label' => 'Make the invoice', 'code' => 'job_invoice', 'id' => (string) $job->id,
            'fp' => Fingerprints::attach([['code' => 'job_invoice', 'id' => (string) $job->id]])[0]['fp']]], $row['actions']);
    }

    /**
     * The timeline has the job's item exactly when the to-do list has it (job_done: or invoice:, hidden ones included),
     * in every stage a finished job can be in.
     */
    public function test_the_timeline_has_the_job_s_item_exactly_when_the_to_do_list_has_it(): void
    {
        $none = $this->client('Acme Events Ltd', ['invoice_route' => 'none']);
        $job = fn (string $title, ?Client $c, string $on, array $extra = []) => $this->job($title, $c, $on, $extra + ['po_not_required' => true]);
        $jobs = [
            'none, booked, 14 days' => $job('A', $none, '2026-12-03', ['status' => 'booked']),
            'none, done, 14 days' => $job('B', $none, '2026-12-03'),
            'none, done, 77 days' => $job('C', $none, '2026-10-01'),
            'none, booked, 107 days' => $job('D', $none, '2026-09-01', ['status' => 'booked']),
            'none, with a draft' => $job('E', $none, '2026-12-03'),
            'done, 14 days' => $job('F', $this->acme, '2026-12-03'),
            'booked, 2 days' => $job('G', $this->acme, '2026-12-15', ['status' => 'booked']),
            'booked, not yet' => $job('H', $this->acme, '2026-12-15', ['status' => 'booked']),
            'done, snoozed' => $job('I', $this->acme, '2026-12-03'),
            'cancelled with a fee' => $job('J', $this->acme, '2026-12-03', ['status' => 'cancelled', 'cancel_charge' => 'fee', 'cancel_fee_pence' => 15000]),
            'cancelled, nothing owed' => $job('K', $this->acme, '2026-12-03', ['status' => 'cancelled', 'cancel_charge' => 'none']),
            'deposit in' => $job('L', $this->acme, '2026-12-03', ['fee_pence' => 65000]),
            'paid in full by income' => $job('M', $this->acme, '2026-12-03', ['fee_pence' => 65000]),
            'invoiced' => $job('N', $this->acme, '2026-12-03'),
            'still to come' => $job('O', $this->acme, '2026-12-28', ['status' => 'booked']),
        ];
        Invoice::query()->create(['status' => 'draft', 'client_id' => $none->id, 'work_job_id' => $jobs['none, with a draft']->id, 'currency' => 'GBP', 'total_minor' => 65000,
            'bill_to_name' => 'Acme Events Ltd']);
        TodoDismissal::query()->create(['key' => 'job_done:'.$jobs['booked, not yet']->id, 'until' => '2026-12-20 00:00:00']);
        TodoDismissal::query()->create(['key' => 'invoice:'.$jobs['done, snoozed']->id, 'until' => '2026-12-24 00:00:00']);
        $this->decide($this->tx(20000, 'ACME EVENTS LTD', '2026-12-05'), [$this->income(20000, ['work_job_id' => $jobs['deposit in']->id])]);
        $this->decide($this->tx(65000, 'ACME EVENTS LTD', '2026-12-06'), [$this->income(65000, ['work_job_id' => $jobs['paid in full by income']->id])]);
        $this->invoice('INV-0050', 65000, $jobs['invoiced'], $this->acme, ['issue_date' => '2026-12-04', 'due_date' => '2027-01-03']);

        $todo = $this->todo()->keys()->all();
        $seen = [];
        foreach ($jobs as $what => $j) {
            $mine = fn (array $keys) => array_values(array_filter($keys, fn ($k) => in_array($k, ['job_done:'.$j->id, 'invoice:'.$j->id], true)));
            $onTimeline = array_map(fn ($k) => substr($k, strlen('missing:')), $this->timeline($j)['missing']->keys()->all());
            $this->assertSame($mine($todo), $mine($onTimeline), $what);
            $seen[$what] = $mine($todo);
        }
        // The cases cover each of the to-do list's answers.
        $this->assertSame(['job_done:'.$jobs['none, booked, 14 days']->id], $seen['none, booked, 14 days']);
        $this->assertSame([], $seen['none, done, 14 days']);
        $this->assertSame(['invoice:'.$jobs['none, done, 77 days']->id], $seen['none, done, 77 days']);
        $this->assertSame(['invoice:'.$jobs['none, booked, 107 days']->id], $seen['none, booked, 107 days']);
        $this->assertSame(['invoice:'.$jobs['none, with a draft']->id], $seen['none, with a draft']);
        $this->assertSame([], $seen['booked, not yet']);
        $this->assertSame(['invoice:'.$jobs['done, snoozed']->id], $seen['done, snoozed']);
        $this->assertSame([], $seen['cancelled, nothing owed']);
        $this->assertSame([], $seen['paid in full by income']);
        $this->assertSame([], $seen['invoiced']);
        $this->assertSame([], $seen['still to come']);

        // And in its words: the draft opened, a cancellation fee and a deposit said, a snoozed one grey with no buttons.
        $this->assertSame('Open the draft', $this->timeline($jobs['none, with a draft'])['missing']['missing:invoice:'.$jobs['none, with a draft']->id]['actions'][0]['label']);
        $this->assertStringContainsString('Cancelled: a £150 cancellation fee is owed.', $this->timeline($jobs['cancelled with a fee'])['missing']['missing:invoice:'.$jobs['cancelled with a fee']->id]['detail']);
        $this->assertStringContainsString('£200 of £650 has come in.', $this->timeline($jobs['deposit in'])['missing']['missing:invoice:'.$jobs['deposit in']->id]['detail']);
        $snoozed = $this->timeline($jobs['done, snoozed'])['missing']['missing:invoice:'.$jobs['done, snoozed']->id];
        $this->assertSame(['snoozed', 'grey', []], [$snoozed['state'], $snoozed['level'], $snoozed['actions']]);
    }

    // ---------------------------------------------------------------- 2. an overdue invoice in the to-do list's words

    /** Money paid back against it: "you paid money back", with the to-do list's very detail, never "still to come". */
    public function test_an_invoice_with_money_paid_back_says_so_in_the_to_do_list_s_words(): void
    {
        $job = $this->job('Acme Events conference', $this->acme, '2026-10-01', ['ends_on' => '2026-10-02', 'po_not_required' => true]);
        $invoice = $this->invoice('INV-0042', 100000, $job, $this->acme, ['issue_date' => '2026-10-03', 'due_date' => '2026-11-07', 'sent_at' => '2026-10-03 09:00:00']);
        $this->decide($this->tx(100000, 'ACME EVENTS LTD', '2026-11-20'), [$this->income(100000, ['work_job_id' => $job->id, 'invoice_id' => $invoice->id])]);
        $this->decide($this->tx(-10000, 'ACME EVENTS LTD', '2026-11-25'), [$this->income(-10000, ['work_job_id' => $job->id, 'invoice_id' => $invoice->id])]);

        $item = $this->todo()['invoice_overdue:'.$invoice->id];
        $row = $this->timeline($job)['missing']['missing:invoice_overdue:'.$invoice->id];
        $this->assertSame('Invoice INV-0042: you paid money back', $row['title']);
        $this->assertSame([$item['title'], $item['detail']], [$row['title'], $row['detail']]);
        $this->assertStringContainsString('You paid back £100.00 against invoice INV-0042.', $row['detail']);
        $this->assertStringNotContainsString('still to come', $row['detail']);
        $this->assertSame([['kind' => 'open', 'label' => 'Open the invoice', 'href' => '/invoices/'.$invoice->id]], $row['actions']);
        // Its due row says the same: money paid back, not money still to come.
        $this->assertSame('You paid £100.00 back against it', $this->timeline($job)['rows']['inv:'.$invoice->id.':due']['detail']);
    }

    /** Paid in another currency, part-paid, unpaid, and a payment waiting in the Inbox: each as the to-do list says it. */
    public function test_each_overdue_case_has_the_to_do_list_s_title_and_words(): void
    {
        $job = $this->job('Acme Events conference', $this->acme, '2026-10-01', ['ends_on' => '2026-10-02', 'po_not_required' => true]);
        $sent = ['issue_date' => '2026-10-03', 'due_date' => '2026-11-07', 'sent_at' => '2026-10-03 09:00:00'];
        $euro = $this->invoice('INV-0042', 100000, $job, $this->acme, $sent + ['currency' => 'EUR']);
        $this->decide($this->tx(50000, 'ACME EVENTS LTD', '2026-11-20'), [$this->income(50000, ['work_job_id' => $job->id, 'invoice_id' => $euro->id])]);
        $part = $this->invoice('INV-0043', 100000, $job, $this->acme, $sent);
        $this->decide($this->tx(40000, 'ACME EVENTS LTD', '2026-11-21'), [$this->income(40000, ['work_job_id' => $job->id, 'invoice_id' => $part->id])]);
        $unpaid = $this->invoice('INV-0044', 30000, $job, $this->acme, $sent);
        $waiting = $this->invoice('INV-0045', 25000, $job, $this->acme, $sent);
        $this->decide($this->tx(25000, 'ACME EVENTS LTD', '2026-12-15'), [$this->income(25000, ['work_job_id' => $job->id, 'invoice_id' => $waiting->id])], 'matcher');

        $todo = $this->todo();
        $missing = $this->timeline($job)['missing'];
        $expect = [
            $euro->id => 'Invoice INV-0042: check it’s been paid',
            $part->id => 'Invoice INV-0043 part-paid',
            $unpaid->id => 'Invoice INV-0044 unpaid',
            $waiting->id => 'Invoice INV-0045 unpaid',
        ];
        foreach ($expect as $id => $title) {
            $item = $todo['invoice_overdue:'.$id] ?? $this->fail("The to-do list has invoice_overdue:{$id}");
            $row = $missing['missing:invoice_overdue:'.$id] ?? $this->fail("The timeline has invoice_overdue:{$id}");
            $this->assertSame([$title, $title], [$item['title'], $row['title']]);
            // The to-do list goes on about its reminder in Gmail (left to the invoice's page); what the timeline says is
            // how the to-do list's words begin.
            $this->assertStringStartsWith(rtrim($row['detail'], '.'), $item['detail'], $title);
        }
        $this->assertStringContainsString('came in for this job in another currency, so Expend can’t tell how much of the invoice it covers.', $missing['missing:invoice_overdue:'.$euro->id]['detail']);
        $this->assertSame('£400.00 of £1,000.00 received from Acme Events, due 7 Nov 2026 (40 days ago); £600.00 still to come.', $missing['missing:invoice_overdue:'.$part->id]['detail']);
        $this->assertSame('£300.00 from Acme Events, due 7 Nov 2026 (40 days ago).', $missing['missing:invoice_overdue:'.$unpaid->id]['detail']);
        $this->assertSame('£250.00 from Acme Events, due 7 Nov 2026 (40 days ago). £250.00 that may be for it is waiting in the Inbox: decide it first.',
            $missing['missing:invoice_overdue:'.$waiting->id]['detail']);
        // The to-do item for that one opens the Inbox; so does the timeline's.
        $this->assertSame('/inbox', $todo['invoice_overdue:'.$waiting->id]['href']);
        $this->assertSame([['kind' => 'open', 'label' => 'Open the Inbox', 'href' => '/inbox']], $missing['missing:invoice_overdue:'.$waiting->id]['actions']);
        $this->assertSame([['kind' => 'open', 'label' => 'Open the invoice', 'href' => '/invoices/'.$unpaid->id]], $missing['missing:invoice_overdue:'.$unpaid->id]['actions']);
    }

    // ---------------------------------------------------------------- 3. each payment once

    /**
     * Income for the job that names no invoice is one row, "For this job" (never towards an invoice, void or not); a
     * payment naming the void invoice is towards it, once; one naming the issued invoice is towards that, once.
     */
    public function test_each_payment_is_one_paid_row_and_a_void_invoice_only_gets_what_names_it(): void
    {
        $job = $this->job('Acme Events conference', $this->acme, '2026-11-01', ['ends_on' => '2026-11-02', 'po_not_required' => true]);
        // £300 came in for INV-0041 before it was voided (a void invoice can't be paid now).
        $void = $this->invoice('INV-0041', 100000, $job, $this->acme, ['issue_date' => '2026-11-03', 'due_date' => '2026-12-03', 'sent_at' => '2026-11-03 09:00:00']);
        $toVoid = $this->tx(30000, 'ACME EVENTS LTD', '2026-11-10');
        $this->decide($toVoid, [$this->income(30000, ['work_job_id' => $job->id, 'invoice_id' => $void->id])]);
        $void->update(['status' => 'void', 'void_reason' => 'Wrong date']);
        $issued = $this->invoice('INV-0042', 100000, $job, $this->acme, ['issue_date' => '2026-11-12', 'due_date' => '2026-12-12', 'sent_at' => '2026-11-12 09:00:00']);
        $forJob = $this->tx(100000, 'ACME EVENTS LTD', '2026-11-28');
        $this->decide($forJob, [$this->income(100000, ['work_job_id' => $job->id])]);

        $paid = fn () => $this->timeline($job)['rows']->filter(fn ($r) => $r['kind'] === 'invoice' && $r['sub'] === 'paid')->values();
        $rows = $paid();
        $this->assertSame([
            ['2026-11-10', '£300.00 paid', 'Towards INV-0041 (void)', '/invoices/'.$void->id],
            ['2026-11-28', '£1,000.00 paid', 'For this job', null],
        ], $rows->map(fn ($r) => [$r['date'], $r['title'], $r['detail'], $r['open']['href'] ?? null])->all(),
            'Each payment once: '.json_encode($rows->map(fn ($r) => $r['title'].' · '.$r['detail'])));
        $row = $rows[1];
        $line = (int) Allocation::query()->where('bank_transaction_id', $forJob->id)->value('id');
        $this->assertSame(['job:'.$job->id.':paid:'.$line, 100000, ['drawer' => ['source' => 'bank', 'id' => $forJob->id]]],
            [$row['key'], $row['amount_minor'], $row['open']]);

        // A payment back naming the issued invoice: once, against it.
        $toIssued = $this->tx(-5000, 'ACME EVENTS LTD', '2026-12-01');
        $this->decide($toIssued, [$this->income(-5000, ['work_job_id' => $job->id, 'invoice_id' => $issued->id])]);
        $rows = $paid();
        $this->assertSame([
            ['2026-11-10', '£300.00 paid', 'Towards INV-0041 (void)', '/invoices/'.$void->id],
            ['2026-11-28', '£1,000.00 paid', 'For this job', null],
            ['2026-12-01', '£50.00 paid back', 'Against INV-0042', '/invoices/'.$issued->id],
        ], $rows->map(fn ($r) => [$r['date'], $r['title'], $r['detail'], $r['open']['href'] ?? null])->all());
        $this->assertSame(3, $rows->pluck('key')->unique()->count());
        $this->assertSame(0, $rows->filter(fn ($r) => str_contains((string) $r['detail'], 'INV-0041') && ! str_contains($r['key'], 'inv:'.$void->id.':'))->count());
        // A suggestion not confirmed yet isn't a payment yet.
        $this->decide($this->tx(20000, 'ACME EVENTS LTD', '2026-12-02'), [$this->income(20000, ['work_job_id' => $job->id, 'invoice_id' => $issued->id])], 'matcher');
        $this->assertCount(3, $paid());
    }

    // ---------------------------------------------------------------- 4. never a job: a hotel Google copied from Gmail

    public function test_an_entry_google_copied_from_gmail_is_never_offered_to_link_on_either_tab(): void
    {
        $job = $this->job('Acme Events conference', $this->acme, '2026-12-02', ['ends_on' => '2026-12-03', 'po_not_required' => true]);
        $hotel = $this->entry('Stay at Premier Inn London Docklands', '2026-12-01 15:00:00', '2026-12-03 11:00:00', ['event_type' => CalendarEvent::FROM_GMAIL, 'location' => 'London']);
        $show = $this->entry('Acme Events conference', '2026-12-02 08:00:00', '2026-12-02 18:00:00');

        $rows = $this->timeline($job)['rows'];
        $this->assertArrayNotHasKey('cal:'.$hotel->key(), $rows->all());
        $this->assertSame('possible', $rows['cal:'.$show->key()]['state'], 'An ordinary entry is still offered');
        $keys = array_column(JobFinderController::calendarFor($job), 'key');
        $this->assertNotContains($hotel->key(), $keys, 'Not on the Details tab either');
        $this->assertContains($show->key(), $keys);
        $this->get("/jobs/{$job->id}")->assertOk()->assertInertia(fn ($p) => $p->where('calendar', fn ($c) => ! collect($c)->contains('key', $hotel->key())));

        // One on this job already (linked before Google said where it came from): still listed, as linked, to unlink.
        CalendarJobLink::query()->create(['event_key' => $hotel->key(), 'event_uid' => $hotel->uid, 'event_starts_at' => $hotel->starts_at, 'summary' => $hotel->summary,
            'work_job_id' => $job->id, 'linked_by' => 'you']);
        $entry = collect(JobFinderController::calendarFor($job))->firstWhere('key', $hotel->key());
        $this->assertSame([true, true], [$entry['linked'], $entry['from_gmail']]);
        $this->assertSame(['linked', []], [$this->timeline($job)['rows']['cal:'.$hotel->key()]['state'], $this->timeline($job)['rows']['cal:'.$hotel->key()]['actions']]);
        // On another job: not offered here.
        $other = $this->job('Acme Events awards', $this->acme, '2026-12-02', ['po_not_required' => true]);
        CalendarJobLink::query()->where('event_key', $hotel->key())->update(['work_job_id' => $other->id]);
        $this->assertNotContains($hotel->key(), array_column(JobFinderController::calendarFor($job), 'key'));
    }

    // ---------------------------------------------------------------- 5. a stale Link press

    /** Offered as Possible, then linked to another job meanwhile: the timeline's Link is refused, and nothing moves. */
    public function test_a_stale_link_press_from_the_timeline_is_refused_and_the_entry_stays_on_the_other_job(): void
    {
        $job = $this->job('Acme Events conference', $this->acme, '2026-12-02', ['ends_on' => '2026-12-03', 'po_not_required' => true]);
        $other = $this->job('Acme Events de-rig', $this->acme, '2026-12-04', ['po_not_required' => true]);
        $entry = $this->entry('Acme Events de-rig', '2026-12-04 07:00:00', '2026-12-04 12:00:00');

        $action = $this->timeline($job)['rows']['cal:'.$entry->key()]['actions'][0];
        $this->assertSame(['link_calendar', null], [$action['kind'], $action['seen_job_id']]);
        $this->visit('POST', "/jobs/{$other->id}/links", ['type' => 'calendar', 'key' => $entry->key(), 'date' => '2026-12-04', 'action' => 'link', 'seen_job_id' => null],
            "/jobs/{$other->id}")->assertSessionHas('success', 'Linked.');
        $this->assertSame($other->id, $this->linkedTo($entry));

        // The press as the timeline sends it.
        $this->visit('POST', "/jobs/{$job->id}/links", ['type' => 'calendar', 'key' => $action['key'], 'date' => $action['date'], 'action' => 'link', 'seen_job_id' => $action['seen_job_id']],
            "/jobs/{$job->id}")->assertRedirect("/jobs/{$job->id}")->assertSessionHas('error', AllocationWriter::CHANGED_SINCE_SHOWN);
        $this->assertSame($other->id, $this->linkedTo($entry));
        $this->assertSame([], $job->fresh()->days()->where('calendar_key', $entry->key())->pluck('id')->all(), 'None of its days came to this job');

        // A press that doesn't say what it saw (an old page) doesn't move it either.
        $this->visit('POST', "/jobs/{$job->id}/links", ['type' => 'calendar', 'key' => $entry->key(), 'date' => '2026-12-04', 'action' => 'link'], "/jobs/{$job->id}")
            ->assertSessionHas('error', AllocationWriter::CHANGED_SINCE_SHOWN);
        $this->assertSame($other->id, $this->linkedTo($entry));

        // On no job, a press that doesn't say links it, as before.
        $free = $this->entry('Acme Events rig', '2026-12-01 09:00:00', '2026-12-01 17:00:00');
        $this->visit('POST', "/jobs/{$job->id}/links", ['type' => 'calendar', 'key' => $free->key(), 'date' => '2026-12-01', 'action' => 'link'], "/jobs/{$job->id}")
            ->assertSessionHas('success', 'Linked.');
        $this->assertSame($job->id, $this->linkedTo($free));
    }

    public function test_a_stale_link_press_from_the_timeline_does_not_take_a_stay_off_another_job(): void
    {
        $job = $this->job('Acme Events conference', $this->acme, '2026-12-02', ['ends_on' => '2026-12-03', 'po_not_required' => true]);
        $other = $this->job('Acme Events awards', $this->acme, '2026-12-02', ['po_not_required' => true]);
        $stay = $this->stay(null, '2026-12-01', '2026-12-03');

        $action = $this->timeline($job)['rows']['travel:'.$stay->id]['actions'][0];
        $this->assertSame(['link_travel', null], [$action['kind'], $action['seen_job_id']]);
        $this->visit('POST', "/jobs/{$other->id}/links", ['type' => 'travel', 'id' => $stay->id, 'action' => 'link', 'seen_job_id' => null], "/jobs/{$other->id}")
            ->assertSessionHas('success', 'Linked. It’s a business expense now.');

        $this->visit('POST', "/jobs/{$job->id}/links", ['type' => 'travel', 'id' => $action['id'], 'action' => 'link', 'seen_job_id' => $action['seen_job_id']], "/jobs/{$job->id}")
            ->assertSessionHas('error', AllocationWriter::CHANGED_SINCE_SHOWN);
        $this->assertSame($other->id, $stay->fresh()->work_job_id);
        $this->visit('POST', "/jobs/{$job->id}/links", ['type' => 'travel', 'id' => $stay->id, 'action' => 'link'], "/jobs/{$job->id}")
            ->assertSessionHas('error', AllocationWriter::CHANGED_SINCE_SHOWN);
        $this->assertSame($other->id, $stay->fresh()->work_job_id);
        // Nor does an Unlink on this job's page (it's not on this job any more).
        $this->visit('POST', "/jobs/{$job->id}/links", ['type' => 'travel', 'id' => $stay->id, 'action' => 'unlink', 'seen_job_id' => $job->id], "/jobs/{$job->id}")
            ->assertSessionHas('error', AllocationWriter::CHANGED_SINCE_SHOWN);
        $this->assertSame($other->id, $stay->fresh()->work_job_id);
    }

    /**
     * The stale-press check is made by the writer, under the item's own lock: a link made by something else between
     * the press arriving and the write (here, the moment the write takes its first lock, the audit head) is seen, and
     * the press is refused with nothing done. Before, the controller checked first and the write then moved the entry
     * or the stay off the job it had just been put on. (The other writer runs inside the press's own transaction here,
     * one connection, so it is undone with the refused press; on the server it is another request and stays.)
     */
    public function test_a_link_made_while_the_press_is_on_its_way_in_is_seen_under_the_lock(): void
    {
        $job = $this->job('Acme Events conference', $this->acme, '2026-12-02', ['ends_on' => '2026-12-03', 'po_not_required' => true]);
        $other = $this->job('Acme Events de-rig', $this->acme, '2026-12-04', ['po_not_required' => true]);
        $entry = $this->entry('Acme Events de-rig', '2026-12-04 07:00:00', '2026-12-04 12:00:00');
        $stay = $this->stay(null, '2026-12-01', '2026-12-03');
        $meanwhile = null;
        DB::listen(function (QueryExecuted $q) use (&$meanwhile) {
            if ($meanwhile && str_contains($q->sql, 'audit_heads') && str_starts_with(strtolower(ltrim($q->sql)), 'select')) {
                [$run, $meanwhile] = [$meanwhile, null];
                $run();
            }
        });

        // A calendar entry on no job when the page was drawn; linked to the other job just as the press comes in.
        $meanwhile = fn () => CalendarJobLink::query()->create(['event_key' => $entry->key(), 'event_uid' => $entry->uid, 'event_starts_at' => $entry->starts_at,
            'summary' => $entry->summary, 'work_job_id' => $other->id, 'linked_by' => 'rules']);
        $this->visit('POST', "/jobs/{$job->id}/links", ['type' => 'calendar', 'key' => $entry->key(), 'date' => '2026-12-04', 'action' => 'link', 'seen_job_id' => null],
            "/jobs/{$job->id}")->assertSessionHas('error', AllocationWriter::CHANGED_SINCE_SHOWN);
        $this->assertNull($meanwhile, 'The other link was made inside the press');
        $this->assertNotSame($job->id, $this->linkedTo($entry));
        $this->assertSame([], $job->fresh()->days()->where('calendar_key', $entry->key())->pluck('id')->all());

        // A stay the same way.
        $meanwhile = fn () => TravelItem::query()->whereKey($stay->id)->update(['work_job_id' => $other->id, 'job_linked_by' => 'rules']);
        $this->visit('POST', "/jobs/{$job->id}/links", ['type' => 'travel', 'id' => $stay->id, 'action' => 'link', 'seen_job_id' => null], "/jobs/{$job->id}")
            ->assertSessionHas('error', AllocationWriter::CHANGED_SINCE_SHOWN);
        $this->assertNull($meanwhile);
        $this->assertNotSame($job->id, $stay->fresh()->work_job_id);
        $this->assertSame(0, DB::table('audit_events')->where('action', 'travel.job_linked')->count(), 'Nothing written, nothing audited');

        // With nothing in the way, the same presses link as before.
        $free = $this->entry('Acme Events rig', '2026-12-01 09:00:00', '2026-12-01 17:00:00');
        $this->visit('POST', "/jobs/{$job->id}/links", ['type' => 'calendar', 'key' => $free->key(), 'date' => '2026-12-01', 'action' => 'link', 'seen_job_id' => null],
            "/jobs/{$job->id}")->assertSessionHas('success', 'Linked.');
        $this->assertSame($job->id, $this->linkedTo($free));
        $this->visit('POST', "/jobs/{$job->id}/links", ['type' => 'travel', 'id' => $stay->id, 'action' => 'link', 'seen_job_id' => null], "/jobs/{$job->id}")
            ->assertSessionHas('success', 'Linked. It’s a business expense now.');
        $this->assertSame([$job->id, 'you'], [$stay->fresh()->work_job_id, $stay->fresh()->job_linked_by]);
    }

    /**
     * Every page that links or unlinks sends the job it saw the item on (seen_job_id), as each sends it: the Details
     * tab (Link on a free entry, "Link to this job" on one shown on another job, which moves it from that one on
     * purpose, Unlink), the Timeline tab, the calendar page's "Not part of this job", Connections (Link with a job
     * picked, Unlink) and an invoice's "Add a cost" (a booking). Each works on what it saw, and is refused once the item
     * is on a job it didn't see.
     */
    public function test_every_page_that_links_sends_what_it_saw_and_is_held_to_it(): void
    {
        $job = $this->job('Acme Events conference', $this->acme, '2026-12-02', ['ends_on' => '2026-12-03', 'po_not_required' => true]);
        $other = $this->job('Acme Events de-rig', $this->acme, '2026-12-04', ['po_not_required' => true]);
        $third = $this->job('Acme Events awards', $this->acme, '2026-12-04', ['po_not_required' => true]);
        $post = fn (WorkJob $on, array $body) => $this->visit('POST', "/jobs/{$on->id}/links", $body, "/jobs/{$on->id}");
        $cal = fn (CalendarEvent $e, string $action, ?int $seen) => ['type' => 'calendar', 'key' => $e->key(), 'date' => $e->day(), 'action' => $action, 'seen_job_id' => $seen];
        $travel = fn (TravelItem $t, string $action, ?int $seen) => ['type' => 'travel', 'id' => $t->id, 'action' => $action, 'seen_job_id' => $seen];

        // The Details tab: Link on a free entry (seen none), and Unlink (seen this job).
        $rig = $this->entry('Acme Events rig', '2026-12-01 09:00:00', '2026-12-01 17:00:00');
        $post($job, $cal($rig, 'link', null))->assertSessionHas('success', 'Linked.');
        $this->assertSame($job->id, $this->linkedTo($rig));
        $post($job, $cal($rig, 'unlink', $job->id))->assertSessionHas('success', 'Unlinked.');
        $this->assertNull($this->linkedTo($rig));

        // The Details tab's "Link to this job" on an entry shown "linked to another job": it says which (other_job), and
        // moves from that one on purpose; had it gone to a third job since, it's refused.
        $derig = $this->entry('Acme Events de-rig', '2026-12-04 07:00:00', '2026-12-04 12:00:00');
        $post($other, $cal($derig, 'link', null))->assertSessionHas('success');
        $shown = collect(JobFinderController::calendarFor($job))->firstWhere('key', $derig->key());
        $this->assertSame($other->id, $shown['other_job']);
        $post($third, $cal($derig, 'link', $other->id))->assertSessionHas('success', 'Linked.');
        $this->assertSame($third->id, $this->linkedTo($derig), 'Moved from the job it was seen on');
        $post($job, $cal($derig, 'link', $shown['other_job']))->assertSessionHas('error', AllocationWriter::CHANGED_SINCE_SHOWN);
        $this->assertSame($third->id, $this->linkedTo($derig), 'Seen on another job than the one it’s on now: left there');
        $post($job, $cal($derig, 'link', $third->id))->assertSessionHas('success', 'Linked.');
        $this->assertSame($job->id, $this->linkedTo($derig));

        // The Details tab's stays: Link (seen none: only free ones are offered) and Unlink (seen this job).
        $hotel = $this->stay(null, '2026-12-01', '2026-12-03');
        $post($job, $travel($hotel, 'link', null))->assertSessionHas('success', 'Linked. It’s a business expense now.');
        $this->assertSame($job->id, $hotel->fresh()->work_job_id);
        $post($job, $travel($hotel, 'unlink', $job->id))->assertSessionHas('success', 'Unlinked.');
        $this->assertNull($hotel->fresh()->work_job_id);

        // The Timeline tab: what its Link carries (seen none).
        $timeline = $this->timeline($job)['rows'];
        $lunch = $this->entry('Acme Events lunch', '2026-12-03 12:00:00', '2026-12-03 13:00:00');
        $a = $this->timeline($job)['rows']['cal:'.$lunch->key()]['actions'][0];
        $post($job, ['type' => 'calendar', 'key' => $a['key'], 'date' => $a['date'], 'action' => 'link', 'seen_job_id' => $a['seen_job_id']])->assertSessionHas('success', 'Linked.');
        $this->assertSame($job->id, $this->linkedTo($lunch));
        $a = $timeline['travel:'.$hotel->id]['actions'][0];
        $post($job, ['type' => 'travel', 'id' => $a['id'], 'action' => 'link', 'seen_job_id' => $a['seen_job_id']])->assertSessionHas('success', 'Linked. It’s a business expense now.');
        $this->assertSame($job->id, $hotel->fresh()->work_job_id);

        // The calendar page's "Not part of this job" (seen: the job it shows the entry on), on that job's address.
        $post($job, $cal($lunch, 'unlink', $job->id))->assertSessionHas('success', 'Unlinked.');
        $this->assertNull($this->linkedTo($lunch));

        // Connections: Link with a job picked (seen none), Unlink from the job it shows (seen that job).
        $call = $this->entry('Acme Events crew call', '2026-12-02 07:00:00', '2026-12-02 08:00:00');
        $post($other, $cal($call, 'link', null))->assertSessionHas('success', 'Linked.');
        $post($job, $cal($call, 'link', null))->assertSessionHas('error', AllocationWriter::CHANGED_SINCE_SHOWN);
        $this->assertSame($other->id, $this->linkedTo($call), 'Put on a job since Connections drew it: left there');
        $post($other, $cal($call, 'unlink', $other->id))->assertSessionHas('success', 'Unlinked.');
        $this->assertNull($this->linkedTo($call));
        $train = $this->stay(null, '2026-12-02', '2026-12-02', ['kind' => 'train', 'provider' => 'Avanti', 'place' => 'Leeds', 'destination' => 'London']);
        $post($other, $travel($train, 'link', null))->assertSessionHas('success', 'Linked. It’s a business expense now.');
        $post($job, $travel($train, 'link', null))->assertSessionHas('error', AllocationWriter::CHANGED_SINCE_SHOWN);
        $post($other, $travel($train, 'unlink', $other->id))->assertSessionHas('success', 'Unlinked.');
        $this->assertNull($train->fresh()->work_job_id);

        // An invoice's "Add a cost": a booking on no job (on_job_id null), linked to the invoice's job.
        $invoice = Invoice::query()->create(['status' => 'draft', 'client_id' => $this->acme->id, 'work_job_id' => $job->id, 'currency' => 'GBP', 'total_minor' => 0,
            'bill_to_name' => 'Acme Events']);
        $booking = collect($this->getJson("/invoices/{$invoice->id}/costs")->assertOk()->json('bookings'))->firstWhere('id', $train->id);
        $this->assertNull($booking['on_job_id']);
        $post($job, $travel($train, 'link', $booking['on_job_id']))->assertSessionHas('success', 'Linked. It’s a business expense now.');
        $this->assertSame($job->id, $train->fresh()->work_job_id);
    }

    /** Each page's own code sends seen_job_id with every press on the jobs/{job}/links endpoint. */
    public function test_every_caller_of_the_links_endpoint_sends_seen_job_id(): void
    {
        $calls = 0;
        foreach (['js/components/job-timeline.tsx', 'js/pages/jobs/calendar.tsx', 'js/pages/connections.tsx', 'js/components/invoice/add-cost-sheet.tsx'] as $file) {
            $source = (string) file_get_contents(resource_path($file));
            $this->assertGreaterThan(0, preg_match_all('/`\/jobs\/\$\{[^}]+\}\/links`,\s*(?:\/\/[^\n]*\n\s*)*(\{[^}]*\})/', $source, $m), $file);
            foreach ($m[1] as $body) {
                $this->assertStringContainsString('seen_job_id:', $body, $file.': '.$body);
                $calls++;
            }
        }
        // The job page posts through its link() helper: every press of it says what it saw.
        $page = (string) file_get_contents(resource_path('js/pages/jobs/show.tsx'));
        $this->assertSame(1, substr_count($page, '/links`'), 'Only the link() helper posts');
        $this->assertSame(4, preg_match_all('/\blink\(\s*(\{[^}]*\})\s*\)/', $page, $m));
        foreach ($m[1] as $body) {
            $this->assertStringContainsString('seen_job_id:', $body, $body);
        }
        $this->assertStringContainsString("action: 'link', seen_job_id: e.other_job ?? null", (string) preg_replace('/\s+/', ' ', $page), '"Link to this job" says the other job it saw');
        $this->assertSame(8, $calls, 'Timeline 2, calendar 1, Connections 4, Add a cost 1');

        // No other page posts to it.
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('js'), \FilesystemIterator::SKIP_DOTS));
        $others = collect(iterator_to_array($files, false))->map(fn (\SplFileInfo $f) => $f->getPathname())
            ->filter(fn ($f) => preg_match('/\.tsx?$/', $f) && preg_match('/\/links[`\'"]/', (string) preg_replace('/\/jobs\/finder\/links/', '', (string) file_get_contents($f))))
            ->map(fn ($f) => str_replace(resource_path().'/', '', $f))->sort()->values()->all();
        $this->assertSame(['js/components/invoice/add-cost-sheet.tsx', 'js/components/job-timeline.tsx', 'js/pages/connections.tsx', 'js/pages/jobs/calendar.tsx', 'js/pages/jobs/show.tsx'], $others);
    }

    // ---------------------------------------------------------------- 6. the cap, and the places it jumps to

    /** Rows with buttons and what's missing are never cut; the rest is cut oldest first, and how many is said. */
    public function test_rows_with_buttons_and_what_is_missing_are_never_cut_and_the_cut_is_counted(): void
    {
        $job = $this->job('Acme Events conference', $this->acme, '2026-06-01', ['ends_on' => '2026-06-01']);
        $car = Vehicle::query()->create(['name' => 'Car', 'type' => 'car_van', 'method' => 'simplified']);
        $trips = [];
        for ($i = 0; $i < 310; $i++) {
            $trips[] = ['vehicle_id' => $car->id, 'work_job_id' => $job->id, 'trip_on' => CarbonImmutable::parse('2026-06-01')->addDays(intdiv($i, 2))->format('Y-m-d'),
                'tax_year' => '2026-27', 'from_place' => 'Home', 'to_place' => 'Venue '.$i, 'miles' => '10', 'purpose' => 'Acme', 'created_at' => now(), 'updated_at' => now()];
        }
        MileageTrip::query()->insert($trips);
        // The oldest rows of all: an entry offered to link (the day before), and something the search found.
        $rig = $this->entry('Acme Events rig', '2026-05-31 09:00:00', '2026-05-31 17:00:00');
        $find = JobFind::query()->create(['work_job_id' => $job->id, 'type' => 'travel', 'ref' => (string) $this->stay(null, '2026-05-30', '2026-05-31')->id, 'status' => 'possible',
            'label' => 'Premier Inn', 'detail' => null, 'on_date' => '2026-05-30']);

        $t = $this->timeline($job);
        // 1 day + 310 trips + 2 rows with buttons: the two kept, and 298 of the rest.
        $this->assertSame(13, $t['cut']);
        $this->assertCount(JobTimeline::MAX_ROWS, $t['rows']);
        $this->assertArrayHasKey('cal:'.$rig->key(), $t['rows']->all());
        $this->assertArrayHasKey('find:'.$find->id, $t['rows']->all());
        $this->assertSame(['find:'.$find->id, 'cal:'.$rig->key()], $t['rows']->keys()->take(2)->all(), 'Still oldest first');
        $this->assertSame('Home → Venue 12', $t['rows']->values()[2]['detail'], 'The oldest of the rest went first');
        $this->assertSame('Home → Venue 309', $t['rows']->last()['detail']);
        $this->assertArrayHasKey('missing:no_po:'.$job->id, $t['missing']->all(), 'What’s missing is apart, never cut');
        $this->assertArrayHasKey('missing:invoice:'.$job->id, $t['missing']->all());

        // The page says how many.
        $source = (string) file_get_contents(resource_path('js/components/job-timeline.tsx'));
        $this->assertStringContainsString('{data.cut > 0 && (', $source);
        $this->assertStringContainsString('`${data.cut} older entries aren’t shown here.`', $source);
        $this->assertStringContainsString("'1 older entry isn’t shown here.'", $source);
        $this->assertStringContainsString('The Details tab has everything.', (string) preg_replace('/\s+/', ' ', $source));

        // Nothing cut: 0.
        MileageTrip::query()->where('id', '>', MileageTrip::query()->min('id') + 5)->delete();
        $this->assertSame(0, $this->timeline($job)['cut']);
    }

    /**
     * Where rows jump to exists whenever they're offered: #po on the Details tab whichever PO line shows, #done on "Is
     * it done?", #emails on an invoice's page (its emails and reminders) for the email rows; and the Timeline tab's panel
     * is always there, so the tabs' aria-controls never names a panel that isn't.
     */
    public function test_the_places_rows_jump_to_exist(): void
    {
        $page = (string) file_get_contents(resource_path('js/pages/jobs/show.tsx'));
        $this->assertSame(1, substr_count($page, 'id="po"'));
        $po = substr($page, strpos($page, '<div id="po" className="scroll-mt-16 empty:hidden">'), 4000);
        foreach (['{job.missing ? (', 'job.po_not_required && !job.po ?', 'job.po && ('] as $branch) {
            $this->assertStringContainsString($branch, $po, 'Inside #po: '.$branch);
        }
        $this->assertStringContainsString('<div id="done" className="scroll-mt-16">', $page);
        $this->assertStringContainsString('<div role="tabpanel" id="job-panel-timeline" aria-labelledby="job-tab-timeline" hidden={tab !== \'timeline\'}>', $page);
        $this->assertStringContainsString('aria-controls={`job-panel-${t}`}', $page);
        $this->assertStringContainsString('<section id="emails" aria-label="What happened"', (string) file_get_contents(resource_path('js/components/invoice/email-timeline.tsx')));

        // The rows: PO requests and Ask for it to #po, "Is it done?" to #done, emails to #emails.
        $job = $this->job('Acme Events conference', $this->acme, '2026-12-15', ['status' => 'booked']);
        $missing = $this->timeline($job)['missing'];
        $this->assertSame(['tab' => 'details', 'anchor' => 'po'], array_intersect_key($missing['missing:no_po:'.$job->id]['actions'][1], ['tab' => 1, 'anchor' => 1]));
        $this->assertSame(['tab' => 'details', 'anchor' => 'done'], array_intersect_key($missing['missing:job_done:'.$job->id]['actions'][0], ['tab' => 1, 'anchor' => 1]));
        $this->get("/jobs/{$job->id}")->assertOk()->assertInertia(fn ($p) => $p->where('stage.done_due', true)->where('job.status', 'booked'));
        $invoice = $this->invoice('INV-0042', 100000, $job, $this->acme, ['issue_date' => '2026-12-16', 'due_date' => '2027-01-15', 'sent_at' => '2026-12-16 09:00:00']);
        $reminder = InvoiceEmail::query()->create(['invoice_id' => $invoice->id, 'kind' => 'reminder', 'route' => 'gmail', 'status' => 'drafted', 'drafted_at' => '2026-12-16 10:00:00']);
        $this->assertSame(['href' => '/invoices/'.$invoice->id.'#emails'], $this->timeline($job)['rows']['email:'.$reminder->id]['open']);
    }
}
