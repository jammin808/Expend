<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Audit\AuditLog;
use App\Domain\Calendar\CalendarReader;
use App\Domain\Gmail\GmailChangeCheck;
use App\Domain\Gmail\GmailClient;
use App\Domain\Gmail\GmailHealth;
use App\Domain\Google\Batch;
use App\Domain\Google\CalendarApi;
use App\Domain\Google\DriveApi;
use App\Domain\Google\GoogleAuth;
use App\Domain\Invoices\InvoiceEmails;
use App\Http\Controllers\IntegrationSettingsController;
use App\Jobs\CheckGmail;
use App\Models\AuditEvent;
use App\Models\CalendarEvent;
use App\Models\CalendarEventVersion;
use App\Models\CalendarSource;
use App\Models\OwnCalendarEvent;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use LogicException;
use RuntimeException;
use Tests\TestCase;

/**
 * Stage C, C7: the one Google sign-in asks for the calendar and Drive too (M's GoogleAuthTest 0a–0e covers keeping
 * earlier grants, google_scopes, the waits and the account-change event; these add C's part). A sign-in that allows
 * only the calendar still works; a different account starts the calendar again; Google taking a permission back, or the
 * Calendar API not being switched on, falls back to the secret address with plain words and nothing on Telegram.
 */
class GoogleConnectTest extends TestCase
{
    use RefreshDatabase;

