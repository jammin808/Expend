<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Gmail\GmailChangeCheck;
use App\Domain\Gmail\GmailClient;
use App\Domain\Gmail\GmailHealth;
use App\Domain\Google\GoogleAuth;
use App\Domain\Google\GoogleError;
use App\Domain\Invoices\InvoiceEmails;
use App\Events\GoogleAccountChanged;
use App\Jobs\CheckGmail;
use App\Jobs\CheckInvoiceEmails;
use App\Models\AuditEvent;
use App\Models\Client;
use App\Models\GmailFlag;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\MailCheck;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Stage M, M0: the one Google sign-in (GoogleAuth) that Gmail (and later Calendar and Drive) go through. It keeps every
 * scope granted, resets what Expend kept about the old account's mail when you sign in with another, waits and tries
 * again where that helps, and never sends to Telegram itself when Google ends the connection.
 */
class GoogleAuthTest extends TestCase
{
    use RefreshDatabase;

    private const MODIFY = 'https://www.googleapis.com/auth/gmail.modify';

    /** @var array<string, mixed> URL pattern => answer, swapped by each step of a test (Http::fake only adds) */
    private array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            foreach ($this->answers as $pattern => $answer) {
                if (Str::is($pattern, $request->url()) || Str::is('https://'.$pattern, $request->url())) {
                    return is_callable($answer) ? $answer($request) : $answer;
                }
            }

