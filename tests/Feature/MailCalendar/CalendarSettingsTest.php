<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Calendar\CalendarReader;
use App\Domain\Calendar\OwnCalendarWriter;
use App\Domain\Gmail\GmailClient;
use App\Domain\Google\CalendarApi;
use App\Jobs\SyncCalendar;
use App\Jobs\WriteOwnCalendar;
use App\Models\AuditEvent;
use App\Models\CalendarEvent;
use App\Models\CalendarEventVersion;
use App\Models\CalendarSource;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Stage C screens (design tests 60 and 61, section 13): Settings › Integrations › Calendar for each way Expend reads
 * your calendar, the calendars you tick, Sync now, the secret address kept as the fallback, Expend's own calendar
 * (switch and removal after the sheet), and Settings › Ledger's pointer line. The new screens use the sheet, never the
 * browser's own pop-ups.
 */
class CalendarSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const ME = FakeCalendar::ACCOUNT;

    private const CREW = 'crew1@group.calendar.google.com';

    private const VENUE = 'venue1@group.calendar.google.com';

    private const FEED = 'https://calendar.example.test/private/basic.ics';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        Queue::fake();
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-24 10:00:00'));
        Setting::put('google_client_id', 'abc.apps.googleusercontent.com');
        Setting::put('google_client_secret', 'shh');
        Setting::put('job_finder_auto', false);
        $this->actingAs(User::factory()->create(['name' => 'Alex Smith', 'email' => 'alex@example.test']));
    }

    private function props(string $page = '/settings/integrations'): array
    {
        return json_decode(json_encode($this->get($page)->assertOk()->viewData('page')['props']), true);
    }

    /** Your main calendar with one entry, a crew calendar with one, and a venue's calendar you can only read. */
    private function connected(): FakeCalendar
    {
        $g = FakeCalendar::install();
        $g->calendar(self::CREW, 'Crew')->calendar(self::VENUE, 'Venue bookings', false, 'reader');
        $g->timed(self::ME, 'Acme Awards rig', '2026-12-03 08:00', '2026-12-03 18:00');
        $g->timed(self::CREW, 'Acme Expo load-in', '2026-12-08 07:00', '2026-12-08 19:00');
        $this->read();

        return $g;
    }

    private function read(): void
    {
        $result = (new CalendarReader)->run('schedule', CalendarReader::BUDGET);
        $this->assertTrue($result['ok'], (string) $result['message']);
    }

    private function source(string $googleId): CalendarSource
    {
        return CalendarSource::query()->where('google_calendar_id', $googleId)->firstOrFail();
    }

    private function feed(): void
    {
        Setting::put('calendar_ics_url', self::FEED);
        Http::fake(['calendar.example.test/*' => Http::response("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:test\r\nBEGIN:VEVENT\r\nUID:feed-1\r\n"
            ."DTSTART:20261203T080000Z\r\nDTEND:20261203T180000Z\r\nSUMMARY:Acme Awards rig\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n")]);
    }

    private function code(string $path): string
    {
        return preg_replace('/\s+/', ' ', (string) file_get_contents(resource_path("js/{$path}")));
    }

    // 60: the props, one way of reading at a time

    public function test_60_reading_from_google_shows_the_calendars_the_permissions_and_expends_own_calendar(): void
    {
        $this->connected();
        Carbon::setTestNow(Carbon::now()->addMinutes(5));

        $props = $this->props();

        $google = $props['google'];
        $this->assertTrue($google['connected']);
        $this->assertSame('Reconnect Google', $google['button']);
        $this->assertFalse($google['banner']);
        $this->assertSame([
            ['key' => 'gmail.modify', 'words' => 'Read your email and add its own labels and drafts', 'allowed' => true],
            ['key' => 'calendar.events', 'words' => 'Read your calendars', 'allowed' => true],
            ['key' => 'calendar.calendarlist.readonly', 'words' => 'See which calendars you have', 'allowed' => true],
            ['key' => 'calendar.app.created', 'words' => 'Keep its own “Expend” calendar', 'allowed' => true],
            ['key' => 'drive.readonly', 'words' => 'Open files attached to calendar entries, such as call sheets', 'allowed' => true],
        ], $google['scopes']);
        $this->assertFalse($google['switches'], 'Everything allowed and working: no words about switching the APIs on');

        $calendar = $props['calendar'];
        $this->assertSame('api', $calendar['mode']);
        $this->assertSame(1, $calendar['entries'], 'Only the ticked (main) calendar is read at first');
        $this->assertSame('10:00', $calendar['checked']);
        $this->assertNull($calendar['trouble']);
        $this->assertTrue($calendar['can_list']);
        $this->assertSame([
            ['name' => self::ME, 'primary' => true, 'selected' => true, 'read_only' => false],
            ['name' => 'Crew', 'primary' => false, 'selected' => false, 'read_only' => false],
            ['name' => 'Venue bookings', 'primary' => false, 'selected' => false, 'read_only' => true],
        ], array_map(fn (array $s) => array_diff_key($s, ['id' => true]), $calendar['sources']), 'Main first, then by name');
        $this->assertSame(['allowed' => true, 'fetched' => 0, 'not_shared' => 0, 'error' => null], $calendar['files']);
        $this->assertSame(['on' => true, 'allowed' => true, 'exists' => false, 'ok' => true, 'connected' => true,
            'words' => 'Expend makes its calendar in Google within the next 15 minutes.'], $calendar['own']);
        $this->assertSame('Expend reads your Google calendar every 15 minutes, only what changed. It never changes your entries.', $calendar['first_line']);
        $this->assertSame('Reconnect Google', $calendar['button']);
        $this->assertFalse($calendar['feed_saved']);
        $this->assertStringNotContainsString('calendar.example.test', json_encode($props), 'No secret address on the page');
    }

    public function test_60_the_secret_address_alone_reads_hourly_and_nothing_says_google_is_missing_anything_alarming(): void
    {
        $this->feed();
        $this->assertSame('ics', CalendarReader::mode());

        $props = $this->props();

        $this->assertFalse($props['google']['connected']);
        $this->assertSame('Connect Google', $props['google']['button']);
        $this->assertFalse($props['google']['banner'], 'No banner before any connection');
        $this->assertSame([false, false, false, false, false], array_column($props['google']['scopes'], 'allowed'));
        $this->assertTrue($props['google']['switches'], 'Not connected yet: the words on the two API switches stay');
        $calendar = $props['calendar'];
        $this->assertSame('ics', $calendar['mode']);
        $this->assertTrue($calendar['feed_saved']);
        $this->assertFalse($calendar['can_list']);
        $this->assertSame([], $calendar['sources']);
        $this->assertFalse($calendar['files']['allowed']);
        $this->assertSame(['on' => true, 'allowed' => false, 'exists' => false, 'ok' => true, 'connected' => false,
            'words' => 'Waits for Google: press Connect Google and tick “Keep its own Expend calendar”.'], $calendar['own']);
        // Never connected: the words name the button you see (Connect Google), not Reconnect Google.
        $this->assertSame('Expend reads your calendar’s secret address every hour. Press Connect Google to read it directly: it then sees cancellations and your replies too.', $calendar['first_line']);
        $this->assertSame('Connect Google', $calendar['button']);
        $this->assertStringNotContainsString(self::FEED, json_encode($props));

        // Sync now reads the address (the route kept its name).
        $this->from('/settings/integrations')->post(route('calendar.sync'))->assertRedirect('/settings/integrations')
            ->assertSessionHas('success', fn (string $words) => str_contains($words, 'To look for jobs in it, press Find jobs now in the job finder.'));
        $this->assertSame(1, CalendarEvent::query()->count());
        $this->assertSame('10:00', $this->props()['calendar']['checked']);
    }

    public function test_60_not_connected_at_all_says_how_to_start_and_sync_now_says_the_same(): void
    {
        $props = $this->props();

        $this->assertSame('off', $props['calendar']['mode']);
        $this->assertSame(0, $props['calendar']['entries']);
        $this->assertNull($props['calendar']['checked']);
        $this->assertSame('Not connected. Press Connect Google, or paste your calendar’s secret address below.', $props['calendar']['first_line']);
        $this->assertFalse($props['calendar']['feed_saved']);

        $this->from('/settings/integrations')->post('/settings/calendar/sync')->assertRedirect('/settings/integrations')
            ->assertSessionHas('error', 'Not connected. Press Connect Google, or paste your calendar’s secret address in Settings › Integrations › Calendar.');
        $this->assertTrue($props['calendar']['configured']);
        $this->assertSame('Waits for Google: press Connect Google and tick “Keep its own Expend calendar”.', $props['calendar']['own']['words']);

        // Before the Google sign-in is set up there's no button to press: the words say where to set it up.
        Setting::put('google_client_id', null);
        $props = $this->props();
        $this->assertFalse($props['calendar']['configured']);
        $this->assertSame('Not connected. Set up the Google sign-in under Gmail, then press Connect Google, or paste your calendar’s secret address below.',
            $props['calendar']['first_line']);
        $this->assertSame(OwnCalendarWriter::NOT_SET_UP, $props['calendar']['own']['words']);
        $this->assertTrue($props['calendar']['own']['on'], 'The switch keeps its default; nothing is written until Google allows it');
    }

    public function test_60_a_failed_read_shows_its_words_instead_of_the_count(): void
    {
        Setting::put('calendar_last_result', ['ok' => false, 'mode' => 'api', 'message' => 'Google didn’t answer. Expend tries again in 15 minutes.', 'at' => now()->toIso8601String()]);
        Setting::put('calendar_synced_at', '2026-11-20 09:05');

        $calendar = $this->props()['calendar'];

        $this->assertSame('Google didn’t answer. Expend tries again in 15 minutes.', $calendar['trouble']);
        $this->assertSame('20 Nov, 09:05', $calendar['checked']);
    }

    public function test_60_sync_now_moves_the_checked_time_even_when_nothing_changed(): void
    {
        $this->connected();
        $this->assertSame('10:00', $this->props()['calendar']['checked']);

        Carbon::setTestNow(CarbonImmutable::parse('2026-11-24 10:40:00'));
        $this->from('/settings/integrations')->post('/settings/calendar/sync')
            ->assertSessionHas('success', 'Calendar checked: nothing changed.');

        $this->assertSame('10:40', $this->props()['calendar']['checked']);
        $this->assertSame('10:40', CarbonImmutable::parse(data_get(Setting::get('calendar_last_result'), 'at'))->format('H:i'));

        // The schedule still writes an unchanged result only now and then.
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-24 10:55:00'));
        $this->read();
        $this->assertSame('10:40', $this->props()['calendar']['checked']);
    }

    public function test_60_sync_now_when_google_doesnt_answer_says_so_and_no_check_is_claimed(): void
    {
        $g = $this->connected();
        Carbon::setTestNow(CarbonImmutable::parse('2026-11-24 10:40:00'));
        $g->down = true;

        $this->from('/settings/integrations')->post('/settings/calendar/sync')->assertRedirect('/settings/integrations')
            ->assertSessionHas('error', CalendarReader::NO_ANSWER)->assertSessionMissing('success');
        Queue::assertNotPushed(SyncCalendar::class);

        $calendar = $this->props()['calendar'];
        $this->assertSame(CalendarReader::NO_ANSWER, $calendar['trouble']);
        $this->assertSame('10:00', $calendar['checked']);

        // Google answers again: the next read clears the trouble.
        $g->down = false;
        $this->from('/settings/integrations')->post('/settings/calendar/sync')->assertSessionHas('success', 'Calendar checked: nothing changed.');
        $this->assertNull($this->props()['calendar']['trouble']);
    }

    // 60: the calendars you tick

    public function test_60_ticking_a_calendar_saves_it_audits_it_and_reads_it_soon(): void
    {
        $this->connected();
        $main = $this->source(self::ME);
        $crew = $this->source(self::CREW);

        $this->from('/settings/integrations')->put('/settings/calendar/calendars', ['selected' => [$main->id, $crew->id]])
            ->assertRedirect('/settings/integrations')
            ->assertSessionHas('success', 'Saved: Expend reads 2 calendars. A newly ticked one is read in the next few minutes.');

        $this->assertTrue($crew->fresh()->selected);
        Queue::assertPushed(SyncCalendar::class);
        $event = AuditEvent::query()->where('action', 'settings.calendar_sources')->sole();
        $this->assertSame(['selected' => [self::ME]], $event->before);
        $this->assertEquals(['ticked' => ['Crew'], 'unticked' => [], 'selected' => 2], $event->after);

        $this->read();
        $this->assertSame(2, CalendarEvent::query()->count(), 'The crew calendar is read');

        // The same ticks again change nothing and audit nothing.
        $this->from('/settings/integrations')->put('/settings/calendar/calendars', ['selected' => [$main->id, $crew->id]])
            ->assertSessionHas('success', 'Nothing changed.');
        $this->assertSame(1, AuditEvent::query()->where('action', 'settings.calendar_sources')->count());
    }

    public function test_60_unticking_takes_its_entries_off_at_once_and_keeps_your_links(): void
    {
        $this->connected();
        $main = $this->source(self::ME);
        $crew = $this->source(self::CREW);
        $crew->update(['selected' => true]);
        $this->read();
        $key = CalendarEvent::query()->where('source_id', $crew->id)->sole()->event_key;
        Queue::fake();

        $this->from('/settings/integrations')->put('/settings/calendar/calendars', ['selected' => [$main->id]])
            ->assertSessionHas('success', 'Saved: Expend stopped reading Crew. Its entries are off the calendar page; your links to jobs are kept.');

        $crew->refresh();
        $this->assertFalse($crew->selected);
        $this->assertNull($crew->sync_token, 'Ticked again later: read in full');
        $this->assertSame(0, CalendarEvent::query()->where('source_id', $crew->id)->count());
        $this->assertSame(1, CalendarEvent::query()->count(), 'Your main calendar stays');
        $this->assertSame('source', CalendarEventVersion::query()->where('event_key', $key)->sole()->missing_why, 'Gone because unticked, not cancelled');
        Queue::assertNotPushed(SyncCalendar::class);
        $this->assertEquals(['ticked' => [], 'unticked' => ['Crew'], 'selected' => 1], AuditEvent::query()->where('action', 'settings.calendar_sources')->sole()->after);

        // Every calendar unticked is refused: Expend would read nothing.
        $this->from('/settings/integrations')->put('/settings/calendar/calendars', ['selected' => []])
            ->assertSessionHasErrors(['selected' => 'Tick at least one calendar.']);
        $this->assertTrue($main->fresh()->selected);
    }

    public function test_60_only_calendars_google_listed_can_be_ticked(): void
    {
        $this->connected();
        $feedSource = CalendarSource::query()->create(['kind' => 'ics', 'name' => 'Secret address', 'selected' => true]);

        $this->from('/settings/integrations')->put('/settings/calendar/calendars', ['selected' => [$feedSource->id]])
            ->assertSessionHasErrors('selected.0');
        $this->from('/settings/integrations')->put('/settings/calendar/calendars', ['selected' => [999999]])
            ->assertSessionHasErrors('selected.0');
        $this->assertSame(0, AuditEvent::query()->where('action', 'settings.calendar_sources')->count());
    }

    // 60: the secret address and Expend's own calendar

    public function test_60_the_secret_address_is_saved_and_removed_and_the_audit_never_holds_it(): void
    {
        $this->from('/settings/integrations')->put('/settings/integrations/calendar', ['calendar_ics_url' => self::FEED])
            ->assertSessionHas('success', 'Saved the secret address: Expend reads it every hour. Press Sync now to read it now.');
        $this->assertSame(self::FEED, Setting::get('calendar_ics_url'));

        $this->from('/settings/integrations')->put('/settings/integrations/calendar', ['calendar_ics_url' => 'not an address'])
            ->assertSessionHasErrors('calendar_ics_url');

        FakeCalendar::install();
        $this->from('/settings/integrations')->put('/settings/integrations/calendar', ['calendar_ics_url' => self::FEED.'?v=2'])
            ->assertSessionHas('success', 'Saved the secret address: Expend uses it only when it can’t read your calendar from Google.');

        $this->from('/settings/integrations')->put('/settings/integrations/calendar', ['clear_calendar' => true])
            ->assertSessionHas('success', 'Removed the saved address.');
        $this->assertNull(Setting::get('calendar_ics_url'));

        $this->from('/settings/integrations')->put('/settings/integrations/calendar', [])->assertSessionHas('success', 'Nothing changed.');
        $events = AuditEvent::query()->where('action', 'settings.calendar_changed')->orderBy('id')->get();
        $this->assertSame([['feed' => 'saved'], ['feed' => 'saved'], ['feed' => 'removed']], $events->pluck('after')->all());
        $this->assertStringNotContainsString('calendar.example.test', $events->toJson());
    }

    public function test_60_the_own_calendar_switch_off_and_on_again(): void
    {
        FakeCalendar::install();

        $this->from('/settings/integrations')->put('/settings/integrations/calendar', ['own_calendar_on' => false])
            ->assertSessionHas('success', 'Off: Expend stopped writing its calendar. What it wrote stays in Google.');
        $this->assertFalse(Setting::get('own_calendar_on'));
        $this->assertSame('Switched off: Expend doesn’t write its calendar. Anything it wrote stays in Google.', $this->props()['calendar']['own']['words']);

        Setting::put('own_calendar_result', ['ok' => false, 'removed' => true, 'message' => OwnCalendarWriter::REMOVED]);
        $this->from('/settings/integrations')->put('/settings/integrations/calendar', ['own_calendar_on' => true])
            ->assertSessionHas('success', 'On: Expend makes its calendar in Google within the next few minutes.');
        $this->assertTrue(Setting::get('own_calendar_on'));
        $this->assertNull(Setting::get('own_calendar_result'), 'The words about last time are gone');
        Queue::assertPushedOn('reads', WriteOwnCalendar::class);
        $this->assertSame([['own_calendar_on' => false], ['own_calendar_on' => true]],
            AuditEvent::query()->where('action', 'settings.calendar_changed')->orderBy('id')->pluck('after')->all());
    }

    public function test_60_switching_on_before_google_allows_it_says_what_to_do_and_queues_nothing(): void
    {
        FakeCalendar::install([GmailClient::SCOPE, CalendarApi::EVENTS, CalendarApi::LIST]);
        Setting::put('own_calendar_on', false);

        $this->from('/settings/integrations')->put('/settings/integrations/calendar', ['own_calendar_on' => true])
            ->assertSessionHas('success', 'On, but Google hasn’t allowed it yet: press Reconnect Google and tick “Keep its own Expend calendar”.');

        Queue::assertNotPushed(WriteOwnCalendar::class);
        $this->assertSame(['on' => true, 'allowed' => false, 'exists' => false, 'ok' => true, 'connected' => true, 'words' => OwnCalendarWriter::NOT_ALLOWED], $this->props()['calendar']['own']);
    }

    public function test_60_removing_the_expend_calendar_after_the_sheet_deletes_only_it(): void
    {
        $g = FakeCalendar::install();
        WorkJob::query()->create(['title' => 'Acme Awards rig', 'starts_on' => '2026-12-03', 'ends_on' => '2026-12-03', 'status' => 'booked']);
        (new OwnCalendarWriter)->run('schedule');
        $own = (string) Setting::get('own_calendar_id');
        $this->assertTrue($this->props()['calendar']['own']['exists']);

        $this->from('/settings/integrations')->delete('/settings/calendar/own')->assertRedirect('/settings/integrations')
            ->assertSessionHas('success', 'Removed the Expend calendar from Google.');

        $this->assertSame(['DELETE', 'calendars/'.$own], [end($g->writes)['method'], end($g->writes)['path']]);
        $this->assertArrayHasKey(self::ME, $g->calendars, 'Your calendar untouched');
        $props = $this->props()['calendar']['own'];
        $this->assertSame([false, false], [$props['on'], $props['exists']]);
        $this->assertSame(1, AuditEvent::query()->where('action', 'calendar.own_deleted')->count());
    }

    public function test_60_after_disconnect_remove_isnt_offered_and_pressing_it_says_why_not_that_google_didnt_answer(): void
    {
        $g = FakeCalendar::install();
        $this->feed();
        $this->read();
        Setting::put('own_calendar_on', true);
        (new OwnCalendarWriter)->run('schedule');
        $own = (string) Setting::get('own_calendar_id');
        $this->assertNotSame('', $own);
        $this->assertTrue($this->props()['calendar']['own']['connected']);

        $this->from('/settings/integrations')->delete('/settings/gmail')->assertRedirect('/settings/integrations')
            ->assertSessionHas('success', 'Disconnected from Google, and Expend’s access taken back there: it no longer reads your Gmail or your Google calendar. '
                .'It reads your calendar’s secret address every hour instead.');
        $props = $this->props()['calendar'];
        $this->assertSame([true, false], [$props['own']['exists'], $props['own']['connected']], 'The Remove button gives way to words');
        $this->assertSame('ics', $props['mode']);
        $writes = count($g->writes);

        $this->from('/settings/integrations')->delete('/settings/calendar/own')->assertRedirect('/settings/integrations')
            ->assertSessionHas('error', 'Expend isn’t connected to Google, so it can’t remove its calendar there. Press Reconnect Google first, '
                .'or delete the “Expend” calendar in Google Calendar yourself.');
        $this->assertSame($own, Setting::get('own_calendar_id'), 'Kept: nothing was removed');
        $this->assertCount($writes, $g->writes, 'Google not asked');
        $this->assertSame(0, AuditEvent::query()->where('action', 'calendar.own_deleted')->count());
    }

    public function test_60_google_calendar_not_switched_on_says_the_secret_address_is_read_meanwhile(): void
    {
        $g = FakeCalendar::install();
        $this->feed();
        $g->failNext(403, 'calendars/', 5, 'accessNotConfigured', 'Google Calendar API has not been used in project 123 before or it is disabled.');

        $this->assertSame('ics', (new CalendarReader)->run('schedule', CalendarReader::BUDGET)['mode'], 'The feed was read meanwhile');

        $calendar = $this->props()['calendar'];
        $this->assertSame('api', $calendar['mode']);
        $this->assertSame('Expend reads your calendar’s secret address every hour until it can read your Google calendar.', $calendar['first_line']);
        $this->assertSame(CalendarReader::SWITCHED_OFF, $calendar['trouble']);
        $this->assertTrue($this->props()['google']['switches'], 'Google said the Calendar API is off: the #google block says where to switch it on');

        // The 15-minute tries in between keep the same words.
        Carbon::setTestNow(Carbon::now()->addMinutes(15));
        (new CalendarReader)->run('schedule', CalendarReader::BUDGET);
        $this->assertSame('Expend reads your calendar’s secret address every hour until it can read your Google calendar.', $this->props()['calendar']['first_line']);
    }

    public function test_60_removing_when_google_refuses_or_is_busy_keeps_it_and_says_so(): void
    {
        $g = FakeCalendar::install();
        WorkJob::query()->create(['title' => 'Acme Awards rig', 'starts_on' => '2026-12-03', 'ends_on' => '2026-12-03', 'status' => 'booked']);
        (new OwnCalendarWriter)->run('schedule');
        $own = (string) Setting::get('own_calendar_id');

        $g->failNext(403, 'calendars/', 1, 'forbidden');
        $this->from('/settings/integrations')->delete('/settings/calendar/own')
            ->assertSessionHas('error', 'Google didn’t let Expend remove its calendar. Press Reconnect Google and tick “Keep its own Expend calendar”, then try again.');
        $this->assertSame($own, Setting::get('own_calendar_id'));

        $g->failNext(500, 'calendars/');
        $g->failNext(500, 'calendars/');
        $g->failNext(500, 'calendars/');
        $this->from('/settings/integrations')->delete('/settings/calendar/own')
            ->assertSessionHas('error', 'Google didn’t answer, so the Expend calendar is still there. Try again in a few minutes.');
        $this->assertArrayHasKey($own, $g->calendars);

        $lock = cache()->lock(OwnCalendarWriter::LOCK, 60);
        $lock->get();
        $this->from('/settings/integrations')->delete('/settings/calendar/own')
            ->assertSessionHas('error', 'Expend is writing its calendar right now. Try again in a minute.');
        $lock->release();
        $this->assertTrue(Setting::get('own_calendar_on'));
        $this->assertSame(0, AuditEvent::query()->where('action', 'calendar.own_deleted')->count());
    }

    // 60: Settings › Ledger

    public function test_60_settings_ledger_points_to_integrations_and_no_longer_saves_the_address(): void
    {
        $props = $this->props('/settings/ledger');
        $this->assertArrayNotHasKey('calendar', $props);

        $ledger = $this->code('pages/settings/ledger.tsx');
        $this->assertStringContainsString('href="/settings/integrations#calendar"', $ledger);
        $this->assertStringContainsString('Calendar settings are in Settings › Integrations › Calendar.', $ledger);
        $this->assertStringNotContainsString('calendar_ics_url', $ledger);
        $this->assertStringNotContainsString('/settings/calendar/sync', $ledger);
    }

    // 61: the page source

    public function test_61_the_new_screens_use_the_sheet_never_the_browsers_pop_ups_and_say_the_designs_words(): void
    {
        foreach (['components/settings/google-access.tsx', 'components/settings/calendar-settings.tsx', 'components/calendar-pick/entry-extras.tsx',
            'pages/settings/integrations.tsx', 'pages/jobs/calendar.tsx'] as $path) {
            $this->assertDoesNotMatchRegularExpression('/\b(window\.)?(confirm|alert|prompt)\s*\(/', $this->code($path), $path);
        }

        $google = $this->code('components/settings/google-access.tsx');
        foreach (['<section id="google"', 'What Google lets Expend do', "'Allowed' : 'Not allowed yet'",
            'Expend works with what you allowed. To allow the rest, press Reconnect Google and tick every box on Google’s screen.',
            'New: Expend can read your Google calendars directly, fetch call sheets and keep its own calendar. Reconnect Google once to allow it.',
            'switch on “Google Calendar API” and “Google Drive API”', "router.post('/settings/gmail/connect')", '{google.switches && configured && ('] as $words) {
            $this->assertStringContainsString($words, $google, $words);
        }

        $this->assertStringContainsString('enable the <strong>Gmail API</strong>, the <strong>Google Calendar API</strong> and the{\' \'}', $this->code('pages/settings/integrations.tsx'),
            'Before the sign-in is set up, the Gmail steps name all three APIs (the #google footer waits for the sign-in)');

        $calendar = $this->code('components/settings/calendar-settings.tsx');
        foreach (['<section id="calendar"',
            '<HeadingSmall title="Calendar" description={calendar.first_line} />',
            "{syncing ? 'Checking…' : 'Sync now'}", 'Calendars Expend reads', "' (main)'", 'You can only read this one',
            'Expend reads your main calendar. To choose others, allow “See which calendars you have”.',
            'Files on calendar entries', 'Not allowed yet: press ${calendar.button} to fetch call sheets.',
            'Not allowed yet: set up the Google sign-in under Gmail first.',
            '{own.exists && !own.connected && (', '{own.exists && own.connected && (',
            'Show your jobs, bills, invoice due dates and tax dates in an “Expend” calendar in Google. No amounts.',
            "import { askFirst } from '@/components/confirm-sheet';", "title: 'Remove the Expend calendar?'",
            'This deletes the “Expend” calendar and everything in it from your Google account. Your own calendars aren’t touched. You can turn it back on later.',
            "confirm: 'Remove it'", "cancel: 'Keep it'", "router.delete('/settings/calendar/own'",
            'Remove the Expend calendar from Google', 'Secret address (fallback)', 'Used only when Expend can’t read your calendar from Google.',
            'Remove the saved address'] as $words) {
            $this->assertStringContainsString($words, $calendar, $words);
        }

        $extras = $this->code('components/calendar-pick/entry-extras.tsx');
        foreach (["'Maybe'", "'You said yes'", "'You said maybe'", "'You said no'", "'You haven’t replied'", 'From Gmail: not a job',
            "'On the job'", "'Kept, not on a job'", "'Not shared with you'", "'Too big to fetch'", "'Waiting'", "'Couldn’t fetch it'", "'Not allowed yet'",
            "'Not fetched (not a work entry)'", '<summary', 'History'] as $words) {
            $this->assertStringContainsString($words, $extras, $words);
        }

        // The calendar page's entry sheet: the phone's Back closes it and leaves the page where it was, with a close
        // button big enough to hit (ResponsiveSheet's 44px one); arriving from a to-do link, ?entry= comes off the
        // address before the sheet puts its own entry on the history, so one Back closes it and the next leaves.
        $month = $this->code('pages/jobs/calendar.tsx');
        $this->assertStringContainsString("<ResponsiveSheet open={!!open} onOpenChange={(o) => !o && setOpen(null)} title={open?.summary ?? ''} closeOnBack>", $month);
        $this->assertStringNotContainsString('<Dialog', $month);
        $this->assertStringContainsString("window.history.replaceState(window.history.state, '', url.pathname + url.search + url.hash);", $month);
        // It opens only once Inertia has put the page on the history (lib/back-guard's afterFirstPage): opened sooner,
        // Inertia's own first entry landed on top of the sheet's and the phone check's Back didn't close it.
        $this->assertStringContainsString('return afterFirstPage(() => {', $month);
        $this->assertStringContainsString('const [open, setOpen] = useState<Entry | null>(null);', $month);
        $guard = $this->code('lib/back-guard.ts');
        $this->assertStringContainsString('export function afterFirstPage(run: () => void): () => void {', $guard);
        $this->assertStringContainsString("router.on('navigate', () => { shown = true; waiting.splice(0).forEach((run) => run()); });", $guard);
        // Inside the sheet, on a phone: the two tabs and the job form's "No PO needed" box are 40px to tap (the phone
        // check measured 38px and 28px).
        $this->assertStringContainsString("'-mb-px min-h-10 border-b-2 px-3 py-2',", $month);
        $this->assertStringContainsString("<label className={cn('flex min-h-10 items-center gap-2 pb-2 text-sm md:min-h-0', (outside || full) && 'min-h-11 pb-0 md:min-h-11')}>",
            $this->code('components/job-form.tsx'));

        $page = $this->code('pages/settings/integrations.tsx');
        $this->assertLessThan(strpos($page, 'id="gmail"'), strpos($page, '<GoogleAccessBlock'), 'Google above Gmail');
        $this->assertLessThan(strpos($page, '<CalendarSettings'), strpos($page, 'id="gmail"'), 'Calendar below Gmail');

        // "From your calendar": a file that isn't shared is priority 4 (design 10.6); the to-do page lists it under
        // "When you can", last, instead of leaving it out (the phone check found it counted in the chip but not shown).
        $todo = $this->code('pages/todo.tsx');
        $this->assertStringContainsString('priority: 1 | 2 | 3 | 4;', $todo);
        $this->assertStringContainsString('shown.filter((i) => Math.min(i.priority, 3) === p)', $todo);
    }
}
