<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Calendar\CalendarReader;
use App\Domain\Calendar\CalendarSync;
use App\Domain\Calendar\CalendarVersions;
use App\Domain\Calendar\FeedBusy;
use App\Domain\Gmail\GmailClient;
use App\Domain\Google\CalendarApi;
use App\Domain\Google\GoogleAuth;
use App\Domain\Jobs\JobFinder;
use App\Jobs\FindJobs;
use App\Jobs\SyncCalendar;
use App\Jobs\WriteOwnCalendar;
use App\Models\AuditEvent;
use App\Models\CalendarEvent;
use App\Models\CalendarEventVersion;
use App\Models\CalendarJobLink;
use App\Models\CalendarSource;
use App\Models\JobCandidate;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Stage C, C1: reading your calendar from Google (CalendarReader). A full read the first time, then only changes; the
 * keys match the secret-address feed's, so links stay when the reading switches; one row per key; versions that let a
 * change count only once it has held across two checks; one writer at a time; and the feed, hourly, as before.
 */
class CalendarApiReaderTest extends TestCase
{
    use RefreshDatabase;

    private const ME = FakeCalendar::ACCOUNT;

    private const FEED = 'https://calendar.example.test/private/basic.ics';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-24 10:00:00'));
        Setting::put('job_finder_auto', false);
    }

    private function later(int $minutes = 15): void
    {
        Carbon::setTestNow(Carbon::now()->addMinutes($minutes));
    }

    private function run_(string $trigger = 'schedule', int $budget = CalendarReader::BUDGET): array
    {
        return (new CalendarReader)->run($trigger, $budget);
    }

    private function primary(): CalendarSource
    {
        return CalendarSource::query()->where('google_calendar_id', self::ME)->sole();
    }

    private function eventsCalls(FakeCalendar $g): array
    {
        return $g->requestsTo('events');
    }

    // 8
    public function test_8_a_full_read_over_two_pages_stores_every_entry_by_key_and_the_sync_token(): void
    {
        $g = FakeCalendar::install();
        $g->pageSize = 2;
        $rig = $g->timed(self::ME, 'Acme Awards rig', '2026-12-03 08:00', '2026-12-03 18:00', ['location' => 'Acme Arena']);
        $g->timed(self::ME, 'Acme Expo build', '2026-12-10 08:00', '2026-12-10 18:00');
        $g->allDay(self::ME, 'Acme warehouse day', '2026-12-15', '2026-12-16');
        $started = Carbon::now()->format('Y-m-d H:i:s');

        $result = $this->run_();

        $this->assertTrue($result['ok'], $result['message']);
        $calls = $this->eventsCalls($g);
        $this->assertCount(2, $calls, 'Two pages');
        $first = $calls[0]['query'];
        $this->assertSame('true', $first['singleEvents']);
        $this->assertSame('1000', $first['maxResults']);
        $this->assertSame('2022-01-01T00:00:00+00:00', $first['timeMin'], 'The start of the year four years back, London');
        foreach (['timeMax', 'q', 'orderBy', 'updatedMin', 'syncToken'] as $absent) {
            $this->assertArrayNotHasKey($absent, $first);
        }
        $this->assertArrayHasKey('pageToken', $calls[1]['query']);
        $this->assertSame($first['timeMin'], $calls[1]['query']['timeMin']);

        $this->assertSame(3, CalendarEvent::query()->count());
        $row = CalendarEvent::query()->where('google_id', $rig['id'])->sole();
        $this->assertSame(CalendarEvent::keyFor($rig['iCalUID'], null), $row->event_key);
        $this->assertSame('2026-12-03 08:00:00', $row->getRawOriginal('starts_at'));
        $this->assertSame('Acme Arena', $row->location);
        $this->assertSame($this->primary()->id, $row->source_id);
        $this->assertNotNull($row->version_id);
        $day = CalendarEvent::query()->where('summary', 'Acme warehouse day')->sole();
        $this->assertTrue((bool) $day->all_day);
        $this->assertSame('2026-12-15 00:00:00', $day->getRawOriginal('starts_at'));
        $this->assertSame('2026-12-17 00:00:00', $day->getRawOriginal('ends_at'), 'Google’s end date is the day after, as the feed’s DTEND');

        $source = $this->primary();
        $this->assertNotNull($source->sync_token);
        $this->assertNull($source->full_page_token);
        $this->assertSame($started, $source->last_ok_at->format('Y-m-d H:i:s'));
        $this->assertSame($started, $source->last_full_at->format('Y-m-d H:i:s'));
        $this->assertTrue($source->is_primary && $source->selected);
        $this->assertSame(3, CalendarEventVersion::query()->count());
        $this->assertSame('2026-11-24 10:00', Setting::get('calendar_synced_at'));
        $this->assertSame('api', Setting::get('calendar_last_result')['mode']);
    }

    // 10
    public function test_10_an_incremental_read_sends_only_the_token_and_writes_only_what_changed(): void
    {
        $g = FakeCalendar::install();
        $rig = $g->timed(self::ME, 'Acme Awards rig', '2026-12-03 08:00', '2026-12-03 18:00');
        $g->timed(self::ME, 'Acme Expo build', '2026-12-10 08:00', '2026-12-10 18:00');
        $this->run_();
        $token = $this->primary()->sync_token;
        $before = CalendarEvent::query()->where('summary', 'Acme Expo build')->sole()->getRawOriginal('updated_at');
        $old = CalendarEventVersion::query()->where('event_key', CalendarEvent::keyFor($rig['iCalUID'], null))->sole();

        $this->later();
        $g->change(self::ME, $rig['id'], ['start' => ['dateTime' => '2026-12-04T08:00:00Z'], 'end' => ['dateTime' => '2026-12-04T18:00:00Z']]);
        $result = $this->run_();

        $this->assertTrue($result['ok']);
        $this->assertSame(1, $result['changed']);
        $last = $this->eventsCalls($g)[array_key_last($this->eventsCalls($g))]['query'];
        ksort($last);
        $this->assertSame(['maxResults' => '1000', 'singleEvents' => 'true', 'syncToken' => $token], $last);
        $this->assertSame('2026-12-04 08:00:00', CalendarEvent::query()->where('google_id', $rig['id'])->sole()->getRawOriginal('starts_at'));
        $this->assertSame($before, CalendarEvent::query()->where('summary', 'Acme Expo build')->sole()->getRawOriginal('updated_at'), 'Untouched rows aren’t written');
        $this->assertNotNull($old->fresh()->superseded_at, 'The old version is superseded');
        $new = CalendarEventVersion::query()->where('event_key', $old->event_key)->whereNull('superseded_at')->sole();
        $this->assertSame('2026-12-04 08:00:00', $new->getRawOriginal('starts_at'));
        $this->assertSame($new->id, CalendarEvent::query()->where('google_id', $rig['id'])->sole()->version_id);
        $this->assertNotSame($token, $this->primary()->sync_token);

        // Settled only once a whole later check has seen nothing newer.
        $this->assertFalse(CalendarVersions::settled($new->fresh()));
        $this->later();
        $this->run_();
        $this->assertTrue(CalendarVersions::settled($new->fresh()));
    }

    // 11
    public function test_11_a_cancelled_item_removes_its_row_and_a_cancelled_series_all_its_occurrences(): void
    {
        $g = FakeCalendar::install();
        $rig = $g->timed(self::ME, 'Acme Awards rig', '2026-12-03 08:00', '2026-12-03 18:00');
        $series = [];
        foreach (['2026-12-01', '2026-12-08', '2026-12-15'] as $day) {
            $id = 'show1_'.str_replace('-', '', $day).'T090000Z';
            $series[] = $g->event(self::ME, ['id' => $id, 'iCalUID' => 'show1@google.com', 'recurringEventId' => 'show1', 'summary' => 'Acme weekly show',
                'start' => ['dateTime' => $day.'T09:00:00Z'], 'end' => ['dateTime' => $day.'T19:00:00Z'], 'originalStartTime' => ['dateTime' => $day.'T09:00:00Z']]);
        }
        $this->run_();
        $this->assertSame(4, CalendarEvent::query()->count());
        $this->assertSame(3, CalendarEvent::query()->where('google_recurring_id', 'show1')->count());

        $this->later();
        $g->cancel(self::ME, $rig['id']);
        $this->run_();
        $this->assertSame(0, CalendarEvent::query()->where('google_id', $rig['id'])->count());
        $key = CalendarEvent::keyFor($rig['iCalUID'], null);
        $current = CalendarEventVersion::query()->where('event_key', $key)->whereNull('superseded_at')->sole();
        $this->assertSame('cancelled', $current->status);
        $this->assertSame('cancelled', $current->missing_why);
        $this->assertNotNull($current->missing_since);
        $this->assertSame(2, CalendarEventVersion::query()->where('event_key', $key)->count(), 'The cancelled copy is a version of its own');

        $this->later();
        $g->cancel(self::ME, 'show1');
        $this->run_();
        $this->assertSame(0, CalendarEvent::query()->count(), 'A deleted series takes every occurrence with it');
        $this->assertSame(3, CalendarEventVersion::query()->where('uid', 'show1@google.com')->where('status', 'cancelled')->where('missing_why', 'cancelled')->count());
    }

    // Going back from Stage C by code only (no migrate:rollback): 37e9301's hourly feed load replaces every row with
    // rows that have no calendar. Coming forward again, every ticked calendar is read in full, so nothing is lost.
    public function test_12_coming_forward_after_a_code_only_rollback_reads_in_full_and_keeps_the_calendar_and_links(): void
    {
        $g = FakeCalendar::install();
        $rig = $g->allDay(self::ME, 'Acme Events – Awards rig', '2026-12-03', '2026-12-04');
        $g->timed(self::ME, 'Acme Events – Expo build', '2026-12-10 08:00', '2026-12-10 18:00');
        $g->timed(self::ME, 'Dentist', '2026-12-11 09:00', '2026-12-11 09:30');
        $this->run_();
        $this->later();
        $this->run_();
        $this->later();
        $this->assertSame(3, CalendarEvent::query()->whereNotNull('source_id')->count());
        $key = CalendarEvent::keyFor($rig['iCalUID'], null);
        $job = WorkJob::query()->create(['title' => 'Awards rig', 'starts_on' => '2026-12-03', 'ends_on' => '2026-12-04', 'status' => 'booked']);
        CalendarJobLink::query()->create(['event_key' => $key, 'event_uid' => $rig['iCalUID'], 'event_starts_at' => '2026-12-03 00:00:00',
            'summary' => 'Acme Events – Awards rig', 'work_job_id' => $job->id, 'linked_by' => 'you']);

        // The code goes back to 37e9301 for a day: its hourly feed load deletes every row and inserts the feed's,
        // with its own columns only.
        Carbon::setTestNow(Carbon::now()->addDay());
        $rows = DB::table('calendar_events')->get(['uid', 'recurrence_id', 'event_key', 'starts_at', 'ends_at', 'all_day', 'summary', 'location'])
            ->map(fn ($r) => (array) $r + ['created_at' => now(), 'updated_at' => now()])->all();
        CalendarEvent::query()->delete();
        DB::table('calendar_events')->insert($rows);
        $this->later();

        // This release again (Google has nothing new since the stored sync token).
        $this->assertTrue($this->run_()['ok']);

        $this->assertSame(3, CalendarEvent::query()->whereNotNull('source_id')->count(), 'Read in full again: every entry from Google');
        $this->assertSame(0, CalendarEvent::query()->whereNull('source_id')->count());
        $this->assertSame(1, CalendarJobLink::query()->where('event_key', $key)->where('work_job_id', $job->id)->count(), 'The link stays');
        $this->assertSame(1, AuditEvent::query()->where('action', 'calendar.sync_reset')->count());
        $this->assertNotNull($this->primary()->sync_token);
        $this->assertSame(0, CalendarEventVersion::query()->whereIn('missing_why', ['gone', 'cancelled'])->count(), 'Nothing called gone');

        // And only once: the next run reads changes only.
        $this->later();
        $calls = count($this->eventsCalls($g));
        $this->run_();
        $this->assertSame(1, AuditEvent::query()->where('action', 'calendar.sync_reset')->count());
        $this->assertArrayHasKey('syncToken', $this->eventsCalls($g)[$calls]['query']);
    }

    // On the first day of Google's reading, the feed's rows from before (no calendar) are no reason to read again.
    public function test_12_the_feeds_rows_from_before_the_first_read_dont_start_another_full_read(): void
    {
        DB::table('calendar_events')->insert(['uid' => 'rig-1', 'event_key' => CalendarEvent::keyFor('rig-1', null), 'starts_at' => '2026-12-03 00:00:00',
            'ends_at' => '2026-12-04 00:00:00', 'all_day' => true, 'summary' => 'Acme Awards rig', 'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
        $g = FakeCalendar::install();
        $g->calendar('crew@group.calendar.google.com', 'Acme crew', false, 'writer');
        CalendarSource::query()->create(['kind' => 'api', 'google_calendar_id' => 'crew@group.calendar.google.com', 'name' => 'Acme crew', 'selected' => true]);
        $g->allDay(self::ME, 'Acme Expo build', '2026-12-10');
        $g->allDay(self::ME, 'Acme Gala', '2026-12-12');
        $g->failNext(500, 'calendars/crew', 50); // the crew calendar doesn't answer: the feed's row stays a while
        $this->run_();
        $this->later();
        $this->assertNotNull($this->primary()->sync_token);
        $this->assertSame(1, CalendarEvent::query()->whereNull('source_id')->count());
        $this->run_();

        $this->assertSame(0, AuditEvent::query()->where('action', 'calendar.sync_reset')->count());
        $this->assertArrayHasKey('syncToken', collect($this->eventsCalls($g))->filter(fn ($r) => str_contains($r['path'], rawurlencode(self::ME)) || str_contains($r['path'], self::ME))->last()['query']);
    }

    // 12
    public function test_12_a_410_reads_everything_again_keeps_links_and_marks_only_what_went_meanwhile_gone(): void
    {
        $g = FakeCalendar::install();
        $rig = $g->timed(self::ME, 'Acme Awards rig', '2026-12-03 08:00', '2026-12-03 18:00');
        $expo = $g->timed(self::ME, 'Acme Expo build', '2026-12-10 08:00', '2026-12-10 18:00');
        $this->run_();
        $job = WorkJob::query()->create(['title' => 'Acme Awards', 'starts_on' => '2026-12-03', 'ends_on' => '2026-12-03']);
        $key = CalendarEvent::keyFor($rig['iCalUID'], null);
        $link = CalendarJobLink::query()->create(['event_key' => $key, 'event_uid' => $rig['iCalUID'], 'event_starts_at' => '2026-12-03 08:00:00',
            'summary' => 'Acme Awards rig', 'work_job_id' => $job->id, 'linked_by' => 'you']);

        $this->later();
        $g->forget(self::ME, $expo['id']); // deleted long enough ago that Google no longer lists it
        $g->expireTokens();
        $result = $this->run_();

        $this->assertTrue($result['ok'], $result['message']);
        $calls = $this->eventsCalls($g);
        $this->assertArrayHasKey('syncToken', $calls[count($calls) - 2]['query'], 'Tried the token first');
        $this->assertArrayHasKey('timeMin', $calls[count($calls) - 1]['query'], 'Then read everything again');
        $this->assertSame(1, AuditEvent::query()->where('action', 'calendar.sync_reset')->count());
        $this->assertSame(['Acme Awards rig'], CalendarEvent::query()->pluck('summary')->all());
        $this->assertSame($key, $link->fresh()->event_key, 'The link stays: the keys don’t change');
        $this->assertSame($job->id, $link->fresh()->work_job_id);
        $gone = CalendarEventVersion::query()->where('event_key', CalendarEvent::keyFor($expo['iCalUID'], null))->sole();
        $this->assertSame('gone', $gone->missing_why);
        $this->assertSame(0, CalendarEventVersion::query()->where('event_key', $key)->whereNotNull('missing_since')->count(), 'Nothing else');
        $this->assertNotNull($this->primary()->sync_token);
    }

    // 13
    public function test_13_too_many_requests_waits_then_carries_on_and_after_four_stops_keeping_the_token(): void
    {
        $g = FakeCalendar::install();
        $g->timed(self::ME, 'Acme Awards rig', '2026-12-03 08:00', '2026-12-03 18:00');
        $this->run_();
        $token = $this->primary()->sync_token;

        $this->later();
        $g->timed(self::ME, 'Acme Expo build', '2026-12-10 08:00', '2026-12-10 18:00');
        $g->failNext(429, 'calendars/', 2);
        $this->assertTrue($this->run_()['ok']);
        Sleep::assertSequence([Sleep::for(1)->second(), Sleep::for(2)->seconds()]);
        $this->assertSame(2, CalendarEvent::query()->count());

        $this->later();
        $token = $this->primary()->sync_token;
        $g->timed(self::ME, 'Acme Gala', '2026-12-12 08:00', '2026-12-12 18:00');
        $g->failNext(429, 'calendars/', 4);
        $result = $this->run_();
        $this->assertFalse($result['ok']);
        $this->assertSame(CalendarReader::SLOW, $result['message']);
        $this->assertSame($token, $this->primary()->sync_token, 'The token is kept');
        $this->assertSame(CalendarReader::SLOW, $this->primary()->last_error);
        $this->assertSame(2, CalendarEvent::query()->count());

        $this->later();
        $this->assertTrue($this->run_()['ok']);
        $calls = $this->eventsCalls($g);
        $this->assertSame($token, $calls[array_key_last($calls)]['query']['syncToken'], 'The next run sends the same token');
        $this->assertSame(3, CalendarEvent::query()->count());
        $this->assertNull($this->primary()->last_error);
    }

    // 14
    public function test_14_a_page_that_fails_keeps_the_old_token_and_the_run_again_adds_no_versions_twice(): void
    {
        $g = FakeCalendar::install();
        foreach (range(1, 3) as $i) {
            $g->timed(self::ME, "Acme rig {$i}", "2026-12-0{$i} 08:00", "2026-12-0{$i} 18:00");
        }
        $this->run_();
        $token = $this->primary()->sync_token;
        $ids = CalendarEvent::query()->orderBy('id')->pluck('google_id')->all();

        $this->later();
        $g->pageSize = 2;
        foreach ($ids as $n => $id) {
            $g->change(self::ME, $id, ['summary' => 'Acme rig moved '.$n]);
        }
        $failed = false;
        $g->before = function ($request, $path) use ($g, &$failed) {
            if (! $failed && str_contains($request->url(), 'pageToken=')) {
                $failed = true;
                $g->failNext(503, 'calendars/', 3);
            }
        };
        $result = $this->run_();

        $this->assertFalse($result['ok']);
        $this->assertSame(CalendarReader::NO_ANSWER, $result['message']);
        $this->assertSame($token, $this->primary()->sync_token, 'Not moved on');
        $this->assertSame(2, CalendarEvent::query()->where('summary', 'like', 'Acme rig moved%')->count(), 'Page 1 kept');
        $this->assertSame(5, CalendarEventVersion::query()->count());

        $this->later();
        $this->assertTrue($this->run_()['ok']);
        $this->assertSame(3, CalendarEvent::query()->where('summary', 'like', 'Acme rig moved%')->count());
        $this->assertSame(6, CalendarEventVersion::query()->count(), 'Page 1 read again adds no version twice');
        $this->assertSame(3, CalendarEvent::query()->count());
    }

    // 15
    public function test_15_two_runs_at_once_the_second_and_sync_now_say_its_busy_and_write_nothing(): void
    {
        $g = FakeCalendar::install();
        $g->timed(self::ME, 'Acme Awards rig', '2026-12-03 08:00', '2026-12-03 18:00');
        $lock = Cache::lock(CalendarReader::LOCK, CalendarReader::LOCK_SECONDS);
        $this->assertTrue($lock->get());

        $result = $this->run_();
        $this->assertTrue($result['busy']);
        $this->assertSame(CalendarReader::BUSY, $result['message']);
        $this->assertSame(0, $g->googleCalls(), 'Nothing asked of Google');
        $this->assertSame(0, CalendarEvent::query()->count());

        $this->actingAs(User::factory()->create(['name' => 'Alex Smith']));
        $this->post('/settings/calendar/sync')->assertSessionHas('error', CalendarReader::BUSY);

        // The feed's load() holds the same lock.
        try {
            app(CalendarSync::class)->load("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nEND:VCALENDAR\r\n");
            $this->fail('The feed waits its turn');
        } catch (FeedBusy $e) {
            $this->assertSame(CalendarReader::BUSY, $e->getMessage());
        }

        $lock->release();
        $this->assertTrue($this->run_()['ok']);
        $this->assertSame(1, CalendarEvent::query()->count());
    }

    // 15a
    public function test_15a_the_schedule_only_queues_one_read_and_a_run_stops_between_pages_after_45_seconds(): void
    {
        $g = FakeCalendar::install();
        Queue::fake();
        $this->artisan('ledger:sync-calendar')->expectsOutputToContain('Calendar check queued')->assertSuccessful();
        $this->artisan('ledger:sync-calendar')->assertSuccessful();
        $this->assertSame([], $g->requests, 'No Google request from the scheduler');
        Queue::assertPushed(SyncCalendar::class, 1); // the second waits behind the first (unique)

        foreach (range(1, 3) as $i) {
            $g->timed(self::ME, "Acme rig {$i}", "2026-12-0{$i} 08:00", "2026-12-0{$i} 18:00");
        }
        (new SyncCalendar)->handle();
        $token = $this->primary()->sync_token;

        $this->later();
        $g->pageSize = 1;
        foreach (CalendarEvent::query()->pluck('google_id') as $n => $id) {
            $g->change(self::ME, $id, ['summary' => 'Acme rig moved '.$n]);
        }
        $g->before = function ($request, $path) {
            if (str_starts_with($path, 'calendars/')) {
                Carbon::setTestNow(Carbon::now()->addSeconds(50)); // page 1 took 50 seconds
            }
        };
        $pages = count($this->eventsCalls($g));
        (new SyncCalendar)->handle();

        $this->assertSame($pages + 1, count($this->eventsCalls($g)), 'Stopped before page 2');
        $this->assertSame($token, $this->primary()->sync_token, 'The old token is kept: read again next time');
        $this->assertSame(1, CalendarEvent::query()->where('summary', 'like', 'Acme rig moved%')->count());
        // What follows a run is queued on "reads", never done here: Expend's own calendar is written by its own job.
        Queue::assertPushedOn('reads', WriteOwnCalendar::class);
        $this->assertSame([], $g->writes, 'Nothing written to Google by the read itself');
    }

    // 15b
    public function test_15b_sync_now_answers_within_its_20_seconds_and_queues_the_rest(): void
    {
        $g = FakeCalendar::install();
        $this->actingAs(User::factory()->create(['name' => 'Alex Smith']));
        $g->pageSize = 1;
        foreach (range(1, 3) as $i) {
            $g->timed(self::ME, "Acme rig {$i}", "2026-12-0{$i} 08:00", "2026-12-0{$i} 18:00");
        }
        $g->before = function ($request, $path) {
            if (str_starts_with($path, 'calendars/')) {
                Carbon::setTestNow(Carbon::now()->addSeconds(12));
            }
        };
        Queue::fake();

        $this->post('/settings/calendar/sync')->assertSessionHas('success', 'Started checking your calendar; the rest follows in a minute.');

        $this->assertSame(2, count($this->eventsCalls($g)), 'Two pages in 20 seconds');
        Queue::assertPushed(SyncCalendar::class, fn (SyncCalendar $job) => $job->trigger === 'button');
        $this->assertNotNull($this->primary()->full_page_token, 'The first read carries on from its page');
        $this->assertSame(2, CalendarEvent::query()->count());

        $g->before = null;
        (new SyncCalendar('button'))->handle();
        $this->assertSame(3, CalendarEvent::query()->count());
        $this->assertNull($this->primary()->full_page_token);

        $this->post('/settings/calendar/sync')->assertSessionHas('success', 'Calendar checked: nothing changed.');
        $g->timed(self::ME, 'Acme Gala', '2026-12-12 08:00', '2026-12-12 18:00');
        $this->post('/settings/calendar/sync')->assertSessionHas('success', 'Calendar checked: 1 change. To look for jobs in it, press Find jobs now in the job finder.');
        Queue::assertPushed(FindJobs::class);
    }

    // 15c
    public function test_15c_one_entry_stored_twice_is_left_once_and_an_item_repeated_on_a_page_is_written_once(): void
    {
        $g = FakeCalendar::install();
        $rig = $g->timed(self::ME, 'Acme Awards rig', '2026-12-03 08:00', '2026-12-03 18:00');
        $key = CalendarEvent::keyFor($rig['iCalUID'], null);
        // Old feed data: the same key twice (there's no unique index on event_key).
        foreach ([1, 2] as $n) {
            DB::table('calendar_events')->insert(['uid' => $rig['iCalUID'], 'recurrence_id' => null, 'event_key' => $key, 'starts_at' => '2026-12-03 08:00:00',
                'ends_at' => '2026-12-03 18:00:00', 'all_day' => false, 'summary' => 'Acme Awards rig (feed '.$n.')', 'created_at' => now(), 'updated_at' => now()]);
        }
        $lowest = (int) DB::table('calendar_events')->min('id');

        $this->run_();
        $this->assertSame([$lowest], CalendarEvent::query()->where('event_key', $key)->pluck('id')->all(), 'The lowest id kept, updated');
        $this->assertSame('Acme Awards rig', CalendarEvent::query()->sole()->summary);

        // Google repeats one item on a page: one row.
        $this->later();
        $page = ['items' => [$rig, ['summary' => 'Acme Awards rig (again)'] + $rig], 'nextSyncToken' => 'sync999'];
        $g->script[self::ME] = [$page];
        $this->run_('button');
        $this->assertSame(1, CalendarEvent::query()->where('event_key', $key)->count());
        $this->assertSame('Acme Awards rig (again)', CalendarEvent::query()->sole()->summary, 'The last one on the page wins');
    }

    // 9
    public function test_9_the_feed_and_google_give_the_same_keys_and_a_link_made_from_the_feed_keeps_its_job(): void
    {
        Carbon::setTestNow(CarbonImmutable::parse('2026-09-01 10:00:00'));
        $ics = file_get_contents(base_path('tests/fixtures/calendar/paired.ics'));
        app(CalendarSync::class)->load($ics);
        $feed = CalendarEvent::query()->get()->mapWithKeys(fn (CalendarEvent $e) => [$e->event_key => [$e->getRawOriginal('starts_at'), (bool) $e->all_day]])->sortKeys()->all();
        $this->assertCount(10, $feed, 'Two one-offs, four of the weekly show, three warehouse days and the invitation');

        // A link made while the feed was read: the moved October show (its original start is its key).
        $moved = CalendarEvent::query()->where('starts_at', '2026-10-14 09:00:00')->sole();
        $job = WorkJob::query()->create(['title' => 'Acme weekly show', 'starts_on' => '2026-10-14', 'ends_on' => '2026-10-14']);
        $link = CalendarJobLink::query()->create(['event_key' => $moved->event_key, 'event_uid' => $moved->uid, 'event_starts_at' => '2026-10-14 09:00:00',
            'summary' => $moved->summary, 'work_job_id' => $job->id, 'linked_by' => 'you']);

        $g = FakeCalendar::install();
        $g->script[self::ME] = [
            json_decode(file_get_contents(base_path('tests/fixtures/calendar/paired-api-page1.json')), true),
            json_decode(file_get_contents(base_path('tests/fixtures/calendar/paired-api-page2.json')), true),
        ];
        $this->later(5);
        $result = $this->run_();

        $this->assertTrue($result['ok'], $result['message']);
        $api = CalendarEvent::query()->get()->mapWithKeys(fn (CalendarEvent $e) => [$e->event_key => [$e->getRawOriginal('starts_at'), (bool) $e->all_day]])->sortKeys()->all();
        $this->assertSame($feed, $api, 'The same keys, starts and all-day both ways');
        $this->assertSame(10, CalendarEvent::query()->where('source_id', $this->primary()->id)->count(), 'Every row is Google’s now');
        $this->assertSame('CPDAlvWDx70CEPDAlvWDx70CGAU=', $this->primary()->sync_token);
        $this->assertSame($moved->event_key, $link->fresh()->event_key);
        $this->assertSame($job->id, $link->fresh()->work_job_id, 'The link keeps its job');
        $this->assertSame(0, AuditEvent::query()->where('action', 'calendar.link_rekeyed')->count());
        $invite = CalendarEvent::query()->where('summary', 'Acme production meeting')->sole();
        $this->assertSame('accepted', $invite->my_response);
        $this->assertSame('acme-events.example.test', $invite->organiser_domain);
        $this->assertSame(0, CalendarEventVersion::query()->whereNotNull('missing_since')->count(), 'Nothing went missing in the switch');
    }

    // 9: a feed entry with no UID (keyed by a hash of its start and title) keeps your link when Google reads it.
    public function test_9_a_link_to_a_feed_entry_with_no_uid_keeps_its_job_and_stays_yours(): void
    {
        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:test\r\nBEGIN:VEVENT\r\nDTSTART:20261203T090000Z\r\nDTEND:20261203T180000Z\r\n"
            ."SUMMARY:Acme warehouse sale crew\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        app(CalendarSync::class)->load($ics);
        $row = CalendarEvent::query()->sole();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $row->uid);
        $job = WorkJob::query()->create(['title' => 'Acme warehouse sale', 'starts_on' => '2026-12-03', 'ends_on' => '2026-12-03']);
        $link = CalendarJobLink::query()->create(['event_key' => $row->event_key, 'event_uid' => $row->uid, 'event_starts_at' => '2026-12-03 09:00:00',
            'summary' => $row->summary, 'work_job_id' => $job->id, 'linked_by' => 'you']);

        $g = FakeCalendar::install();
        $e = $g->timed(self::ME, 'Acme warehouse sale crew', '2026-12-03 09:00', '2026-12-03 18:00', ['iCalUID' => 'sale-1@acme-events.example.test']);
        $this->later(5);
        $this->assertTrue($this->run_()['ok']);

        $link->refresh();
        $this->assertSame(CalendarEvent::keyFor($e['iCalUID'], null), $link->event_key, 'Matched to Google’s entry by its start and title');
        $this->assertSame(['you', $job->id], [$link->linked_by, $link->work_job_id]);
        $this->assertSame(1, CalendarJobLink::query()->count());
        $this->assertSame(1, AuditEvent::query()->where('action', 'calendar.link_rekeyed')->count());
    }

    // 16
    public function test_16_from_gmail_is_kept_with_its_type_and_never_a_possible_job_and_other_types_arent_stored(): void
    {
        $g = FakeCalendar::install();
        $hotel = $g->allDay(self::ME, 'Stay at Acme Hotel Birmingham', '2026-12-03', '2026-12-04', ['eventType' => 'fromGmail']);
        $g->allDay(self::ME, 'Home', '2026-12-05', null, ['eventType' => 'workingLocation']);
        $g->allDay(self::ME, 'Alex Smith’s birthday', '2026-12-06', null, ['eventType' => 'birthday']);
        $g->timed(self::ME, 'Focus', '2026-12-07 09:00', '2026-12-07 11:00', ['eventType' => 'focusTime']);

        $this->run_();

        $this->assertSame(['Stay at Acme Hotel Birmingham'], CalendarEvent::query()->pluck('summary')->all());
        $row = CalendarEvent::query()->sole();
        $this->assertSame('fromGmail', $row->event_type);
        $this->assertTrue($row->isFromGmail());
        $this->assertSame(0, app(JobFinder::class)->workScore($row), 'Never work');

        $this->artisan('ledger:find-jobs', ['--no-ai' => true])->assertSuccessful();
        $this->assertSame(0, JobCandidate::query()->count(), 'Never a possible job');

        // A stored entry that becomes another type is removed quietly.
        $this->later();
        $g->change(self::ME, $hotel['id'], ['eventType' => 'outOfOffice']);
        $this->run_();
        $this->assertSame(0, CalendarEvent::query()->count());
        $this->assertSame('source', CalendarEventVersion::query()->sole()->missing_why, 'Never a finding');
    }

    // 17
    public function test_17_guests_give_domains_only_and_your_reply_comes_from_you(): void
    {
        $g = FakeCalendar::install();
        // The title and place are your own words, kept as you wrote them (an address there is masked wherever they're
        // shown to the AI or the assistant: CalendarPrivacyTest); guests' addresses are never kept at all.
        $g->timed(self::ME, 'Acme production meeting', '2026-12-03 13:00', '2026-12-03 14:00', [
            'location' => 'Acme Studios',
            'description' => '<p>Dial in: <a href="mailto:producer@acme-events.example.test">producer@acme-events.example.test</a></p>',
            'organizer' => ['email' => 'producer@acme-events.example.test', 'displayName' => 'Acme Producer'],
            'attendees' => [
                ['email' => self::ME, 'self' => true, 'responseStatus' => 'tentative'],
                ['email' => 'producer@acme-events.example.test', 'organizer' => true, 'responseStatus' => 'accepted'],
                ['email' => 'crew@lighting.example.test', 'responseStatus' => 'needsAction'],
                ['email' => 'acme.events.crew.example.test@gmail.com', 'responseStatus' => 'accepted'],
                ['email' => 'colleague@example.test', 'responseStatus' => 'accepted'],
                ['email' => 'room-1@resource.calendar.google.com', 'resource' => true, 'responseStatus' => 'accepted'],
            ],
        ]);

        $this->run_();

        $row = CalendarEvent::query()->sole();
        $this->assertSame('tentative', $row->my_response);
        $this->assertSame('acme-events.example.test', $row->organiser_domain);
        $this->assertFalse($row->organiser_self);
        $this->assertEqualsCanonicalizing(['acme-events.example.test', 'lighting.example.test'], $row->guest_domains, 'Not you, free mail, your own domain or a room');
        foreach ([DB::table('calendar_events')->get(), DB::table('calendar_event_versions')->get()] as $rows) {
            foreach ($rows as $r) {
                // The UID is the entry's iCal id (…@google.com, as in the feed): the key rests on it, and it's no address.
                foreach (array_diff_key((array) $r, ['uid' => true]) as $column => $value) {
                    $this->assertStringNotContainsString('@', (string) $value, "No address kept in {$column}");
                }
            }
        }
        $this->assertStringContainsString('[email]', (string) $row->description);
    }

    // 18
    public function test_18_expends_own_calendar_is_never_read_and_its_copies_elsewhere_are_left_out(): void
    {
        $g = FakeCalendar::install();
        Setting::put('own_calendar_id', 'expend1@group.calendar.google.com');
        $g->calendar('expend1@group.calendar.google.com', 'Expend', false, 'owner');
        $g->timed('expend1@group.calendar.google.com', 'Acme Awards rig (job)', '2026-12-03 08:00', '2026-12-03 18:00');
        $g->timed(self::ME, 'Acme Awards rig (job)', '2026-12-03 08:00', '2026-12-03 18:00', ['extendedProperties' => ['private' => ['expend' => '1', 'expendKey' => 'job:1']]]);
        $g->timed(self::ME, 'Acme Awards rig', '2026-12-03 08:00', '2026-12-03 18:00');

        $this->run_();

        $this->assertSame(0, CalendarSource::query()->where('google_calendar_id', 'expend1@group.calendar.google.com')->count());
        $this->assertSame(['Acme Awards rig'], CalendarEvent::query()->pluck('summary')->all());
        $this->assertSame([], array_values(array_filter($g->requests, fn ($r) => str_contains($r['path'], 'expend1'))), 'Never asked for');
    }

    // 19
    public function test_19_the_list_ticks_only_your_main_calendar_and_unticking_or_losing_one_removes_its_rows_quietly(): void
    {
        $g = FakeCalendar::install();
        $g->calendar('crew@group.calendar.google.com', 'Acme crew', false, 'writer');
        $g->calendar('busy@group.calendar.google.com', 'Someone’s busy times', false, 'freeBusyReader');
        $g->calendar('en.uk#holiday@group.v.calendar.google.com', 'Holidays in the UK', false, 'reader');
        $g->timed(self::ME, 'Acme Awards rig', '2026-12-03 08:00', '2026-12-03 18:00');
        $g->timed('crew@group.calendar.google.com', 'Acme crew call', '2026-12-04 08:00', '2026-12-04 18:00');

        $this->run_();

        $this->assertEqualsCanonicalizing([self::ME, 'crew@group.calendar.google.com'], CalendarSource::query()->api()->pluck('google_calendar_id')->all());
        $this->assertTrue($this->primary()->selected);
        $crew = CalendarSource::query()->where('google_calendar_id', 'crew@group.calendar.google.com')->sole();
        $this->assertFalse($crew->selected, 'Others start unticked');
        $this->assertSame('Acme crew', $crew->name);
        $this->assertSame(['Acme Awards rig'], CalendarEvent::query()->pluck('summary')->all());
        $this->assertSame(1, AuditEvent::query()->where('action', 'calendar.source_added')->where('after->name', 'Acme crew')->count());

        // Ticked: read on the next run.
        $crew->update(['selected' => true]);
        $this->later();
        $this->run_('button');
        $this->assertEqualsCanonicalizing(['Acme Awards rig', 'Acme crew call'], CalendarEvent::query()->pluck('summary')->all());

        // Unticked: its rows go, as "source" (no finding).
        $crew->update(['selected' => false]);
        $this->later();
        $this->run_('button');
        $this->assertSame(['Acme Awards rig'], CalendarEvent::query()->pluck('summary')->all());
        $this->assertSame('source', CalendarEventVersion::query()->where('summary', 'Acme crew call')->sole()->missing_why);

        // Gone from your Google account: unticked, its rows removed.
        $crew->update(['selected' => true]);
        $this->later();
        $this->run_('button');
        $this->assertSame(2, CalendarEvent::query()->count());
        $g->dropCalendar('crew@group.calendar.google.com');
        $this->later();
        $this->run_('button');
        $this->assertSame(['Acme Awards rig'], CalendarEvent::query()->pluck('summary')->all());
        $crew->refresh();
        $this->assertFalse($crew->selected);
        $this->assertSame(CalendarReader::GONE, $crew->last_error);
        $this->assertSame('source', CalendarEventVersion::query()->where('summary', 'Acme crew call')->whereNull('superseded_at')->sole()->missing_why);
        $this->assertSame(1, AuditEvent::query()->where('action', 'calendar.source_removed')->count());
    }

    // 19, without permission to see the list
    public function test_19_without_the_list_only_your_main_calendar_is_read(): void
    {
        $g = FakeCalendar::install([GmailClient::SCOPE, CalendarApi::EVENTS]);
        $g->timed(self::ME, 'Acme Awards rig', '2026-12-03 08:00', '2026-12-03 18:00');

        $this->run_();

        $source = CalendarSource::query()->api()->sole();
        $this->assertSame('primary', $source->google_calendar_id);
        $this->assertSame(CalendarSource::PRIMARY_NAME, $source->name);
        $this->assertTrue($source->selected && $source->is_primary);
        $this->assertSame([], $g->requestsTo('calendarList'));
        $this->assertSame(1, CalendarEvent::query()->count());
    }

    // 19: the list alone taken back (reading entries still allowed): only that permission goes and reading carries on.
    public function test_19_losing_only_the_calendar_list_keeps_reading_your_calendars_and_asks_for_the_list_again(): void
    {
        $g = FakeCalendar::install();
        $g->calendar('crew@group.calendar.google.com', 'Acme crew', false, 'writer');
        $g->timed(self::ME, 'Acme Awards rig', '2026-12-03 08:00', '2026-12-03 18:00');
        $this->run_();
        CalendarSource::query()->where('google_calendar_id', 'crew@group.calendar.google.com')->update(['selected' => true]);
        $this->later();
        $g->timed(self::ME, 'Acme Expo build', '2026-12-10 08:00', '2026-12-10 18:00');
        $g->timed('crew@group.calendar.google.com', 'Acme Expo load-in', '2026-12-09 07:00', '2026-12-09 19:00');
        $g->failNext(403, 'users/me/calendarList', 1, 'insufficientPermissions');

        $result = $this->run_('button');

        $this->assertTrue($result['ok'], (string) $result['message']);
        $scopes = (array) Setting::get('google_scopes');
        $this->assertContains(CalendarApi::EVENTS, $scopes, 'Reading entries still works: not taken away');
        $this->assertNotContains(CalendarApi::LIST, $scopes);
        $this->assertSame('api', CalendarReader::mode());
        $this->assertSame(3, CalendarEvent::query()->count(), 'Your main calendar and the ticked crew calendar are still read');

        // The next run doesn't ask for the list again, and Settings asks for that permission.
        $this->later();
        $lists = count($g->requestsTo('calendarList'));
        $this->assertTrue($this->run_('button')['ok']);
        $this->assertCount($lists, $g->requestsTo('calendarList'));
        $this->assertContains(CalendarApi::LIST, GoogleAuth::missing());
    }

    // 20
    public function test_20_one_entry_in_two_ticked_calendars_is_kept_once_your_main_calendars_copy(): void
    {
        $g = FakeCalendar::install();
        $g->calendar('crew@group.calendar.google.com', 'Acme crew', false, 'writer');
        $invite = ['iCalUID' => 'invite-1@acme-events.example.test', 'start' => ['dateTime' => '2026-12-03T13:00:00Z'], 'end' => ['dateTime' => '2026-12-03T14:00:00Z']];
        $g->event('crew@group.calendar.google.com', ['id' => 'crewcopy', 'summary' => 'Production meeting (crew copy)'] + $invite);
        $g->event(self::ME, ['id' => 'mine', 'summary' => 'Production meeting'] + $invite);
        $this->run_();
        CalendarSource::query()->where('google_calendar_id', 'crew@group.calendar.google.com')->update(['selected' => true]);

        $this->later();
        $this->run_('button');

        $row = CalendarEvent::query()->sole();
        $this->assertSame('Production meeting', $row->summary);
        $this->assertSame($this->primary()->id, $row->source_id);
        $this->assertSame(1, Setting::get('calendar_last_result')['twice']);
    }

    // 21
    public function test_21_entries_outside_the_four_years_back_to_one_year_ahead_arent_kept(): void
    {
        $g = FakeCalendar::install();
        $g->timed(self::ME, 'Acme old job', '2021-06-01 08:00', '2021-06-01 18:00');
        $g->timed(self::ME, 'Acme far job', '2028-06-01 08:00', '2028-06-01 18:00');
        $near = $g->timed(self::ME, 'Acme Awards rig', '2026-12-03 08:00', '2026-12-03 18:00');

        $this->run_();
        $this->assertSame(['Acme Awards rig'], CalendarEvent::query()->pluck('summary')->all());

        $this->later();
        $g->change(self::ME, $near['id'], ['start' => ['dateTime' => '2028-12-03T08:00:00Z'], 'end' => ['dateTime' => '2028-12-03T18:00:00Z']]);
        $this->run_();
        $this->assertSame(0, CalendarEvent::query()->count());
        $this->assertSame('window', CalendarEventVersion::query()->sole()->missing_why, 'No finding');
    }

    // 22
    public function test_22_the_feed_is_read_hourly_within_the_15_minute_schedule_and_a_removed_entry_is_gone_after_two_reads(): void
    {
        Setting::put('calendar_ics_url', self::FEED);
        $body = $this->ics($this->vevent('rig-1', '20261203T080000Z', 'Acme Awards rig'), $this->vevent('expo-1', '20261210T080000Z', 'Acme Expo build'));
        Http::fake(['calendar.example.test/*' => function () use (&$body) {
            return Http::response($body);
        }]);
        Queue::fake();

        $this->artisan('ledger:sync-calendar')->expectsOutputToContain('Calendar feed read queued')->assertSuccessful();
        (new SyncCalendar)->handle();
        $this->assertSame(2, CalendarEvent::query()->count());
        $this->assertSame(2, CalendarEventVersion::query()->count());
        $feed = CalendarSource::query()->where('kind', 'ics')->sole();
        $this->assertSame(CalendarSource::FEED_NAME, $feed->name);
        $this->assertSame($feed->id, CalendarEvent::query()->first()->source_id);

        $this->later(15);
        $this->artisan('ledger:sync-calendar')->expectsOutputToContain('read under an hour ago')->assertSuccessful();
        Queue::assertPushed(SyncCalendar::class, 1);

        $this->later(45);
        $body = $this->ics($this->vevent('rig-1', '20261203T080000Z', 'Acme Awards rig'));
        (new SyncCalendar)->handle();
        $gone = CalendarEventVersion::query()->where('summary', 'Acme Expo build')->sole();
        $this->assertSame('gone', $gone->missing_why);
        $this->assertFalse(CalendarVersions::settled($gone->fresh()), 'Not yet: one read');
        $this->later(60);
        (new SyncCalendar)->handle();
        $this->assertTrue(CalendarVersions::settled($gone->fresh()), 'Held across two reads');
        $this->assertSame(2, CalendarEventVersion::query()->count(), 'The same feed again adds nothing');
    }

    // 22a
    public function test_22a_a_feed_repeating_an_entry_keeps_one_row_per_key_and_says_how_many(): void
    {
        Setting::put('calendar_ics_url', self::FEED);
        $nouid = fn () => "BEGIN:VEVENT\r\nDTSTART:20261205T080000Z\r\nDTEND:20261205T180000Z\r\nSUMMARY:Acme load-in\r\nEND:VEVENT\r\n";
        Http::fake(['calendar.example.test/*' => Http::response($this->ics(
            $this->vevent('rig-1', '20261203T080000Z', 'Acme Awards rig'),
            $this->vevent('rig-1', '20261203T080000Z', 'Acme Awards rig (copy)'),
            $nouid(), $nouid(),
        ))]);

        $result = $this->run_('button');

        $this->assertTrue($result['ok'], $result['message']);
        $this->assertSame(2, CalendarEvent::query()->count());
        $this->assertSame(2, CalendarEvent::query()->distinct()->count('event_key'));
        $this->assertSame('Acme Awards rig (copy)', CalendarEvent::query()->where('uid', 'rig-1')->sole()->summary, 'The last one in the feed');
        $this->assertSame(2, Setting::get('calendar_last_result')['repeats']);
        $this->assertStringContainsString('2 entries were in the feed twice and kept once', Setting::get('calendar_last_result')['message']);
    }

    private function ics(string ...$events): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:test\r\n".implode('', $events)."END:VCALENDAR\r\n";
    }

    private function vevent(string $uid, string $start, string $summary): string
    {
        $end = CarbonImmutable::parse($start)->addHours(10)->format('Ymd\THis\Z');

        return "BEGIN:VEVENT\r\nUID:{$uid}\r\nDTSTART:{$start}\r\nDTEND:{$end}\r\nSUMMARY:{$summary}\r\nEND:VEVENT\r\n";
    }
}
