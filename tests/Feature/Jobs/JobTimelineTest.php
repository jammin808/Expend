<?php

namespace Tests\Feature\Jobs;

use App\Domain\Jobs\JobTimeline;
use App\Domain\Ledger\AllocationWriter;
use App\Domain\Todo\Fingerprints;
use App\Domain\Todo\TodoList;
use App\Models\Allocation;
use App\Models\AuditEvent;
use App\Models\CalendarEvent;
use App\Models\CalendarJobLink;
use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentArrival;
use App\Models\DocumentFact;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\JobDay;
use App\Models\JobFind;
use App\Models\MailEvent;
use App\Models\ManualExpense;
use App\Models\MileageTrip;
use App\Models\PoRequest;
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
 * Stage T2 (docs/mail-and-calendar.md §2G): a job's timeline. Every kind of row with its date, who linked it and what
 * tapping it opens; Link and Not this job on what may belong; what's expected but missing by the very rules the to-do
 * list uses (no PO, not invoiced, not paid by the due date, the close-out, a paid stay with no bank line), grey with no
 * buttons once snoozed; capped at 300 rows; stage M's rows; and only ever read: nothing saved, no audit, no call out.
 */
class JobTimelineTest extends TestCase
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

    private function conference(array $extra = []): WorkJob
    {
        return $this->job('Acme Events conference', $this->acme, '2026-12-02', $extra + ['ends_on' => '2026-12-03']);
    }

    private function entry(string $summary, string $start, string $end, ?string $location = null): CalendarEvent
    {
        return CalendarEvent::query()->create(['uid' => md5($summary.$start).'@calendar.example.test', 'starts_at' => $start, 'ends_at' => $end, 'all_day' => false,
            'summary' => $summary, 'location' => $location]);
    }

    private function linkEntry(CalendarEvent $e, WorkJob $job, string $by): void
    {
        CalendarJobLink::query()->create(['event_key' => $e->key(), 'event_uid' => $e->uid, 'event_starts_at' => $e->starts_at, 'summary' => $e->summary,
            'work_job_id' => $job->id, 'linked_by' => $by]);
    }

    private function document(WorkJob $job, string $name, string $kind = 'po', string $received = '2026-11-20 10:30:00', ?string $by = 'you'): Document
    {
        return Document::query()->create(['source' => 'email', 'original_name' => $name, 'sha256' => hash('sha256', $name), 'stored_path' => 'x', 'kind' => $kind,
            'status' => 'extracted', 'work_job_id' => $job->id, 'job_linked_by' => $by, 'received_at' => $received]);
    }

    private function fact(Document $doc, string $label, string $on): DocumentFact
    {
        return DocumentFact::query()->create(['document_id' => $doc->id, 'work_job_id' => $doc->work_job_id, 'field' => 'date', 'label' => $label, 'value' => $on,
            'on_date' => $on, 'quote' => $label.' '.$on]);
    }

    private function stay(?WorkJob $job, string $from, string $to, array $extra = []): TravelItem
    {
        return TravelItem::query()->create($extra + ['kind' => 'hotel', 'provider' => 'Premier Inn', 'place' => 'London Docklands', 'status' => 'booked', 'starts_on' => $from,
            'ends_on' => $to, 'amount_minor' => 18000, 'currency' => 'GBP', 'payment' => 'paid', 'source' => 'manual', 'evidence' => [], 'work_job_id' => $job?->id,
            'job_linked_by' => $job ? 'you' : null, 'decision' => 'business', 'decided_at' => now()]);
    }

    /** @return array{rows: Collection, missing: Collection, cut: int, today: string} */
    private function timeline(WorkJob $job): array
    {
        $t = JobTimeline::for($job->fresh());

        return ['rows' => collect($t['rows'])->keyBy('key'), 'missing' => collect($t['missing'])->keyBy('key'), 'cut' => $t['cut'], 'today' => $t['today']];
    }

    /** These fields of a row, in this order. */
    private static function take(array $row, array $fields): array
    {
        return array_map(fn (string $f) => $row[$f], $fields);
    }

    /** The to-do list's items as it works them out now, with the ones you hid marked (TodoList::everything()). */
    private function todo(): Collection
    {
        return collect(TodoList::everything())->keyBy('key');
    }

    public function test_24_every_kind_of_row_has_its_date_who_linked_it_and_what_it_opens(): void
    {
        $job = $this->conference(['fee_pence' => 100000]);

        // Calendar: the show itself, linked by AI (checked).
        $show = $this->entry('Acme Events conference', '2026-12-02 08:00:00', '2026-12-02 18:00:00', 'ExCeL London');
        $this->linkEntry($show, $job, 'ai');

        // Days: one from the job's dates, one from the calendar, one you added.
        JobDay::query()->where('work_job_id', $job->id)->where('on_date', '2026-12-03')->update(['source' => 'calendar', 'calendar_key' => $show->key(), 'kind' => 'derig']);
        $travelDay = JobDay::query()->create(['work_job_id' => $job->id, 'on_date' => '2026-12-01', 'kind' => 'travel', 'source' => 'you', 'start_time' => '14:00']);
        $range = JobDay::query()->where('work_job_id', $job->id)->where('on_date', '2026-12-02')->sole();
        $fromCalendar = JobDay::query()->where('work_job_id', $job->id)->where('on_date', '2026-12-03')->sole();

        // A PO that mentions two dates: one row for the document, one for each date.
        $po = $this->document($job, 'Acme PO 4471.pdf');
        $showDate = $this->fact($po, 'Show date', '2026-12-02');
        $payBy = $this->fact($po, 'Payment due', '2027-01-15');

        // A stay linked by you.
        $hotel = $this->stay($job, '2026-12-01', '2026-12-03');

        // A bank line by your rule, an expense you added, and a suggestion not confirmed yet.
        $taxi = $this->tx(-4500, 'UBER TRIP', '2026-12-02');
        app(AllocationWriter::class)->decide($taxi, AllocationWriter::lines(-4500, 'business_expense', $this->cat('travel_taxi'), $job->id), 'rule', true, 'Your rule');
        $tape = ManualExpense::query()->create(['spent_on' => '2026-12-02', 'tax_year' => '2026-27', 'description' => 'Gaffer tape', 'merchant_key' => 'GAFFER TAPE',
            'paid_with' => 'cash', 'amount_pence' => -1299]);
        app(AllocationWriter::class)->decide($tape, AllocationWriter::lines(-1299, 'business_expense', $this->cat('other'), $job->id));
        $parking = $this->tx(-1800, 'NCP EXCEL', '2026-12-03');
        $this->decide($parking, AllocationWriter::lines(-1800, 'business_expense', $this->cat('travel_parking'), $job->id), 'matcher', 'suggest.travel');

        // Its invoice: issued, sent, due, and half paid; then a reminder.
        $invoice = $this->invoice('INV-0042', 100000, $job, $this->acme, ['issue_date' => '2026-12-04', 'due_date' => '2027-01-03', 'sent_at' => '2026-12-04 09:15:00']);
        $fee = $this->tx(50000, 'ACME EVENTS LTD', '2026-12-10');
        $this->decide($fee, [$this->income(50000, ['work_job_id' => $job->id, 'invoice_id' => $invoice->id])]);
        $reminder = InvoiceEmail::query()->create(['invoice_id' => $invoice->id, 'kind' => 'reminder', 'route' => 'gmail', 'status' => 'sent', 'sent_at' => '2026-12-12 11:00:00']);

        // A mileage trip, and something the job's search found that may belong.
        $car = Vehicle::query()->create(['name' => 'Car', 'type' => 'car_van', 'method' => 'simplified']);
        $trip = MileageTrip::query()->create(['vehicle_id' => $car->id, 'work_job_id' => $job->id, 'trip_on' => '2026-12-02', 'tax_year' => '2026-27', 'from_place' => 'Home',
            'to_place' => 'ExCeL London', 'miles' => '42', 'purpose' => 'Acme Events conference']);
        $schedule = $this->document($job, 'Crew schedule.pdf', 'call_sheet', '2026-11-28 16:00:00');
        $schedule->update(['work_job_id' => null, 'job_linked_by' => null]);
        $find = JobFind::query()->create(['work_job_id' => $job->id, 'type' => 'document', 'ref' => (string) $schedule->id, 'status' => 'possible', 'label' => 'Crew schedule.pdf',
            'detail' => 'Mentions Acme Events conference', 'on_date' => '2026-12-01']);

        $t = $this->timeline($job);
        $rows = $t['rows'];
        $pick = fn (string $key) => $rows[$key] ?? $this->fail("No row {$key}: ".implode(', ', $rows->keys()->all()));
        $fields = ['kind', 'date', 'time', 'title', 'by', 'state', 'open', 'why'];
        $shape = fn (string $key) => array_combine($fields, self::take($pick($key), $fields));

        $this->assertSame(['kind' => 'calendar', 'date' => '2026-12-02', 'time' => '08:00', 'title' => 'Acme Events conference', 'by' => 'linked by AI (checked)',
            'state' => 'linked', 'open' => ['href' => '/jobs/calendar?entry='.$show->key().'&m=2026-12'], 'why' => 'cal:'.$show->key()], $shape('cal:'.$show->key()));
        $this->assertSame('08:00–18:00 · ExCeL London', $pick('cal:'.$show->key())['detail']);

        $this->assertSame(['kind' => 'day', 'date' => '2026-12-02', 'time' => null, 'title' => 'Work', 'by' => 'from the job’s dates', 'state' => 'linked',
            'open' => ['tab' => 'details', 'anchor' => 'days'], 'why' => null], $shape('day:'.$range->id));
        $this->assertSame(['De-rig / load-out', 'from your calendar'], [$pick('day:'.$fromCalendar->id)['title'], $pick('day:'.$fromCalendar->id)['by']]);
        $this->assertSame(['2026-12-01', '14:00', 'Travel', 'added by you'], [$pick('day:'.$travelDay->id)['date'], $pick('day:'.$travelDay->id)['time'],
            $pick('day:'.$travelDay->id)['title'], $pick('day:'.$travelDay->id)['by']]);

        $this->assertSame(['kind' => 'document', 'date' => '2026-11-20', 'time' => '10:30', 'title' => 'Acme PO 4471.pdf', 'by' => 'linked by you', 'state' => 'linked',
            'open' => ['href' => '/documents/'.$po->id], 'why' => null], $shape('doc:'.$po->id));
        $this->assertSame('Purchase order · Mentions: 2 Dec (show date), 15 Jan (payment due)', $pick('doc:'.$po->id)['detail']);
        $this->assertSame(['mention', '2026-12-02', 'Show date', 'In Acme PO 4471.pdf', ['href' => '/documents/'.$po->id]],
            [$pick('fact:'.$showDate->id)['kind'], $pick('fact:'.$showDate->id)['date'], $pick('fact:'.$showDate->id)['title'], $pick('fact:'.$showDate->id)['detail'], $pick('fact:'.$showDate->id)['open']]);
        $this->assertSame(['2027-01-15', 'Payment due'], [$pick('fact:'.$payBy->id)['date'], $pick('fact:'.$payBy->id)['title']]);

        $this->assertSame(['kind' => 'travel', 'date' => '2026-12-01', 'time' => null, 'title' => 'Hotel: Premier Inn', 'by' => 'linked by you', 'state' => 'linked',
            'open' => ['href' => '/travel?year=2026-27'], 'why' => null], $shape('travel:'.$hotel->id));
        $this->assertSame('London Docklands · 2 nights · Business', $pick('travel:'.$hotel->id)['detail']);

        $line = fn (int|string $sourceId, string $source = 'bank') => $rows->first(fn ($r) => $r['kind'] === 'money' && $r['open'] === ['drawer' => ['source' => $source, 'id' => (int) $sourceId]]);
        $this->assertSame(['2026-12-02', 'UBER TRIP', 'linked by your rule', -4500, 'tx:'.$taxi->id], [$line($taxi->id)['date'], $line($taxi->id)['title'], $line($taxi->id)['by'],
            $line($taxi->id)['amount_minor'], $line($taxi->id)['why']]);
        $this->assertSame(['Gaffer tape', 'linked by you', null], [$line($tape->id, 'manual')['title'], $line($tape->id, 'manual')['by'], $line($tape->id, 'manual')['why']]);
        $this->assertSame('suggested, not confirmed', $line($parking->id)['by']);
        $this->assertSame([50000, true, 'linked by you'], [$line($fee->id)['amount_minor'], $line($fee->id)['signed'], $line($fee->id)['by']]);

        $inv = fn (string $step) => $pick('inv:'.$invoice->id.':'.$step);
        $this->assertSame(['2026-12-04', 'INV-0042 issued', 'by you', ['href' => '/invoices/'.$invoice->id]], [$inv('issued')['date'], $inv('issued')['title'], $inv('issued')['by'], $inv('issued')['open']]);
        $this->assertSame(['2026-12-04', '09:15', 'Sent to Acme Events'], [$inv('sent')['date'], $inv('sent')['time'], $inv('sent')['title']]);
        $this->assertSame(['2027-01-03', 'INV-0042 due', '£500.00 still to come'], [$inv('due')['date'], $inv('due')['title'], $inv('due')['detail']]);
        $feeLine = (int) Allocation::query()->where('bank_transaction_id', $fee->id)->value('id');
        $this->assertSame(['2026-12-10', '£500.00 paid', 'Towards INV-0042', 50000], [$inv('paid:'.$feeLine)['date'], $inv('paid:'.$feeLine)['title'], $inv('paid:'.$feeLine)['detail'],
            $inv('paid:'.$feeLine)['amount_minor']]);

        $this->assertSame(['email', '2026-12-12', '11:00', 'Reminder sent', 'INV-0042 · from your Gmail', 'by you', ['href' => '/invoices/'.$invoice->id.'#emails']],
            self::take($pick('email:'.$reminder->id), ['kind', 'date', 'time', 'title', 'detail', 'by', 'open']));

        $this->assertSame(['mileage', '2026-12-02', '42.0 miles', 'Home → ExCeL London', 'added by you', ['href' => '/mileage?year=2026-27']],
            self::take($pick('trip:'.$trip->id), ['kind', 'date', 'title', 'detail', 'by', 'open']));

        $this->assertSame(['find', '2026-12-01', 'Document or PO: Crew schedule.pdf', 'found by Expend', 'possible', ['href' => '/documents/'.$schedule->id]],
            self::take($pick('find:'.$find->id), ['kind', 'date', 'title', 'by', 'state', 'open']));

        // Oldest first, and on one day the calendar before what was spent.
        $keys = $rows->keys()->all();
        $this->assertSame('doc:'.$po->id, $keys[0]);
        $this->assertLessThan((int) array_search($line($taxi->id)['key'], $keys, true), array_search('cal:'.$show->key(), $keys, true));
        $dates = $rows->pluck('date')->all();
        $sorted = $dates;
        sort($sorted);
        $this->assertSame($sorted, $dates);
        $this->assertSame(0, $t['cut']);
        $this->assertSame('2026-12-17', $t['today']);
    }

    public function test_25_possible_entries_and_stays_have_link_and_finds_have_link_and_not_this_job_on_the_existing_routes(): void
    {
        $job = $this->conference();
        $derig = $this->entry('Acme Events de-rig', '2026-12-04 07:00:00', '2026-12-04 12:00:00');
        $elsewhere = $this->entry('Other show', '2026-12-04 13:00:00', '2026-12-04 18:00:00');
        CalendarJobLink::query()->create(['event_key' => $elsewhere->key(), 'event_uid' => $elsewhere->uid, 'event_starts_at' => $elsewhere->starts_at,
            'summary' => $elsewhere->summary, 'work_job_id' => $this->job('Other show', $this->acme, '2026-12-04')->id, 'linked_by' => 'you']);
        $nearby = $this->stay(null, '2026-12-01', '2026-12-02');
        $doc = $this->document($job, 'Crew schedule.pdf', 'call_sheet');
        $doc->update(['work_job_id' => null, 'job_linked_by' => null]);
        $find = JobFind::query()->create(['work_job_id' => $job->id, 'type' => 'document', 'ref' => (string) $doc->id, 'status' => 'possible', 'label' => 'Crew schedule.pdf', 'detail' => null]);
        $payment = $this->tx(-2400, 'TRAINLINE', '2026-12-01');
        $paid = JobFind::query()->create(['work_job_id' => $job->id, 'type' => 'payment', 'ref' => (string) $payment->id, 'status' => 'possible', 'label' => 'TRAINLINE',
            'detail' => null, 'on_date' => '2026-12-01', 'amount_pence' => -2400, 'currency' => 'GBP']);

        $rows = $this->timeline($job)['rows'];
        $this->assertSame([['kind' => 'link_calendar', 'label' => 'Link', 'key' => $derig->key(), 'date' => '2026-12-04', 'seen_job_id' => null]], $rows['cal:'.$derig->key()]['actions']);
        $this->assertSame(['possible', null, null], [$rows['cal:'.$derig->key()]['state'], $rows['cal:'.$derig->key()]['by'], $rows['cal:'.$derig->key()]['why']]);
        $this->assertSame('/jobs/calendar?entry='.$derig->key().'&job='.$job->id.'&m=2026-12', $rows['cal:'.$derig->key()]['open']['href']);
        $this->assertArrayNotHasKey('cal:'.$elsewhere->key(), $rows->all(), 'Another job’s entry isn’t offered');
        $this->assertSame([['kind' => 'link_travel', 'label' => 'Link', 'id' => $nearby->id, 'seen_job_id' => null]], $rows['travel:'.$nearby->id]['actions']);
        $this->assertSame([['kind' => 'find_accept', 'label' => 'Link', 'id' => $find->id], ['kind' => 'find_reject', 'label' => 'Not this job', 'id' => $find->id]],
            $rows['find:'.$find->id]['actions']);
        $this->assertSame('2026-12-02', $rows['find:'.$find->id]['date'], 'A find with no date sits on the job’s first day');
        $this->assertSame([['kind' => 'find_decide', 'label' => 'Decide', 'id' => $payment->id], ['kind' => 'find_reject', 'label' => 'Not this job', 'id' => $paid->id]],
            $rows['find:'.$paid->id]['actions']);
        $this->assertSame(['drawer' => ['source' => 'bank', 'id' => $payment->id]], $rows['find:'.$paid->id]['open']);
        $this->assertTrue($rows->where('state', 'linked')->every(fn ($r) => $r['actions'] === []));

        // The buttons post what the existing routes take.
        $this->visit('POST', "/jobs/{$job->id}/links", ['type' => 'calendar', 'key' => $derig->key(), 'date' => '2026-12-04', 'action' => 'link', 'seen_job_id' => null], "/jobs/{$job->id}")
            ->assertRedirect()->assertSessionHas('success', 'Linked.');
        $this->assertSame($job->id, CalendarJobLink::query()->where('event_key', $derig->key())->value('work_job_id'));
        $this->visit('POST', "/jobs/{$job->id}/links", ['type' => 'travel', 'id' => $nearby->id, 'action' => 'link', 'seen_job_id' => null], "/jobs/{$job->id}")
            ->assertRedirect()->assertSessionHas('success', 'Linked.');
        $this->assertSame($job->id, $nearby->fresh()->work_job_id);
        $this->visit('POST', "/job-finds/{$find->id}/reject", [], "/jobs/{$job->id}")->assertRedirect();
        $this->assertNotSame('possible', $find->fresh()->status);

        $rows = $this->timeline($job)['rows'];
        $this->assertSame(['linked', 'linked by you', []], [$rows['cal:'.$derig->key()]['state'], $rows['cal:'.$derig->key()]['by'], $rows['cal:'.$derig->key()]['actions']]);
        $this->assertArrayNotHasKey('find:'.$find->id, $rows->all());
    }

    public function test_26_no_po_has_no_po_needed_with_a_fingerprint_that_works_and_a_snoozed_one_has_no_buttons(): void
    {
        $job = $this->conference(['status' => 'booked', 'starts_on' => '2027-01-12', 'ends_on' => '2027-01-13']);

        $row = $this->timeline($job)['missing']['missing:no_po:'.$job->id];
        $this->assertSame(['No PO yet', 'Job starts 12 Jan 2027. Link the PO email or file, add the number, or mark it not needed.', 'missing', 'amber', null],
            [$row['title'], $row['detail'], $row['state'], $row['level'], $row['by']]);
        $this->assertSame([
            ['kind' => 'todo', 'label' => 'No PO needed', 'code' => 'job_no_po', 'id' => (string) $job->id, 'fp' => Fingerprints::attach([['code' => 'job_no_po', 'id' => (string) $job->id]])[0]['fp']],
            ['kind' => 'open', 'label' => 'Ask for it', 'tab' => 'details', 'anchor' => 'po'],
        ], $row['actions']);
        $this->assertArrayHasKey('no_po:'.$job->id, $this->todo()->all(), 'The to-do list has it too');

        // Snoozed on the to-do list: grey, with when it comes back, and no buttons.
        TodoDismissal::query()->create(['key' => 'no_po:'.$job->id, 'until' => '2026-12-22 00:00:00']);
        $row = $this->timeline($job)['missing']['missing:no_po:'.$job->id];
        $this->assertSame(['snoozed', 'grey', 'Snoozed until Tue 22 Dec', []], [$row['state'], $row['level'], $row['by'], $row['actions']]);
        $this->assertTrue((bool) $this->todo()['no_po:'.$job->id]['hidden']);
        TodoDismissal::query()->update(['until' => null]);
        $this->assertSame('You said not relevant', $this->timeline($job)['missing']['missing:no_po:'.$job->id]['by']);
        TodoDismissal::query()->delete();

        // The press, with the fingerprint the timeline gave: done, and the row goes.
        $fp = $this->timeline($job)['missing']['missing:no_po:'.$job->id]['actions'][0]['fp'];
        $this->visit('POST', "/todo/job_no_po/{$job->id}", ['fp' => $fp], "/jobs/{$job->id}")->assertRedirect()->assertSessionMissing('error');
        $this->assertTrue((bool) $job->fresh()->po_not_required);
        $this->assertArrayNotHasKey('missing:no_po:'.$job->id, $this->timeline($job)['missing']->all());
    }

    public function test_27_not_invoiced_is_grey_until_fourteen_days_after_the_finish_then_amber_and_a_draft_is_opened(): void
    {
        $job = $this->conference(['po_not_required' => true]);
        $missing = fn () => $this->timeline($job)['missing']['missing:invoice:'.$job->id] ?? null;

        Carbon::setTestNow('2026-12-16 10:00:00');
        CarbonImmutable::setTestNow('2026-12-16 10:00:00');
        $row = $missing();
        $this->assertSame(['Not invoiced yet', 'Finished 3 Dec 2026.', 'grey', 'missing'], [$row['title'], $row['detail'], $row['level'], $row['state']]);
        $this->assertSame([['kind' => 'todo', 'label' => 'Make the invoice', 'code' => 'job_invoice', 'id' => (string) $job->id,
            'fp' => Fingerprints::attach([['code' => 'job_invoice', 'id' => (string) $job->id]])[0]['fp']]], $row['actions']);
        $this->assertArrayHasKey('invoice:'.$job->id, $this->todo()->all());

        Carbon::setTestNow('2026-12-17 10:00:00');
        CarbonImmutable::setTestNow('2026-12-17 10:00:00');
        $row = $missing();
        $this->assertSame(['Not invoiced: finished 14 days ago', 'amber'], [$row['title'], $row['level']]);

        // A draft: open it.
        $draft = Invoice::query()->create(['status' => 'draft', 'client_id' => $this->acme->id, 'work_job_id' => $job->id, 'currency' => 'GBP', 'total_minor' => 65000,
            'bill_to_name' => 'Acme Events']);
        $row = $missing();
        $this->assertSame('Finished 3 Dec 2026. Its draft is ready to check.', $row['detail']);
        $this->assertSame([['kind' => 'open', 'label' => 'Open the draft', 'href' => '/invoices/'.$draft->id]], $row['actions']);

        // Snoozed on the to-do list: grey, no buttons. Issued: gone.
        TodoDismissal::query()->create(['key' => 'invoice:'.$job->id, 'until' => '2026-12-24 09:00:00']);
        $this->assertSame(['snoozed', []], [$missing()['state'], $missing()['actions']]);
        $this->assertTrue((bool) $this->todo()['invoice:'.$job->id]['hidden']);
        $draft->delete();
        $this->invoice('INV-0043', 65000, $job, $this->acme, ['issue_date' => '2026-12-17', 'due_date' => '2027-01-16']);
        $this->assertNull($missing());
        $this->assertArrayNotHasKey('invoice:'.$job->id, $this->todo()->all());

        // A job still booked whose last day has gone: "Is it done?", as on the to-do list (answered on the Details tab,
        // where it's asked), not "Not invoiced".
        $booked = $this->job('Acme Events awards', $this->acme, '2026-12-15', ['status' => 'booked', 'po_not_required' => true]);
        $missing = $this->timeline($booked)['missing'];
        $this->assertArrayNotHasKey('missing:invoice:'.$booked->id, $missing->all());
        $row = $missing['missing:job_done:'.$booked->id];
        $this->assertSame(['Is it done?', 'Last day was Tue 15 Dec 2026. Marking it done gets its invoice ready to check.', 'grey',
            [['kind' => 'open', 'label' => 'Answer it', 'tab' => 'details', 'anchor' => 'done']]], [$row['title'], $row['detail'], $row['level'], $row['actions']]);
        $this->assertArrayHasKey('job_done:'.$booked->id, $this->todo()->all());
        $this->assertArrayNotHasKey('invoice:'.$booked->id, $this->todo()->all());
        // "Not yet" on "Is it done?": the to-do list has nothing for it for now, and nor has the timeline.
        TodoDismissal::query()->create(['key' => 'job_done:'.$booked->id, 'until' => '2026-12-20 00:00:00']);
        $this->assertSame([], $this->timeline($booked)['missing']->keys()->filter(fn ($k) => str_contains($k, ':'.$booked->id) && ! str_contains($k, 'no_po'))->values()->all());
        $this->assertSame([], collect($this->todo())->reject(fn ($i) => $i['hidden'] ?? false)->keys()->filter(fn ($k) => in_array($k, ['invoice:'.$booked->id, 'job_done:'.$booked->id], true))->values()->all());
    }

    public function test_28_an_overdue_invoice_is_missing_its_payment_until_it_is_paid_in_full(): void
    {
        $job = $this->conference(['po_not_required' => true, 'starts_on' => '2026-10-01', 'ends_on' => '2026-10-02']);
        $invoice = $this->invoice('INV-0042', 100000, $job, $this->acme, ['issue_date' => '2026-10-03', 'due_date' => '2026-11-07', 'sent_at' => '2026-10-03 09:00:00']);
        $missing = fn () => $this->timeline($job)['missing']['missing:invoice_overdue:'.$invoice->id] ?? null;

        $row = $missing();
        $this->assertSame(['Invoice INV-0042 unpaid', '£1,000.00 from Acme Events, due 7 Nov 2026 (40 days ago).', 'amber', 100000],
            [$row['title'], $row['detail'], $row['level'], $row['amount_minor']]);
        $this->assertSame($this->todo()['invoice_overdue:'.$invoice->id]['title'], $row['title'], 'In the to-do list’s words');
        $this->assertSame([['kind' => 'open', 'label' => 'Open the invoice', 'href' => '/invoices/'.$invoice->id]], $row['actions']);
        $this->assertSame('2026-11-07', $row['date']);
        $this->assertArrayHasKey('invoice_overdue:'.$invoice->id, $this->todo()->all());

        // Part paid: what's left. Paid in full: gone, from both.
        $this->decide($this->tx(40000, 'ACME EVENTS LTD', '2026-12-01'), [$this->income(40000, ['work_job_id' => $job->id, 'invoice_id' => $invoice->id])]);
        $this->assertSame(['Invoice INV-0042 part-paid', '£400.00 of £1,000.00 received from Acme Events, due 7 Nov 2026 (40 days ago); £600.00 still to come.'],
            [$missing()['title'], $missing()['detail']]);
        $this->assertSame($this->todo()['invoice_overdue:'.$invoice->id]['title'], $missing()['title']);
        $this->decide($this->tx(60000, 'ACME EVENTS LTD', '2026-12-15'), [$this->income(60000, ['work_job_id' => $job->id, 'invoice_id' => $invoice->id])]);
        $this->assertNull($missing());
        $this->assertArrayNotHasKey('invoice_overdue:'.$invoice->id, $this->todo()->all());

        // Never sent: not overdue (it's listed to send instead).
        $unsent = $this->invoice('INV-0044', 30000, $job, $this->acme, ['issue_date' => '2026-10-03', 'due_date' => '2026-11-07']);
        $this->assertArrayNotHasKey('missing:invoice_overdue:'.$unsent->id, $this->timeline($job)['missing']->all());
    }

    public function test_29_close_out_rows_are_the_to_do_list_s_and_a_dismissed_one_is_snoozed(): void
    {
        $job = $this->conference(['po_number' => 'PO-4471']);
        Document::query()->create(['source' => 'email', 'original_name' => 'po.pdf', 'sha256' => hash('sha256', 'po'), 'stored_path' => 'x', 'kind' => 'po', 'status' => 'extracted',
            'work_job_id' => $job->id, 'job_linked_by' => 'you', 'email_subject' => 'PO for the conference',
            'extraction' => ['po' => ['po_number' => 'PO-4471', 'currency' => 'GBP', 'stated_total_minor' => 120000, 'total_verified' => true, 'bill_to_name' => 'Acme Events',
                'bill_to_address' => null, 'bill_to_email' => null, 'lines' => [['description' => 'Crew', 'quantity' => 1, 'unit_price_minor' => 120000, 'amount_minor' => 120000, 'quote' => 'Crew']]]]]);
        $invoice = Invoice::query()->create(['status' => 'draft', 'number' => 'INV-0042', 'client_id' => $this->acme->id, 'work_job_id' => $job->id, 'po_number' => 'PO-4471',
            'po_total_minor' => 120000, 'currency' => 'GBP', 'total_minor' => 105000, 'bill_to_name' => 'Acme Events', 'issue_date' => '2026-12-05', 'due_date' => '2027-01-04',
            'issued_at' => '2026-12-05 09:00:00']);
        $invoice->allLines()->create(['description' => 'Crew day', 'quantity' => 1, 'unit_price_minor' => 105000, 'amount_minor' => 105000, 'sort' => 0]);
        $invoice->update(['status' => 'issued']);
        $this->stay($job, '2026-12-01', '2026-12-02', ['decision' => 'recharge', 'bank_transaction_id' => null, 'payment' => 'paid_by_other']);

        $item = $this->todo()['closeout:'.$job->id] ?? $this->fail('The to-do list has no close-out for the job');
        $row = $this->timeline($job)['missing']['missing:closeout:'.$job->id];
        $this->assertSame([$item['title'], $item['detail'], $item['amount'], $item['currency']], [$row['title'], $row['detail'], $row['amount_minor'], $row['currency']]);
        $this->assertSame([['kind' => 'open', 'label' => 'Open', 'href' => $item['href']]], $row['actions']);
        $this->assertSame(['missing', 'amber'], [$row['state'], $row['level']]);

        // "Not relevant" on the to-do list (kept by its parts as shown): the timeline shows it hidden, with no buttons.
        TodoDismissal::query()->create(['key' => TodoList::dismissKeyFor('closeout:'.$job->id), 'until' => null]);
        $hidden = $this->todo()['closeout:'.$job->id] ?? null;
        $row = $this->timeline($job)['missing']['missing:closeout:'.$job->id];
        $this->assertTrue((bool) ($hidden['hidden'] ?? false));
        $this->assertSame(['snoozed', 'grey', 'You said not relevant', []], [$row['state'], $row['level'], $row['by'], $row['actions']]);
    }

    public function test_29b_a_close_out_that_goes_wrong_is_one_grey_line_and_the_rest_still_shows(): void
    {
        $job = $this->conference(['status' => 'booked', 'starts_on' => '2027-01-12', 'ends_on' => '2027-01-13']);
        // The close-out's first query (its finished jobs) fails: it throws, and is reported.
        $failed = false;
        DB::listen(function (QueryExecuted $q) use (&$failed) {
            if (! $failed && str_contains($q->sql, 'cancel_charge') && str_contains($q->sql, 'ends_on')) {
                $failed = true;
                throw new \RuntimeException('The close-out failed');
            }
        });
        $missing = $this->timeline($job)['missing'];
        $this->assertTrue($failed);
        $this->assertSame(['Couldn’t check what’s short of the PO just now.', 'grey', []],
            [$missing['missing:closeout']['title'], $missing['missing:closeout']['level'], $missing['missing:closeout']['actions']]);
        $this->assertArrayHasKey('missing:no_po:'.$job->id, $missing->all());
    }

    public function test_30_a_paid_stay_with_no_bank_line_is_missing_a_week_after_it_ended_but_not_one_the_client_booked(): void
    {
        $job = $this->conference(['po_not_required' => true]);
        $this->invoice('INV-0042', 65000, $job, $this->acme, ['issue_date' => '2026-12-04', 'due_date' => '2027-01-03']);
        $hotel = $this->stay($job, '2026-12-03', '2026-12-04');
        $theirs = $this->stay($job, '2026-12-03', '2026-12-04', ['provider' => 'Hilton', 'decision' => 'client_booked']);
        $byThem = $this->stay($job, '2026-12-03', '2026-12-04', ['provider' => 'Travelodge', 'payment' => 'paid_by_other']);
        $missing = fn () => $this->timeline($job)['missing'];

        // Ended 4 Dec: still within the week on 11 Dec.
        Carbon::setTestNow('2026-12-11 10:00:00');
        CarbonImmutable::setTestNow('2026-12-11 10:00:00');
        $this->assertArrayNotHasKey('missing:stay_no_bank:'.$hotel->id, $missing()->all());

        Carbon::setTestNow('2026-12-12 10:00:00');
        CarbonImmutable::setTestNow('2026-12-12 10:00:00');
        $row = $missing()['missing:stay_no_bank:'.$hotel->id];
        $this->assertSame(['Stay paid, but no bank line found: Premier Inn, 3–4 Dec', 'amber', 18000, [['kind' => 'open', 'label' => 'Open', 'href' => '/travel?year=2026-27']]],
            [$row['title'], $row['level'], $row['amount_minor'], $row['actions']]);
        $this->assertArrayNotHasKey('missing:stay_no_bank:'.$theirs->id, $missing()->all());
        $this->assertArrayNotHasKey('missing:stay_no_bank:'.$byThem->id, $missing()->all());

        // Its bank line found: gone.
        $hotel->update(['bank_transaction_id' => $this->tx(-18000, 'PREMIER INN', '2026-12-04')->id]);
        $this->assertArrayNotHasKey('missing:stay_no_bank:'.$hotel->id, $missing()->all());
    }

    public function test_31_it_only_reads_nothing_is_saved_audited_or_sent(): void
    {
        $job = $this->conference(['status' => 'booked']);
        $show = $this->entry('Acme Events conference', '2026-12-02 08:00:00', '2026-12-02 18:00:00');
        $this->linkEntry($show, $job, 'ai');
        $this->entry('Acme Events de-rig', '2026-12-04 07:00:00', '2026-12-04 12:00:00');
        $po = $this->document($job, 'Acme PO 4471.pdf');
        $this->fact($po, 'Show date', '2026-12-02');
        $this->stay($job, '2026-12-01', '2026-12-03');
        $invoice = $this->invoice('INV-0042', 100000, $job, $this->acme, ['issue_date' => '2026-10-04', 'due_date' => '2026-11-03', 'sent_at' => '2026-10-04 09:15:00']);
        InvoiceEmail::query()->create(['invoice_id' => $invoice->id, 'kind' => 'reminder', 'route' => 'gmail', 'status' => 'drafted', 'drafted_at' => '2026-12-12 11:00:00']);
        DocumentArrival::query()->create(['document_id' => $po->id, 'channel' => 'gmail', 'external_id' => 'm-1', 'observed_at' => '2026-11-20 10:31:00', 'reason' => 'po_words']);
        MailEvent::query()->create(['kind' => 'reply', 'invoice_id' => $invoice->id, 'client_id' => $this->acme->id, 'sender_name' => 'Acme Events', 'received_at' => '2026-12-14 08:00:00']);
        PoRequest::query()->create(['work_job_id' => $job->id, 'to_address' => 'accounts@acme.example.test', 'subject' => 'PO for the conference', 'status' => 'drafted',
            'drafted_at' => '2026-11-15 09:00:00']);
        $audits = AuditEvent::query()->count();

        $writes = [];
        DB::listen(function (QueryExecuted $q) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace|create|drop|alter|truncate)\b/i', $q->sql)) {
                $writes[] = $q->sql;
            }
        });
        $t = JobTimeline::for($job->fresh());

        $this->assertNotEmpty($t['rows']);
        $this->assertNotEmpty($t['missing']);
        $this->assertSame([], $writes);
        $this->assertSame($audits, AuditEvent::query()->count());
        Http::assertNothingSent();
    }

    public function test_33_more_than_300_rows_are_cut_oldest_first(): void
    {
        $job = $this->conference(['po_not_required' => true, 'starts_on' => '2026-06-01', 'ends_on' => '2026-06-01']);
        $car = Vehicle::query()->create(['name' => 'Car', 'type' => 'car_van', 'method' => 'simplified']);
        $rows = [];
        $day = CarbonImmutable::parse('2026-06-01');
        for ($i = 0; $i < 310; $i++) {
            $on = $day->addDays(intdiv($i, 2))->format('Y-m-d');
            $rows[] = ['vehicle_id' => $car->id, 'work_job_id' => $job->id, 'trip_on' => $on, 'tax_year' => '2026-27', 'from_place' => 'Home', 'to_place' => 'Venue '.$i,
                'miles' => '10', 'purpose' => 'Acme', 'created_at' => now(), 'updated_at' => now()];
        }
        MileageTrip::query()->insert($rows);

        $t = JobTimeline::for($job->fresh());
        $this->assertSame(11, $t['cut'], 'The day and the ten oldest trips');
        $this->assertCount(JobTimeline::MAX_ROWS, $t['rows']);
        // The day row and the first ten trips (the oldest) went; the newest is last.
        $this->assertSame('Home → Venue 309', end($t['rows'])['detail']);
        $this->assertNotContains('day', array_column($t['rows'], 'kind'));
        $this->assertNotContains('Home → Venue 0', array_column($t['rows'], 'detail'));
        $this->assertContains('Home → Venue 10', array_column($t['rows'], 'detail'));
    }

    public function test_34_stage_m_s_rows_use_m_s_dates_and_each_empty_table_just_has_none(): void
    {
        $job = $this->conference(['po_not_required' => true]);
        $po = $this->document($job, 'Acme PO 4471.pdf');
        $invoice = $this->invoice('INV-0042', 100000, $job, $this->acme, ['issue_date' => '2026-12-04', 'due_date' => '2027-01-03', 'sent_at' => '2026-12-04 09:15:00']);
        $arrival = DocumentArrival::query()->create(['document_id' => $po->id, 'channel' => 'gmail', 'external_id' => 'm-1', 'sender' => 'Acme Events',
            'subject' => 'PO 4471 for the conference', 'occurred_at' => '2026-11-20 10:28:00', 'observed_at' => '2026-11-20 11:02:00', 'reason' => 'po_words']);
        $reply = MailEvent::query()->create(['kind' => 'reply', 'invoice_id' => $invoice->id, 'client_id' => $this->acme->id, 'sender_name' => 'Acme Events',
            'received_at' => '2026-12-14 08:05:00']);
        $remit = MailEvent::query()->create(['kind' => 'remittance', 'invoice_id' => $invoice->id, 'client_id' => $this->acme->id, 'sender_name' => 'Acme Events',
            'amount_minor' => 100000, 'currency' => 'GBP', 'received_at' => '2026-12-16 07:45:00', 'resolved_at' => '2026-12-16 09:00:00']);
        $request = PoRequest::query()->create(['work_job_id' => $job->id, 'to_address' => 'accounts@acme.example.test', 'subject' => 'PO for the Acme Events conference',
            'status' => 'sent', 'drafted_at' => '2026-11-15 09:00:00', 'sent_at' => '2026-11-15 09:20:00']);

        $rows = $this->timeline($job)['rows'];
        $this->assertSame(['arrival', '2026-11-20', '11:02', 'Arrived in Gmail: PO 4471 for the conference', 'Mentions a PO', 'found in Gmail by Expend', ['href' => '/documents/'.$po->id]],
            self::take($rows['arrival:'.$arrival->id], ['kind', 'date', 'time', 'title', 'detail', 'by', 'open']));
        $this->assertSame(['mail', '2026-12-14', '08:05', 'Acme Events replied about INV-0042', 'found in Gmail by Expend', ['href' => '/invoices/'.$invoice->id]],
            self::take($rows['mail:'.$reply->id], ['kind', 'date', 'time', 'title', 'by', 'open']));
        $this->assertSame(['2026-12-16', 'Remittance from Acme Events', 'For INV-0042 · Dealt with', 100000],
            [$rows['mail:'.$remit->id]['date'], $rows['mail:'.$remit->id]['title'], $rows['mail:'.$remit->id]['detail'], $rows['mail:'.$remit->id]['amount_minor']]);
        $this->assertSame(['po_request', '2026-11-15', '09:00', 'PO request put in your Gmail drafts', 'made by Expend when you pressed', ['tab' => 'details', 'anchor' => 'po']],
            self::take($rows['po_request:'.$request->id.':drafted'], ['kind', 'date', 'time', 'title', 'by', 'open']));
        $this->assertSame(['09:20', 'PO request sent', 'sent by you'],
            [$rows['po_request:'.$request->id.':sent']['time'], $rows['po_request:'.$request->id.':sent']['title'], $rows['po_request:'.$request->id.':sent']['by']]);

        // Each of M's tables empty in turn: the rest still shows, with none of that kind.
        foreach ([DocumentArrival::class => 'arrival', MailEvent::class => 'mail', PoRequest::class => 'po_request'] as $model => $kind) {
            $model::query()->delete();
            $kinds = $this->timeline($job)['rows']->pluck('kind');
            $this->assertNotContains($kind, $kinds->all());
            $this->assertContains('document', $kinds->all());
            $this->assertContains('invoice', $kinds->all());
        }
    }
}
