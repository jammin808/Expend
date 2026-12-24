<?php

namespace Tests\Feature\Jobs;

use App\Domain\Charges\ChargeTermsWriter;
use App\Domain\Invoices\InvoiceService;
use App\Domain\Tax\ReturnSummary;
use App\Models\Allocation;
use App\Models\AuditEvent;
use App\Models\InvoiceLine;
use App\Models\ManualExpense;
use App\Models\TaxYear;
use App\Models\WorkJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Charges\ChargeFixtures;
use Tests\TestCase;

/**
 * A hand-added expense changed from its job's cost sheet: its amount, date and description, audited as yours. The
 * job's costs, the year's totals and the job's draft invoice follow. Refused in a locked year; one split into parts of
 * your own keeps its amount. A bank line is never edited there.
 */
class JobExpenseEditTest extends TestCase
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

    /** @return array{0:WorkJob, 1:ManualExpense} */
    private function expenseOnJob(): array
    {
        $client = $this->client('Acme Events');
        app(ChargeTermsWriter::class)->applyPreset($client, 'mileage', 45);
        $job = $this->job($client, '2026-06-03', null, ['fee_pence' => 50000]);
        $expense = $this->expense(-4500, '2026-06-03', 'Train to Leeds');
        $this->decide($expense, [$this->cost(4500, 'travel_rail', $job)]);

        return [$job, $expense];
    }

    public function test_the_cost_sheet_shows_the_expense_and_saving_it_changes_the_job_totals_and_the_draft(): void
    {
        [$job, $expense] = $this->expenseOnJob();
        $ref = 'exp:'.$expense->id.'#j'.$job->id;
        $draft = app(InvoiceService::class)->draftForJob($job);
        $line = InvoiceLine::query()->where('invoice_id', $draft->id)->where('source_ref', $ref)->first();
        $this->assertNotNull($line, 'The expense is on the job’s draft');
        $this->assertSame(4500, (int) $line->amount_minor);
        $before = ReturnSummary::for('2026-27')['allowable_expenses_pence'];

        $this->get('/jobs/'.$job->id)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('charges', fn ($rows) => collect($rows)
            ->contains(fn ($r) => $r['ref'] === $ref && $r['expense']['id'] === $expense->id && $r['expense']['amount'] === '45.00' && $r['expense']['editable'] === true
                && $r['expense']['amount_editable'] === true && $r['job_title'] === $job->title)));

        $this->patch('/expenses/'.$expense->id, ['amount' => '52.30', 'spent_on' => '2026-06-04', 'description' => 'Train to Leeds and back'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $expense->refresh();
        $this->assertSame([-5230, '2026-06-04', 'Train to Leeds and back'], [(int) $expense->amount_pence, $expense->spent_on->format('Y-m-d'), $expense->description]);
        $this->assertSame([[-5230, $job->id, 'business_expense']], Allocation::query()->where('manual_expense_id', $expense->id)->get()
            ->map(fn (Allocation $a) => [(int) $a->amount_pence, (int) $a->work_job_id, $a->kind])->all(), 'Its line follows, still on the job');
        $audit = AuditEvent::query()->where('action', 'manual_expense.corrected')->sole();
        $this->assertSame(['you', -4500, -5230, 'Changed on the job’s cost sheet'], [$audit->actor, $audit->before['amount_pence'], $audit->after['amount_pence'], $audit->reason]);
        $this->assertSame($before + 730, ReturnSummary::for('2026-27')['allowable_expenses_pence'], 'The year’s totals follow');
        $this->assertSame(5230, (int) InvoiceLine::query()->where('invoice_id', $draft->id)->where('source_ref', $ref)->value('amount_minor'), 'The draft follows');
    }

    public function test_nothing_changed_writes_nothing(): void
    {
        [, $expense] = $this->expenseOnJob();
        $this->patch('/expenses/'.$expense->id, ['amount' => '45.00', 'spent_on' => '2026-06-03', 'description' => 'Train to Leeds'])
            ->assertSessionHas('success', 'Nothing changed.');
        $this->assertSame(0, AuditEvent::query()->where('action', 'manual_expense.corrected')->count());
    }

    public function test_a_locked_year_is_refused_and_nothing_changes(): void
    {
        [$job, $expense] = $this->expenseOnJob();
        TaxYear::query()->updateOrCreate(['label' => '2026-27'], ['starts_on' => '2026-04-06', 'ends_on' => '2027-04-05', 'locked_at' => now(), 'status' => 'filed']);

        $this->get('/jobs/'.$job->id)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('charges', fn ($rows) => collect($rows)
            ->contains(fn ($r) => ($r['expense']['id'] ?? null) === $expense->id && $r['expense']['editable'] === false && str_contains((string) $r['expense']['why'], 'locked'))));
        $this->patch('/expenses/'.$expense->id, ['amount' => '60.00'])->assertSessionHasErrors(['amount' => 'Tax year 2026-27 is locked. Unlock it (with a reason) before changing anything in it.']);
        $this->assertSame(-4500, (int) $expense->fresh()->amount_pence);
        $this->assertSame(0, AuditEvent::query()->where('action', 'manual_expense.corrected')->count());
    }

    public function test_a_date_into_a_locked_year_is_refused(): void
    {
        [, $expense] = $this->expenseOnJob();
        TaxYear::query()->updateOrCreate(['label' => '2025-26'], ['starts_on' => '2025-04-06', 'ends_on' => '2026-04-05', 'locked_at' => now(), 'status' => 'filed']);
        $this->patch('/expenses/'.$expense->id, ['spent_on' => '2026-03-30'])->assertSessionHasErrors('spent_on');
        $this->assertSame('2026-06-03', $expense->fresh()->spent_on->format('Y-m-d'));
    }

    public function test_one_split_into_parts_of_your_own_keeps_its_amount_but_its_description_can_change(): void
    {
        $job = $this->job($this->client());
        $expense = $this->expense(-6000, '2026-06-03', 'Hotel and dinner');
        $this->decide($expense, [$this->cost(4500, 'travel_accommodation', $job), ['kind' => 'personal', 'amount_pence' => -1500]]);
        $this->decide($expense, [$this->cost(4000, 'travel_accommodation', $job), $this->cost(500, 'travel_taxi', $job), ['kind' => 'personal', 'amount_pence' => -1500]]);

        $this->patch('/expenses/'.$expense->id, ['amount' => '70.00'])->assertSessionHasErrors('amount');
        $this->assertSame(-6000, (int) $expense->fresh()->amount_pence);
        $this->patch('/expenses/'.$expense->id, ['description' => 'Premier Inn and dinner'])->assertSessionHasNoErrors();
        $this->assertSame('Premier Inn and dinner', $expense->fresh()->description);
    }

    public function test_the_amount_must_be_a_number(): void
    {
        [, $expense] = $this->expenseOnJob();
        $this->patch('/expenses/'.$expense->id, ['amount' => 'lots'])->assertSessionHasErrors('amount');
        $this->assertSame(-4500, (int) $expense->fresh()->amount_pence);
    }
}
