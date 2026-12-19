<?php

namespace App\Domain\Google;

use App\Domain\Audit\AuditLog;
use App\Domain\Gmail\GmailClient;
use App\Domain\Invoices\InvoiceEmails;
use App\Events\GoogleAccountChanged;
use App\Jobs\CheckGmail;
use App\Jobs\CheckInvoiceEmails;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The one Google sign-in, for Gmail, Calendar and Drive: your own Google sign-in client, the consent screen, the tokens,
 * and every call to a Google API (GmailClient, Google\CalendarApi, Google\DriveApi, Google\Batch). The setting keys are the ones Gmail always used
 * (gmail_refresh_token, gmail_access_token, gmail_access_expires, gmail_oauth_nonce, gmail_scopes, gmail_account); the
 * refresh token is stored encrypted.
 *
 * request() waits and tries again where that can help: once more with a fresh access token after a 401; after 1 s and
 * 2 s when Google says "too many"; twice more, 500 ms apart, when a read meets no answer or Google's own server error.
 * A write (POST, PUT, DELETE) is never sent twice after a server error or no answer, because Google may have done it
 * (a draft made twice). A request made while you wait (with a timeout) waits for nothing but the fresh token. Inside
 * within() (the hourly check, a PO search) no call waits past the deadline given, the Gmail quota units spent stay
 * within the share given (GmailQuota: Gmail allows 6,000 a minute), and once Gmail has said "slow down" (or that its
 * quota is used up) no other call is made: what's left waits for the next run.
 *
 * When Google ends the connection (invalid_grant), the refresh token is cleared and "Expend can't see your Gmail" is
 * set; nothing is sent to Telegram from here. The once-only message is the Gmail health check's, outside quiet hours.
 */
final class GoogleAuth
{
    /** What the sign-in asks for: Gmail (Stage M), then the calendar reader, the calendar picker, Expend's own calendar and Drive files (Stage C). */
    public const SCOPES = [GmailClient::SCOPE, CalendarApi::EVENTS, CalendarApi::LIST, CalendarApi::OWN, DriveApi::READ];

    /** Other grants that count for one of SCOPES (an older consent screen, or a wider tick). */
    public const ALSO = [
        CalendarApi::EVENTS => [CalendarApi::FULL, CalendarApi::READONLY, CalendarApi::EVENTS_READONLY],
        CalendarApi::LIST => [CalendarApi::FULL, CalendarApi::READONLY, CalendarApi::LIST_FULL],
        CalendarApi::OWN => [CalendarApi::FULL],
        DriveApi::READ => [DriveApi::FULL],
    ];

    /** What each of SCOPES lets Expend do, in the words Settings and the sign-in's answer use. */
    public const WORDS = [
        GmailClient::SCOPE => 'Read your email and add its own labels and drafts',
        CalendarApi::EVENTS => 'Read your calendars',
        CalendarApi::LIST => 'See which calendars you have',
        CalendarApi::OWN => 'Keep its own “Expend” calendar',
        DriveApi::READ => 'Open files attached to calendar entries, such as call sheets',
    ];

    /** The button's name in every sentence that tells you to sign in again. */
    public const BUTTON = 'Reconnect Google';

    /** The same button before the first connection. */
    public const FIRST_BUTTON = 'Connect Google';

    /** Nothing Expend can use was allowed on Google's screen. */
    public const REFUSED = 'Google didn’t allow anything. Press '.self::BUTTON.' and tick the boxes on Google’s screen.';

    /** Google ended the connection: shown on the Settings page, and the refusal of every call until you connect again. */
    public const ENDED = 'Google ended Expend’s Gmail access: it was taken back, or your Google app is in Testing, which ends it after 7 days. Press '.self::BUTTON.' to carry on.';

    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const SCOPE_PREFIX = 'https://www.googleapis.com/auth/';

    /** The waits (seconds) when Google says "too many", then it gives up. */
    private const RATE_WAITS = [1, 2];

