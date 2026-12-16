<?php

namespace Tests\Feature\Income;

use App\Domain\Income\IncomeTargets;
use App\Domain\Jobs\JobBilling;
use App\Models\Client;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Stage 5, item 1: "Still owed" looks back a year (JobBilling::OWED_DAYS). For a payment, a client's finished jobs
 * with nothing billed that ended on or before the day it came in, in the year before it: a job finished after the
 * payment is never offered for it, and later jobs never push the right one out (the days are in the query). With no
 * payment, the year before today. The client's page lists those and counts older ones, with the way to see them.
 */
class StillOwedWindowTest extends TestCase
{
    use HttpFixtures;
    use RefreshDatabase;

    private Client $acme;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-10 10:00:00');
        CarbonImmutable::setTestNow('2026-06-10 10:00:00');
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

    /** @param  Collection<int, WorkJob>  $jobs */
    private static function titles(Collection $jobs): array
    {
        return $jobs->pluck('title')->all();
    }

    private function merged(string $name): Client
    {
        $client = $this->client($name);
        $client->forceFill(['merged_into_id' => $this->acme->id])->save();

        return $client;
    }

    public function test_for_a_payment_its_day_and_the_year_before_it_count_and_nothing_after(): void
    {
        $this->job('On the day', $this->acme, '2026-03-10');
        $this->job('A year before', $this->acme, '2025-03-10'); // exactly 365 days before
        $this->job('A year and a day before', $this->acme, '2025-03-09'); // 366 days before
        $this->job('After the payment', $this->acme, '2026-03-11');
        $this->job('Cancelled', $this->acme, '2026-03-01', ['status' => 'cancelled']);
        $billed = $this->job('Billed', $this->acme, '2026-03-02');
        $this->invoice('INV-0001', 10000, $billed, $this->acme);
        $this->job('Merged one', $this->merged('Acme Productions'), '2026-02-01');

        $this->assertSame(365, JobBilling::OWED_DAYS);
        $this->assertSame(['On the day', 'Merged one', 'A year before'], self::titles(JobBilling::owed($this->acme->id, 20, '2026-03-10')));
        // A merged client's id counts as the client it went into; the day may come with a time.
        $old = Client::query()->where('name', 'Acme Productions')->sole();
        $this->assertSame(['On the day', 'Merged one', 'A year before'], self::titles(JobBilling::owed($old->id, 20, CarbonImmutable::parse('2026-03-10 18:30'))));
        // With no payment: finished before today (10 Jun 2026), in the year before it.
        $this->assertSame(['After the payment', 'On the day', 'Merged one'], self::titles(JobBilling::owed($this->acme->id)));
    }

    public function test_twenty_five_later_unbilled_jobs_never_hide_the_one_a_payment_was_for(): void
    {
        // Expend knows ACME PAYROLL pays for Acme Events.
        $this->decide($this->tx(10000, 'ACME PAYROLL', '2025-12-01'), [$this->income(10000, ['client_id' => $this->acme->id])]);
        $winter = $this->job('Winter show', $this->acme, '2026-01-20');
        for ($i = 0; $i < 25; $i++) {
            $this->job('Spring show '.$i, $this->acme, CarbonImmutable::parse('2026-03-01')->addDays($i)->format('Y-m-d'));
        }
        $tx = $this->tx(45000, 'ACME PAYROLL', '2026-02-01');

        // The chip: the job that ended last before the payment, not one of the 25 after it.
        $this->assertSame([['job', 'Winter show · 20 Jan · nothing billed'], ['client', 'Acme Events · no job']],
            array_map(fn (array $c) => [$c['kind'], $c['label']], IncomeTargets::for($tx)));
        $this->assertSame($winter->id, IncomeTargets::for($tx)[0]['job_id']);

        // "Still owed by" in the drawer, with the payment's day.
        $owed = $this->getJson('/lookups/owed?client='.$this->acme->id.'&on=2026-02-01')->assertOk()->json();
        $this->assertSame(['Winter show'], array_column($owed['jobs'], 'title'));
        // Without a day: the latest 20 finished in the year before today.
        $all = $this->getJson('/lookups/owed?client='.$this->acme->id)->assertOk()->json('jobs');
        $this->assertCount(20, $all);
        $this->assertSame(['Spring show 24', 'Spring show 5'], [$all[0]['title'], $all[19]['title']]);

        // The job search for money in, with the payment's day: the same job first, as "Still owed by Acme Events".
        $found = $this->getJson('/lookups/jobs?for=income&client='.$this->acme->id.'&on=2026-02-01')->assertOk()->json();
        $this->assertSame(['Winter show'], array_column($found['owed'], 'title'));
        $this->assertSame('Still owed by Acme Events', $found['owed_label']);
        $this->assertNotContains($winter->id, array_column($found['jobs'], 'id'), 'listed once');
        // Before any job finished: nothing still owed, and no label.
        $early = $this->getJson('/lookups/jobs?for=income&client='.$this->acme->id.'&on=2026-01-19')->json();
        $this->assertSame([[], null], [$early['owed'], $early['owed_label']]);

        // A day that isn't a date is refused, in words.
        $this->getJson('/lookups/owed?client='.$this->acme->id.'&on=soon')->assertStatus(422)->assertJsonValidationErrors(['on']);
        // Open invoices are open whatever their date.
        $this->invoice('INV-0009', 30000, null, $this->acme, ['issue_date' => '2024-01-10', 'due_date' => '2024-02-09']);
        $this->assertSame(['INV-0009'], array_column($this->getJson('/lookups/owed?client='.$this->acme->id.'&on=2026-02-01')->json('invoices'), 'number'));
    }

