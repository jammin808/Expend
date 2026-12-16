<?php

namespace Tests\Feature\Clients;

use App\Models\Client;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Income\HttpFixtures;
use Tests\TestCase;

/**
 * Stage 6, item C. The clients list's "to invoice" count is what the client's page lists as not invoiced yet
 * (JobBilling::owed: finished in the year before today, not cancelled, nothing billed), counted for every client in
 * one query. Older jobs aren't in it (the client's page tells you about those separately), and the "To invoice" filter
 * uses the same count.
 */
class ToInvoiceCountTest extends TestCase
{
    use HttpFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-10 10:00:00');
        CarbonImmutable::setTestNow('2026-06-10 10:00:00');
        Queue::fake();
        $this->signIn();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function props(string $uri, string $component): array
    {
        $page = $this->get($uri)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component($component, false))->viewData('page');

        return json_decode(json_encode($page['props']), true);
    }

    public function test_the_list_counts_exactly_the_jobs_the_clients_page_lists_as_not_invoiced(): void
    {
        $acme = $this->client('Acme Events');
        // Finished in the last year, nothing billed: listed on the page, and counted.
        $this->job('Spring show', $acme, '2026-03-01');
        $this->job('May show', $acme, '2026-05-20');
        $drafted = $this->job('June show', $acme, '2026-06-01');
        $this->invoice('', 30000, $drafted, $acme, ['status' => 'draft', 'number' => null, 'issue_date' => null, 'due_date' => null]);
        // A merged client's job counts as theirs.
        $old = $this->client('Acme Productions');
        $old->forceFill(['merged_into_id' => $acme->id])->save();
        $this->job('Arena load-in', $old, '2026-04-10');
        // Not listed, and not counted: finished over a year ago, invoiced, cancelled, not finished yet.
        $this->job('Old show', $acme, '2025-05-01');
        $this->job('Older show', $acme, '2024-11-01');
        $this->invoice('INV-0001', 45000, $this->job('Billed show', $acme, '2026-04-01'), $acme);
        $this->job('Called off', $acme, '2026-05-01', ['status' => 'cancelled']);
        $this->job('Next week', $acme, '2026-06-17', ['status' => 'booked']);
        $this->job('Today', $acme, '2026-06-10', ['status' => 'booked']);

        $other = $this->client('Big Prod Co');
        $this->job('Old only', $other, '2025-01-10');

        $page = $this->props('/clients/'.$acme->id, 'clients/show');
        $listed = array_column($page['owed']['jobs'], 'title');
        sort($listed);
        $this->assertSame(['Arena load-in', 'June show', 'May show', 'Spring show'], $listed);

        $rows = collect($this->props('/clients', 'clients/index')['clients'])->keyBy('name');
        $this->assertSame(count($listed), $rows['Acme Events']['to_invoice']);
        $this->assertSame(0, $rows['Big Prod Co']['to_invoice'], 'only older jobs: the page says so separately, not in the count');
        $this->assertSame(['Acme Events'], array_column($this->props('/clients?show=to_invoice', 'clients/index')['clients'], 'name'));

        $this->assertSame(count($listed), $page['owed']['jobs_count']);

        // A client who never gets invoices has nothing to invoice.
        $acme->forceFill(['invoice_route' => 'none'])->save();
        $this->assertSame(0, collect($this->props('/clients', 'clients/index')['clients'])->keyBy('name')['Acme Events']['to_invoice']);
        // Their page still lists the finished jobs, said as not paid yet (nothing is invoiced to them).
        $page = $this->props('/clients/'.$acme->id, 'clients/show');
        $this->assertSame('none', $page['client']['invoice_route']);
        $this->assertSame(count($listed), $page['owed']['jobs_count']);
        $show = preg_replace('/\s+/', ' ', (string) file_get_contents(resource_path('js/pages/clients/show.tsx')));
        $this->assertStringContainsString("const unpaid = client.invoice_route === 'none' ? 'not paid yet' : 'not invoiced yet';", $show);
        $this->assertStringContainsString("{client.invoice_route === 'none' ? 'Not paid yet' : 'Not invoiced yet'} · {jobDates(j)}", $show);
    }

    public function test_a_client_with_more_jobs_to_invoice_than_the_page_lists_says_how_many_in_all(): void
    {
        $acme = $this->client('Acme Events');
        // A weekly gig: 24 finished in the last half year, none billed.
        for ($week = 1; $week <= 24; $week++) {
            $this->job('Weekly gig '.$week, $acme, CarbonImmutable::parse('2026-06-09')->subWeeks($week - 1)->format('Y-m-d'));
        }

        $page = $this->props('/clients/'.$acme->id, 'clients/show');
        $this->assertCount(20, $page['owed']['jobs'], 'the card lists the latest 20');
        $this->assertSame('Weekly gig 1', $page['owed']['jobs'][0]['title']);
        // The page's count is the list's, so "and 4 more" can be said and the numbers agree.
        $this->assertSame(24, $page['owed']['jobs_count']);
        $this->assertSame(24, collect($this->props('/clients', 'clients/index')['clients'])->keyBy('name')['Acme Events']['to_invoice']);
    }
}
