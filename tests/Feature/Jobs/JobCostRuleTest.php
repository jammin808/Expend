<?php

namespace Tests\Feature\Jobs;

use App\Domain\Intel\Backfills\JobBusinessBackfill;
use App\Domain\Jobs\JobBusinessSweep;
use App\Domain\Jobs\JobCostRule;
use App\Domain\Jobs\JobFinder;
use App\Domain\Jobs\JobGatherer;
use App\Domain\Ledger\AllocationWriter;
use App\Domain\Tax\ReturnSummary;
use App\Domain\Todo\TodoList;
use App\Domain\Travel\TravelMatcher;
use App\Models\Allocation;
use App\Models\AuditEvent;
use App\Models\BankTransaction;
use App\Models\Document;
use App\Models\JobFind;
use App\Models\JobLinkRestore;
use App\Models\QuickEntry;
use App\Models\Setting;
use App\Models\TaxYear;
use App\Models\WorkJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Charges\ChargeFixtures;
use Tests\TestCase;

/**
 * Your rule: a cost linked to a job is a business expense. Linking it (or accepting a suggested link) makes it one at
 * once, audited; taking it off the job puts it back as it was; part business and booked-by-the-client stay as you
 * chose; a link Expend only suggests changes nothing. The one-off backfill does the same for costs linked before the
 * rule, leaving locked years and your own choices alone and listing them for you.
 */