    public function test_many_later_billed_jobs_never_hide_an_unbilled_one(): void
    {
        // A forgotten January job, then 105 later jobs for the same client that were billed: invoiced, or paid with
        // no invoice. What's billed is left out in the query, before the limit.
        $forgotten = $this->job('Forgotten January show', $this->acme, '2025-07-15');
        for ($i = 0; $i < 105; $i++) {
            $job = $this->job('Billed show '.$i, $this->acme, CarbonImmutable::parse('2025-08-01')->addDays($i * 2)->format('Y-m-d'));
            if ($i % 15 === 0) {
                $this->decide($this->tx(10000, 'ACME PAYROLL', $job->ends_on->format('Y-m-d')), [$this->income(10000, ['work_job_id' => $job->id])]);
            } else {
                $this->invoice(sprintf('INV-%04d', $i + 1), 10000, $job, $this->acme);
            }
        }

        // The client's page (and IncomeTargets, /lookups/owed with no day).
        $this->assertSame(['Forgotten January show'], self::titles(JobBilling::owed($this->acme->id)));
        $this->assertSame(['count' => 0, 'before' => '2025-06-10'], JobBilling::olderOwed($this->acme->id));
        // The drawer's "Still owed by" and the job search for money in, with the payment's day (limits 20 and 10).
        $this->assertSame(['Forgotten January show'], array_column($this->getJson('/lookups/owed?client='.$this->acme->id.'&on=2026-06-01')->assertOk()->json('jobs'), 'title'));
        $found = $this->getJson('/lookups/jobs?for=income&client='.$this->acme->id.'&on=2026-06-01')->assertOk()->json();
        $this->assertSame(['Forgotten January show'], array_column($found['owed'], 'title'));
        // The payment's chip, the job with its year (it isn't the payment's).
        $tx = $this->tx(45000, 'ACME PAYROLL', '2026-06-01');
        $this->assertContains(['job', 'Forgotten January show · 15 Jul 2025 · nothing billed', $forgotten->id],
            array_map(fn (array $c) => [$c['kind'], $c['label'], $c['job_id'] ?? null], IncomeTargets::for($tx)));
    }

    public function test_a_job_from_another_year_than_the_payment_says_its_year(): void
    {
        $this->job('Festival stage', $this->acme, '2025-01-19');
        // Expend knows ACME PAYROLL pays for Acme Events.
        $this->decide($this->tx(10000, 'ACME PAYROLL', '2024-12-01'), [$this->income(10000, ['client_id' => $this->acme->id])]);
        $tx = $this->tx(45000, 'ACME PAYROLL', '2026-01-10');

        $this->assertSame('Festival stage · 19 Jan 2025 · nothing billed', IncomeTargets::for($tx)[0]['label']);
        $owed = $this->getJson('/lookups/owed?client='.$this->acme->id.'&on=2026-01-10')->assertOk()->json('jobs');
        $this->assertSame(['Festival stage · 19 Jan 2025 · nothing billed'], array_column($owed, 'label'));
        // In the payment's own year, no year.
        $this->job('Spring show', $this->acme, '2026-01-05');
        $this->assertSame('Spring show · 5 Jan · nothing billed', $this->getJson('/lookups/owed?client='.$this->acme->id.'&on=2026-01-10')->json('jobs.0.label'));
        // With no payment, the year when it isn't this one (today is 10 Jun 2026; the festival is over a year ago).
        $this->job('Autumn show', $this->acme, '2025-09-01');
        $this->assertSame(['Spring show · 5 Jan · nothing billed', 'Autumn show · 1 Sep 2025 · nothing billed'],
            array_column($this->getJson('/lookups/owed?client='.$this->acme->id)->json('jobs'), 'label'));
        // The drawer shows the year when the job's isn't the payment's (stage 6: the day it reached the bank, posted_on).
        $this->assertStringContainsString('day(j.ends_on, j.ends_on.slice(0, 4) !== paidOn.slice(0, 4))', (string) file_get_contents(resource_path('js/components/income-allocator.tsx')));
    }