    private const ME = FakeCalendar::ACCOUNT;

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
    }

    private function feed(FakeCalendar $g): void
    {
        Setting::put('calendar_ics_url', self::FEED);
        Http::fake(['calendar.example.test/*' => Http::response("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:test\r\nBEGIN:VEVENT\r\nUID:feed-1\r\n"
            ."DTSTART:20261203T080000Z\r\nDTEND:20261203T180000Z\r\nSUMMARY:Acme Awards rig\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n")]);
    }

    public function test_1_the_sign_in_asks_for_gmail_the_calendar_and_drive(): void
    {
        parse_str((string) parse_url(GoogleAuth::authUrl(), PHP_URL_QUERY), $q);

        $this->assertSame([GmailClient::SCOPE, CalendarApi::EVENTS, CalendarApi::LIST, CalendarApi::OWN, DriveApi::READ], explode(' ', $q['scope']));
        $this->assertSame('true', $q['include_granted_scopes']);
        $this->assertSame('Reconnect Google', GoogleAuth::BUTTON);
    }

    public function test_2_everything_allowed_keeps_every_scope_and_says_so(): void
    {
        $g = FakeCalendar::bare()->signInWith(FakeCalendar::ALL_SCOPES);

        $this->assertSame(self::ME, GoogleAuth::complete('code', 'verifier'));

        $this->assertSame(FakeCalendar::ALL_SCOPES, Setting::get('google_scopes'));
        $this->assertSame([GmailClient::SCOPE], Setting::get('gmail_scopes'));
        $this->assertSame(self::ME, Setting::get('gmail_account'));
        $this->assertSame([], GoogleAuth::missing());
        $this->assertSame('api', CalendarReader::mode());
        $event = AuditEvent::query()->where('action', 'settings.google_connected')->sole();
        $this->assertSame(['gmail.modify', 'calendar.events', 'calendar.calendarlist.readonly', 'calendar.app.created', 'drive.readonly'], $event->after['granted']);
        $this->assertSame([], $event->after['missing']);
        $this->assertStringNotContainsString('rt-new', json_encode($event->after));
        $this->assertStringStartsWith('Google connected for alex@example.test. Expend can read your email and calendars', IntegrationSettingsController::connectedWords(self::ME));
        $this->assertStringContainsString('never sends anything, changes your own calendar entries', IntegrationSettingsController::connectedWords(self::ME));
        $this->assertSame([], $g->requestsTo('calendarList'), 'Gmail names the account');
    }

    public function test_3_the_calendar_without_gmail_works_and_names_the_account_from_the_calendar(): void
    {
        $g = FakeCalendar::bare()->signInWith([CalendarApi::EVENTS, CalendarApi::LIST]);

        $this->assertSame(self::ME, GoogleAuth::complete('code', 'verifier'));

        $this->assertSame([], Setting::get('gmail_scopes'));
        $this->assertSame(self::ME, Setting::get('gmail_account'), 'From your main calendar in the list');
        $this->assertSame('users/me/calendarList/primary', $g->requests[1]['path']);
        $this->assertSame([], $g->gmail->calls, 'Gmail not asked');
        Queue::assertNotPushed(CheckGmail::class);
        $this->assertSame('api', CalendarReader::mode());
        $this->assertFalse(GmailClient::canModify());
        $run = app(GmailChangeCheck::class)->run('hourly');
        $this->assertSame(['blind', 'Gmail permission missing'], [$run->status, $run->error]);
        $words = IntegrationSettingsController::connectedWords(self::ME);
        $this->assertStringContainsString('Not allowed: read your email and add its own labels and drafts; keep its own “Expend” calendar; open files attached to calendar entries', $words);
        $this->assertStringContainsString('press Reconnect Google and tick every box', $words);
    }

    public function test_3_the_calendar_without_gmail_is_never_called_read_only_gmail(): void
    {
        FakeCalendar::install([CalendarApi::EVENTS, CalendarApi::LIST, CalendarApi::OWN, DriveApi::READ]);
        Setting::put('gmail_account', self::ME);
        $this->actingAs(User::factory()->create(['name' => 'Alex Smith', 'email' => 'alex@example.test']));
        $this->assertSame([], Setting::get('gmail_scopes'));
        $this->assertTrue(GmailClient::connected());
        $this->assertFalse(GmailClient::canRead());

        $props = json_decode(json_encode($this->get('/settings/integrations')->assertOk()->viewData('page')['props']), true);
        $this->assertFalse($props['gmail']['can_read'], 'the card says Google didn’t allow Expend to read your email, not "it can only read."');
        $this->assertFalse($props['gmail']['check']['can_check']);
        $this->assertFalse($props['google']['scopes'][0]['allowed']);

        $state = GmailHealth::state();
        $this->assertSame('no_gmail', $state['kind']);
        $words = GmailHealth::words($state);
        $this->assertSame('Gmail not allowed', $words['title']);
        $this->assertSame('Google didn’t allow Expend to read your email, so it can’t look for POs, see replies to invoices or put drafts in Gmail. '
            .'Press Reconnect Google in Settings › Integrations and tick “Read your email and add its own labels and drafts”.', $words['detail']);
        $this->assertStringNotContainsString('can read your Gmail', $words['detail']);

        // An invoice waiting in drafts it can't check: still not "Expend reads your Gmail".
        InvoiceEmails::markBlind(InvoiceEmails::CANT_WRITE_DRAFTS);
        $this->assertSame('no_gmail', GmailHealth::state()['kind']);
        $this->assertStringStartsWith('Google didn’t allow Expend to read your email since 24 Nov', (string) GmailHealth::message());

        $this->from('/settings/integrations')->post('/settings/gmail/check')->assertRedirect('/settings/integrations')
            ->assertSessionHas('error', 'Google didn’t allow Expend to read your email: press Reconnect Google and tick “Read your email and add its own labels and drafts”.');
        Queue::assertNotPushed(CheckGmail::class);

        // A read-only connection still reads as before.
        Setting::put('gmail_scopes', [GmailClient::READONLY]);
        InvoiceEmails::clearBlind();
        $this->assertTrue(GmailClient::canRead());
        $this->assertSame('scope', GmailHealth::state()['kind']);
    }

    public function test_3_only_read_your_calendars_names_the_account_from_the_main_calendars_events(): void
    {
        $g = FakeCalendar::bare()->signInWith([CalendarApi::EVENTS]);

        $this->assertSame(self::ME, GoogleAuth::complete('code', 'verifier'));

        $this->assertSame(self::ME, Setting::get('gmail_account'));
        $this->assertSame(['token', 'users/me/calendarList/primary', 'calendars/primary/events'], array_column($g->requests, 'path'), 'The list is refused, the events list names it');
    }

    public function test_4_nothing_expend_knows_allowed_is_refused_and_nothing_is_stored(): void
    {
        FakeCalendar::bare()->signInWith(['openid', 'https://www.googleapis.com/auth/userinfo.email']);

        try {
            GoogleAuth::complete('code', 'verifier');
            $this->fail('Refused');
        } catch (RuntimeException $e) {
            $this->assertSame('Google didn’t allow anything. Press Reconnect Google and tick the boxes on Google’s screen.', $e->getMessage());
        }
        $this->assertNull(Setting::get('gmail_refresh_token'));
        $this->assertEmpty(Setting::get('google_scopes'));
        $this->assertSame('off', CalendarReader::mode());
    }

    /** Settings › Integrations' Google block, as the page gets it. */
    private function google(): array
    {
        $this->actingAs(User::query()->first() ?? User::factory()->create(['name' => 'Alex Smith', 'email' => 'alex@example.test']));

        return json_decode(json_encode($this->get('/settings/integrations')->assertOk()->viewData('page')['props']['google']), true);
    }

    public function test_5_settings_lists_each_permission_in_plain_words_and_the_banner_shows_only_after_a_sign_in_from_before(): void
    {
        // Connected before Stage C: Gmail alone, and M's audit of that sign-in named only Gmail.
        $g = FakeCalendar::install([GmailClient::SCOPE]);
        AuditLog::record('settings.google_connected', 'Settings', null, ['account' => self::ME, 'granted' => ['gmail.modify'], 'missing' => []]);

        $google = $this->google();

        $this->assertTrue($google['connected']);
        $this->assertSame('Reconnect Google', $google['button']);
        $this->assertTrue($google['banner'], 'New: Expend can read your Google calendars directly…');
        $this->assertSame([
            ['key' => 'gmail.modify', 'words' => 'Read your email and add its own labels and drafts', 'allowed' => true],
            ['key' => 'calendar.events', 'words' => 'Read your calendars', 'allowed' => false],
            ['key' => 'calendar.calendarlist.readonly', 'words' => 'See which calendars you have', 'allowed' => false],
            ['key' => 'calendar.app.created', 'words' => 'Keep its own “Expend” calendar', 'allowed' => false],
            ['key' => 'drive.readonly', 'words' => 'Open files attached to calendar entries, such as call sheets', 'allowed' => false],
        ], $google['scopes']);
        $this->assertSame('off', CalendarReader::mode(), 'Until Reconnect Google, as today (no secret address saved here)');

        // Reconnected and asked, but only the calendar ticked: no banner; the rows say what's still not allowed.
        $g->signInWith([GmailClient::SCOPE, CalendarApi::EVENTS]);
        $this->assertSame(self::ME, GoogleAuth::complete('code', 'verifier'));
        $google = $this->google();
        $this->assertFalse($google['banner']);
        $this->assertSame([true, true, false, false, false], array_column($google['scopes'], 'allowed'));
        $this->assertSame('api', CalendarReader::mode());

        // Everything allowed.
        $g->signInWith(FakeCalendar::ALL_SCOPES);
        GoogleAuth::complete('code', 'verifier');
        $google = $this->google();
        $this->assertFalse($google['banner']);
        $this->assertSame([true, true, true, true, true], array_column($google['scopes'], 'allowed'));
    }

    public function test_5_never_connected_shows_connect_google_and_no_banner(): void
    {
        $google = $this->google();

        $this->assertFalse($google['connected']);
        $this->assertSame('Connect Google', $google['button']);
        $this->assertFalse($google['banner']);
        $this->assertSame([false, false, false, false, false], array_column($google['scopes'], 'allowed'));
    }

    public function test_6_google_ending_the_connection_in_a_calendar_run_sends_nothing_to_telegram_and_the_feed_takes_over(): void
    {
        $g = FakeCalendar::install();
        Setting::put('telegram_bot_token', '123:abc');
        Setting::put('telegram_chat_id', '42');
        $g->timed(self::ME, 'Acme Awards rig', '2026-12-03 08:00', '2026-12-03 18:00');
        Setting::put('gmail_access_expires', now()->subMinute()->timestamp); // the next call refreshes the token
        $g->revoked = true;

        $result = (new CalendarReader)->run();

        $this->assertFalse($result['ok']);
        $this->assertSame('Google ended Expend’s connection. Press Reconnect Google in Settings › Integrations.', $result['message']);
        $this->assertNull(Setting::get('gmail_refresh_token'));
        $this->assertSame($result['message'], Setting::get('calendar_last_result')['message']);
        $this->assertSame([], $g->telegram, 'Nothing on Telegram from the calendar run');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'api.telegram.org'));

        $this->feed($g);
        $this->assertSame('ics', CalendarReader::mode());
        $this->assertTrue((new CalendarReader)->run('button')['ok']);
        $this->assertSame(['Acme Awards rig'], CalendarEvent::query()->pluck('summary')->all());
    }

    public function test_6a_another_account_starts_the_calendar_again_and_the_same_account_changes_nothing(): void
    {
        $g = FakeCalendar::install();
        $g->timed(self::ME, 'Acme Awards rig', '2026-12-03 08:00', '2026-12-03 18:00');
        (new CalendarReader)->run();
        $old = CalendarSource::query()->api()->sole();
        Setting::put('own_calendar_id', 'expend1@group.calendar.google.com');
        OwnCalendarEvent::query()->create(['ref' => 'job:1:2026-12-03', 'google_event_id' => str_repeat('a', 40), 'calendar_id' => 'expend1@group.calendar.google.com',
            'content_sha1' => sha1('x'), 'status' => 'written', 'written_at' => now()]);

        // Signed in again as Jo, allowing the calendar only (the account comes from Jo's main calendar).
        $g->dropCalendar(self::ME);
        $g->calendar('jo@example.test', 'jo@example.test', true);
        $g->timed('jo@example.test', 'Acme Expo build', '2026-12-10 08:00', '2026-12-10 18:00');
        $g->signInWith([CalendarApi::EVENTS, CalendarApi::LIST, CalendarApi::OWN]);
        $this->assertSame('jo@example.test', GoogleAuth::complete('code', 'verifier'));

        $this->assertSame(0, CalendarSource::query()->api()->count(), 'The old account’s calendars are gone');
        $this->assertSame(0, CalendarEvent::query()->count());
        $version = CalendarEventVersion::query()->sole();
        $this->assertSame('source', $version->missing_why, 'No finding');
        $this->assertNull($version->source_id);
        $this->assertNull(Setting::get('own_calendar_id'));
        $this->assertSame(0, OwnCalendarEvent::query()->count());
        $audit = AuditEvent::query()->where('action', 'calendar.account_changed')->sole();
        $this->assertSame(['calendars' => 1, 'entries' => 1, 'versions' => 1, 'own_events' => 1, 'own_calendar' => true, 'own_calendar_back' => false], $audit->after);
        $this->assertSame('system', $audit->actor);

        (new CalendarReader)->run();
        $new = CalendarSource::query()->api()->sole();
        $this->assertNotSame($old->id, $new->id);
        $this->assertSame('jo@example.test', $new->google_calendar_id);
        $this->assertTrue($new->selected && $new->is_primary);
        $this->assertSame(['Acme Expo build'], CalendarEvent::query()->pluck('summary')->all());

        // The same account again: nothing is reset.
        $this->assertSame('jo@example.test', GoogleAuth::complete('code', 'verifier'));
        $this->assertSame(1, AuditEvent::query()->where('action', 'calendar.account_changed')->count());
        $this->assertSame(1, CalendarEvent::query()->count());
        $this->assertSame($new->id, CalendarSource::query()->api()->sole()->id);
    }

    public function test_7_a_permission_taken_back_falls_back_to_the_feed_and_the_api_switched_off_keeps_the_scope(): void
    {
        $g = FakeCalendar::install();
        $this->feed($g);
        $g->failNext(403, 'calendars/', 1, 'insufficientPermissions');

        $result = (new CalendarReader)->run();

        $this->assertFalse($result['ok']);
        $this->assertSame('Google stopped letting Expend read your calendar. Reconnect Google in Settings › Integrations.', $result['message']);
        $this->assertFalse(GoogleAuth::allows(CalendarApi::EVENTS), 'Taken off');
        $this->assertTrue(GoogleAuth::allows(CalendarApi::LIST));
        $this->assertSame('ics', CalendarReader::mode(), 'The next run reads the feed');
        $this->assertTrue((new CalendarReader)->run('button')['ok']);
        $this->assertSame(1, CalendarEvent::query()->count());

        // The Calendar API isn't switched on in Expend's Google project: the scope stays, the feed keeps the calendar going.
        Setting::put('google_scopes', FakeCalendar::ALL_SCOPES);
        Carbon::setTestNow(Carbon::now()->addMinutes(61)); // the feed is read hourly
        $g->failNext(403, 'calendars/', 1, 'accessNotConfigured');
        $result = (new CalendarReader)->run();
        $this->assertFalse($result['ok']);
        $this->assertSame('Google Calendar isn’t switched on for Expend’s Google project. Switch on “Google Calendar API” in Google Cloud (APIs & Services), then press Sync now.', $result['message']);
        $this->assertTrue(GoogleAuth::allows(CalendarApi::EVENTS), 'Kept');
        $this->assertSame('api', CalendarReader::mode());
        $this->assertSame('ics', $result['mode'], 'The feed was read meanwhile');
        $this->assertSame('2026-11-24 11:01', Setting::get('calendar_synced_at'));
        $this->assertSame($result['message'], Setting::get('calendar_last_result')['message']);
        $this->assertSame(1, CalendarEvent::query()->count());
        $this->assertSame([], $g->telegram);
    }

    public function test_a_batch_is_built_and_read_back_by_part_and_writes_only_to_expends_own_calendar(): void
    {
        $g = FakeCalendar::install();
        $own = 'expend1@group.calendar.google.com';
        $g->calendar($own, 'Expend', false, 'owner');
        Setting::put('own_calendar_id', $own);
        $parts = [
            CalendarApi::writePart('a', $own, 'POST', null, ['id' => 'exjob1', 'summary' => 'Acme Awards rig', 'start' => ['date' => '2026-12-03'], 'end' => ['date' => '2026-12-04']]),
            CalendarApi::writePart('b', $own, 'DELETE', 'missing1'),
        ];

        $answers = CalendarApi::batch($own, $parts);

        $this->assertSame(200, $answers['a']['status']);
        $this->assertSame('Acme Awards rig', $answers['a']['body']['summary']);
        $this->assertSame(410, $answers['b']['status']);
        $this->assertSame('deleted', $answers['b']['reason']);
        $this->assertSame(['POST', 'DELETE'], array_column($g->writes, 'method'));
        $this->assertStringEndsWith('?sendUpdates=none', $parts[0]['path']);
        $this->assertSame(1, count($g->requestsTo('batch')));

        // Never to another calendar: refused before anything is sent.
        foreach ([fn () => CalendarApi::writePart('c', self::ME, 'POST', null, ['summary' => 'x']),
            fn () => CalendarApi::batch(self::ME, []),
            fn () => CalendarApi::batch($own, [['id' => 'd', 'method' => 'POST', 'path' => '/calendar/v3/calendars/'.rawurlencode(self::ME).'/events?sendUpdates=none', 'body' => []]]),
            fn () => CalendarApi::deleteOwnCalendar(self::ME)] as $write) {
            try {
                $write();
                $this->fail('Refused');
            } catch (LogicException $e) {
                $this->assertSame('Expend writes only to its own calendar.', $e->getMessage());
            }
        }
        $this->assertSame(1, count($g->requestsTo('batch')));
        $this->assertSame(Batch::MAX_PARTS, 50);
    }
}