            return null;
        });
        Setting::put('google_client_id', 'abc.apps.googleusercontent.com');
        Setting::put('google_client_secret', 'shh');
    }

    private function answer(array $answers): void
    {
        $this->answers = $answers;
    }

    private function connected(): void
    {
        Setting::put('gmail_refresh_token', 'rt');
        Setting::put('gmail_access_token', 'at');
        Setting::put('gmail_access_expires', now()->addHour()->timestamp);
        Setting::put('gmail_scopes', [self::MODIFY]);
        Setting::put('gmail_account', 'alex@example.test');
    }

    /** Google's answer to the sign-in: tokens and the scopes granted, then Gmail's profile for the account. */
    private function fakeSignIn(string $scopes, string $account = 'alex@example.test'): void
    {
        $this->answer([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'at-new', 'expires_in' => 3600, 'refresh_token' => 'rt-new', 'scope' => $scopes]),
            'gmail.googleapis.com/gmail/v1/users/me/profile' => Http::response(['emailAddress' => $account, 'historyId' => '900']),
        ]);
    }

    public function test_0a_the_sign_in_link_keeps_earlier_grants_and_asks_for_every_scope(): void
    {
        parse_str((string) parse_url(GoogleAuth::authUrl(), PHP_URL_QUERY), $q);

        $this->assertSame('true', $q['include_granted_scopes']);
        $this->assertSame(implode(' ', GoogleAuth::SCOPES), $q['scope']);
        $this->assertContains(GmailClient::SCOPE, GoogleAuth::SCOPES);
        $this->assertSame('offline', $q['access_type']);
        $this->assertSame('consent', $q['prompt']);
        $this->assertSame('S256', $q['code_challenge_method']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $q['code_challenge']);
        $this->assertSame(GmailClient::redirectUri(), $q['redirect_uri']);
        $nonce = Setting::get('gmail_oauth_nonce');
        $this->assertSame(32, strlen($nonce['nonce']));
        $this->assertNotNull(GoogleAuth::acceptState($q['state']), 'the state is this app’s own');
        $this->assertNull(GoogleAuth::acceptState($q['state']), 'and works once');
    }

    public function test_0b_finishing_keeps_every_granted_scope_and_audits_short_names_only(): void
    {
        $this->fakeSignIn(self::MODIFY.' openid https://www.googleapis.com/auth/userinfo.email');

        $this->assertSame('alex@example.test', GoogleAuth::complete('code', 'verifier'));

        $this->assertSame([self::MODIFY, 'openid', 'https://www.googleapis.com/auth/userinfo.email'], Setting::get('google_scopes'));
        $this->assertSame([self::MODIFY], Setting::get('gmail_scopes'));
        $this->assertTrue(GmailClient::canModify());
        $this->assertTrue(GoogleAuth::has(self::MODIFY));
        $this->assertTrue(GoogleAuth::has('openid'));
        $this->assertSame('rt-new', Setting::get('gmail_refresh_token'));
        $this->assertSame('alex@example.test', Setting::get('gmail_account'));

        $event = AuditEvent::query()->where('action', 'settings.google_connected')->sole();
        // Stage C asks for the calendar and Drive too: not ticked here, so named missing.
        $this->assertSame(['account' => 'alex@example.test', 'granted' => ['gmail.modify', 'openid', 'userinfo.email'],
            'missing' => ['calendar.events', 'calendar.calendarlist.readonly', 'calendar.app.created', 'drive.readonly']], $event->after);
        $this->assertStringNotContainsString('rt-new', json_encode($event->toArray()));
        $this->assertStringNotContainsString('at-new', json_encode($event->toArray()));
        $this->assertFalse(AuditEvent::query()->where('action', 'settings.gmail_connected')->exists(), 'the old event is replaced');
    }

    public function test_0b_read_only_is_kept_and_named_missing_and_no_gmail_scope_is_refused(): void
    {
        $this->fakeSignIn(GmailClient::READONLY);
        GoogleAuth::complete('code', 'verifier');
        $this->assertSame([GmailClient::READONLY], Setting::get('gmail_scopes'));
        $this->assertFalse(GmailClient::canModify());
        $this->assertSame(['gmail.modify', 'calendar.events', 'calendar.calendarlist.readonly', 'calendar.app.created', 'drive.readonly'],
            AuditEvent::query()->where('action', 'settings.google_connected')->sole()->after['missing']);

        // Nothing Expend can use granted: the refusal (Stage C's words, naming the button), and nothing stored.
        Setting::put('gmail_refresh_token', null);
        Setting::put('google_scopes', null);
        Setting::put('gmail_scopes', null);
        $this->fakeSignIn('openid https://www.googleapis.com/auth/userinfo.email');
        try {
            GoogleAuth::complete('code', 'verifier');
            $this->fail('Nothing known granted should be refused');
        } catch (RuntimeException $e) {
            $this->assertSame('Google didn’t allow anything. Press Reconnect Google and tick the boxes on Google’s screen.', $e->getMessage());
        }
        $this->assertNull(Setting::get('gmail_refresh_token'));
        $this->assertSame([], Setting::get('google_scopes'));
        $this->assertSame(1, AuditEvent::query()->where('action', 'settings.google_connected')->count());
    }

    public function test_0c_another_account_resets_the_gmail_check_once_and_the_same_account_resets_nothing(): void
    {
        $this->connected();
        $fired = 0;
        Event::listen(GoogleAccountChanged::class, function (GoogleAccountChanged $e) use (&$fired) {
            $fired++;
            $this->assertSame(['alex@example.test', 'alex.smith@example.test'], [$e->old, $e->new]);
            $this->assertSame('alex@example.test', Setting::get('gmail_account'), 'fired before the new account is saved');
        });
        $this->mailState();

        // The same account (whatever its capitals): nothing resets.
        $this->fakeSignIn(self::MODIFY, 'Alex@Example.test');
        Setting::put('gmail_account', 'alex@example.test');
        GoogleAuth::complete('code', 'verifier');
        $this->assertSame(0, $fired);
        $this->assertSame('4400', Setting::get('gmail_history_id'));
        $this->assertSame('Label_9', Setting::get('gmail_needs_you_label_id'));

        // A different account: one event, and the listener resets cursor, waiting list and label ids, and counts every
        // label Expend put on as off (it's in the other account).
        Setting::put('gmail_account', 'alex@example.test');
        $this->fakeSignIn(self::MODIFY, 'alex.smith@example.test');
        GoogleAuth::complete('code', 'verifier');

        $this->assertSame(1, $fired);
        $this->assertNull(Setting::get('gmail_history_id'));
        $this->assertSame([], Setting::get('gmail_check_backlog'));
        $this->assertNull(Setting::get('gmail_needs_you_label_id'));
        $this->assertNull(Setting::get('gmail_label_id'));
        $this->assertNotNull(GmailFlag::query()->where('message_id', 'm1')->value('unlabelled_at'));
        $this->assertSame('2026-01-02 10:00:00', GmailFlag::query()->where('message_id', 'm2')->first()->unlabelled_at->format('Y-m-d H:i:s'), 'one already off keeps its time');
        $this->assertSame(2, GmailFlag::query()->count(), 'nothing is deleted');
        $this->assertSame('alex.smith@example.test', Setting::get('gmail_account'));
    }

    public function test_0c_a_different_account_after_disconnecting_still_resets(): void
    {
        $this->connected();
        $this->mailState();
        $this->answer(['oauth2.googleapis.com/revoke' => Http::response([])]);
        GmailClient::disconnect();
        $this->assertNull(Setting::get('gmail_account'));
        $this->assertSame('4400', Setting::get('gmail_history_id'), 'disconnecting alone keeps the place');

        $this->fakeSignIn(self::MODIFY, 'alex.smith@example.test');
        GoogleAuth::complete('code', 'verifier');

        $this->assertNull(Setting::get('gmail_history_id'));
        $this->assertNull(Setting::get('gmail_needs_you_label_id'));
    }

    // Connecting again ends "Expend can't see your Gmail" at once (not at the next hourly check), counts the stale hours
    // from the new connection (the checks while it wasn't connected couldn't finish) and queues a check and a look at the
    // invoice drafts, as Check now does.
    public function test_0c_connecting_again_clears_cant_see_gmail_and_starts_the_stale_hours_again(): void
    {
        Queue::fake([CheckGmail::class, CheckInvoiceEmails::class]);
        $this->freezeTime();
        $this->connected();
        MailCheck::query()->create(['trigger' => 'hourly', 'status' => 'done', 'started_at' => now()->subDays(2), 'finished_at' => now()->subDays(2)]);
        MailCheck::query()->create(['trigger' => 'hourly', 'status' => 'failed', 'error' => 'Google ended the connection', 'started_at' => now()->subDay(), 'finished_at' => now()->subDay()]);
        InvoiceEmails::markBlind('Google ended the connection');
        Setting::put('gmail_refresh_token', null);
        $this->assertSame('ended', GmailHealth::state()['kind']);

        $this->fakeSignIn(self::MODIFY);
        GoogleAuth::complete('code', 'verifier');

        $this->assertNull(InvoiceEmails::cantSee(), 'Gmail lets Expend in again');
        $this->assertNull(GmailHealth::state(), 'Not “no check for 2 days”: the hours count from connecting');
        $this->assertSame(now()->toIso8601String(), GmailChangeCheck::summary()['reconnected_at'], 'The check line doesn’t still say Google ended it');
        $this->assertStringContainsString('Connected again ${when(reconnectedAt)}: the next check shows here', (string) file_get_contents(resource_path('js/pages/settings/integrations.tsx')));
        Queue::assertPushed(CheckGmail::class, 1);
        Queue::assertPushed(CheckInvoiceEmails::class, 1);

        $this->travel(GmailHealth::STALE_HOURS + 1)->hours();
        $this->assertSame(['stale', null], [GmailHealth::state()['kind'], GmailHealth::state()['why']], 'No check since connecting: said once, without the old failure');
        MailCheck::query()->create(['trigger' => 'button', 'status' => 'failed', 'error' => 'Gmail had a problem at its end', 'started_at' => now(), 'finished_at' => now()]);
        $this->assertNull(GmailChangeCheck::summary()['reconnected_at'], 'A check after connecting speaks for itself');
    }

    public function test_0c_connecting_read_only_with_an_invoice_draft_waiting_keeps_cant_check_the_drafts(): void
    {
        Queue::fake([CheckGmail::class, CheckInvoiceEmails::class]);
        $this->connected();
        $client = Client::query()->create(['name' => 'Acme Events', 'billing_email' => 'accounts@acme.example.test']);
        $invoice = Invoice::query()->create(['client_id' => $client->id, 'number' => 'INV-0001', 'status' => 'issued', 'currency' => 'GBP']);
        InvoiceEmail::query()->create(['invoice_id' => $invoice->id, 'kind' => 'invoice', 'route' => 'gmail', 'status' => 'drafted', 'gmail_draft_id' => 'r1']);
        InvoiceEmails::markBlind('Google ended the connection');

        $this->fakeSignIn(GmailClient::READONLY);
        GoogleAuth::complete('code', 'verifier');

        $this->assertSame(InvoiceEmails::CANT_WRITE_DRAFTS, InvoiceEmails::cantSee()['why']);
        $this->assertSame(['scope', true], [GmailHealth::state()['kind'], GmailHealth::state()['drafts'] ?? null]);
    }

    public function test_0d_a_refused_token_is_refreshed_once_and_the_call_tried_again(): void
    {
        $this->connected();
        $this->answer([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'at2', 'expires_in' => 3600]),
            'gmail.googleapis.com/*' => Http::sequence()->push(['error' => ['code' => 401, 'message' => 'Invalid Credentials']], 401)->push(['emailAddress' => 'alex@example.test']),
        ]);

        $this->assertSame('alex@example.test', GmailClient::get('profile')['emailAddress']);

        $gmail = collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => str_contains($r->url(), 'gmail.googleapis.com'))->values();
        $this->assertSame(['Bearer at', 'Bearer at2'], $gmail->map(fn (Request $r) => $r->header('Authorization')[0])->all());
        Http::assertSentCount(3);
    }

    public function test_0d_too_many_requests_waits_one_then_two_seconds(): void
    {
        $this->connected();
        Sleep::fake();
        $this->answer(['gmail.googleapis.com/*' => Http::sequence()
            ->push(['error' => ['code' => 429, 'message' => 'Too many', 'errors' => [['reason' => 'rateLimitExceeded']]]], 429)
            ->push(['error' => ['code' => 403, 'message' => 'User rate limit', 'errors' => [['reason' => 'userRateLimitExceeded']]]], 403)
            ->push(['historyId' => '77', 'emailAddress' => 'alex@example.test'])]);

        $this->assertSame('77', GmailClient::profile()['historyId']);
        Sleep::assertSequence([Sleep::for(1)->second(), Sleep::for(2)->seconds()]);

        // Still too many after both waits: refused as "rate limited", which is worth trying later (never blind).
        $this->answer(['gmail.googleapis.com/*' => Http::response(['error' => ['code' => 429, 'message' => 'Too many']], 429)]);
        try {
            GmailClient::profile();
            $this->fail('Should have given up');
        } catch (GoogleError $e) {
            $this->assertTrue($e->rateLimited);
            $this->assertSame(429, $e->getCode());
            $this->assertTrue(InvoiceEmails::transient($e));
            $this->assertFalse(InvoiceEmails::isBlind($e));
        }
    }

    public function test_0d_server_errors_are_tried_three_times_and_keep_their_status(): void
    {
        $this->connected();
        Sleep::fake();
        $this->answer(['gmail.googleapis.com/*' => Http::response(['error' => ['code' => 503, 'message' => 'Backend Error', 'status' => 'UNAVAILABLE']], 503)]);

        try {
            GmailClient::get('profile');
            $this->fail('Should have given up');
        } catch (GoogleError $e) {
            $this->assertSame([503, 503, 'UNAVAILABLE', false, 'Gmail said: Backend Error'], [$e->getCode(), $e->status, $e->reason, $e->rateLimited, $e->getMessage()]);
            $this->assertTrue(InvoiceEmails::transient($e));
        }
        Http::assertSentCount(3);
        Sleep::assertSleptTimes(2);

        // A write is never sent twice after a server error: Google may have done it.
        $this->answer(['gmail.googleapis.com/*' => Http::response(['error' => ['code' => 503, 'message' => 'Backend Error']], 503)]);
        $before = count(Http::recorded());
        try {
            GmailClient::post('drafts', ['message' => ['raw' => 'x']]);
            $this->fail('Should have stopped');
        } catch (GoogleError $e) {
            $this->assertSame(503, $e->getCode());
        }
        $this->assertCount($before + 1, Http::recorded());
    }

    public function test_0d_a_404_keeps_its_code_and_words_for_existing_callers(): void
    {
        $this->connected();
        $this->answer(['gmail.googleapis.com/*' => Http::response(['error' => ['code' => 404, 'message' => 'Requested entity was not found.', 'errors' => [['reason' => 'notFound']]]], 404)]);

        try {
            GmailClient::message('gone');
            $this->fail('Should have refused');
        } catch (RuntimeException $e) {
            $this->assertInstanceOf(GoogleError::class, $e);
            $this->assertSame([404, 'Gmail said: Requested entity was not found.', 'notFound'], [$e->getCode(), $e->getMessage(), $e->reason]);
        }
        Http::assertSentCount(1);
    }

    public function test_0e_google_ending_the_connection_sends_nothing_to_telegram(): void
    {
        $this->connected();
        Setting::put('gmail_access_expires', now()->subMinute()->timestamp);
        Setting::put('telegram_bot_token', '123456:abc');
        Setting::put('telegram_chat_id', '42');
        $this->answer(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400)]);

        try {
            GoogleAuth::accessToken();
            $this->fail('Should have stopped');
        } catch (GoogleError $e) {
            $this->assertSame([401, 'invalid_grant', GoogleAuth::ENDED], [$e->getCode(), $e->reason, $e->getMessage()]);
            $this->assertTrue(InvoiceEmails::isBlind($e));
        }

        $this->assertNull(Setting::get('gmail_refresh_token'));
        $this->assertSame(['ok' => false, 'message' => 'Google ended Expend’s Gmail access: it was taken back, or your Google app is in Testing, which ends it after 7 days. Press Reconnect Google to carry on.'],
            array_intersect_key(Setting::get('gmail_last_result'), ['ok' => 1, 'message' => 1]));
        $this->assertSame('Google ended the connection', InvoiceEmails::cantSee()['why']);
        $this->assertFalse(InvoiceEmails::cantSee()['told']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'api.telegram.org'));
        Http::assertSentCount(1);
    }

    public function test_0f_within_a_deadline_no_call_waits_past_it(): void
    {
        $this->connected();
        Sleep::fake();
        $this->freezeTime();
        $timeouts = [];
        // Google hangs: each try waits out its whole timeout.
        Http::fake(function (Request $request, array $options) use (&$timeouts) {
            $timeouts[] = $options['timeout'] ?? null;
            $this->travel((int) ($options['timeout'] ?? 0))->seconds();

            return Http::failedConnection();
        });

        // Without a deadline: three tries of 30 s (as before).
        try {
            GmailClient::profile();
            $this->fail('No answer');
        } catch (ConnectionException) {
        }
        $this->assertSame([30, 30, 30], $timeouts);

        // With 40 s left: 30 s, then the 10 s left, then no more tries.
        $timeouts = [];
        $started = now()->toImmutable();
        try {
            GoogleAuth::within(now()->addSeconds(40), fn () => GmailClient::profile());
            $this->fail('No answer');
        } catch (ConnectionException $e) {
            $this->assertSame('Gmail didn’t answer', InvoiceEmails::why($e));
            $this->assertTrue(InvoiceEmails::transient($e));
        }
        $this->assertSame([30, 10], $timeouts);
        $this->assertSame(40, (int) $started->diffInSeconds(now()));

        // Past the deadline nothing is sent at all; outside within() calls are as before.
        $timeouts = [];
        try {
            GoogleAuth::within(now()->subSecond(), fn () => GmailClient::profile());
            $this->fail('Out of time');
        } catch (ConnectionException) {
        }
        $this->assertSame([], $timeouts);
    }

    public function test_0f_a_rate_limit_wait_is_not_taken_without_the_time_for_it(): void
    {
        $this->connected();
        Sleep::fake();
        $this->freezeTime();
        $this->answer(['gmail.googleapis.com/*' => Http::response(['error' => ['code' => 429, 'message' => 'Too many']], 429)]);

        try {
            GoogleAuth::within(now()->addSeconds(1), fn () => GmailClient::profile());
            $this->fail('Should have given up');
        } catch (GoogleError $e) {
            $this->assertTrue($e->rateLimited);
        }
        Sleep::assertNeverSlept();
        Http::assertSentCount(1);
    }

    /** The Gmail check's place, waiting list, label ids and the labels it put on. */
    private function mailState(): void
    {
        Setting::put('gmail_history_id', '4400');
        Setting::put('gmail_check_backlog', [['id' => 'm9', 'reason' => 'client', 'check' => 1]]);
        Setting::put('gmail_needs_you_label_id', 'Label_9');
        Setting::put('gmail_label_id', 'Label_3');
        GmailFlag::query()->create(['message_id' => 'm1', 'thread_id' => 't1', 'todo_keys' => ['remit:1'], 'labelled_at' => now()]);
        GmailFlag::query()->create(['message_id' => 'm2', 'thread_id' => 't2', 'todo_keys' => [], 'labelled_at' => '2026-01-01 10:00:00', 'unlabelled_at' => '2026-01-02 10:00:00']);
    }
}