    /** Google's "slow down" reasons (with a 403): a wait may help. */
    private const RATE_REASONS = ['rateLimitExceeded', 'userRateLimitExceeded'];

    /** Google's "quota used up" reasons (with a 403 or 429): no wait helps, but it passes (never "can't see Gmail"). */
    private const QUOTA_REASONS = ['dailyLimitExceeded', 'quotaExceeded', 'RESOURCE_EXHAUSTED'];

    /** More tries after no answer or a server error, and the wait before each (milliseconds). */
    private const SERVER_TRIES = 2;

    private const SERVER_WAIT_MS = 500;

    /**
     * While set (the hourly Gmail check, within()): no call to Google waits past it, and none is started or tried again
     * once it has passed. Each try waits at most the time left.
     */
    private static ?CarbonImmutable $until = null;

    /** The Gmail quota units this process has spent (GmailQuota::cost of every try sent). */
    private static int $spent = 0;

    /** While set (within() with a share): the most $spent may reach; a call that would pass it isn't made. */
    private static ?int $cap = null;

    /** Set inside within() once Google said "slow down" or "quota used up": every later call there fails the same way. */
    private static ?GoogleError $slowed = null;

    /**
     * The Google consent URL. The state carries the PKCE verifier encrypted with the app key, plus a one-time nonce
     * kept on the server, because the session cookie (SameSite=Strict) isn't sent when Google redirects back. Scopes
     * granted before stay granted (include_granted_scopes), so a later stage can ask for more without losing Gmail.
     */
    public static function authUrl(): string
    {
        $verifier = Str::random(64);
        $nonce = Str::random(32);
        Setting::put('gmail_oauth_nonce', ['nonce' => $nonce, 'expires' => now()->addMinutes(15)->timestamp]);

        return self::AUTH_URL.'?'.http_build_query([
            'client_id' => Setting::get('google_client_id'),
            'redirect_uri' => GmailClient::redirectUri(),
            'response_type' => 'code',
            'scope' => implode(' ', self::SCOPES),
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
            'state' => Crypt::encryptString(json_encode(['nonce' => $nonce, 'verifier' => $verifier])),
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]);
    }

    /**
     * Check the state Google sent back and use up its one-time nonce. Returns the PKCE verifier, or null if the state
     * isn't one this app issued in the last 15 minutes (forged, replayed or expired).
     */
    public static function acceptState(string $state): ?string
    {
        try {
            $data = json_decode(Crypt::decryptString($state), true);
        } catch (\Throwable) {
            return null;
        }
        $expected = Setting::get('gmail_oauth_nonce');
        if (! $expected || ($expected['expires'] ?? 0) < now()->timestamp || ! hash_equals((string) $expected['nonce'], (string) ($data['nonce'] ?? ''))) {
            return null;
        }
        Setting::put('gmail_oauth_nonce', null);

        return (string) ($data['verifier'] ?? '');
    }

