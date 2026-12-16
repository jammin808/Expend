<?php

namespace Tests\Feature;

use App\Domain\Import\CsvReader;
use App\Domain\Import\Importer;
use App\Domain\Import\ProfileDetector;
use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\ImportBatch;
use App\Models\JobCandidate;
use App\Models\MerchantRule;
use App\Models\MileageTrip;
use App\Models\Opportunity;
use App\Models\Setting;
use App\Models\TaxYear;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WorkJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Stage 6, item A (server side). Every route an "are you sure?" sheet (askFirst) posts to answers a refusal in words,
 * never an error page: decided already, gone since the page loaded, a locked year, too many tries in a minute. The
 * page is sent back with the words as its error message (the sheet shows them in itself), and nothing is written.
 */
class RefusalsInWordsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Setting::put('job_finder_auto', false);
        $this->actingAs(User::factory()->create(['name' => 'Alex Smith', 'email' => 'alex@example.test']));
    }

    /** A press from a page, as Inertia sends it (router.post / router.delete / router.patch). */
    private function press(string $method, string $from, string $url, array $body = []): TestResponse
    {
        return $this->from($from)->call($method, $url, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'text/html, application/xhtml+xml', 'HTTP_X_INERTIA' => 'true',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ], json_encode($body));
    }

    /**
     * Refused in these words, back on the page it came from. A DELETE or PATCH is sent back with a 303, so the page
     * follows it with a read (a 302 would be followed with the same DELETE, to the page's own address).
     */
    private function refused(TestResponse $response, string $words, string $to): void
    {
        $response->assertRedirect($to)->assertSessionHas('error', $words)->assertSessionMissing('success');
        if (in_array($response->baseRequest->getMethod(), ['DELETE', 'PATCH', 'PUT'], true)) {
            $response->assertStatus(303);
        }
    }

    private function candidate(string $status): JobCandidate
    {
        return JobCandidate::query()->create(['status' => $status, 'title' => 'Acme Expo', 'starts_on' => '2026-09-02', 'ends_on' => '2026-09-02',
            'sources' => [], 'reasons' => ['why' => [], 'jobs' => []], 'score' => 3]);
    }

    public function test_a_possible_job_decided_already_says_how_and_changes_nothing(): void
    {
        $job = WorkJob::query()->create(['title' => 'Acme Gala', 'starts_on' => '2026-09-01', 'ends_on' => '2026-09-03']);
        $said = [
            'accepted' => 'That’s already been decided: it was added as a job. Reload the page to see what’s left.',
            'merged' => 'That’s already been decided: it was added to one of your jobs. Reload the page to see what’s left.',
            'dismissed' => 'That’s already been decided: it was marked as not a job. Reload the page to see what’s left.',
        ];
        $audits = AuditEvent::query()->count();
        foreach ($said as $status => $words) {
            $c = $this->candidate($status);
            $this->refused($this->press('POST', '/jobs/finder', "/jobs/finder/{$c->id}/dismiss", ['note' => 'Not mine']), $words, '/jobs/finder');
            $this->refused($this->press('POST', '/jobs/finder', "/jobs/finder/{$c->id}/accept", ['title' => 'Acme Expo', 'starts_on' => '2026-09-02', 'ends_on' => '2026-09-02']),
                $words, '/jobs/finder');
            $this->refused($this->press('POST', '/jobs/finder', "/jobs/finder/{$c->id}/merge", ['work_job_id' => $job->id]), $words, '/jobs/finder');
            $this->refused($this->press('PATCH', '/jobs/finder', "/jobs/finder/{$c->id}", ['title' => 'Renamed', 'starts_on' => '2026-09-02', 'ends_on' => '2026-09-02']),
                $words, '/jobs/finder');
            $this->assertSame([$status, 'Acme Expo', null], [$c->fresh()->status, $c->fresh()->title, $c->fresh()->work_job_id]);
        }
        $this->assertSame(1, WorkJob::query()->count());
        $this->assertSame($audits, AuditEvent::query()->count());

        // Still open: dismissed as before.
        $open = $this->candidate('open');
        $this->press('POST', '/jobs/finder', "/jobs/finder/{$open->id}/dismiss", ['note' => 'Not mine'])->assertSessionHas('success');
        $this->assertSame('dismissed', $open->fresh()->status);
    }

    public function test_a_possible_job_or_link_gone_since_the_page_loaded_is_said_in_words(): void
    {
        $gone = 'That possible job is no longer there: the job finder dropped it when it looked again.';
        $this->refused($this->press('POST', '/jobs/finder', '/jobs/finder/999999/dismiss'), $gone, '/jobs/finder');
        $this->refused($this->press('POST', '/jobs/finder', '/jobs/finder/999999/accept'), $gone, '/jobs/finder');
        $this->refused($this->press('POST', '/jobs/finder', '/jobs/finder/999999/merge'), $gone, '/jobs/finder');
        $this->refused($this->press('PATCH', '/jobs/finder', '/jobs/finder/999999'), $gone, '/jobs/finder');

        $link = 'That link is no longer there: it may have been undone already. Reload the page to see what’s left.';
        foreach (['calendar', 'document'] as $type) {
            $this->refused($this->press('POST', '/jobs/finder', '/jobs/finder/links', ['type' => $type, 'id' => 999999, 'action' => 'unlink']), $link, '/jobs/finder');
        }
        $this->assertSame(0, AuditEvent::query()->count());
    }

    public function test_an_opportunity_decided_the_same_way_or_gone_is_said_in_words(): void
    {
        $o = Opportunity::query()->create(['status' => 'enquiry', 'title' => 'Acme Awards', 'source' => 'gmail', 'found_by' => 'ai', 'evidence' => [],
            'fingerprint' => Str::random(40), 'first_seen_at' => '2026-02-01', 'last_seen_at' => '2026-02-01']);
        $this->press('POST', "/opportunities/{$o->id}", "/opportunities/{$o->id}/decline", ['note' => 'Busy'])->assertSessionHas('success');
        $audits = AuditEvent::query()->count();
        $decidedAt = $o->fresh()->decided_at;

        $this->refused($this->press('POST', "/opportunities/{$o->id}", "/opportunities/{$o->id}/decline", ['note' => 'Twice']), 'It’s already marked as declined.', "/opportunities/{$o->id}");
        $this->assertSame(['declined', 'Busy'], [$o->fresh()->status, $o->fresh()->note]);
        $this->assertEquals($decidedAt, $o->fresh()->decided_at);

        $this->press('POST', "/opportunities/{$o->id}", "/opportunities/{$o->id}/dismiss")->assertSessionHas('success');
        $audits++;
        $this->refused($this->press('POST', "/opportunities/{$o->id}", "/opportunities/{$o->id}/dismiss"), 'It’s already put away as not work.', "/opportunities/{$o->id}");
        $this->assertSame('dismissed', $o->fresh()->status);
        $this->assertSame($audits, AuditEvent::query()->count());

        $gone = 'That piece of work is no longer there. Reload the page to see what’s there now.';
        $this->refused($this->press('POST', '/opportunities', '/opportunities/999999/decline'), $gone, '/opportunities');
        $this->refused($this->press('POST', '/opportunities', '/opportunities/999999/dismiss'), $gone, '/opportunities');
    }

    public function test_a_rule_removed_already_is_said_in_words(): void
    {
        $rule = MerchantRule::query()->create(['merchant_key' => 'ACME HIRE', 'kind' => 'personal', 'business_pct' => 100]);
        $this->press('POST', '/settings/rules', "/rules/{$rule->id}/undo")->assertSessionHas('success');
        $this->assertNull(MerchantRule::query()->find($rule->id));
        $audits = AuditEvent::query()->count();

        $this->refused($this->press('POST', '/settings/rules', "/rules/{$rule->id}/undo"), 'That rule’s already been removed.', '/settings/rules');
        $this->refused($this->press('DELETE', '/settings/rules', "/settings/rules/{$rule->id}"), 'That rule’s already been removed.', '/settings/rules');
        $this->assertSame($audits, AuditEvent::query()->count());
    }

    public function test_an_import_in_another_state_gone_or_in_a_locked_year_is_said_in_words(): void
    {
        $account = Account::query()->create(['name' => 'Starling Business', 'kind' => 'bank', 'provider' => 'starling']);
        $path = base_path('tests/fixtures/starling.csv');
        $batch = app(Importer::class)->commit($account, $path, 'starling.csv', ProfileDetector::detect(CsvReader::read($path)['headers'], $account->kind));
        $why = ['reason' => 'Wrong statement'];

        // Undone already (in another tab): undoing again, accepting or discarding say how it stands now.
        $this->press('POST', '/imports', "/imports/{$batch->id}/revert", $why)->assertSessionHas('success');
        $audits = AuditEvent::query()->count();
        $undone = 'This import has already been undone, so that can’t be done. Reload the page to see how it stands now.';
        foreach (['revert', 'accept', 'discard'] as $action) {
            $this->refused($this->press('POST', '/imports', "/imports/{$batch->id}/{$action}", $why), $undone, '/imports');
        }
        $this->assertSame('reverted', $batch->fresh()->status);

        // Restored, then pressed Restore again.
        $this->press('POST', '/imports', "/imports/{$batch->id}/restore", $why)->assertSessionHas('success');
        $audits = AuditEvent::query()->count();
        $this->refused($this->press('POST', '/imports', "/imports/{$batch->id}/restore", $why),
            'This import already counts, so that can’t be done. Reload the page to see how it stands now.', '/imports');
        $this->assertSame('committed', $batch->fresh()->status);

        // A locked year: refused, unchanged.
        TaxYear::track('2024-25')->forceFill(['locked_at' => now()])->save();
        $this->refused($this->press('POST', '/imports', "/imports/{$batch->id}/revert", $why),
            'This import includes transactions in a locked tax year (2024-25). Unlock it first.', '/imports');
        $this->assertSame('committed', $batch->fresh()->status);
        $this->assertSame($audits, AuditEvent::query()->count());

        // Gone.
        foreach (['revert', 'accept', 'discard', 'restore'] as $action) {
            $this->refused($this->press('POST', '/imports', "/imports/999999/{$action}", $why), 'That import is no longer there. Reload the page to see your imports.', '/imports');
        }
        $this->assertSame(1, ImportBatch::query()->count());
    }

    public function test_a_trip_gone_or_in_a_locked_year_is_said_in_words(): void
    {
        $car = Vehicle::query()->create(['name' => 'Car', 'type' => 'car_van', 'method' => 'simplified']);
        $trip = MileageTrip::query()->create(['vehicle_id' => $car->id, 'trip_on' => '2026-06-08', 'tax_year' => '2026-27', 'from_place' => 'Home', 'to_place' => 'Acme Arena',
            'miles' => '10', 'purpose' => 'Load-in']);
        TaxYear::track('2026-27')->forceFill(['locked_at' => now()])->save();
        $this->refused($this->press('DELETE', '/mileage', "/mileage/{$trip->id}"), 'Tax year 2026-27 is locked, so its trips can’t be removed. Unlock it first.', '/mileage');
        $this->assertNotNull($trip->fresh());

        $this->refused($this->press('DELETE', '/mileage', '/mileage/999999'), 'That trip’s already been removed.', '/mileage');
        $this->assertSame(1, MileageTrip::query()->count());
        $this->assertSame(0, AuditEvent::query()->where('action', 'mileage.deleted')->count());
    }

    public function test_a_document_deleted_already_goes_to_the_documents_list_with_words(): void
    {
        $doc = Document::query()->create(['source' => 'upload', 'original_name' => 'receipt.jpg', 'mime' => 'image/jpeg', 'size' => 1, 'sha256' => str_repeat('c', 64),
            'stored_path' => 'documents/receipt.jpg', 'kind' => 'receipt', 'status' => 'extracted']);
        $this->press('DELETE', "/documents/{$doc->id}", "/documents/{$doc->id}")->assertRedirect('/documents')->assertSessionHas('success', 'Document removed.');

        // Pressed again from the document's own page (another tab): back would only lead to that page's 404.
        $this->refused($this->press('DELETE', "/documents/{$doc->id}", "/documents/{$doc->id}"), 'That document’s already been deleted.', '/documents');
        $this->assertSame(1, AuditEvent::query()->where('action', 'document.deleted')->count());
    }

    public function test_a_route_asked_for_json_says_gone_as_json(): void
    {
        $this->postJson('/rules/999999/undo')->assertNotFound()->assertExactJson(['message' => 'That rule’s already been removed.']);
        $this->deleteJson('/documents/999999')->assertNotFound()->assertExactJson(['message' => 'That document’s already been deleted.']);
    }

    public function test_too_many_presses_in_a_minute_are_said_in_words_not_an_error_page(): void
    {
        // Starling's "Import from a date" (throttle 10 a minute): the eleventh press is refused in words.
        for ($i = 0; $i < 10; $i++) {
            $this->press('POST', '/settings/integrations', '/settings/starling/sync', ['from' => '2026-01-01'])->assertRedirect('/settings/integrations');
        }
        $this->refused($this->press('POST', '/settings/integrations', '/settings/starling/sync', ['from' => '2026-01-01']),
            'That’s a lot of tries in a minute. Wait a moment, then try again.', '/settings/integrations');

        // Not from a page (JSON, or a plain read): 429 as before.
        $this->postJson('/settings/starling/sync', ['from' => '2026-01-01'])->assertStatus(429);
    }

    public function test_too_many_two_factor_codes_in_a_minute_are_said_on_the_sign_in_page(): void
    {
        $this->app['auth']->guard('web')->logout();
        // The sign-in step's own limit is 10 a minute: the eleventh code is refused in words, back on its page.
        for ($i = 0; $i < 10; $i++) {
            $this->press('POST', '/two-factor-challenge', '/two-factor-challenge', ['code' => '000000']);
        }
        $this->refused($this->press('POST', '/two-factor-challenge', '/two-factor-challenge', ['code' => '000000']),
            'That’s a lot of tries in a minute. Wait a moment, then try again.', '/two-factor-challenge');

        // The sign-in pages show the server's words as every other page does (the toaster), so the refusal is seen.
        $layout = (string) file_get_contents(resource_path('js/layouts/auth-layout.tsx'));
        $this->assertStringContainsString("import { Toaster } from '@/components/toaster';", $layout);
        $this->assertStringContainsString('<Toaster />', $layout);
        foreach (glob(resource_path('js/pages/auth/*.tsx')) as $page) {
            $this->assertStringContainsString("import AuthLayout from '@/layouts/auth-layout';", (string) file_get_contents($page), basename($page));
        }
    }

    public function test_signing_out_when_signed_out_already_goes_to_sign_in_not_an_error_page(): void
    {
        $this->press('POST', '/dashboard', '/logout')->assertRedirect('/');
        $this->assertGuest();
        $this->press('POST', '/dashboard', '/logout')->assertRedirect('/login');
    }
}