    public function test_the_client_page_lists_the_last_years_jobs_and_only_counts_older_ones(): void
    {
        $this->job('This spring', $this->acme, '2026-04-01');
        $this->job('Just in the year', $this->acme, '2025-06-10'); // 365 days before today
        // Older, with nothing billed: counted.
        $this->job('Just before the year', $this->acme, '2025-06-09');
        $this->job('Two years ago', $this->acme, '2024-05-01');
        $this->job('Merged, old', $this->merged('Acme Productions'), '2024-01-01');
        $void = $this->job('Void invoice only', $this->acme, '2024-02-01');
        $this->invoice('INV-0001', 10000, $void, $this->acme, ['status' => 'void']);
        $back = $this->job('Paid and paid back', $this->acme, '2024-03-01');
        $this->decide($this->tx(20000, 'ACME PAYROLL', '2024-03-20'), [$this->income(20000, ['work_job_id' => $back->id])]);
        $this->decide($this->tx(-20000, 'ACME PAYROLL', '2024-03-25'), [$this->income(-20000, ['work_job_id' => $back->id])]);
        $held = $this->job('Paid on a held statement', $this->acme, '2024-04-01');
        $heldTx = $this->tx(20000, 'ACME PAYROLL', '2024-04-10');
        $this->decide($heldTx, [$this->income(20000, ['work_job_id' => $held->id])]);
        DB::table('bank_transactions')->where('id', $heldTx->id)->update(['state' => 'quarantined']);
        $waiting = $this->job('Payment waiting', $this->acme, '2024-04-15');
        $this->decide($this->tx(20000, 'ACME PAYROLL', '2024-04-20'), [$this->income(20000, ['work_job_id' => $waiting->id])], 'matcher', 'jobs.gather');
        // Older, but billed or not owed: not counted.
        $issued = $this->job('Invoiced', $this->acme, '2024-05-10');
        $this->invoice('INV-0002', 10000, $issued, $this->acme);
        $legacy = $this->job('Legacy paid', $this->acme, '2024-05-11');
        $this->invoice('INV-0003', 10000, $legacy, $this->acme, ['status' => 'paid']);
        $paid = $this->job('Paid without an invoice', $this->acme, '2024-05-12');
        $this->decide($this->tx(20000, 'ACME PAYROLL', '2024-05-20'), [$this->income(20000, ['work_job_id' => $paid->id])]);
        $this->job('Cancelled', $this->acme, '2024-05-13', ['status' => 'cancelled']);
        $this->job('Someone else’s', $this->client('Other Ltd'), '2024-05-14');
        // With a draft: the page lists the draft ("Check the draft"), so it isn't counted again.
        $drafted = $this->job('Drafted', $this->acme, '2024-05-15');
        $this->invoice('', 10000, $drafted, $this->acme, ['status' => 'draft', 'number' => null]);

        $older = ['count' => 7, 'before' => '2025-06-10'];
        $this->assertSame($older, JobBilling::olderOwed($this->acme->id));
        $page = $this->get('/clients/'.$this->acme->id)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('clients/show', false))->viewData('page');
        $owed = json_decode(json_encode($page['props']['owed']), true);
        $this->assertSame(['This spring', 'Just in the year'], array_column($owed['jobs'], 'title'), 'no [Draft its invoice] on jobs over a year old');
        $this->assertSame($older, $owed['older_jobs']);

        // A client with nothing older says nothing about it.
        $other = $this->client('Brightside Live');
        $this->job('Recent', $other, '2026-05-01');
        $page = $this->get('/clients/'.$other->id)->assertOk()->viewData('page');
        $this->assertNull(json_decode(json_encode($page['props']['owed']), true)['older_jobs']);
    }

    public function test_the_client_page_says_how_many_older_jobs_and_links_to_them(): void
    {
        $page = (string) file_get_contents(resource_path('js/pages/clients/show.tsx'));
        $this->assertStringContainsString('older jobs, finished before ${day(older.before)}, have nothing billed or paid.', $page);
        $this->assertStringContainsString('older job, finished before ${day(older.before)}, has nothing billed or paid.', $page);
        // To the client's jobs not invoiced yet, where the older ones are (not every job they've had).
        $this->assertStringContainsString('href={`/jobs?client=${client.id}&show=not_invoiced`}>See them</Link>', $page);
        // The drawer asks for what's still owed with the payment's day (stage 6: the day it reached the bank, posted_on).
        $this->assertStringContainsString("getJson<Owed>('/lookups/owed', { client: client.id, on: paidOn }", (string) file_get_contents(resource_path('js/components/income-allocator.tsx')));
    }
}