    /**
     * Finish the sign-in: swap the code for tokens, keep every scope Google granted (google_scopes) and its Gmail part
     * (gmail_scopes), and remember the account. A different account from the one before fires GoogleAccountChanged
     * first, so what Expend kept about the old account's mail is reset. Returns the account.
     */
    public static function complete(string $code, string $verifier): string
    {
        $response = Http::asForm()->timeout(20)->post(self::TOKEN_URL, [
            'code' => $code,
            'client_id' => Setting::get('google_client_id'),
            'client_secret' => Setting::get('google_client_secret'),
            'redirect_uri' => GmailClient::redirectUri(),
            'grant_type' => 'authorization_code',
            'code_verifier' => $verifier,
        ])->json() ?? [];

        if (empty($response['refresh_token'])) {
            throw new RuntimeException('Google didn’t grant access: '.($response['error_description'] ?? $response['error'] ?? 'no refresh token returned').'.');
        }
        $granted = array_values(array_unique(array_filter(explode(' ', (string) ($response['scope'] ?? '')))));
        if (array_intersect($granted, self::known()) === []) {
            throw new RuntimeException(self::REFUSED);
        }
        $gmail = array_values(array_intersect($granted, [GmailClient::SCOPE, GmailClient::READONLY]));

        Setting::put('gmail_refresh_token', $response['refresh_token']);
        Setting::put('google_scopes', $granted);
        Setting::put('gmail_scopes', $gmail);
        self::rememberAccess($response);
        $email = $gmail === [] ? '' : (string) (GmailClient::get('profile')['emailAddress'] ?? '');
        // Gmail not allowed (only the calendar, say): the account comes from the calendar instead (Stage C).
        if ($email === '' && array_intersect($granted, self::calendarScopes()) !== []) {
            $email = (string) CalendarApi::account();
        }

        $before = (string) (Setting::get('gmail_account') ?: Setting::get('gmail_last_account'));
        if ($before !== '' && $email !== '' && mb_strtolower($before) !== mb_strtolower($email)) {
            event(new GoogleAccountChanged($before, $email));
        }
        Setting::put('gmail_account', $email);
        Setting::put('gmail_last_account', $email !== '' ? $email : null);
        Setting::put('gmail_connected_at', now()->toIso8601String());
        // Connected again, so Gmail lets Expend in: "can't see your Gmail" ends now, not at the next hourly check. Only
        // an invoice waiting in drafts this connection can't check (read only) keeps it, as the check would.
        if (InvoiceEmails::draftsUnchecked()) {
            InvoiceEmails::markBlind(InvoiceEmails::CANT_WRITE_DRAFTS);
        } else {
            InvoiceEmails::clearBlind();
        }
        AuditLog::record('settings.google_connected', 'Settings', null, [
            'account' => $email,
            'granted' => array_map(self::shortName(...), $granted),
            'missing' => array_map(self::shortName(...), self::missing()),
        ]);
        // A check at once, as Check now does, and a look at the invoice drafts (one opened again on connecting its
        // account again may have been sent from there): the Settings card and the to-do catch up within a minute. Not on
        // a queue that runs jobs at once (the sign-in page would wait for Gmail).
        if ($gmail !== [] && ! (Queue::connection() instanceof SyncQueue)) {
            CheckGmail::dispatch('button');
            CheckInvoiceEmails::dispatch();
        }

        return $email;
    }

    /**
     * Run $work with every Google call in it kept within $until: each try waits at most the time left, none is started
     * or tried again after it (it fails as "Gmail didn't answer", which may pass), so one hung call can't run a job
     * past its time. The hourly check keeps its 50 seconds this way, and a PO search its 45. With $units, the calls in
     * it also spend at most that many Gmail quota units (GmailQuota): a call that would pass them isn't made and fails
     * as "Gmail asked Expend to slow down" (it passes; what's left waits for the next run), and so does every call after
     * Gmail itself said so. The share is never more than what's left of Gmail's minute after the runs of the last 60
     * seconds (GmailQuota::lastMinute()), and the run holds it while it runs. Inside another within(), the nearer deadline
     * and the smaller share count.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function within(CarbonInterface $until, callable $work, ?int $units = null): mixed
    {
        $was = [self::$until, self::$cap, self::$slowed];
        $until = CarbonImmutable::instance($until);
        self::$until = self::$until !== null && self::$until->lessThan($until) ? self::$until : $until;
        [$hold, $start] = [null, self::$spent];
        if ($units !== null) {
            if (self::$cap === null) {
                // What other runs spent or hold in the last minute (this process or another) counts against Gmail's too.
                $units = min(max(0, $units), max(0, GmailQuota::PER_USER_PER_MINUTE - GmailQuota::lastMinute()));
                $hold = GmailQuota::hold($units);
            }
            self::$cap = min(self::$cap ?? PHP_INT_MAX, self::$spent + max(0, $units));
        }
        try {
            return $work();
        } finally {
            if ($hold !== null) {
                GmailQuota::spent($hold, self::$spent - $start);
            }
            $slowed = self::$slowed;
            [self::$until, self::$cap, self::$slowed] = $was;
            // Gmail's "slow down" holds for the run around this one too.
            if (self::$until !== null) {
                self::$slowed ??= $slowed;
            }
        }
    }

    /** The Gmail quota units the work inside within() may still spend (null: no share set). */
    public static function unitsLeft(): ?int
    {
        return self::$cap === null ? null : max(0, self::$cap - self::$spent);
    }

