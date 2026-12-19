<?php

namespace Tests\Feature\Jobs;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Client;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Income\HttpFixtures;
use Tests\TestCase;

/**
 * Stage T2 on the job page: the Timeline tab asks for its rows on the same route with the same sign-in (a partial
 * reload of 'timeline'), and a normal visit sends exactly what it always did, so the Details tab is as it was. The tab
 * sits in the address (#timeline, in place), is at least 44px tall, and nothing on it uses a browser dialog.
 */
class JobTimelinePageTest extends TestCase
{
    use HttpFixtures;
    use RefreshDatabase;

    /** The job page's props before the timeline: a normal visit still sends these, and only these. */
    private const PROPS = ['job', 'stage', 'offers_draft', 'days_to_come', 'not_yet_fp', 'no_po_fp', 'po_needed_fp', 'po_request', 'cancel_charges', 'charges', 'terms',
        'lines', 'mileage', 'totals', 'near', 'quick_waiting', 'facts', 'documents', 'calendar', 'finds', 'days', 'day_kinds', 'gather', 'travel', 'invoices', 'kinds',
        'lookups', 'clients'];

    private WorkJob $job;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-17 10:00:00');
        CarbonImmutable::setTestNow('2026-12-17 10:00:00');
        Http::fake();
        Http::preventStrayRequests();
        Queue::fake();
        $acme = Client::query()->create(['name' => 'Acme Events']);
        $this->job = WorkJob::query()->create(['title' => 'Acme Events conference', 'client_id' => $acme->id, 'starts_on' => '2026-12-02', 'ends_on' => '2026-12-03',
            'status' => 'done']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, string> */
    private function partial(string $only): array
    {
        return ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'X-Inertia-Partial-Component' => 'jobs/show', 'X-Inertia-Partial-Data' => $only,
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())];
    }

    public function test_32_guests_go_to_sign_in_a_visit_has_no_timeline_and_the_tab_s_reload_has_it(): void
    {
        $this->get("/jobs/{$this->job->id}")->assertRedirect('/login');
        $this->get("/jobs/{$this->job->id}", $this->partial('timeline'))->assertRedirect('/login');

        $this->signIn();
        $this->get("/jobs/{$this->job->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('jobs/show', false)->missing('timeline'));

        $props = $this->get("/jobs/{$this->job->id}", $this->partial('timeline'))->assertOk()->json('props');
        $this->assertSame(['rows', 'missing', 'cut', 'today'], array_keys($props['timeline']));
        $this->assertSame('2026-12-17', $props['timeline']['today']);
        $this->assertArrayNotHasKey('lines', $props);

        // The drawer's reload of the job's lines doesn't bring the timeline with it.
        $props = $this->get("/jobs/{$this->job->id}", $this->partial('lines,totals'))->assertOk()->json('props');
        $this->assertArrayNotHasKey('timeline', $props);
        Http::assertNothingSent();
    }

    public function test_35_the_tabs_keep_to_the_address_are_tall_enough_and_use_no_browser_dialogs(): void
    {
        $page = (string) file_get_contents(resource_path('js/pages/jobs/show.tsx'));
        $timeline = (string) file_get_contents(resource_path('js/components/job-timeline.tsx'));

        $this->assertStringContainsString('role="tablist"', $page);
        $this->assertStringContainsString("'flex min-h-11 shrink-0 items-center border-b-2 px-3'", $page);
        $this->assertStringContainsString("window.history.replaceState(window.history.state, '', url)", $page);
        $this->assertStringContainsString("'#timeline'", $page);
        // Loaded only when the tab opens, and each press keeps the address (#timeline) as it is.
        $this->assertStringContainsString("only: ['timeline']", $timeline);
        $this->assertStringContainsString('preserveUrl: true', $timeline);
        // Chips, rows and buttons at least 44px tall (40px for Why?, as everywhere).
        $this->assertStringContainsString('min-h-11 rounded-full', $timeline);
        $this->assertStringContainsString('className="h-11 min-w-10"', $timeline);
        $this->assertStringContainsString("'hover:bg-muted/40 flex min-h-11 w-full", $timeline);
        foreach ([$page, $timeline] as $source) {
            $this->assertDoesNotMatchRegularExpression('/\b(window\.)?(confirm|alert|prompt)\s*\(/', $source);
        }
        // The words the design gives.
        foreach (['Couldn’t load the timeline.', 'Try again', 'Expected but missing', 'Emails and files', 'Dates and travel', 'older entries aren’t shown here.', 'The Details tab has everything.',
            'Nothing dated for this job yet. Link its PO, calendar entries or payments and they’ll show here.'] as $words) {
            $this->assertStringContainsString($words, (string) preg_replace('/\s+/', ' ', $timeline));
        }
    }

    public function test_36_without_a_hash_the_page_is_details_as_it_was(): void
    {
        $this->signIn();
        $this->get("/jobs/{$this->job->id}")->assertOk()->assertInertia(function (AssertableInertia $p) {
            $props = array_keys($p->toArray()['props']);
            $shared = ['errors', 'name', 'auth', 'flash', 'sidebarOpen', 'nav'];
            $this->assertEqualsCanonicalizing(self::PROPS, array_values(array_diff($props, $shared, array_keys(app(HandleInertiaRequests::class)->share(request())))));
        });

        // The tab is Details unless the address says #timeline (or a press on the Timeline tab came back), and Details
        // is today's page, only hidden while the timeline shows.
        $page = (string) file_get_contents(resource_path('js/pages/jobs/show.tsx'));
        $this->assertStringContainsString("(window.location.hash === '#timeline' || timelineOf === job.id) ? 'timeline' : 'details'", $page);
        $this->assertStringContainsString("hidden={tab !== 'details'}", $page);
        $this->assertStringContainsString("{tab === 'timeline' && (", $page);
        // The timeline's panel is always there (empty and hidden while Details shows), so aria-controls names a panel.
        $this->assertStringContainsString('<div role="tabpanel" id="job-panel-timeline" aria-labelledby="job-tab-timeline" hidden={tab !== \'timeline\'}>', $page);
    }
}
