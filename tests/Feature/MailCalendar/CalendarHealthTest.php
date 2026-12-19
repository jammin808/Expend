<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Audit\AuditLog;
use App\Domain\Calendar\CalendarReader;
use App\Domain\Gmail\GmailClient;
use App\Domain\Google\CalendarApi;
use App\Domain\Google\DriveApi;
use App\Domain\Google\GoogleAuth;
use App\Domain\Intel\Cycle\CycleContext;
use App\Domain\Intel\Detectors\Health;
use App\Domain\Intel\FindingDraft;
use App\Models\CalendarSource;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Stage C, Health (design test 62): the calendar read through Google that hasn't worked for two hours says so in
 * words with a link to its settings; Expend's own calendar failing for two hours is its own item; a permission the
 * calendar or Drive needs is asked for only once it matters (lost after you had it, or 14 days after the calendar was
 * first read), never on deploy day.
 */
class CalendarHealthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        Queue::fake();
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-24 10:00:00'));
        Setting::put('job_finder_auto', false);
        $this->actingAs(User::factory()->create(['name' => 'Alex Smith']));
    }

    /** Health's calendar items now, by key. */
    private function health(): array
    {
        return collect((new Health)->detect(new CycleContext))->filter(fn (FindingDraft $d) => in_array($d->key, ['health:calendar', 'health:own_calendar', 'health:calendar_access'], true))
            ->keyBy(fn (FindingDraft $d) => $d->key)->all();
    }

    // 62
    public function test_62_the_calendar_not_read_through_google_for_two_hours_says_so_with_its_settings_link(): void
    {
        $g = FakeCalendar::install();
        $g->timed(FakeCalendar::ACCOUNT, 'Acme Awards rig', '2026-12-03 08:00', '2026-12-03 18:00');
        $this->assertTrue((new CalendarReader)->run()['ok']);
        $this->assertSame('api', CalendarReader::mode());

        Carbon::setTestNow(Carbon::now()->addMinutes(119));
        $this->assertSame([], $this->health(), 'Under two hours: quiet');

        Carbon::setTestNow(Carbon::now()->addMinutes(2));
        $g->failNext(503, 'calendars/', 4);
        (new CalendarReader)->run();
        $item = $this->health()['health:calendar'];
        $this->assertSame('health.calendar', $item->code);
        $this->assertSame('Calendar not updated since 24 Nov, 10:00', $item->title);
        $this->assertStringStartsWith('Expend reads your Google calendar every 15 minutes. ', $item->detail);
        $this->assertStringEndsWith('Check Settings › Integrations › Calendar.', $item->detail);
        $this->assertSame('/settings/integrations#calendar', $item->href);
        $this->assertNull($item->grade, 'About Expend, not your money');
    }

    // 62: the secret address, as before
    public function test_62_the_feed_not_read_for_two_hours_keeps_its_own_words(): void
    {
        Setting::put('calendar_ics_url', 'https://calendar.example.test/private/basic.ics');
        Setting::put('calendar_synced_at', '2026-11-24 07:00');

        $item = $this->health()['health:calendar'];
        $this->assertSame('Calendar not updated since 24 Nov, 07:00', $item->title);
        $this->assertSame('It’s read from your calendar’s secret address every hour, and jobs are found from it. Check the address in Settings › Integrations › Calendar '
            .'still works: calendar apps sometimes issue a new one.', $item->detail);
        $this->assertSame('/settings/integrations#calendar', $item->href);
    }

    // 62
    public function test_62_expends_own_calendar_failing_for_two_hours_is_its_own_item(): void
    {
        Setting::put('own_calendar_on', true);
        Setting::put('own_calendar_result', ['ok' => false, 'at' => now()->toIso8601String(), 'failing_since' => now()->subMinutes(90)->toIso8601String(),
            'message' => 'Google said Expend’s calendar is gone. Switch it on again in Settings › Integrations › Calendar.']);
        $this->assertArrayNotHasKey('health:own_calendar', $this->health(), 'Ninety minutes: quiet');

        Carbon::setTestNow(Carbon::now()->addMinutes(31));
        $item = $this->health()['health:own_calendar'];
        $this->assertSame('health.own_calendar', $item->code);
        $this->assertSame('Expend’s calendar in Google isn’t updating', $item->title);
        $this->assertSame('Google said Expend’s calendar is gone. Switch it on again in Settings › Integrations › Calendar.', $item->detail);
        $this->assertSame('/settings/integrations#calendar', $item->href);

        // Working again, or switched off: quiet.
        Setting::put('own_calendar_on', false);
        $this->assertArrayNotHasKey('health:own_calendar', $this->health());
        Setting::put('own_calendar_on', true);
        Setting::put('own_calendar_result', ['ok' => true, 'at' => now()->toIso8601String()]);
        $this->assertArrayNotHasKey('health:own_calendar', $this->health());
    }

    // 62 (and 5): a missing permission only once it matters
    public function test_62_a_missing_permission_waits_on_deploy_day_and_shows_once_lost_or_after_14_days(): void
    {
        // Deploy day: connected before Stage C (Gmail only), the feed fresh. Nothing.
        FakeCalendar::install([GmailClient::SCOPE]);
        Setting::put('calendar_ics_url', 'https://calendar.example.test/private/basic.ics');
        Setting::put('calendar_synced_at', now()->format('Y-m-d H:i'));
        CalendarSource::feed();
        $this->assertSame('ics', CalendarReader::mode());
        $this->assertSame([], $this->health(), 'Deploy day is quiet');

        // Fourteen days on, still not reconnected: asked for, in words.
        DB::table('calendar_sources')->update(['created_at' => now()->subDays(15)]);
        $item = $this->health()['health:calendar_access'];
        $this->assertSame('Expend can’t read your calendars, see which calendars you have, keep its own Expend calendar or open files attached to calendar entries', $item->title);
        $this->assertSame('Press Reconnect Google in Settings › Integrations and tick every box.', $item->detail);
        $this->assertSame('/settings/integrations#google', $item->href);
        $this->assertSame('health.calendar_access', $item->code, 'Its own code, to-do only (ToDoOnly::CODES)');
        $this->assertArrayNotHasKey('health:calendar', $this->health(), 'The feed is fresh: no stale item');
    }

    // 62: one you had and lost is asked for straight away
    public function test_62_a_permission_you_had_and_lost_is_asked_for_at_once(): void
    {
        FakeCalendar::install([GmailClient::SCOPE, CalendarApi::EVENTS, CalendarApi::LIST, CalendarApi::OWN]);
        CalendarSource::feed();
        AuditLog::record('settings.google_connected', 'Settings', null, ['account' => FakeCalendar::ACCOUNT,
            'granted' => array_map(GoogleAuth::shortName(...), FakeCalendar::ALL_SCOPES), 'missing' => []]);

        $item = $this->health()['health:calendar_access'];
        $this->assertSame('Expend can’t open files attached to calendar entries', $item->title);
        $this->assertSame('/settings/integrations#google', $item->href);

        Setting::put('google_scopes', FakeCalendar::ALL_SCOPES);
        $this->assertArrayNotHasKey('health:calendar_access', $this->health(), 'Reconnected with every box ticked');
        $this->assertContains(DriveApi::READ, FakeCalendar::ALL_SCOPES);
    }
}