    /** The Gmail quota units this process has spent so far: a run's own spend is the difference across it. */
    public static function spent(): int
    {
        return self::$spent;
    }

    /** Whether Gmail has said "slow down" (or that its quota is used up) inside the current within(). */
    public static function slowed(): bool
    {
        return self::$slowed !== null;
    }

    /**
     * Whether work inside within() can still make a call that costs $units and may take $seconds: Gmail hasn't said
     * "slow down", and the time and units left are enough. Always true outside within().
     */
    public static function room(int $units, float $seconds): bool
    {
        $left = self::left();

        return self::$slowed === null && ($left === null || $left >= $seconds) && (self::unitsLeft() ?? PHP_INT_MAX) >= $units;
    }

    /** Seconds left before the deadline set by within() (null: no deadline). */
    private static function left(): ?float
    {
        return self::$until === null ? null : (self::$until->getPreciseTimestamp(3) - CarbonImmutable::now()->getPreciseTimestamp(3)) / 1000;
    }

    /** How long this try may wait: $seconds, or less when the deadline is nearer. Past the deadline nothing is sent. */
    private static function wait(int $seconds): int
    {
        $left = self::left();
        if ($left === null) {
            return $seconds;
        }
        if ($left < 1) {
            throw new ConnectionException('Gmail didn’t answer in time.');
        }

        return max(1, min($seconds, (int) floor($left)));
    }

    /** Whether there's time for a wait of $seconds and another try after it. */
    private static function timeFor(float $seconds): bool
    {
        $left = self::left();

        return $left === null || $left >= $seconds + 1;
    }

    /** Whether Google granted this scope at the last sign-in (a connection made before google_scopes: its Gmail scopes). */
    public static function has(string $scope): bool
    {
        $granted = (array) Setting::get('google_scopes');
        if ($granted === []) {
            $granted = (array) Setting::get('gmail_scopes');
        }

        return in_array($scope, $granted, true);
    }

