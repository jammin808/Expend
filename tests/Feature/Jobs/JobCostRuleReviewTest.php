<?php

namespace Tests\Feature\Jobs;

use App\Domain\Audit\AuditLog;
use App\Domain\Jobs\JobBusinessSweep;
use App\Domain\Jobs\JobCostRule;
use App\Domain\Jobs\JobFinder;
use App\Domain\Jobs\JobGatherer;
use App\Domain\Ledger\AllocationWriter;
use App\Domain\Ledger\ManualExpenses;
use App\Domain\Tax\ReturnSummary;
use App\Domain\Travel\TravelMatcher;
use App\Models\Allocation;
use App\Models\AuditEvent;
use App\Models\BankTransaction;
use App\Models\Document;
use App\Models\JobFind;
use App\Models\JobLinkRestore;
use App\Models\ManualExpense;
use App\Models\MerchantRule;
use App\Models\QuickEntry;
use App\Models\TaxYear;
use App\Models\TravelItem;
use App\Models\WorkJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Feature\Charges\ChargeFixtures;
use Tests\TestCase;

/**
 * Review fixes for your rule (a cost linked to a job is a business expense): moving a stay between jobs, shares kept
 * only when they're decisions, locked years listed and never lost, your later "Personal" honoured and listed, receipts
 * that take their cost off with them, and the backfill's receipts and personal-before-the-link stays.
 */
