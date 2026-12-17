<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Gmail\GmailChangeCheck;
use App\Domain\Gmail\GmailScanner;
use App\Domain\Google\GmailQuota;
use App\Domain\Jobs\JobGatherer;
use App\Domain\Jobs\PoSearch;
use App\Domain\Todo\Fingerprints;
use App\Jobs\GatherFromGmail;
use App\Models\AuditEvent;
use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentArrival;
use App\Models\GmailMessage;
use App\Models\Invoice;
use App\Models\JobFind;
use App\Models\Opportunity;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Feature\Invoices\FakeGmail;
use Tests\TestCase;
use Throwable;

/**
 * Stage M, M3: a job's PO looked for in Gmail in three passes (its PO number, PO words from the client, then the job's
 * own search), within 45 seconds a run; linking unchanged (only the firm rules link); "No PO needed" stops it and its
 * Undo starts it again. AI reading is off here (no key): nothing is read, so nothing links on what was read.
 */
class PoSearchTest extends TestCase
{
    use RefreshDatabase;

    private FakeGmail $gmail;

    private Client $acme;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        $this->travelTo(CarbonImmutable::parse('2027-03-01 12:00:00', 'Europe/London'));
        $this->gmail = FakeGmail::install();
        Setting::put('po_found_seeded', true);
        $this->acme = Client::query()->create(['name' => 'Acme Events', 'billing_email' => 'Acme Accounts <accounts@acme-events.example.test>']);
    }

    private function job(array $extra = []): WorkJob
    {
        return WorkJob::query()->create($extra + ['title' => 'Arena load-in', 'client_id' => $this->acme->id, 'starts_on' => '2027-03-10', 'ends_on' => '2027-03-11',
            'location' => 'Leeds Arena', 'po_number' => '4471', 'status' => 'booked']);
    }

    /** @return list<string> the Gmail searches made, in order */
    private function searches(): array
    {
        return collect($this->gmail->callsTo('messages'))->filter(fn (string $c) => str_starts_with($c, 'GET messages?'))
            ->map(function (string $c) {
                parse_str((string) parse_url(substr($c, 4), PHP_URL_QUERY), $q);

                return (string) ($q['q'] ?? '');
            })->values()->all();
    }

    private function search(WorkJob $job): array
    {
        return app(PoSearch::class)->run($job);
    }

    /** The email documents read as a PO when kept (as if the AI had read them as one): a PO that links stops the passes. */
    private function readAsPo(string $words): void
    {
        Document::created(function (Document $d) use ($words) {
            if ($d->parent_id === null && str_contains((string) $d->email_subject, $words)) {
                $d->forceFill(['kind' => 'po', 'extraction' => ['po' => ['po_number' => '4471', 'lines' => []]]])->saveQuietly();
            }
        });
    }

    // 19
    public function test_three_passes_in_order_each_without_sent_mail(): void
    {
        $job = $this->job();
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Order number for March', ['text' => 'Your order number will follow.', 'at' => now()->subDays(3)->timestamp]);

        $out = $this->search($job);

        $searches = $this->searches();
        $this->assertCount(3, $searches);
        $this->assertStringStartsWith('"4471" after:2026/06/10 before:2027/07/11', $searches[0]);
        $this->assertStringStartsWith('("PO" OR "purchase order" OR "order number") from:(acme-events.example.test) after:2026/06/10 before:2027/07/11', $searches[1]);
        $this->assertStringStartsWith('("4471" OR "Acme Events" OR "Leeds Arena" OR "Arena load-in")', $searches[2]);
        foreach ($searches as $q) {
            foreach (['-in:sent', '-in:drafts', '-in:chats', '-in:spam'] as $not) {
                $this->assertStringContainsString($not, $q);
            }
        }
        $this->assertSame(['po_number', 'client_po', 'broad'], $out['passes']);
        $this->assertTrue($out['done']);
        $state = $job->fresh()->gather_state;
        $this->assertSame('2027-03-01 12:00', $state['po_search_at']);
        $this->assertSame([], $state['po_passes']);
        $this->assertSame(['po_search', 'client_po'], [GmailMessage::query()->sole()->search, DocumentArrival::query()->sole()->reason]);
    }

    public function test_the_passes_stop_once_a_po_links(): void
    {
        $job = $this->job();
        $this->readAsPo('PO 4471');
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'PO 4471 for the Arena', ['text' => 'Please find PO 4471 attached.', 'at' => now()->subDays(3)->timestamp]);

        $out = $this->search($job);

        $this->assertCount(1, $this->searches(), 'Only the PO number pass ran');
        $this->assertSame(['linked' => true, 'done' => true], ['linked' => $out['linked'], 'done' => $out['done']]);
        $email = Document::query()->sole();
        $this->assertSame([$job->id, 'rules'], [$email->work_job_id, $email->job_linked_by]);
        $this->assertFalse(PoSearch::inScope($job->fresh()), 'Its PO is linked: no more passes');
    }

    // 20
    public function test_a_free_mail_contact_is_searched_by_the_whole_address_never_the_domain(): void
    {
        Opportunity::query()->create(['status' => 'enquiry', 'title' => 'Acme summer show', 'client_id' => $this->acme->id, 'contact_email' => 'acme.events.crew.example.test@gmail.com',
            'source' => 'gmail', 'found_by' => 'rules', 'evidence' => [], 'fingerprint' => 'acme-contact', 'last_seen_at' => now()->subMonth()]);
        $job = $this->job();

        $q = PoSearch::query($job, 'client_po');

        $this->assertStringContainsString('from:(acme-events.example.test OR acme.events.crew.example.test@gmail.com)', $q);
        $this->assertDoesNotMatchRegularExpression('/[(\s]gmail\.com/', $q);
        $this->assertNull(PoSearch::query($this->job(['client_id' => null, 'po_number' => null]), 'client_po'), 'No client: no client pass');
        $this->assertNull(PoSearch::query($this->job(['po_number' => 'P1']), 'po_number'), 'A PO number under 4 characters has no pass of its own');
    }

    // 21
    public function test_only_the_firm_rules_link_and_a_rejection_sticks(): void
    {
        $job = $this->job();
        $po = $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Purchase order', ['text' => 'Hi Alex, please find PO 4471 for the Arena load-in.', 'at' => now()->subDays(5)->timestamp]);
        $dated = $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Load-in schedule', ['text' => 'Acme Events: load-in on 10 March 2027 at Leeds Arena from 8am.', 'at' => now()->subDays(4)->timestamp]);
        $mention = $this->gmail->arrive('Venue Team <team@venue.example.test>', 'Parking', ['text' => 'Parking at Leeds Arena is on level 2.', 'at' => now()->subDays(3)->timestamp]);

        $this->search($job);

        $doc = fn (array $m) => Document::query()->whereNull('parent_id')->where('email_subject', $this->gmail->messages[$m['id']]['headers']['Subject'])->sole();
        $this->assertSame([$job->id, 'rules'], [$doc($po)->work_job_id, $doc($po)->job_linked_by]);
        $this->assertSame([$job->id, 'rules'], [$doc($dated)->work_job_id, $doc($dated)->job_linked_by]);
        $this->assertNull($doc($mention)->work_job_id);
        $find = JobFind::query()->where('work_job_id', $job->id)->where('type', 'document')->where('ref', (string) $doc($mention)->id)->sole();
        $this->assertSame('possible', $find->status);

        // Not this: it sticks across a later run.
        app(JobGatherer::class)->reject($find);
        $job->forceFill(['gather_state' => []])->save();
        $this->search($job->fresh());
        app(JobGatherer::class)->gather($job->fresh(), false);
        $this->assertSame('rejected', $find->fresh()->status);
        $this->assertNull($doc($mention)->work_job_id);
    }

    // 22
    public function test_a_po_number_only_the_ai_read_never_links(): void
    {
        $job = $this->job();
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Paperwork', ['text' => 'Hi Alex, the paperwork for next month is attached.', 'at' => now()->subDays(5)->timestamp]);
        app(GmailScanner::class)->store('g1', 'po_search', 'client_po');
        $email = Document::query()->sole();
        // As if the AI had read a PO number the words don't have.
        $email->update(['kind' => 'po', 'status' => 'extracted', 'extraction' => ['po' => ['po_number' => '4471', 'lines' => []]]]);

        app(JobGatherer::class)->gather($job, false);

        $this->assertNull($email->fresh()->work_job_id);
        $this->assertTrue(PoSearch::inScope($job->fresh()));
    }

    // 23
    public function test_no_po_needed_stops_the_passes_and_undo_starts_them_again(): void
    {
        $this->actingAs(User::factory()->create());
        $job = $this->job();
        $this->assertTrue(PoSearch::inScope($job));

        $this->post('/todo/job_no_po/'.$job->id, ['fp' => Fingerprints::of('job_no_po', (string) $job->id)])
            ->assertSessionHas('success', 'Arena load-in: marked as needing no PO. Expend stops looking for one.')
            ->assertSessionHas('undo', fn (array $u) => $u['code'] === 'job_po_needed' && $u['id'] === (string) $job->id && $u['fp'] === Fingerprints::of('job_po_needed', (string) $job->id));
        $this->assertTrue($job->fresh()->po_not_required);
        $this->assertFalse(PoSearch::inScope($job->fresh()));
        $this->assertSame([], PoSearch::wanted(8, true)->all());

        // The job's search still runs on Look again, without the PO passes.
        (new GatherFromGmail($job->id))->handle(app(GmailScanner::class), app(JobGatherer::class));
        $this->assertCount(1, $this->searches());
        $this->assertArrayNotHasKey('po_search_at', (array) $job->fresh()->gather_state);

        // Undo: Expend looks again.
        $this->post('/todo/job_po_needed/'.$job->id, ['fp' => Fingerprints::of('job_po_needed', (string) $job->id)])
            ->assertSessionHas('success', 'Arena load-in: Expend will look for its PO again.');
        $this->assertFalse($job->fresh()->po_not_required);
        $this->assertTrue(PoSearch::inScope($job->fresh()));
        $events = AuditEvent::query()->where('action', 'job.updated')->where('subject_id', $job->id)->orderBy('id')->get();
        $this->assertSame(['No PO needed', 'PO needed after all'], $events->pluck('reason')->all());
        $this->assertSame([['po_not_required' => false], ['po_not_required' => true]], $events->pluck('before')->all());

        // A press on what has changed since is refused, and nothing is done.
        $stale = Fingerprints::of('job_no_po', (string) $job->id);
        $job->update(['po_number' => '4480']);
        $this->post('/todo/job_no_po/'.$job->id, ['fp' => $stale])
            ->assertSessionHas('error', 'This changed since the page was shown, so nothing was done. Look at it again.');
        $this->assertFalse($job->fresh()->po_not_required);
        // And a second Undo just says so.
        $this->post('/todo/job_po_needed/'.$job->id, ['fp' => Fingerprints::of('job_po_needed', (string) $job->id)])
            ->assertSessionHas('success', 'Arena load-in already needs a PO.');
    }

    public function test_the_job_page_offers_no_po_needed_and_its_undo(): void
    {
        $this->actingAs(User::factory()->create());
        $job = $this->job(['po_number' => null]);

        $this->get('/jobs/'.$job->id)->assertOk()->assertInertia(fn ($p) => $p->component('jobs/show', false)
            ->where('no_po_fp', Fingerprints::of('job_no_po', (string) $job->id))
            ->where('po_needed_fp', Fingerprints::of('job_po_needed', (string) $job->id))
            ->where('job.missing', true));
    }

    // 24
    public function test_wanted_keeps_to_its_scope_order_and_six_hours(): void
    {
        $at = fn (int $hoursAgo) => ['po_search_at' => now()->subHours($hoursAgo)->format('Y-m-d H:i'), 'po_passes' => []];
        $later = $this->job(['title' => 'Later show', 'starts_on' => '2027-03-20', 'ends_on' => '2027-03-20']);
        $soon = $this->job(['title' => 'Soon show', 'starts_on' => '2027-03-05', 'ends_on' => '2027-03-05', 'gather_state' => $at(2)]);
        $done = $this->job(['title' => 'Done show', 'starts_on' => '2027-02-10', 'ends_on' => '2027-02-10', 'status' => 'done']);
        $past = $this->job(['title' => 'Past show', 'starts_on' => '2027-02-01', 'ends_on' => '2027-02-01', 'gather_state' => $at(7)]);
        // Never: cancelled, no PO needed, its PO linked, invoiced, too long ago, too far ahead.
        $this->job(['title' => 'Cancelled', 'status' => 'cancelled']);
        $this->job(['title' => 'Waived', 'po_not_required' => true]);
        $linked = $this->job(['title' => 'Has its PO']);
        Document::query()->create(['source' => 'gmail', 'original_name' => 'po.pdf', 'sha256' => str_repeat('a', 64), 'stored_path' => 'x', 'kind' => 'po',
            'status' => 'extracted', 'work_job_id' => $linked->id, 'job_linked_by' => 'rules', 'extraction' => ['po' => ['po_number' => '4471', 'lines' => []]]]);
        $invoiced = $this->job(['title' => 'Invoiced', 'starts_on' => '2027-02-01', 'ends_on' => '2027-02-01', 'status' => 'done']);
        Invoice::query()->create(['number' => 'INV-0003', 'work_job_id' => $invoiced->id, 'status' => 'issued', 'issued_at' => now(), 'total_minor' => 1000]);
        $this->job(['title' => 'Long ago', 'starts_on' => '2026-10-01', 'ends_on' => '2026-10-01']);
        $this->job(['title' => 'Far ahead', 'starts_on' => '2027-10-01', 'ends_on' => '2027-10-01']);

        $this->assertSame(['Later show', 'Done show', 'Past show'], PoSearch::wanted()->pluck('title')->all(), 'Soon show was searched 2 hours ago');
        $this->assertSame(['Soon show', 'Later show', 'Done show', 'Past show'], PoSearch::wanted(8, true)->pluck('title')->all(), 'Check now doesn’t wait');
        $this->assertSame(['Soon show', 'Later show'], PoSearch::wanted(2, true)->pluck('title')->all());
        $this->assertNotNull($soon);
        $this->assertNotNull($later);
        $this->assertNotNull($done);
        $this->assertNotNull($past);
    }

    // 24a
    public function test_a_run_keeps_to_45_seconds_and_the_next_carries_on(): void
    {
        $job = $this->job();
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: 4471', ['text' => 'Ref 4471 noted.', 'at' => now()->subDays(3)->timestamp]);
        // The clock moves 50 seconds while pass 1's email is fetched.
        $this->gmail->before = function (Request $r, string $path) {
            if (str_starts_with($path, 'messages/g1')) {
                $this->travel(50)->seconds();
            }
        };

        $out = $this->search($job);

        $this->assertSame(['po_number'], $out['passes']);
        $this->assertFalse($out['done']);
        $this->assertCount(1, $this->searches(), 'Pass 2 doesn’t start');
        $this->assertSame(['po_number'], $job->fresh()->gather_state['po_passes']);
        $this->assertArrayNotHasKey('po_search_at', $job->fresh()->gather_state);
        $this->assertTrue(PoSearch::wanted()->contains('id', $job->id), 'Still wanted: the round isn’t finished');

        $this->gmail->before = null;
        $this->gmail->calls = [];
        $next = $this->search($job->fresh());
        $this->assertSame(['client_po', 'broad'], $next['passes']);
        $this->assertStringStartsWith('("PO" OR', $this->searches()[0]);
        $this->assertSame([], $job->fresh()->gather_state['po_passes']);
    }

    public function test_the_check_queues_the_searches_on_the_reads_queue(): void
    {
        Queue::fake();
        $job = $this->job();
        $this->job(['title' => 'Waived', 'po_not_required' => true]);
        Setting::put('gmail_history_id', (string) $this->gmail->historyId);

        $run = app(GmailChangeCheck::class)->run('button');

        Queue::assertPushedOn('reads', GatherFromGmail::class, fn (GatherFromGmail $g) => $g->jobId === $job->id && $g->checkId === $run->id);
        Queue::assertPushed(GatherFromGmail::class, 1);
        $this->assertSame(1, $run->po_jobs);
    }

    public function test_the_searches_are_queued_a_minute_apart(): void
    {
        Queue::fake();
        foreach (['Arena load-in', 'Spring Gala', 'Awards night'] as $i => $title) {
            $this->job(['title' => $title, 'po_number' => (string) (4471 + $i), 'starts_on' => '2027-03-1'.$i, 'ends_on' => '2027-03-1'.$i]);
        }
        Setting::put('gmail_history_id', (string) $this->gmail->historyId);

        app(GmailChangeCheck::class)->run('button');

        $delays = Queue::pushed(GatherFromGmail::class)->map(fn (GatherFromGmail $g) => $g->delay)->all();
        $this->assertSame([PoSearch::SPACING_SECONDS, 2 * PoSearch::SPACING_SECONDS, 3 * PoSearch::SPACING_SECONDS], $delays);
    }

    /** As busy a mailbox for the job as a search meets: what it spends is its own share of Gmail's minute. */
    public function test_one_search_keeps_to_its_share_of_gmails_quota(): void
    {
        $job = $this->job();
        for ($i = 1; $i <= 20; $i++) {
            $this->gmail->arrive("Venue {$i} <desk{$i}@venue.example.test>", "Ref 4471 note {$i}", ['at' => now()->subDays($i)->timestamp]);
            $this->gmail->arrive("Acme Buyer <buyer{$i}@acme-events.example.test>", "PO question {$i}", ['at' => now()->subDays($i)->timestamp]);
        }
        for ($i = 1; $i <= 40; $i++) {
            $this->gmail->arrive("Arena desk <desk{$i}@arena.example.test>", "Leeds Arena parking {$i}", ['at' => now()->subDays($i)->timestamp]);
        }
        $this->gmail->calls = [];

        (new GatherFromGmail($job->id))->handle(app(GmailScanner::class), app(JobGatherer::class));

        $this->assertLessThanOrEqual(GmailQuota::SEARCH_UNITS, $this->gmail->units());
        $this->assertSame(['po_number'], $job->fresh()->gather_state['po_passes'], 'The other passes wait for the next search');
    }

    public function test_a_hung_gmail_call_keeps_the_job_within_its_45_seconds(): void
    {
        $this->freezeTime();
        $job = $this->job();
        $this->gmail->arrive('Acme Accounts <accounts@acme-events.example.test>', 'Re: 4471', ['text' => 'Ref 4471 noted.', 'at' => now()->subDays(3)->timestamp]);
        // The search answers; Gmail stops answering when the email itself is fetched.
        $this->gmail->before = function (Request $request, string $path) {
            if (str_starts_with($path, 'messages/')) {
                $this->gmail->hangs = true;
            }
        };
        $started = CarbonImmutable::now();

        try {
            (new GatherFromGmail($job->id))->handle(app(GmailScanner::class), app(JobGatherer::class));
        } catch (Throwable) {
            // Gmail didn't answer: the job is tried again by the queue.
        }

        $this->assertLessThanOrEqual(PoSearch::BUDGET_SECONDS, (int) $started->diffInSeconds(CarbonImmutable::now()));
    }

    public function test_the_jobs_own_search_keeps_to_45_seconds_too(): void
    {
        $this->freezeTime();
        $job = $this->job(['po_not_required' => true]);
        $this->assertFalse(PoSearch::inScope($job));
        for ($i = 0; $i < 20; $i++) {
            $this->gmail->arrive('Acme Producer <producer@acme-events.example.test>', "Arena load-in notes {$i}", ['text' => 'Leeds Arena load-in', 'at' => now()->subDays(5)->timestamp]);
        }
        // Each email takes 5 s to fetch (a slow but answering Gmail).
        $this->gmail->before = function (Request $request, string $path) {
            if (str_starts_with($path, 'messages/')) {
                $this->travel(5)->seconds();
            }
        };
        $started = CarbonImmutable::now();

        (new GatherFromGmail($job->id))->handle(app(GmailScanner::class), app(JobGatherer::class));

        $this->assertLessThanOrEqual(PoSearch::BUDGET_SECONDS, (int) $started->diffInSeconds(CarbonImmutable::now()));
        $this->assertGreaterThan(0, GmailMessage::query()->count(), 'What there was time for is kept');
    }
}
