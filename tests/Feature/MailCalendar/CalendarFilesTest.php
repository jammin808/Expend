<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Calendar\AttachmentFetcher;
use App\Domain\Calendar\CalendarReader;
use App\Domain\Gmail\GmailClient;
use App\Domain\Google\CalendarApi;
use App\Domain\Google\DriveApi;
use App\Domain\Todo\TodoList;
use App\Jobs\FetchCalendarAttachments;
use App\Jobs\SyncCalendar;
use App\Models\AuditEvent;
use App\Models\CalendarAttachment;
use App\Models\CalendarEvent;
use App\Models\CalendarEventVersion;
use App\Models\CalendarJobLink;
use App\Models\Document;
use App\Models\DocumentArrival;
use App\Models\JobDay;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Stage C, C2 (design tests 26-32): files attached to calendar entries (call sheets in Google Drive) are fetched as
 * documents, only from entries that look like work, and put on the entry's job when you or the rules put it there. One
 * your account can't open is a to-do item asking you to get it forwarded. Without Drive allowed nothing is asked of
 * Google. Drive is never changed.
 */
class CalendarFilesTest extends TestCase
{
    use RefreshDatabase;

    private const ME = FakeCalendar::ACCOUNT;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        Queue::fake();
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-24 10:00:00'));
        Setting::put('job_finder_auto', false);
        $this->actingAs(User::factory()->create(['name' => 'Alex Smith', 'email' => 'alex@example.test']));
    }

    private function read(): void
    {
        $result = (new CalendarReader)->run('schedule', CalendarReader::BUDGET);
        $this->assertTrue($result['ok'], $result['message']);
        Carbon::setTestNow(Carbon::now()->addMinutes(15));
    }

    private function fetch(): array
    {
        return (new AttachmentFetcher)->run();
    }

    /** "Acme Awards" on 3 Dec with these files on it. */
    private function entry(FakeCalendar $g, array $files, string $summary = 'Acme Awards', array $extra = []): array
    {
        return $g->timed(self::ME, $summary, '2026-12-03 08:00', '2026-12-03 18:00', $extra + ['attachments' => array_map(fn (array $f) => [
            'fileId' => $f[0], 'title' => $f[1], 'mimeType' => $f[2], 'fileUrl' => 'https://drive.google.com/file/d/'.$f[0].'/view',
        ], $files)]);
    }

    private function key(array $event): string
    {
        return CalendarEvent::keyFor($event['iCalUID'], null);
    }

    /** The entry on a booked job, linked by $by. */
    private function onJob(string $key, string $by = 'you', string $title = 'Acme Awards'): WorkJob
    {
        $job = WorkJob::query()->create(['title' => $title, 'starts_on' => '2026-12-03', 'ends_on' => '2026-12-03', 'status' => 'booked']);
        $row = CalendarEvent::query()->where('event_key', $key)->firstOrFail();
        CalendarJobLink::query()->create(['event_key' => $key, 'event_uid' => $row->uid, 'event_starts_at' => $row->getRawOriginal('starts_at'),
            'summary' => $row->summary, 'work_job_id' => $job->id, 'linked_by' => $by]);

        return $job;
    }

    private function file(string $fileId): CalendarAttachment
    {
        return CalendarAttachment::query()->where('file_id', $fileId)->firstOrFail();
    }

    private function props(): array
    {
        TodoList::forget();

        return json_decode(json_encode($this->get('/todo')->assertOk()->viewData('page')['props']), true);
    }

    private function item(string $key): ?array
    {
        $props = $this->props();

        return collect([...$props['items'], ...$props['below']])->firstWhere('key', $key);
    }

    private function fp(array $item, string $code, string $id): string
    {
        return collect($item['actions'])->first(fn ($a) => ($a['code'] ?? null) === $code && ($a['id'] ?? null) === $id)['fp'];
    }

    private function press(string $code, string $id, ?string $fp): TestResponse
    {
        return $this->from('/todo')->call('POST', "/todo/{$code}/{$id}", [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'text/html, application/xhtml+xml', 'HTTP_X_INERTIA' => 'true', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ], json_encode(['fp' => $fp]));
    }

    // 26
    public function test_26_a_file_on_a_jobs_entry_is_fetched_and_put_on_the_job_by_the_rules(): void
    {
        $g = FakeCalendar::install();
        $g->file('f1', 'Call sheet v3.pdf', 'application/pdf', '%PDF-1.4 Acme Awards call sheet, crew call 08:00');
        $e = $this->entry($g, [['f1', 'Call sheet v3.pdf', 'application/pdf']]);
        $this->read();
        $this->assertSame('waiting', $this->file('f1')->status);
        $job = $this->onJob($this->key($e));

        $result = $this->fetch();
        $this->assertSame(['busy' => false, 'fetched' => 1, 'asked' => 1, 'stopped' => null], $result);

        $drive = $g->requestsTo('drive');
        $this->assertCount(2, $drive, 'Its details, then its bytes');
        $this->assertSame(['fields' => DriveApi::META_FIELDS, 'supportsAllDrives' => 'true'], $drive[0]['query']);
        $this->assertSame(['alt' => 'media', 'supportsAllDrives' => 'true'], $drive[1]['query']);
        $this->assertSame(['GET', 'GET'], array_column($drive, 'method'), 'Read only');

        $doc = Document::query()->where('source', 'drive')->sole();
        $this->assertSame('Call sheet v3.pdf', $doc->original_name);
        $this->assertSame('application/pdf', $doc->mime);
        $this->assertSame([$job->id, 'rules'], [$doc->work_job_id, $doc->job_linked_by]);
        $this->assertSame('2026-11-20 09:00:00', $doc->received_at->format('Y-m-d H:i:s'));
        $linked = AuditEvent::query()->where('action', 'document.job_linked')->where('subject_id', $doc->id)->sole();
        $this->assertSame('Attached to your calendar entry “Acme Awards”, which is on this job', $linked->reason);
        $this->assertSame('matcher', $linked->actor);
        $this->assertSame('system', AuditEvent::query()->where('action', 'document.received')->where('subject_id', $doc->id)->value('actor'));
        $arrival = DocumentArrival::query()->where('document_id', $doc->id)->sole();
        $this->assertSame(['drive', 'f1@2026-11-20T09:00:00Z', 'calendar_file'], [$arrival->channel, $arrival->external_id, $arrival->reason]);

        $row = $this->file('f1');
        $this->assertSame(['fetched', $doc->id, 0, null], [$row->status, $row->document_id, $row->tries, $row->error]);
        $this->assertSame('2026-11-20 09:00:00', $row->drive_modified_at->format('Y-m-d H:i:s'));
        $this->assertNotNull($row->fetched_at);

        // Nothing left: the next run asks Drive nothing.
        $this->assertSame(0, $this->fetch()['asked']);
        $this->assertCount(2, $g->requestsTo('drive'));
        $this->assertSame([], $g->telegram, 'Nothing about the calendar goes to Telegram');
    }

    // 26: what follows a calendar run
    public function test_26_a_calendar_run_queues_the_fetch_on_reads_only_with_google_and_files_waiting(): void
    {
        $g = FakeCalendar::install();
        SyncCalendar::after('api');
        Queue::assertNotPushed(FetchCalendarAttachments::class);

        $this->entry($g, [['f1', 'Call sheet v3.pdf', 'application/pdf']]);
        $this->read();
        SyncCalendar::after('ics');
        Queue::assertNotPushed(FetchCalendarAttachments::class);
        SyncCalendar::after('api');
        Queue::assertPushedOn('reads', FetchCalendarAttachments::class);
        $this->assertSame('calendar-files', (new FetchCalendarAttachments)->uniqueId());
        $this->assertSame([], $g->requestsTo('drive'), 'Queued, not fetched in the calendar run');
    }

    // 27
    public function test_27_a_google_doc_comes_as_pdf_and_one_too_big_to_export_is_too_big(): void
    {
        $g = FakeCalendar::install();
        $g->file('g1', 'Running order', 'application/vnd.google-apps.document', '');
        $g->file('g2', 'Full production pack', 'application/vnd.google-apps.presentation', '');
        $g->file('g3', 'Crew sign-up', 'application/vnd.google-apps.form', '');
        $e = $this->entry($g, [['g1', 'Running order', 'application/vnd.google-apps.document'], ['g2', 'Full production pack', 'application/vnd.google-apps.presentation'],
            ['g3', 'Crew sign-up', 'application/vnd.google-apps.form']]);
        $this->read();
        $job = $this->onJob($this->key($e));
        $g->failNext(403, 'drive:g2/export', 1, 'exportSizeLimitExceeded', 'This file is too large to be exported.');

        $this->fetch();

        $export = collect($g->requestsTo('drive'))->first(fn ($r) => $r['path'] === 'drive:g1/export');
        $this->assertSame(['mimeType' => 'application/pdf'], $export['query']);
        $this->assertSame([], collect($g->requestsTo('drive'))->filter(fn ($r) => ($r['query']['alt'] ?? null) === 'media')->all(), 'Google types are exported, never downloaded');
        $doc = Document::query()->where('source', 'drive')->sole();
        $this->assertSame(['Running order.pdf', 'application/pdf', $job->id], [$doc->original_name, $doc->mime, $doc->work_job_id]);
        $this->assertSame('fetched', $this->file('g1')->status);
        $this->assertSame('too_big', $this->file('g2')->status);
        $this->assertSame(['skipped', 'kind'], [$this->file('g3')->status, $this->file('g3')->skipped_why], 'A form has nothing to read');
        $this->assertNull(collect($g->requestsTo('drive'))->first(fn ($r) => $r['path'] === 'drive:g3/export'));
    }

    // 28
    public function test_28_a_file_that_isnt_shared_asks_you_to_get_it_forwarded_with_try_again_and_not_needed(): void
    {
        $g = FakeCalendar::install();
        $g->file('f403', 'Rigging plan.pdf', 'application/pdf', '%PDF-1.4 rigging plan');
        $e = $this->entry($g, [['f404', 'Call sheet v3.pdf', 'application/pdf'], ['f403', 'Rigging plan.pdf', 'application/pdf']]);
        $this->read();
        $this->onJob($this->key($e));
        $g->failNext(403, 'drive:f403', 1, 'insufficientFilePermissions', 'The user does not have sufficient permissions for file f403.');

        $this->fetch();
        $this->assertSame('not_shared', $this->file('f404')->status, '404: your account can’t see it');
        $this->assertSame('not_shared', $this->file('f403')->status, '403: not shared with you');
        $this->assertSame(0, Document::query()->where('source', 'drive')->count());

        $f404 = $this->file('f404');
        $item = $this->item('cal_file:'.$f404->id);
        $this->assertNotNull($item);
        $this->assertSame('“Call sheet v3” on “Acme Awards” isn’t shared with you: ask whoever sent it to forward it', $item['title']);
        $this->assertSame('It’s attached to “Acme Awards” on Thu 3 Dec in your calendar, but Google Drive won’t let your account open it. '
            .'When they’ve shared it, press Try again; if they email it, it’ll arrive by itself.', $item['detail']);
        $this->assertSame('calendar', $item['group']);
        $this->assertSame('calendar.file_unshared', $item['code']);
        $this->assertSame('/jobs/calendar?entry='.$this->key($e).'&m=2026-12', $item['href']);
        $this->assertSame(['Try again', 'Not needed', 'Open in Drive'], array_column($item['actions'], 'label'));
        $this->assertSame('https://drive.google.com/file/d/f404/view', $item['actions'][2]['href']);

        // Try again: fetched again once they've shared it.
        $this->press('calfile', $f404->id.':retry', $this->fp($item, 'calfile', $f404->id.':retry'))->assertSessionHas('success');
        Queue::assertPushedOn('reads', FetchCalendarAttachments::class);
        $this->assertSame(['waiting', 0], [$this->file('f404')->status, $this->file('f404')->tries]);
        $g->file('f404', 'Call sheet v3.pdf', 'application/pdf', '%PDF-1.4 the call sheet, now shared');
        $this->fetch();
        $this->assertSame('fetched', $this->file('f404')->status);
        $this->assertNull($this->item('cal_file:'.$f404->id), 'Dealt with');

        // Not needed: off the list; Undo brings it back.
        $f403 = $this->file('f403');
        $item = $this->item('cal_file:'.$f403->id);
        $this->assertSame('“Rigging plan” on “Acme Awards” isn’t shared with you: ask whoever sent it to forward it', $item['title']);
        $this->press('calfile', $f403->id.':skip', $this->fp($item, 'calfile', $f403->id.':skip'))->assertSessionHas('success', 'OK: Expend won’t ask about “Rigging plan” again.');
        $undo = $this->props()['flash']['undo'];
        $this->assertSame(['calfile', $f403->id.':unskip'], [$undo['code'], $undo['id']]);
        $this->assertSame(['skipped', 'you'], [$this->file('f403')->status, $this->file('f403')->skipped_why]);
        $this->assertSame('you', AuditEvent::query()->where('action', 'calendar.file_skipped')->sole()->actor);
        $this->assertNull($this->item('cal_file:'.$f403->id));
        $this->press('calfile', $f403->id.':unskip', $undo['fp'])->assertSessionHas('success', 'Undone: “Rigging plan” is back on the list.');
        $item = $this->item('cal_file:'.$f403->id);
        $this->assertNotNull($item, 'Back on the list');
        $this->fetch();
        $this->assertSame('not_shared', $this->file('f403')->status, 'Not asked of Drive again by itself');

        // A press after the row changed is refused, and changes nothing.
        $fp = $this->fp($item, 'calfile', $f403->id.':skip');
        CalendarAttachment::query()->whereKey($f403->id)->update(['tries' => 2]);
        $this->press('calfile', $f403->id.':skip', $fp)->assertSessionHas('error', 'This changed since the page was shown, so nothing was done. Look at it again.');
        $this->assertSame('not_shared', $this->file('f403')->status);
        $this->assertSame([], $g->telegram);
    }

    // 29
    public function test_29_an_entry_that_isnt_work_asks_drive_nothing(): void
    {
        $g = FakeCalendar::install();
        $g->file('p1', 'Party plan.pdf', 'application/pdf', '%PDF-1.4 party');
        $this->entry($g, [['p1', 'Party plan.pdf', 'application/pdf']], 'Sam’s birthday');
        $this->read();

        $this->fetch();
        $this->assertSame([], $g->requestsTo('drive'));
        $this->assertSame(['skipped', 'not_work'], [$this->file('p1')->status, $this->file('p1')->skipped_why]);
        $this->assertSame(0, Document::query()->count());

        // Once it's on a job, it's fetched.
        $this->onJob(CalendarEvent::query()->where('summary', 'Sam’s birthday')->value('event_key'), 'you', 'Birthday gig');
        $this->fetch();
        $this->assertSame('fetched', $this->file('p1')->status);
    }

    // 29: a video or a folder is never fetched
    public function test_29_videos_audio_and_folders_are_skipped_without_asking_drive(): void
    {
        $g = FakeCalendar::install();
        $e = $this->entry($g, [['v1', 'Walkthrough.mp4', 'video/mp4'], ['d1', 'Show files', 'application/vnd.google-apps.folder']], 'Acme rig');
        $this->read();
        $this->onJob($this->key($e), 'you', 'Acme rig');
        $this->fetch();
        $this->assertSame([], $g->requestsTo('drive'));
        $this->assertSame(['skipped', 'kind'], [$this->file('v1')->status, $this->file('v1')->skipped_why]);
        $this->assertSame(['skipped', 'kind'], [$this->file('d1')->status, $this->file('d1')->skipped_why]);
    }

    // 30
    public function test_30_without_drive_allowed_nothing_goes_to_drive(): void
    {
        $g = FakeCalendar::install([GmailClient::SCOPE, CalendarApi::EVENTS, CalendarApi::LIST, CalendarApi::OWN]);
        $g->file('f1', 'Call sheet v3.pdf', 'application/pdf', '%PDF-1.4 call sheet');
        $e = $this->entry($g, [['f1', 'Call sheet v3.pdf', 'application/pdf']]);
        $this->read();
        $this->onJob($this->key($e));

        $this->fetch();
        $this->assertSame([], $g->requestsTo('drive'), 'No request to Drive at all');
        $this->assertSame('no_access', $this->file('f1')->status);
        $this->assertFalse(AttachmentFetcher::summary()['allowed'], 'Settings: not allowed yet');
        $settings = $this->get('/settings/integrations')->assertOk()->viewData('page')['props'];
        $this->assertFalse($settings['calendar']['files']['allowed']);
        $this->assertFalse(collect($settings['google']['scopes'])->firstWhere('key', 'drive.readonly')['allowed'], 'Its row says “Not allowed yet”');
        $page = (string) file_get_contents(resource_path('js/components/settings/calendar-settings.tsx'));
        $this->assertStringContainsString('Not allowed yet: press ${calendar.button} to fetch call sheets.', $page);
        $this->assertSame('Reconnect Google', $settings['calendar']['button']);
        $this->assertStringContainsString("'Allowed' : 'Not allowed yet'", (string) file_get_contents(resource_path('js/components/settings/google-access.tsx')));
        $this->assertNull($this->item('cal_file:'.$this->file('f1')->id), 'No to-do item for it');

        // Allowed later (Reconnect Google): fetched on the next run.
        Setting::put('google_scopes', FakeCalendar::ALL_SCOPES);
        $this->assertTrue(AttachmentFetcher::due(true));
        $this->fetch();
        $this->assertSame('fetched', $this->file('f1')->status);
    }

    // 30: Drive taken back in your Google account
    public function test_30_drive_taken_back_stops_asking_and_forgets_the_permission(): void
    {
        $g = FakeCalendar::install();
        $g->file('f1', 'Call sheet v3.pdf', 'application/pdf', '%PDF-1.4 call sheet');
        $g->file('f2', 'Rigging plan.pdf', 'application/pdf', '%PDF-1.4 rigging');
        $e = $this->entry($g, [['f1', 'Call sheet v3.pdf', 'application/pdf'], ['f2', 'Rigging plan.pdf', 'application/pdf']]);
        $this->read();
        $this->onJob($this->key($e));
        $g->failNext(403, 'drive:', 1, 'insufficientPermissions');

        $this->assertSame('scope', $this->fetch()['stopped']);
        $this->assertCount(1, $g->requestsTo('drive'), 'Stopped at once');
        $this->assertNotContains(DriveApi::READ, Setting::get('google_scopes'));
        $this->assertSame('no_access', $this->file('f1')->status);
        $this->assertSame('waiting', $this->file('f2')->status);
        $this->fetch();
        $this->assertCount(1, $g->requestsTo('drive'));
        $this->assertSame('no_access', $this->file('f2')->status);
    }

    // 30: the Drive API not switched on in the Google project
    public function test_30_drive_not_switched_on_says_so_and_waits_an_hour_unless_you_press_sync_now(): void
    {
        $g = FakeCalendar::install();
        $g->file('f1', 'Call sheet v3.pdf', 'application/pdf', '%PDF-1.4 call sheet');
        $e = $this->entry($g, [['f1', 'Call sheet v3.pdf', 'application/pdf']]);
        $this->read();
        $this->onJob($this->key($e));
        $g->failNext(403, 'drive:', 1, 'accessNotConfigured', 'Google Drive API has not been used in project 123 before or it is disabled.');

        $this->assertSame('off', $this->fetch()['stopped']);
        $this->assertSame(['waiting', AttachmentFetcher::SWITCHED_OFF], [$this->file('f1')->status, $this->file('f1')->error]);
        $this->assertSame(AttachmentFetcher::SWITCHED_OFF, AttachmentFetcher::summary()['error']);
        $this->assertContains(DriveApi::READ, Setting::get('google_scopes'), 'The permission is kept');

        SyncCalendar::after('api');
        Queue::assertNotPushed(FetchCalendarAttachments::class);
        SyncCalendar::after('api', true); // Sync now, once it's switched on
        Queue::assertPushedOn('reads', FetchCalendarAttachments::class);
        $this->fetch();
        $this->assertSame(['fetched', null], [$this->file('f1')->status, $this->file('f1')->error]);
        $this->assertNull(AttachmentFetcher::summary()['error']);
        $this->assertSame([], $g->telegram);
    }

    // 31
    public function test_31_an_unchanged_file_isnt_downloaded_again_and_a_changed_one_is_a_second_document(): void
    {
        $g = FakeCalendar::install();
        $g->file('f1', 'Call sheet v3.pdf', 'application/pdf', '%PDF-1.4 call sheet, crew call 08:00');
        $e = $this->entry($g, [['f1', 'Call sheet v3.pdf', 'application/pdf']]);
        $this->read();
        $job = $this->onJob($this->key($e));
        $this->fetch();
        $first = Document::query()->where('source', 'drive')->sole();

        $this->fetch();
        $this->assertCount(2, $g->requestsTo('drive'), 'Looked at again at most once a day');

        Carbon::setTestNow(Carbon::now()->addHours(25));
        $this->fetch();
        $drive = $g->requestsTo('drive');
        $this->assertCount(3, $drive, 'Only its details');
        $this->assertSame(DriveApi::META_FIELDS, $drive[2]['query']['fields']);
        $this->assertSame(1, Document::query()->where('source', 'drive')->count());

        $g->file('f1', 'Call sheet v3.pdf', 'application/pdf', '%PDF-1.4 call sheet, crew call now 07:00', '2026-11-25T16:30:00.000Z');
        Carbon::setTestNow(Carbon::now()->addHours(25));
        $this->assertSame(1, $this->fetch()['fetched']);
        $this->assertSame(['alt' => 'media', 'supportsAllDrives' => 'true'], $g->requestsTo('drive')[4]['query']);
        $docs = Document::query()->where('source', 'drive')->orderBy('id')->get();
        $this->assertCount(2, $docs, 'The changed file is a second document; the first stays');
        $this->assertSame($first->id, $docs[0]->id);
        $this->assertSame($job->id, $docs[1]->work_job_id);
        $this->assertSame([$docs[1]->id, '2026-11-25 16:30:00'], [$this->file('f1')->document_id, $this->file('f1')->drive_modified_at->format('Y-m-d H:i:s')]);
    }

    // 32
    public function test_32_an_entry_the_ai_put_on_a_job_keeps_the_file_unlinked(): void
    {
        $g = FakeCalendar::install();
        $g->file('f1', 'Call sheet v3.pdf', 'application/pdf', '%PDF-1.4 call sheet');
        $e = $this->entry($g, [['f1', 'Call sheet v3.pdf', 'application/pdf']]);
        $this->read();
        $this->onJob($this->key($e), 'ai');

        $this->fetch();
        $doc = Document::query()->where('source', 'drive')->sole();
        $this->assertSame('fetched', $this->file('f1')->status);
        $this->assertNull($doc->work_job_id, 'Nothing is linked on the AI’s guess alone');
        $this->assertSame(0, AuditEvent::query()->where('action', 'document.job_linked')->count());
    }

    // 32: a "Not this" on the document is kept
    public function test_32_a_document_you_took_off_the_job_isnt_put_back(): void
    {
        $g = FakeCalendar::install();
        $g->file('f1', 'Call sheet v3.pdf', 'application/pdf', '%PDF-1.4 call sheet');
        $e = $this->entry($g, [['f1', 'Call sheet v3.pdf', 'application/pdf']]);
        $this->read();
        $job = $this->onJob($this->key($e));
        $this->fetch();
        $doc = Document::query()->where('source', 'drive')->sole();
        $doc->update(['work_job_id' => null, 'job_linked_by' => null, 'job_rejected' => [$job->id]]);

        $g->file('f1', 'Call sheet v3.pdf', 'application/pdf', '%PDF-1.4 call sheet', '2026-11-25T16:30:00.000Z'); // same bytes, newer date
        Carbon::setTestNow(Carbon::now()->addHours(25));
        $this->fetch();
        $this->assertNull($doc->fresh()->work_job_id);
        $this->assertSame(1, Document::query()->where('source', 'drive')->count(), 'The same bytes are the same document');
        $this->assertSame(1, JobDay::query()->where('work_job_id', $job->id)->count());
    }

    // 32: one file on two jobs' entries (a client's crew handbook): it stays on the first job, fetched once
    public function test_32_one_file_on_entries_of_two_jobs_stays_on_the_first_job_and_is_fetched_once(): void
    {
        $g = FakeCalendar::install();
        $g->file('f1', 'Acme crew handbook.pdf', 'application/pdf', '%PDF-1.4 Acme Events crew handbook');
        $attach = ['attachments' => [['fileId' => 'f1', 'title' => 'Acme crew handbook.pdf', 'mimeType' => 'application/pdf', 'fileUrl' => 'https://drive.google.com/file/d/f1/view']]];
        $awards = $g->timed(self::ME, 'Acme Awards', '2026-12-03 08:00', '2026-12-03 18:00', $attach);
        $expo = $g->timed(self::ME, 'Acme Expo', '2026-12-12 08:00', '2026-12-12 18:00', $attach);
        $this->read();
        $first = $this->onJob($this->key($awards), 'rules');
        $second = $this->onJob($this->key($expo), 'you', 'Acme Expo');

        $this->fetch();

        $doc = Document::query()->where('source', 'drive')->sole();
        $this->assertSame([$first->id, 'rules'], [$doc->work_job_id, $doc->job_linked_by], 'Never moved to the second job by the rules');
        $this->assertSame(1, AuditEvent::query()->where('action', 'document.job_linked')->where('subject_id', $doc->id)->count());
        $this->assertCount(2, $g->requestsTo('drive'), 'Its details and its bytes, once for both entries');
        $this->assertSame([['fetched', $doc->id], ['fetched', $doc->id]],
            CalendarAttachment::query()->orderBy('id')->get()->map(fn ($r) => [$r->status, $r->document_id])->all());

        // A day on, both are looked at again: one question to Drive, not two, and the document still doesn't move.
        Carbon::setTestNow(Carbon::now()->addHours(25));
        $this->fetch();
        $this->assertCount(3, $g->requestsTo('drive'));
        $this->assertSame($first->id, $doc->fresh()->work_job_id);
        $this->assertSame(0, Document::query()->where('work_job_id', $second->id)->count());
    }

    // 31: a repeating entry's call sheet on every week
    public function test_31_the_same_file_on_several_entries_is_downloaded_once(): void
    {
        $g = FakeCalendar::install();
        $g->file('f1', 'Call sheet.pdf', 'application/pdf', '%PDF-1.4 weekly call sheet');
        $attach = ['attachments' => [['fileId' => 'f1', 'title' => 'Call sheet.pdf', 'mimeType' => 'application/pdf', 'fileUrl' => 'https://drive.google.com/file/d/f1/view']]];
        $keys = [];
        foreach (['2026-12-03', '2026-12-10', '2026-12-17'] as $day) {
            $keys[] = $this->key($g->timed(self::ME, 'Acme rehearsal', $day.' 08:00', $day.' 18:00', $attach));
        }
        $this->read();
        $job = WorkJob::query()->create(['title' => 'Acme rehearsals', 'starts_on' => '2026-12-03', 'ends_on' => '2026-12-17', 'status' => 'booked']);
        foreach ($keys as $key) {
            $row = CalendarEvent::query()->where('event_key', $key)->firstOrFail();
            CalendarJobLink::query()->create(['event_key' => $key, 'event_uid' => $row->uid, 'event_starts_at' => $row->getRawOriginal('starts_at'),
                'summary' => $row->summary, 'work_job_id' => $job->id, 'linked_by' => 'rules']);
        }

        $result = $this->fetch();

        $this->assertSame(1, $result['asked'], 'One file asked of Drive, not three');
        $this->assertCount(2, $g->requestsTo('drive'));
        $doc = Document::query()->where('source', 'drive')->sole();
        $this->assertSame($job->id, $doc->work_job_id);
        $this->assertSame(3, CalendarAttachment::query()->where('status', 'fetched')->where('document_id', $doc->id)->count());
    }

    // 13.4: the entry sheet says what became of each file, and History tells versions apart
    public function test_the_entry_sheet_says_what_became_of_each_file_and_history_shows_each_versions_days(): void
    {
        $event = CalendarEvent::query()->create(['uid' => 'awards@example.test', 'starts_at' => '2026-12-03 08:00:00', 'ends_at' => '2026-12-04 18:00:00',
            'all_day' => false, 'summary' => 'Acme Awards']);
        $key = $event->key();
        $files = [
            ['waiting', 0, null, 'Waiting'],
            ['failed', 1, null, 'Waiting'],
            ['failed', AttachmentFetcher::TRIES, null, 'Couldn’t fetch it'],
            ['no_access', 0, null, 'Not allowed yet'],
            ['skipped', 0, 'not_work', 'Not fetched (not a work entry)'],
            ['skipped', 0, 'kind', 'Not fetched'],
            ['skipped', 0, 'you', 'Not needed'],
            ['not_shared', 0, null, 'Not shared with you'],
            ['too_big', 0, null, 'Too big to fetch'],
        ];
        foreach ($files as $i => [$status, $tries, $why]) {
            CalendarAttachment::query()->create(['event_key' => $key, 'file_id' => 'f'.$i, 'title' => 'File '.$i.'.pdf', 'status' => $status, 'tries' => $tries, 'skipped_why' => $why]);
        }
        $version = fn (string $start, string $end, ?string $reply, string $seen) => CalendarEventVersion::query()->create(['event_key' => $key, 'uid' => 'awards@example.test',
            'summary' => 'Acme Awards', 'starts_at' => $start, 'ends_at' => $end, 'all_day' => false, 'my_response' => $reply, 'content_sha1' => sha1($start.$end.$reply),
            'first_seen_at' => $seen, 'last_seen_at' => $seen]);
        $version('2026-12-03 08:00:00', '2026-12-03 18:00:00', 'needsAction', '2026-11-20 10:00:00');
        $version('2026-12-03 08:00:00', '2026-12-04 18:00:00', 'needsAction', '2026-11-21 10:00:00'); // only the last day moved
        $version('2026-12-03 08:00:00', '2026-12-04 18:00:00', 'accepted', '2026-11-22 10:00:00'); // only your reply changed

        $entry = collect($this->getJson('/calendar/month?m=2026-12')->assertOk()->json('events'))->firstWhere('key', $key);

        $this->assertSame([false, false, true, false, false, false, false, false, false], array_column($entry['files'], 'given_up'));
        $this->assertSame([null, null, null, null, 'not_work', 'kind', 'you', null, null], array_column($entry['files'], 'why'));
        // The newest first, each with its days as a span and its reply, so no two rows read the same.
        $this->assertSame(['3–4 Dec', '3–4 Dec', '3 Dec'], array_column($entry['history'], 'when'));
        $this->assertSame(['accepted', 'needsAction', 'needsAction'], array_column($entry['history'], 'reply'));
        $this->assertSame(['2026-11-22', '2026-11-21', '2026-11-20'], array_column($entry['history'], 'seen'));

        // The sheet's words for each (entry-extras.tsx): none says "Waiting" for a file that will never come.
        $tsx = (string) file_get_contents(resource_path('js/components/calendar-pick/entry-extras.tsx'));
        foreach (array_unique(array_column($files, 3)) as $words) {
            $this->assertStringContainsString("'".$words."'", $tsx);
        }
        $this->assertStringContainsString('f.given_up ? \'Couldn’t fetch it\' : \'Waiting\'', $tsx);
        $this->assertStringContainsString('v.when ?? shortDay(v.date)', $tsx);
    }
}