class JobCostRuleReviewTest extends TestCase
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

    /** @return list<array{0:string, 1:?int, 2:int, 3:bool, 4:string}> kind, job, amount, confirmed, who */
    private function lines(BankTransaction|ManualExpense $source): array
    {
        return $source->allocations()->orderBy('id')->get()
            ->map(fn (Allocation $a) => [$a->kind, $a->work_job_id === null ? null : (int) $a->work_job_id, (int) $a->amount_pence, $a->confirmed_at !== null, (string) $a->decided_by])->all();
    }

    private function lock(string $label): void
    {
        TaxYear::query()->updateOrCreate(['label' => $label], ['starts_on' => substr($label, 0, 4).'-04-06', 'ends_on' => '20'.substr($label, 5, 2).'-04-05', 'locked_at' => now(), 'status' => 'filed']);
    }

    private function unlock(string $label): void
    {
        TaxYear::query()->where('label', $label)->update(['locked_at' => null, 'status' => 'open']);
    }

    private function receipt(ManualExpense|BankTransaction $source, string $key): Document
    {
        $doc = Document::query()->create(['source' => 'upload', 'original_name' => $key.'.jpg', 'mime' => 'image/jpeg', 'size' => 1, 'sha256' => hash('sha256', $key),
            'stored_path' => 'x', 'kind' => 'receipt', 'status' => 'extracted', 'received_at' => '2026-06-03 10:00:00']);
        QuickEntry::query()->create(['client_key' => 'quick-'.$key, 'status' => $source instanceof ManualExpense ? 'added' : 'attached', 'spent_on' => '2026-06-03',
            'amount_minor' => abs((int) $source->amount_pence), 'currency' => 'GBP', 'what' => 'Receipt', 'captured_at' => now(), 'document_id' => $doc->id]
            + ($source instanceof ManualExpense ? ['manual_expense_id' => $source->id] : ['bank_transaction_id' => $source->id]));

        return $doc;
    }

    private function find(WorkJob $job, BankTransaction $tx): JobFind
    {
        return JobFind::query()->create(['work_job_id' => $job->id, 'type' => 'payment', 'ref' => (string) $tx->id, 'status' => 'possible', 'label' => 'Payment', 'detail' => 'Same day']);
    }

    // ---------------------------------------------------------------- stays and journeys

    public function test_moving_a_stay_to_another_job_moves_its_payment_and_taking_it_off_puts_it_back(): void
    {
        $a = $this->job($this->client());
        $b = $this->job($this->client('Big Prod Co'));
        $tx = $this->tx(-9000, '2026-06-03', 'PREMIER INN');
        $stay = $this->booking($a, 'hotel', 'Premier Inn', 9000, '2026-06-03', ['work_job_id' => null, 'job_linked_by' => null, 'bank_transaction_id' => $tx->id]);
        $finder = app(JobFinder::class);
        $finder->linkTravel($stay, $a, 'you');
        $this->assertSame([['business_expense', $a->id, -9000, true, 'you']], $this->lines($tx));

        $finder->linkTravel($stay->fresh(), $b, 'you');

        $this->assertSame($b->id, (int) $stay->fresh()->work_job_id);
        $this->assertSame([['business_expense', $b->id, -9000, true, 'you']], $this->lines($tx), 'Its payment is on the job the stay is on');
        $this->assertSame('Its payment moved with it.', $finder->costNote);

        $finder->linkTravel($stay->fresh(), null, 'you');
        $this->assertNull($stay->fresh()->decision);
        $this->assertSame([], array_filter($this->lines($tx), fn ($l) => $l[3]), 'Back to how it was before either link: nothing confirmed');
    }

    public function test_a_rules_part_business_share_on_a_stays_payment_is_kept_when_the_stay_is_linked(): void
    {
        $job = $this->job($this->client());
        $tx = $this->tx(-9000, '2026-06-03', 'PREMIER INN');
        $lines = AllocationWriter::lines(-9000, 'business_expense', $this->cat('travel_accommodation'), null, 50, null);
        $this->assertTrue(app(AllocationWriter::class)->decide($tx, $lines, 'rule', true, 'Your rule for Premier Inn'));
        $stay = $this->booking($job, 'hotel', 'Premier Inn', 9000, '2026-06-03', ['work_job_id' => null, 'job_linked_by' => null, 'bank_transaction_id' => $tx->id]);

        app(JobFinder::class)->linkTravel($stay, $job, 'you');

        $this->assertSame('business', $stay->fresh()->decision);
        $this->assertEqualsCanonicalizing([['business_expense', $job->id, -4500, true, 'you'], ['personal', null, -4500, true, 'you']], $this->lines($tx), 'Half business, now on the job');
    }

    public function test_deciding_a_linked_stay_personal_applies_to_its_payment_and_is_listed(): void
    {
        $job = $this->job($this->client());
        $tx = $this->tx(-4500, '2026-06-03', 'AVANTI');
        $journey = $this->booking($job, 'train', 'Avanti', 4500, '2026-06-03', ['work_job_id' => null, 'job_linked_by' => null, 'bank_transaction_id' => $tx->id]);
        app(JobFinder::class)->linkTravel($journey, $job, 'you');
        $this->assertSame('business_expense', $this->lines($tx)[0][0]);

        $this->post('/travel/'.$journey->id.'/decide', ['decision' => 'personal', 'job_id' => $job->id])
            ->assertSessionHas('success', 'Saved, and applied to its payment.');

        $this->assertSame([['personal', null, -4500, true, 'you']], $this->lines($tx), 'Your Personal is its payment’s too');
        $this->assertSame([['travel:'.$journey->id, 'personal']], array_map(fn ($e) => [$e['ref'], $e['why']], JobCostRule::open()), 'Personal on a job: listed for you');

        app(JobFinder::class)->linkTravel($journey->fresh(), null, 'you');
        $this->assertSame([['personal', null, -4500, true, 'you']], $this->lines($tx), 'Taking it off leaves your decision');
    }

    public function test_a_stay_you_decided_personal_is_made_business_by_linking_and_put_back_on_unlinking(): void
    {
        $job = $this->job($this->client());
        $tx = $this->tx(-4500, '2026-06-03', 'AVANTI');
        $journey = $this->booking($job, 'train', 'Avanti', 4500, '2026-06-03', ['work_job_id' => null, 'job_linked_by' => null, 'bank_transaction_id' => $tx->id]);
        app(TravelMatcher::class)->decide($journey, 'personal', null, null, null);

        app(JobFinder::class)->linkTravel($journey->fresh(), $job, 'you');
        $this->assertSame(['business', [['business_expense', $job->id, -4500, true, 'you']]], [$journey->fresh()->decision, $this->lines($tx)]);

        app(JobFinder::class)->linkTravel($journey->fresh(), null, 'you');
        $this->assertSame(['personal', [['personal', null, -4500, true, 'you']]], [$journey->fresh()->decision, $this->lines($tx)]);
    }

    public function test_a_stay_decided_again_after_the_link_keeps_your_decision_when_taken_off(): void
    {
        $job = $this->job($this->client());
        $journey = $this->booking($job, 'train', 'Avanti', 4500, '2026-06-03', ['work_job_id' => null, 'job_linked_by' => null]);
        app(JobFinder::class)->linkTravel($journey, $job, 'you');
        $this->travel(5)->minutes();
        app(TravelMatcher::class)->decide($journey->fresh(), 'business', $job->id, null, 'For the get-in');

        app(JobFinder::class)->linkTravel($journey->fresh(), null, 'you');

        $this->assertSame(['business', 'For the get-in'], [$journey->fresh()->decision, $journey->fresh()->note]);
    }

    public function test_taking_a_journey_off_in_a_locked_year_changes_nothing_and_remembers_it(): void
    {
        $job = $this->job($this->client());
        $journey = $this->booking($job, 'train', 'Avanti', 4500, '2026-06-03', ['work_job_id' => null, 'job_linked_by' => null]);
        app(JobFinder::class)->linkTravel($journey, $job, 'you');
        $this->lock('2026-27');

        $finder = app(JobFinder::class);
        $finder->linkTravel($journey->fresh(), null, 'you');

        $this->assertSame('business', $journey->fresh()->decision, 'A locked year never changes');
        $this->assertStringContainsString('2026-27 is locked', (string) $finder->costNote);
        $this->assertNotNull(JobLinkRestore::query()->where('subject_ref', 'travel:'.$journey->id)->first(), 'What it was is still remembered');
    }

    public function test_a_payment_taken_off_in_a_locked_year_is_refused_and_remembered(): void
    {
        $job = $this->job($this->client());
        $tx = $this->tx(-4500, '2026-06-03', 'TRAINLINE');
        $find = $this->find($job, $tx);
        app(JobGatherer::class)->accept($find);
        $this->lock('2026-27');

        try {
            app(JobGatherer::class)->reject($find->fresh());
            $this->fail('A locked year is refused');
        } catch (InvalidArgumentException) {
        }
        $this->unlock('2026-27');

        $this->assertNotNull(JobLinkRestore::query()->where('subject_ref', 'tx:'.$tx->id)->first());
        app(JobGatherer::class)->reject($find->fresh());
        $this->assertSame([], $this->lines($tx), 'Once the year is open, taking it off puts it back as it was');
    }

    // ---------------------------------------------------------------- shares, suggestions and refunds

    public function test_a_part_business_share_expend_only_suggested_becomes_all_business_when_you_accept_the_link(): void
    {
        $job = $this->job($this->client());
        $tx = $this->tx(-10000, '2026-06-03', 'EE MOBILE');
        $this->assertTrue(app(AllocationWriter::class)->decide($tx, AllocationWriter::lines(-10000, 'business_expense', $this->cat('software'), null, 40, null), 'matcher', false, 'Looks like your phone'));

        app(JobGatherer::class)->accept($this->find($job, $tx));

        $this->assertSame([['business_expense', $job->id, -10000, true, 'you']], $this->lines($tx), 'All of it, as your rule says: the 40% was never yours');
    }

    public function test_a_suggestion_accepted_by_linking_and_taken_off_can_be_suggested_again(): void
    {
        $job = $this->job($this->client());
        $tx = $this->tx(-4500, '2026-06-03', 'TRAINLINE');
        $suggestion = [['kind' => 'business_expense', 'category_id' => $this->cat('travel_rail'), 'work_job_id' => null, 'amount_pence' => -4500, 'business_use_pct' => 100]];
        $this->assertTrue(app(AllocationWriter::class)->decide($tx, $suggestion, 'matcher', false, 'Looks like travel'));
        $find = $this->find($job, $tx);
        app(JobGatherer::class)->accept($find);
        $this->assertSame([['business_expense', $job->id, -4500, true, 'you']], $this->lines($tx));

        app(JobGatherer::class)->reject($find->fresh());

        $this->assertSame([], $this->lines($tx));
        $this->assertTrue(app(AllocationWriter::class)->decide($tx, $suggestion, 'matcher', false, 'Looks like travel'), 'No veto left behind: it can be suggested again');
    }

    public function test_a_rules_decision_comes_back_as_the_rules_when_taken_off(): void
    {
        $job = $this->job($this->client());
        $tx = $this->tx(-2000, '2026-06-03', 'TRAINLINE');
        $rule = MerchantRule::query()->create(['merchant_key' => 'TRAINLINE', 'kind' => 'personal', 'auto_confirm' => true, 'direction' => 'out']);
        $this->assertTrue(app(AllocationWriter::class)->decide($tx, [['kind' => 'personal', 'amount_pence' => -2000]], 'rule', true, 'Your rule for TRAINLINE', $rule->id));
        $find = $this->find($job, $tx);
        app(JobGatherer::class)->accept($find);

        app(JobGatherer::class)->reject($find->fresh());

        $this->assertSame([['personal', null, -2000, true, 'rule']], $this->lines($tx), 'The rule’s, not yours');
        $this->assertSame($rule->id, (int) $tx->allocations()->value('merchant_rule_id'));
    }

    public function test_a_refund_suggestion_linked_and_taken_off_is_not_left_confirmed(): void
    {
        $job = $this->job($this->client());
        $refund = $this->tx(2000, '2026-06-03', 'TRAINLINE');
        $this->assertTrue(app(AllocationWriter::class)->decide($refund, [['kind' => 'business_expense', 'category_id' => $this->cat('travel_rail'), 'amount_pence' => 2000, 'business_use_pct' => 100]],
            'matcher', false, 'A refund'));
        $before = ReturnSummary::for('2026-27')['allowable_expenses_pence'];
        app(JobCostRule::class)->linkCost($refund, $job);

        $this->assertSame(JobCostRule::RESTORED, app(JobCostRule::class)->unlinkCost($refund, $job));

        $this->assertSame([], array_filter($this->lines($refund), fn ($l) => $l[3]), 'Nothing confirmed');
        $this->assertSame($before, ReturnSummary::for('2026-27')['allowable_expenses_pence']);
    }

    public function test_a_transfer_is_never_made_a_cost(): void
    {
        $job = $this->job($this->client());
        $tx = $this->tx(-50000, '2026-06-03', 'SAVINGS');
        $this->decide($tx, [['kind' => 'transfer', 'amount_pence' => -50000]]);

        try {
            app(JobCostRule::class)->linkCost($tx, $job);
            $this->fail('A transfer is refused');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('not a cost', $e->getMessage());
        }
        $this->assertSame([['transfer', null, -50000, true, 'you']], $this->lines($tx));
    }

    public function test_choosing_personal_for_a_payment_on_a_job_keeps_it_and_lists_it(): void
    {
        $job = $this->job($this->client());
        $tx = $this->tx(-4500, '2026-06-03', 'TRAINLINE');
        $this->decide($tx, [$this->cost(4500, 'travel_rail', $job)]);

        $this->post('/items/bank/'.$tx->id.'/decide', ['kind' => 'personal', 'work_job_id' => $job->id])->assertSessionHas('success');

        $this->assertSame('personal', $this->lines($tx)[0][0]);
        $this->assertSame([['tx:'.$tx->id, 'personal']], array_map(fn ($e) => [$e['ref'], $e['why']], JobCostRule::open()));
    }

    // ---------------------------------------------------------------- receipts

    public function test_a_receipt_linked_in_a_locked_year_is_listed_for_you(): void
    {
        $job = $this->job($this->client(), '2025-06-03');
        $expense = $this->expense(-1250, '2025-06-03', 'Uber to the arena');
        $this->decide($expense, [['kind' => 'personal', 'amount_pence' => -1250]]);
        $doc = $this->receipt($expense, 'r-locked');
        $this->lock('2025-26');

        $this->patch('/documents/'.$doc->id, ['work_job_id' => $job->id])->assertSessionHas('success');

        $this->assertSame('personal', $this->lines($expense)[0][0], 'A locked year never changes');
        $this->assertSame([['exp:'.$expense->id, 'locked', '2025-26']], array_map(fn ($e) => [$e['ref'], $e['why'], $e['year']], JobCostRule::open()));
        $this->patch('/documents/'.$doc->id, ['work_job_id' => null]);
        $this->assertSame([], JobCostRule::open(), 'Off the job with its receipt: nothing to look at');
    }

    public function test_a_receipt_taken_off_takes_its_cost_off_the_job_when_the_link_put_it_there(): void
    {
        $job = $this->job($this->client());
        $expense = $this->expense(-1250, '2026-06-03', 'Uber to the arena');
        $this->decide($expense, [$this->cost(1250, 'travel_taxi')]);
        $doc = $this->receipt($expense, 'r1');

        $this->patch('/documents/'.$doc->id, ['work_job_id' => $job->id]);
        $this->assertSame([['business_expense', $job->id, -1250, true, 'you']], $this->lines($expense));
        $this->patch('/documents/'.$doc->id, ['work_job_id' => null]);
        $this->assertSame([['business_expense', null, -1250, true, 'you']], $this->lines($expense), 'Business as you had it, off the job');

        // Linked again, its amount corrected on the cost sheet, then taken off: off the job, your amount kept.
        $this->patch('/documents/'.$doc->id, ['work_job_id' => $job->id]);
        $this->patch('/expenses/'.$expense->id, ['amount' => '14.00'])->assertSessionHas('success');
        $this->patch('/documents/'.$doc->id, ['work_job_id' => null]);
        $this->assertSame([['business_expense', null, -1400, true, 'you']], $this->lines($expense->fresh()));
    }

    public function test_a_receipt_on_a_job_before_the_link_keeps_its_cost_there(): void
    {
        $job = $this->job($this->client());
        $expense = $this->expense(-1250, '2026-06-03', 'Uber to the arena');
        $this->decide($expense, [$this->cost(1250, 'travel_taxi', $job)]);
        $doc = $this->receipt($expense, 'r2');

        $this->patch('/documents/'.$doc->id, ['work_job_id' => $job->id]);
        $this->patch('/documents/'.$doc->id, ['work_job_id' => null]);

        $this->assertSame([['business_expense', $job->id, -1250, true, 'you']], $this->lines($expense), 'It was on the job already');
    }

    public function test_confirming_a_receipts_suggested_job_applies_your_rule(): void
    {
        $job = $this->job($this->client());
        $expense = $this->expense(-1250, '2026-06-03', 'Uber to the arena');
        $this->decide($expense, [['kind' => 'personal', 'amount_pence' => -1250]]);
        $doc = $this->receipt($expense, 'r3');
        app(JobFinder::class)->linkDocument($doc, $job, 'rules');
        $this->assertSame('personal', $this->lines($expense)[0][0], 'Expend’s link alone changes nothing');

        $this->patch('/documents/'.$doc->id, ['work_job_id' => $job->id]);

        $this->assertSame([['business_expense', $job->id, -1250, true, 'you']], $this->lines($expense));
    }

    public function test_a_receipt_linked_by_the_ai_changes_nothing(): void
    {
        $job = $this->job($this->client());
        $expense = $this->expense(-1250, '2026-06-03', 'Uber to the arena');
        $this->decide($expense, [['kind' => 'personal', 'amount_pence' => -1250]]);
        $doc = $this->receipt($expense, 'r4');

        app(JobFinder::class)->linkDocument($doc, $job, 'ai');

        $this->assertSame([['personal', null, -1250, true, 'you']], $this->lines($expense));
    }

    // ---------------------------------------------------------------- the backfill

    public function test_the_backfill_switches_a_stay_decided_personal_before_its_link_with_its_payment(): void
    {
        $job = $this->job($this->client());
        $tx = $this->tx(-4500, '2026-06-03', 'AVANTI');
        $journey = $this->booking($job, 'train', 'Avanti', 4500, '2026-06-03', ['work_job_id' => null, 'job_linked_by' => null, 'bank_transaction_id' => $tx->id]);
        app(TravelMatcher::class)->decide($journey, 'personal', null, null, null);
        // Linked afterwards, before the rule (as older records have it).
        $journey->fresh()->update(['work_job_id' => $job->id, 'job_linked_by' => 'you']);
        AuditLog::record('travel.job_linked', $journey, ['work_job_id' => null], ['work_job_id' => $job->id, 'job_linked_by' => 'you']);
        // And one linked by the matcher only: a suggestion, never switched.
        $suggested = $this->booking($job, 'train', 'LNER', 3000, '2026-06-03', ['job_linked_by' => 'rules']);

        $r = app(JobBusinessSweep::class)->run(true);

        $this->assertSame([1, 0], [$r['changed'], $r['listed']]);
        $this->assertSame('business', $journey->fresh()->decision);
        $this->assertSame([['business_expense', $job->id, -4500, true, 'policy']], $this->lines($tx), 'An automatic decision you allowed, by your rule');
        $this->assertSame('system', AuditEvent::query()->where('action', 'allocation.cleared')->where('subject_id', $tx->id)->latest('id')->value('actor'));
        $this->assertNull($suggested->fresh()->decision);
    }

    public function test_the_backfill_makes_a_receipts_cost_business_unless_you_decided_it_after_the_link(): void
    {
        $job = $this->job($this->client());
        // Decided personal, then its receipt linked: switched.
        $before = $this->expense(-1250, '2026-06-03', 'Uber to the arena');
        $this->decide($before, [['kind' => 'personal', 'amount_pence' => -1250]]);
        $doc = $this->receipt($before, 'b1');
        $doc->update(['work_job_id' => $job->id, 'job_linked_by' => 'you']);
        AuditLog::record('document.job_linked', $doc, ['work_job_id' => null], ['work_job_id' => $job->id, 'job_linked_by' => 'you']);
        // Receipt linked, then decided personal: yours, listed.
        $after = $this->expense(-900, '2026-06-03', 'Lunch');
        $doc2 = $this->receipt($after, 'b2');
        $doc2->update(['work_job_id' => $job->id, 'job_linked_by' => 'you']);
        AuditLog::record('document.job_linked', $doc2, ['work_job_id' => null], ['work_job_id' => $job->id, 'job_linked_by' => 'you']);
        $this->decide($after, [['kind' => 'personal', 'amount_pence' => -900]]);

        $dry = app(JobBusinessSweep::class)->run(false);
        $this->assertSame([1, 1], [$dry['changed'], $dry['listed']]);
        $this->assertSame('personal', $this->lines($before)[0][0], 'A dry run writes nothing');

        $r = app(JobBusinessSweep::class)->run(true);

        $this->assertSame([1, 1], [$r['changed'], $r['listed']]);
        $this->assertSame([['business_expense', $job->id, -1250, true, 'policy']], $this->lines($before));
        $this->assertSame('personal', $this->lines($after)[0][0]);
        $this->assertSame([['exp:'.$after->id, 'personal']], array_map(fn ($e) => [$e['ref'], $e['why']], JobCostRule::open()));
        $this->assertSame([0, 1], array_values(array_intersect_key(app(JobBusinessSweep::class)->run(true), ['changed' => 1, 'listed' => 1])), 'Again: nothing more changes');
    }

    public function test_the_backfill_never_lists_money_in_and_keeps_its_place_in_pages(): void
    {
        $job = $this->job($this->client());
        $in = $this->tx(50000, '2026-06-03', 'ACME EVENTS');
        $this->decide($in, [$this->income(45000, $job), ['kind' => 'personal', 'work_job_id' => $job->id, 'amount_pence' => 5000]]);
        $this->assertSame(0, app(JobBusinessSweep::class)->run(true)['listed']);

        $this->booking($job, 'train', 'Avanti', 4500, '2026-06-03');
        $this->booking($job, 'train', 'LNER', 3000, '2026-06-04');
        $first = app(JobBusinessSweep::class)->run(true, [], 1);
        $this->assertFalse($first['done']);
        $this->assertSame(1, $first['changed']);
        $second = app(JobBusinessSweep::class)->run(true, $first['after'], 1);
        $this->assertSame(1, $second['changed']);
        $this->assertSame(0, TravelItem::query()->whereNull('decision')->count());
    }

    // ---------------------------------------------------------------- editing a hand-added expense

    public function test_an_expense_edit_refuses_a_minus_and_a_future_date(): void
    {
        $job = $this->job($this->client());
        $expense = $this->expense(-1250, '2026-06-03', 'Uber to the arena');
        $this->decide($expense, [$this->cost(1250, 'travel_taxi', $job)]);

        $this->patch('/expenses/'.$expense->id, ['amount' => '-12.50'])->assertSessionHasErrors('amount');
        $this->patch('/expenses/'.$expense->id, ['spent_on' => '2026-07-01'])->assertSessionHasErrors('spent_on');
        $this->assertSame([-1250, '2026-06-03'], [(int) $expense->fresh()->amount_pence, $expense->fresh()->spent_on->format('Y-m-d')]);
    }

    public function test_the_cost_sheet_says_when_a_split_expense_keeps_its_amount_and_shows_a_foreign_amount_as_typed(): void
    {
        $job = $this->job($this->client());
        $split = $this->expense(-10000, '2026-06-03', 'Phone');
        $this->decide($split, [$this->cost(4000, 'software', $job), ['kind' => 'personal', 'amount_pence' => -6000]]);
        $euro = $this->expense(-4300, '2026-06-03', 'Taxi in Lyon');
        $euro->update(['original_currency' => 'EUR', 'original_amount_minor' => -5000]);
        $this->decide($euro, [$this->cost(4300, 'travel_taxi', $job)]);

        $out = ManualExpenses::forCosts([
            ['kind' => 'cost', 'ref' => 'exp:'.$split->id.'#j'.$job->id],
            ['kind' => 'cost', 'ref' => 'exp:'.$euro->id.'#j'.$job->id],
        ]);

        $this->assertSame([true, false], [$out['exp:'.$split->id.'#j'.$job->id]['editable'], $out['exp:'.$split->id.'#j'.$job->id]['amount_editable']]);
        $this->assertSame(['50.00', 'EUR'], [$out['exp:'.$euro->id.'#j'.$job->id]['amount'], $out['exp:'.$euro->id.'#j'.$job->id]['currency']]);
        $this->patch('/expenses/'.$euro->id, ['amount' => '50.00', 'description' => 'Taxi in Lyon'])->assertSessionHas('success', 'Nothing changed.');
    }
}