    /** Whether Google allows what $scope (one of SCOPES) allows: that scope, or one of its ALSO grants. */
    public static function allows(string $scope): bool
    {
        foreach ([$scope, ...(self::ALSO[$scope] ?? [])] as $one) {
            if (self::has($one)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Which of SCOPES the last sign-in didn't allow, given ALSO (a connection made before google_scopes was kept is
     * judged by its Gmail scopes alone, so it lacks every Calendar and Drive one).
     *
     * @return list<string>
     */
    public static function missing(): array
    {
        return array_values(array_filter(self::SCOPES, fn (string $scope) => ! self::allows($scope)));
    }

    /** A Google connection of any kind (Gmail, the calendar, or both). */
    public static function connected(): bool
    {
        return Setting::get('gmail_refresh_token') !== null;
    }

    /** The button's words: "Connect Google" before the first connection, "Reconnect Google" after it. */
    public static function button(): string
    {
        return self::connected() || Setting::get('gmail_account') || Setting::get('gmail_last_account') ? self::BUTTON : self::FIRST_BUTTON;
    }

    /** Every grant Expend can use: one known is enough to connect. */
    private static function known(): array
    {
        return array_values(array_unique([...self::SCOPES, GmailClient::READONLY, ...array_merge(...array_values(self::ALSO))]));
    }

    /** The grants that let Expend reach your calendar at all (so it can name the account). */
    private static function calendarScopes(): array
    {
        return array_values(array_unique([CalendarApi::EVENTS, CalendarApi::LIST, CalendarApi::OWN, ...self::ALSO[CalendarApi::EVENTS], ...self::ALSO[CalendarApi::LIST]]));
    }

    /** "gmail.modify" for https://www.googleapis.com/auth/gmail.modify: how a scope is named in the audit log. */
    public static function shortName(string $scope): string
    {
        return str_starts_with($scope, self::SCOPE_PREFIX) ? substr($scope, strlen(self::SCOPE_PREFIX)) : $scope;
    }

    /**
     * A working access token: the one kept while it has more than a minute left, else a fresh one from the refresh
     * token. Google ending the connection (invalid_grant) clears the refresh token, says so on the Settings page and
     * sets "Expend can't see your Gmail", then refuses with GoogleError 401 (reason invalid_grant).
     */
    public static function accessToken(): string
    {
        $token = Setting::get('gmail_access_token');
        if ($token && (int) Setting::get('gmail_access_expires') > now()->addMinute()->timestamp) {
            return $token;
        }

        $refresh = Setting::get('gmail_refresh_token');
        if (! $refresh) {
            throw new GoogleError('Gmail isn’t connected. Connect it in Settings › Integrations.', 0, 'not_connected');
        }
        $answer = Http::asForm()->timeout(self::wait(20))->post(self::TOKEN_URL, [
            'client_id' => Setting::get('google_client_id'),
            'client_secret' => Setting::get('google_client_secret'),
            'refresh_token' => $refresh,
            'grant_type' => 'refresh_token',
        ]);
        $response = $answer->json() ?? [];

        if (($response['error'] ?? null) === 'invalid_grant') {
            Setting::put('gmail_refresh_token', null);
            Setting::put('gmail_last_result', ['ok' => false, 'message' => self::ENDED, 'at' => now()->toIso8601String()]);
            InvoiceEmails::markBlind('Google ended the connection');

            throw new GoogleError(self::ENDED, 401, 'invalid_grant');
        }
        if (empty($response['access_token'])) {
            // Google's own trouble may pass (a later try may work); anything else means Expend can't get in.
            $status = $answer->serverError() || $answer->status() === 429 ? $answer->status() : 0;

            throw new GoogleError('Couldn’t refresh Gmail access: '.($response['error_description'] ?? (is_string($response['error'] ?? null) ? $response['error'] : 'no answer')).'.', $status, is_string($response['error'] ?? null) ? $response['error'] : null);
        }

        return self::rememberAccess($response);
    }

    /**
     * Call a Google API: $url in full, $query as an array or a string (for a parameter given more than once), $json as
     * the body. With a timeout (seconds), a request made while you wait, it isn't retried after a wait. Returns the
     * answer; any failure Google gives throws GoogleError with its status, reason and message ("Gmail said: …").
     */
    public static function request(string $method, string $url, array|string $query = [], ?array $json = null, array $headers = [], ?int $timeout = null, ?string $body = null): Response
    {
        $method = strtoupper($method);
        $patient = $timeout === null;
        $retriable = $patient && $method === 'GET';
        $options = [];
        if ($query !== [] && $query !== '') {
            $options['query'] = $query;
        }
        if ($json !== null) {
            $options['json'] = $json;
        }
        // A body of its own (a batch's multipart/mixed): sent as given, with the Content-Type from $headers.
        $contentType = null;
        if ($body !== null) {
            foreach ($headers as $name => $value) {
                if (strcasecmp((string) $name, 'Content-Type') === 0) {
                    $contentType = (string) $value;
                    unset($headers[$name]);
                }
            }
        }
        $refreshed = false;
        $waits = self::RATE_WAITS;
        $serverTries = 0;
        $cost = GmailQuota::cost($method, $url, $query);

        while (true) {
            if (self::$slowed !== null) {
                throw self::$slowed;
            }
            if (self::$cap !== null && $cost > 0 && self::$spent + $cost > self::$cap) {
                throw self::slowDown(new GoogleError('Expend’s share of Gmail for this run is used up: the rest waits for the next run.', 429, 'expendShareUsed', true));
            }
            try {
                $token = self::accessToken();
                self::$spent += $cost;
                $pending = Http::withToken($token)->withHeaders($headers)->timeout(self::wait($timeout ?? 30));
                if ($body !== null) {
                    $pending->withBody($body, $contentType ?? 'application/octet-stream');
                }
                $response = $pending->send($method, $url, $options);
            } catch (ConnectionException $e) {
                if ($retriable && $serverTries < self::SERVER_TRIES && self::timeFor(self::SERVER_WAIT_MS / 1000)) {
                    $serverTries++;
                    Sleep::for(self::SERVER_WAIT_MS)->milliseconds();

                    continue;
                }

                throw $e;
            }

            if ($response->status() === 401 && ! $refreshed) {
                Setting::put('gmail_access_token', null);
                $refreshed = true;

                continue;
            }
            if (self::rateLimited($response)) {
                // "Quota used up" doesn't pass in seconds: no wait.
                if ($patient && $waits !== [] && ! in_array(self::reason($response), self::QUOTA_REASONS, true) && self::timeFor($waits[0])) {
                    Sleep::for(array_shift($waits))->seconds();

                    continue;
                }

                throw self::slowDown(self::error($url, $response, true));
            }
            if (in_array($response->status(), [500, 502, 503, 504], true) && $retriable && $serverTries < self::SERVER_TRIES && self::timeFor(self::SERVER_WAIT_MS / 1000)) {
                $serverTries++;
                Sleep::for(self::SERVER_WAIT_MS)->milliseconds();

                continue;
            }
            if ($response->failed()) {
                throw self::error($url, $response);
            }

            return $response;
        }
    }

    /**
     * 429, or 403 with Google's "rate limit exceeded" or "quota used up" reasons (developers.google.com/workspace/gmail/
     * api/guides/handle-errors: a 403 dailyLimitExceeded, rateLimitExceeded or userRateLimitExceeded). Each passes:
     * none means Expend can't see Gmail, and reconnecting wouldn't help.
     */
    private static function rateLimited(Response $response): bool
    {
        return $response->status() === 429
            || ($response->status() === 403 && in_array(self::reason($response), [...self::RATE_REASONS, ...self::QUOTA_REASONS], true));
    }

    /** Inside within(), no other call is made once Gmail has said "slow down": the run carries on without Gmail. */
    private static function slowDown(GoogleError $error): GoogleError
    {
        if (self::$until !== null) {
            self::$slowed ??= $error;
        }

        return $error;
    }

    private static function reason(Response $response): ?string
    {
        $json = $response->json();
        if (! is_array($json)) {
            return null;
        }
        $error = $json['error'] ?? null;
        if (is_string($error)) {
            return $error;
        }
        $reason = data_get($error, 'errors.0.reason') ?? data_get($error, 'status');

        return is_string($reason) ? $reason : null;
    }

    private static function error(string $url, Response $response, bool $rateLimited = false): GoogleError
    {
        $message = $response->json('error.message');

        return new GoogleError(
            self::service($url).' said: '.(is_string($message) && $message !== '' ? $message : 'HTTP '.$response->status()),
            $response->status(),
            self::reason($response),
            $rateLimited,
        );
    }

    /** Which Google service a URL is, for the refusal's words. */
    private static function service(string $url): string
    {
        return match (true) {
            str_contains($url, '//gmail.googleapis.com/') => 'Gmail',
            str_contains($url, '/calendar/') => 'Google Calendar',
            str_contains($url, '/drive/') => 'Google Drive',
            default => 'Google',
        };
    }

    private static function rememberAccess(array $response): string
    {
        Setting::put('gmail_access_token', $response['access_token']);
        Setting::put('gmail_access_expires', now()->addSeconds((int) ($response['expires_in'] ?? 3600))->timestamp);

        return $response['access_token'];
    }
}