class JobCostRuleTest extends TestCase
{
    use ChargeFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startCharges();
    }

    protected function tearDown(): void
    {
        $this->stopCharges();
        parent::tearDown();
    }

    private function find(WorkJob $job, BankTransaction $tx): JobFind
    {
        return JobFind::query()->create(['work_job_id' => $job->id, 'type' => 'payment', 'ref' => (string) $tx->id, 'status' => 'possible', 'label' => 'Trainline', 'detail' => 'Same day']);
    }

    /** @return list<array{0:string, 1:?int, 2:?int, 3:int, 4:bool}> kind, category, job, amount, confirmed */
    private function lines(BankTransaction $tx): array
    {
        return Allocation::query()->where('bank_transaction_id', $tx->id)->orderBy('id')->get()
            ->map(fn (Allocation $a) => [$a->kind, $a->category_id === null ? null : (int) $a->category_id, $a->work_job_id === null ? null : (int) $a->work_job_id,
                (int) $a->amount_pence, $a->confirmed_at !== null])->all();
    }

    private function lock(string $label): void
    {
        TaxYear::query()->updateOrCreate(['label' => $label], ['starts_on' => substr($label, 0, 4).'-04-06', 'ends_on' => '20'.substr($label, 5, 2).'-04-05', 'locked_at' => now(), 'status' => 'filed']);
    }

    public function test_accepting_a_payment_for_a_job_makes_it_a_business_expense_on_the_job_and_tax_totals_follow(): void
    {
        $job = $this->job($this->client());
        $tx = $this->tx(-4500, '2026-06-03', 'TRAINLINE');
        // Expend suggests it's personal: a suggestion, never counted.
        $this->decide($tx, [['kind' => 'personal', 'amount_pence' => -4500]], false);
        $before = ReturnSummary::for('2026-27')['allowable_expenses_pence'];

        $message = app(JobGatherer::class)->accept($this->find($job, $tx));

        $this->assertSame('Added to the job’s costs, as a business expense.', $message);
        $this->assertSame([['business_expense', $this->cat('travel_rail'), $job->id, -4500, true]], $this->lines($tx), 'Business, on the job, confirmed as yours');
        $audit = AuditEvent::query()->where('action', 'allocation.decided')->where('subject_id', $tx->id)->latest('id')->first();
        $this->assertSame('you', $audit->actor);
        $this->assertStringContainsString('a cost on a job is a business expense', (string) $audit->reason);
        $this->assertSame($before + 4500, ReturnSummary::for('2026-27')['allowable_expenses_pence'], 'The year’s allowable expenses go up by it');
        $this->assertNotNull(JobLinkRestore::query()->where('subject_ref', 'tx:'.$tx->id)->first(), 'What it was is remembered');
    }

    public function test_not_this_job_puts_it_back_as_it_was_before_the_link(): void
    {
        $job = $this->job($this->client());
        $tx = $this->tx(-4500, '2026-06-03', 'TRAINLINE');
        $this->decide($tx, [['kind' => 'personal', 'amount_pence' => -4500]]);
        $find = $this->find($job, $tx);
        app(JobGatherer::class)->accept($find);
        $this->assertSame('business_expense', $this->lines($tx)[0][0]);

        app(JobGatherer::class)->reject($find->fresh());

        $this->assertSame([['personal', null, null, -4500, true]], $this->lines($tx), 'Back to your personal decision');
        $this->assertNull(JobLinkRestore::query()->where('subject_ref', 'tx:'.$tx->id)->first());
        $this->assertSame(['personal'], collect(AuditEvent::query()->where('action', 'allocation.decided')->where('subject_id', $tx->id)->latest('id')->first()->after)->pluck('kind')->unique()->values()->all());
    }

    public function test_an_undecided_payment_taken_off_the_job_is_undecided_again(): void
    {
        $job = $this->job($this->client());
        $tx = $this->tx(-4500, '2026-06-03', 'TRAINLINE');
        $find = $this->find($job, $tx);
        app(JobGatherer::class)->accept($find);
        $this->assertSame([['business_expense', $this->cat('travel_rail'), $job->id, -4500, true]], $this->lines($tx));

        app(JobGatherer::class)->reject($find->fresh());

        $this->assertSame([], $this->lines($tx), 'Undecided, as it was');
    }

    public function test_a_payment_you_changed_after_linking_keeps_your_change_when_taken_off(): void
    {
        $job = $this->job($this->client());
        $tx = $this->tx(-4500, '2026-06-03', 'TRAINLINE');
        $find = $this->find($job, $tx);
        app(JobGatherer::class)->accept($find);
        $this->decide($tx, [$this->cost(4500, 'travel_taxi', $job)]);

        app(JobGatherer::class)->reject($find->fresh());

        $this->assertSame([['business_expense', $this->cat('travel_taxi'), null, -4500, true]], $this->lines($tx), 'Yours stands: only the job comes off');
    }

    public function test_part_business_keeps_its_parts_and_only_gets_the_job(): void
    {
        $job = $this->job($this->client());
        $tx = $this->tx(-10000, '2026-06-03', 'EE MOBILE');
        $lines = AllocationWriter::lines(-10000, 'business_expense', $this->cat('software'), null, 40, null);
        $this->assertTrue(app(AllocationWriter::class)->decide($tx, $lines));

        app(JobGatherer::class)->accept($this->find($job, $tx));

        $this->assertEqualsCanonicalizing([['business_expense', $this->cat('software'), $job->id, -4000, true], ['personal', null, null, -6000, true]], $this->lines($tx));
    }

    public function test_money_in_and_a_transfer_are_never_made_a_cost(): void
    {
        $job = $this->job($this->client());
        $in = $this->tx(5000, '2026-06-03', 'ACME EVENTS');
        $this->expectExceptionMessage('money in');
        try {
            app(JobCostRule::class)->linkCost($in, $job);
        } finally {
            $this->assertSame([], $this->lines($in));
        }
    }

    public function test_a_suggested_link_alone_changes_nothing(): void
    {
        $job = $this->job($this->client());
        $tx = $this->tx(-9000, '2026-06-03', 'PREMIER INN');
        $stay = $this->booking($job, 'hotel', 'Premier Inn', 9000, '2026-06-03', ['work_job_id' => null, 'job_linked_by' => null, 'bank_transaction_id' => $tx->id]);

        // Expend links it (by rules): a suggestion only.
        app(JobFinder::class)->linkTravel($stay, $job, 'rules');
        $this->assertSame([$job->id, 'rules', null], [$stay->fresh()->work_job_id, $stay->fresh()->job_linked_by, $stay->fresh()->decision]);
        $this->assertFalse(collect($this->lines($tx))->contains(fn ($l) => $l[4]), 'Nothing on its payment is confirmed');
        $this->assertNull(JobLinkRestore::query()->first());

        // A payment found for the job, not yet accepted: nothing written.
        $other = $this->tx(-1200, '2026-06-03', 'NCP');
        $this->find($job, $other);
        $this->assertSame([], $this->lines($other));
    }

    public function test_accepting_a_suggested_stay_makes_it_business_and_taking_it_off_puts_it_back(): void
    {
        $job = $this->job($this->client());
        $tx = $this->tx(-9000, '2026-06-03', 'PREMIER INN');
        $stay = $this->booking($job, 'hotel', 'Premier Inn', 9000, '2026-06-03', ['work_job_id' => null, 'job_linked_by' => null, 'bank_transaction_id' => $tx->id]);
        app(JobFinder::class)->linkTravel($stay, $job, 'rules');
        $suggested = $this->lines($tx);

        $finder = app(JobFinder::class);
        $finder->linkTravel($stay->fresh(), $job, 'you');

        $this->assertSame('It’s a business expense now.', $finder->costNote);
        $this->assertSame(['business', $job->id], [$stay->fresh()->decision, $stay->fresh()->work_job_id]);
        $this->assertSame([['business_expense', $this->cat('travel_accommodation'), $job->id, -9000, true]], $this->lines($tx), 'Its payment too');
        $this->assertSame('you', AuditEvent::query()->where('action', 'travel.decided')->latest('id')->first()->actor);

        $finder->linkTravel($stay->fresh(), null, 'you');
        $this->assertSame([null, null], [$stay->fresh()->decision, $stay->fresh()->decided_at]);
        $this->assertFalse(collect($this->lines($tx))->contains(fn ($l) => $l[4]), 'Its payment is a suggestion again, as before');
        $this->assertNotSame([], $suggested);
    }

    public function test_client_booked_and_part_business_stays_stay_as_you_chose(): void
    {
        $job = $this->job($this->client());
        $booked = $this->booking($job, 'hotel', 'Premier Inn', null, '2026-06-03', ['work_job_id' => null, 'job_linked_by' => null, 'payment' => 'paid_by_other']);
        $booked->update(['decision' => 'client_booked', 'decided_at' => now()]);
        app(JobFinder::class)->linkTravel($booked->fresh(), $job, 'you');
        $this->assertSame('client_booked', $booked->fresh()->decision);

        $mixed = $this->booking($job, 'hotel', 'Travelodge', 18000, '2026-06-02', ['work_job_id' => null, 'job_linked_by' => null, 'ends_on' => '2026-06-04']);
        $mixed->update(['decision' => 'mixed', 'business_nights' => 1, 'decided_at' => now()]);
        app(JobFinder::class)->linkTravel($mixed->fresh(), $job, 'you');
        $this->assertSame(['mixed', 1], [$mixed->fresh()->decision, (int) $mixed->fresh()->business_nights]);
        $this->assertNull(JobLinkRestore::query()->first(), 'Nothing changed, so nothing to put back');
    }

    public function test_a_stay_with_nights_away_from_the_job_is_left_for_you(): void
    {
        $job = $this->job($this->client(), '2026-06-03');
        $stay = $this->booking($job, 'hotel', 'Premier Inn', 27000, '2026-06-01', ['work_job_id' => null, 'job_linked_by' => null, 'ends_on' => '2026-06-06']);

        $finder = app(JobFinder::class);
        $finder->linkTravel($stay, $job, 'you');

        $this->assertNull($stay->fresh()->decision);
        $this->assertStringContainsString('left for you', (string) $finder->costNote);
        $this->assertSame(['nights'], array_column(JobCostRule::open(), 'why'));
    }

    public function test_a_stay_linked_in_a_locked_year_is_left_as_it_was_and_listed(): void
    {
        $this->lock('2025-26');
        $job = $this->job($this->client(), '2025-06-03');
        $stay = $this->booking($job, 'hotel', 'Premier Inn', 9000, '2025-06-03', ['work_job_id' => null, 'job_linked_by' => null]);

        $finder = app(JobFinder::class);
        $finder->linkTravel($stay, $job, 'you');

        $this->assertSame([$job->id, null], [$stay->fresh()->work_job_id, $stay->fresh()->decision], 'Linked, but its classification is untouched');
        $this->assertStringContainsString('2025-26 is locked', (string) $finder->costNote);
        $open = JobCostRule::open();
        $this->assertSame([['locked', '2025-26']], array_map(fn ($e) => [$e['why'], $e['year']], $open));
        $item = collect(TodoList::everything())->firstWhere('key', 'job_cost:travel:'.$stay->id.':j'.$job->id);
        $this->assertNotNull($item, 'On your to-do list');
        $this->assertSame('records', $item['group']);
        $this->assertStringContainsString('2025-26 is locked', $item['detail']);
    }

    public function test_the_backfill_dry_run_changes_nothing_apply_changes_and_lists_and_a_second_run_changes_nothing(): void
    {
        $job = $this->job($this->client(), '2026-06-03');
        $tx = $this->tx(-9000, '2026-06-03', 'PREMIER INN');
        // Linked by you before the rule: undecided.
        $stay = $this->booking($job, 'hotel', 'Premier Inn', 9000, '2026-06-03', ['bank_transaction_id' => $tx->id]);
        // Linked, then decided personal by you afterwards: yours, kept and listed.
        $kept = $this->booking($job, 'train', 'Avanti', 4500, '2026-06-03', ['work_job_id' => null, 'job_linked_by' => null]);
        app(JobFinder::class)->linkTravel($kept, $job, 'you');
        app(TravelMatcher::class)->decide($kept->fresh(), 'personal', null, null, null);
        $kept->fresh()->update(['work_job_id' => $job->id, 'job_linked_by' => 'you']); // as older records have it
        // A payment you decided as personal that still carries the job.
        $phone = $this->tx(-2000, '2026-06-03', 'TESCO');
        $this->decide($phone, [['kind' => 'personal', 'work_job_id' => $job->id, 'amount_pence' => -2000]]);
        // A phone entry on the job you said isn't a business cost.
        $quick = QuickEntry::query()->create(['status' => 'set_aside', 'work_job_id' => $job->id, 'what' => 'Lunch', 'spent_on' => '2026-06-03', 'amount_minor' => 900, 'currency' => 'GBP',
            'captured_at' => now(), 'client_key' => 'quick-a1']);
        // A locked year's stay.
        $this->lock('2025-26');
        $oldJob = $this->job($this->client('Big Prod Co'), '2025-06-03');
        $old = $this->booking($oldJob, 'hotel', 'Travelodge', 8000, '2025-06-03');
        $audits = AuditEvent::query()->count();

        $dry = app(JobBusinessSweep::class)->run(false);
        $this->assertSame([1, 4], [$dry['changed'], $dry['listed']]);
        $this->assertNull($stay->fresh()->decision);
        $this->assertSame($audits, AuditEvent::query()->count(), 'A dry run writes nothing');
        $this->assertSame([], JobCostRule::listed());

        $this->artisan('ledger:job-business')->expectsOutputToContain('Dry run')->assertSuccessful();
        $this->assertNull($stay->fresh()->decision);

        $this->assertSame(['changed' => 1, 'done' => true], app(JobBusinessBackfill::class)->run());
        $this->assertSame(['business', $job->id], [$stay->fresh()->decision, $stay->fresh()->work_job_id]);
        $this->assertSame([['business_expense', $this->cat('travel_accommodation'), $job->id, -9000, true]], $this->lines($tx));
        $decided = AuditEvent::query()->where('action', 'travel.decided')->where('subject_id', $stay->id)->latest('id')->first();
        $this->assertSame('system', $decided->actor);
        $this->assertSame(JobCostRule::reason($job), $decided->reason);
        $this->assertSame('personal', $kept->fresh()->decision, 'Your later personal decision is kept');
        $this->assertSame([null, 'personal'], [$old->fresh()->decision, $this->lines($phone)[0][0]], 'Locked year and your personal payment untouched');
        $this->assertSame('set_aside', $quick->fresh()->status);
        $this->assertEqualsCanonicalizing(['personal', 'personal', 'set_aside', 'locked'], array_column(JobCostRule::open(), 'why'));
        $keys = collect(TodoList::everything())->pluck('key')->filter(fn ($k) => str_starts_with($k, 'job_cost:'))->values()->all();
        $this->assertCount(4, $keys);

        // Again: nothing more changes, nothing new is written.
        Setting::put(JobBusinessBackfill::AFTER, null);
        $audits = AuditEvent::query()->count();
        $again = app(JobBusinessSweep::class)->run(true);
        $this->assertSame([0, 4], [$again['changed'], $again['listed']]);
        $this->assertSame($audits, AuditEvent::query()->count());
        $this->assertCount(4, JobCostRule::open());

        // You make the personal payment business on the job: it leaves the list.
        $this->decide($phone, [$this->cost(2000, 'travel_taxi', $job)]);
        $this->assertCount(3, JobCostRule::open());
    }

    public function test_a_receipt_put_on_a_job_takes_its_expense_with_it_and_taking_it_off_puts_it_back(): void
    {
        $job = $this->job($this->client());
        $expense = $this->expense(-1250, '2026-06-03', 'Uber to the arena');
        $this->decide($expense, [['kind' => 'personal', 'amount_pence' => -1250]]);
        $doc = Document::query()->create(['source' => 'upload', 'original_name' => 'r.jpg', 'mime' => 'image/jpeg', 'size' => 1, 'sha256' => str_repeat('d', 64),
            'stored_path' => 'x', 'kind' => 'receipt', 'status' => 'extracted', 'received_at' => '2026-06-03 10:00:00']);
        QuickEntry::query()->create(['client_key' => 'quick-r1', 'status' => 'added', 'spent_on' => '2026-06-03', 'amount_minor' => 1250, 'currency' => 'GBP',
            'what' => 'Uber to the arena', 'captured_at' => now(), 'document_id' => $doc->id, 'manual_expense_id' => $expense->id]);
        $lines = fn () => Allocation::query()->where('manual_expense_id', $expense->id)->get()->map(fn (Allocation $a) => [$a->kind, $a->work_job_id === null ? null : (int) $a->work_job_id])->all();

        $this->patch('/documents/'.$doc->id, ['work_job_id' => $job->id])->assertSessionHas('success', 'Saved.');
        $this->assertSame([['business_expense', $job->id]], $lines(), 'Its expense is a business expense on the job');

        $this->patch('/documents/'.$doc->id, ['work_job_id' => null])->assertSessionHas('success');
        $this->assertSame([['personal', null]], $lines(), 'Back to personal, as you had it');
    }

    public function test_the_backfill_is_run_by_the_schedule_of_backfills(): void
    {
        $this->artisan('ledger:intel-backfill', ['name' => 'job_business'])->assertSuccessful();
        $this->assertContains('job_business', (array) Setting::get('intel_backfills_done', []));
    }
}
