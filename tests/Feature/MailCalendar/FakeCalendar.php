<?php

namespace Tests\Feature\MailCalendar;

use App\Domain\Gmail\GmailClient;
use App\Domain\Google\CalendarApi;
use App\Domain\Google\DriveApi;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Invoices\FakeGmail;

/**
 * A pretend Google Calendar and Drive for Stage C's tests, on the same Http::fake base as FakeGmail (which it holds and
 * hands Gmail's requests to), so no test ever calls Google. One closure answers every request: the token endpoint,
 * Calendar (calendarList, calendars, events.list full and incremental by sync token, with pages, cancelled items and 410
 * once a token is too old), Calendar batches (writes to Expend's own calendar), Drive (metadata, download, export) and
 * Telegram (recorded and answered ok). Anything else is left to the test's own Http::fake stubs (answered null).
 *
 * It keeps every request (calls, requests), can fail the next calls to a path (failNext), can answer a calendar's
 * events.list from scripted pages (script: Google's own JSON, as in tests/fixtures/calendar), keeps the timeout each
 * call was given (timeouts), can hang (each call waits out its timeout on the clock), can be revoked (invalid_grant), and
 * runs a closure before each answer (before: a test moves the clock or changes the calendar at that moment).
 */
final class FakeCalendar
{
    public const ACCOUNT = FakeGmail::ACCOUNT;

    public const CAL = 'https://www.googleapis.com/calendar/v3/';

    public const DRIVE = 'https://www.googleapis.com/drive/v3/files/';

    public const ALL_SCOPES = [GmailClient::SCOPE, CalendarApi::EVENTS, CalendarApi::LIST, CalendarApi::OWN, DriveApi::READ];

    public FakeGmail $gmail;

    /** @var array<string, array{entry: array<string, mixed>, items: array<string, array<string, mixed>>}> calendar id => its list entry and its events by id */
    public array $calendars = [];

    /** @var array<string, array<string, int>> calendar id => event id => the change number it was last changed at */
    private array $changedAt = [];

    /** The change number now: each change to an event moves it on. */
    private int $change = 0;

    /** Sync tokens from before this change number answer 410 (Google wants everything read again). */
    public int $tokenFloor = 0;

    /** Events per page (Google's maxResults; small in tests to make pages). */
    public ?int $pageSize = null;

    /** Calendar list entries per page. */
    public int $listPageSize = 250;

    /** @var array<string, list<array<string, mixed>|array{status:int, body:mixed}>> calendar id => scripted events.list answers, in order */
    public array $script = [];

    /** @var list<string> "METHOD path?query" for each call to Google (Calendar, Drive, batch, token) */
    public array $calls = [];

    /** @var list<array{method:string, url:string, path:string, query:array<string, string>, body:mixed}> */
    public array $requests = [];

    /** @var list<array{method:string, path:string, body:?array}> writes made (calendars.insert/delete and batch parts) */
    public array $writes = [];

    /** @var list<array<string, mixed>> what was sent to Telegram */
    public array $telegram = [];

    /** @var array<string, array{name:string, mimeType:string, bytes:string, modifiedTime:string, size:int, canDownload:bool}> */
    public array $files = [];

    public bool $revoked = false;

    /** Google's answer to the sign-in's code exchange (tokens and the scopes ticked); null: no sign-in expected. */
    public ?array $signIn = null;

    public bool $down = false;

    public bool $hangs = false;

    public ?\Closure $before = null;

    /** @var list<?int> */
    public array $timeouts = [];

    /** @var list<array{status:int, prefix:?string, times:int, reason:?string, message:?string}> */
    private array $failures = [];

    /** @var list<array{match:string, status:int, reason:?string, times:int}> batch parts to fail (by words in the event's title or its path) */
    private array $partFailures = [];

    private int $n = 0;

    /**
     * Connected with these scopes (all five by default), the main calendar ($primary: its id, the account's address)
     * made, and every request answered here. $gmail false: the sign-in didn't allow Gmail.
     */
    public static function install(?array $scopes = null, bool $primary = true): self
    {
        $fake = new self;
        $fake->gmail = FakeGmail::install(false);
        $scopes ??= self::ALL_SCOPES;
        Setting::put('google_scopes', $scopes);
        Setting::put('gmail_scopes', in_array(GmailClient::SCOPE, $scopes, true) ? [GmailClient::SCOPE] : []);
        if ($primary) {
            $fake->calendar(self::ACCOUNT, self::ACCOUNT, true);
        }
        Http::fake(fn (Request $request, array $options = []) => $fake->answer($request, $options));

        return $fake;
    }

    /** Not connected yet (no tokens or scopes saved): for the sign-in itself. Your main calendar is $account. */
    public static function bare(string $account = self::ACCOUNT): self
    {
        $fake = new self;
        $fake->gmail = new FakeGmail;
        $fake->calendar($account, $account, true);
        Http::fake(fn (Request $request, array $options = []) => $fake->answer($request, $options));

        return $fake;
    }

    /** The sign-in ticks these scopes (Google's answer to the code exchange). */
    public function signInWith(array $scopes): self
    {
        $this->signIn = ['access_token' => 'at-new', 'expires_in' => 3600, 'refresh_token' => 'rt-new', 'scope' => implode(' ', $scopes)];

        return $this;
    }

    /** A calendar in your list ($primary: your main one). */
    public function calendar(string $id, string $summary, bool $primary = false, string $role = 'owner', array $extra = []): self
    {
        $this->calendars[$id] = ['entry' => ['kind' => 'calendar#calendarListEntry', 'id' => $id, 'summary' => $summary, 'accessRole' => $role,
            'backgroundColor' => '#9fe1e7', 'timeZone' => 'Europe/London'] + ($primary ? ['primary' => true] : []) + $extra, 'items' => $this->calendars[$id]['items'] ?? []];
        $this->changedAt[$id] ??= [];

        return $this;
    }

    /**
     * A calendar in another Google account (still there, but not in this account's list), or back in the list (false).
     */
    public function away(string $id, bool $away = true): self
    {
        if (isset($this->calendars[$id])) {
            $this->calendars[$id]['away'] = $away;
        }

        return $this;
    }

    /** A calendar gone from your list (its events go with it). */
    public function dropCalendar(string $id): self
    {
        unset($this->calendars[$id], $this->changedAt[$id], $this->script[$id]);

        return $this;
    }

    /**
     * An event (added or changed): Google's own JSON, filled in where not given (id, iCalUID, status, updated, etag,
     * eventType). $start and $end: "2026-12-03 08:00" (a time, UTC) or "2026-12-03" (all day).
     */
    public function event(string $calendarId, array $item): array
    {
        $id = (string) ($item['id'] ?? 'ev'.(++$this->n));
        $item += ['kind' => 'calendar#event', 'iCalUID' => $id.'@google.com', 'status' => 'confirmed', 'eventType' => 'default', 'summary' => '', 'sequence' => 0];
        $item['id'] = $id;
        $item['updated'] = CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s.v\Z');
        $item['etag'] = '"'.(++$this->change).'"';
        $this->calendars[$calendarId]['items'][$id] = $item;
        $this->changedAt[$calendarId][$id] = $this->change;

        return $item;
    }

    /** A timed event: $start and $end as UTC "Y-m-d H:i". */
    public function timed(string $calendarId, string $summary, string $start, string $end, array $extra = []): array
    {
        return $this->event($calendarId, ['summary' => $summary,
            'start' => ['dateTime' => CarbonImmutable::parse($start, 'UTC')->format('Y-m-d\TH:i:s\Z')],
            'end' => ['dateTime' => CarbonImmutable::parse($end, 'UTC')->format('Y-m-d\TH:i:s\Z')]] + $extra);
    }

    /** An all-day event from $first to $last (both days on: Google's end date is the day after). */
    public function allDay(string $calendarId, string $summary, string $first, ?string $last = null, array $extra = []): array
    {
        return $this->event($calendarId, ['summary' => $summary, 'start' => ['date' => $first],
            'end' => ['date' => CarbonImmutable::parse($last ?? $first)->addDay()->format('Y-m-d')]] + $extra);
    }

    /** Change an event (only the fields given). */
    public function change(string $calendarId, string $id, array $fields): array
    {
        return $this->event($calendarId, array_replace($this->calendars[$calendarId]['items'][$id], $fields));
    }

    /** Cancelled (or deleted) in Google: an incremental read gives only its id and status; a full read leaves it out. */
    public function cancel(string $calendarId, string $id): void
    {
        $this->calendars[$calendarId]['items'][$id] = ['kind' => 'calendar#event', 'id' => $id, 'status' => 'cancelled'];
        $this->changedAt[$calendarId][$id] = ++$this->change;
    }

    /** Gone without a trace (as an event deleted long enough ago that Google no longer lists it as cancelled). */
    public function forget(string $calendarId, string $id): void
    {
        unset($this->calendars[$calendarId]['items'][$id], $this->changedAt[$calendarId][$id]);
    }

    /** Every sync token given so far answers 410 from now on. */
    public function expireTokens(): void
    {
        $this->tokenFloor = $this->change + 1;
    }

    /**
     * Fail the next $times calls whose path (after /calendar/v3/, /drive/v3/files/ or the host) starts $prefix (any when
     * null) with $status and Google's reason (else the usual one for the status) and message.
     */
    public function failNext(int $status, ?string $prefix = null, int $times = 1, ?string $reason = null, ?string $message = null): self
    {
        $this->failures[] = ['status' => $status, 'prefix' => $prefix, 'times' => $times, 'reason' => $reason, 'message' => $message];

        return $this;
    }

    /** Fail the next $times batch parts whose event title or path holds $match, with $status and Google's reason. */
    public function failPart(string $match, int $status, ?string $reason = null, int $times = 1): self
    {
        $this->partFailures[] = ['match' => $match, 'status' => $status, 'reason' => $reason, 'times' => $times];

        return $this;
    }

    /** A Drive file attached to calendar entries. */
    public function file(string $id, string $name, string $mime, string $bytes, ?string $modified = null, bool $canDownload = true): self
    {
        $this->files[$id] = ['name' => $name, 'mimeType' => $mime, 'bytes' => $bytes, 'modifiedTime' => $modified ?? '2026-11-20T09:00:00.000Z',
            'size' => strlen($bytes), 'canDownload' => $canDownload];

        return $this;
    }

    /** The requests to one kind of path ("events", "calendarList", "batch", "drive", "token"). */
    public function requestsTo(string $kind): array
    {
        return array_values(array_filter($this->requests, fn ($r) => match ($kind) {
            'events' => (bool) preg_match('#^calendars/[^/]+/events$#', $r['path']) && $r['method'] === 'GET',
            'calendarList' => str_starts_with($r['path'], 'users/me/calendarList'),
            'batch' => $r['path'] === 'batch',
            'drive' => str_starts_with($r['url'], self::DRIVE),
            'token' => $r['path'] === 'token',
            default => false,
        }));
    }

    /** Every request to Google other than the token endpoint and Gmail. */
    public function googleCalls(): int
    {
        return count(array_filter($this->requests, fn ($r) => $r['path'] !== 'token'));
    }

    public function answer(Request $request, array $options = []): mixed
    {
        $url = $request->url();
        if (str_starts_with($url, 'https://gmail.googleapis.com/')) {
            return $this->gmail->answer($request, $options);
        }
        if (str_contains($url, 'api.telegram.org/bot')) {
            $this->telegram[] = $request->data();

            return Http::response(['ok' => true, 'result' => ['message_id' => count($this->telegram)]]);
        }
        $isToken = str_starts_with($url, 'https://oauth2.googleapis.com/token');
        if (! $isToken && ! str_starts_with($url, self::CAL) && ! str_starts_with($url, self::DRIVE) && ! str_starts_with($url, CalendarApi::BATCH_URL)) {
            return null; // the test's own stubs (Anthropic, a feed, …)
        }
        $this->timeouts[] = isset($options['timeout']) ? (int) $options['timeout'] : null;
        $base = strtok($url, '?');
        $path = match (true) {
            $isToken => 'token',
            str_starts_with($url, CalendarApi::BATCH_URL) => 'batch',
            str_starts_with($url, self::DRIVE) => 'drive:'.substr((string) $base, strlen(self::DRIVE)),
            default => rawurldecode(substr((string) $base, strlen(self::CAL))),
        };
        $query = [];
        foreach (explode('&', (string) parse_url($url, PHP_URL_QUERY)) as $pair) {
            if ($pair !== '') {
                [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
                $query[urldecode($k)] = urldecode($v);
            }
        }
        $method = $request->method();
        $this->calls[] = $method.' '.$path.(parse_url($url, PHP_URL_QUERY) ? '?'.parse_url($url, PHP_URL_QUERY) : '');
        $this->requests[] = ['method' => $method, 'url' => $url, 'path' => $path, 'query' => $query, 'body' => $path === 'batch' ? $request->body() : $request->data()];
        if ($this->before) {
            ($this->before)($request, $path);
        }
        if ($this->hangs) {
            Carbon::setTestNow(Carbon::now()->addSeconds($this->timeouts[array_key_last($this->timeouts)] ?? 30));

            return Http::failedConnection();
        }
        if ($isToken && ! $this->down && $this->signIn !== null && ($request->data()['grant_type'] ?? null) === 'authorization_code') {
            return Http::response($this->signIn);
        }
        if ($isToken && ! $this->down) {
            return $this->revoked
                ? Http::response(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400)
                : Http::response(['access_token' => 'at2', 'expires_in' => 3600]);
        }
        if ($this->down) {
            return Http::failedConnection();
        }
        foreach ($this->failures as $i => $failure) {
            if ($failure['times'] > 0 && ($failure['prefix'] === null || str_starts_with($path, $failure['prefix']))) {
                $this->failures[$i]['times']--;

                return self::error($failure['status'], $failure['reason'], $failure['message']);
            }
        }
        if ($path === 'batch') {
            return $this->batch($request);
        }
        if (str_starts_with($path, 'drive:')) {
            return $this->drive(substr($path, 6), $query);
        }

        return $this->calendarAnswer($method, $path, $query, $request->data());
    }

    private function calendarAnswer(string $method, string $path, array $query, array $body): mixed
    {
        // As Google: each call needs a scope the sign-in allowed (the token's scopes are the ones saved).
        $granted = (array) Setting::get('google_scopes');
        $own = (string) Setting::get('own_calendar_id');
        $needs = match (true) {
            // A calendar this app made (Expend's own): "Keep its own calendar" is enough to read and write it.
            $own !== '' && ($path === 'calendars/'.$own || str_starts_with($path, 'calendars/'.$own.'/')) => [CalendarApi::OWN, CalendarApi::FULL],
            str_starts_with($path, 'users/me/calendarList') => [CalendarApi::LIST, CalendarApi::LIST_FULL, CalendarApi::READONLY, CalendarApi::FULL],
            (bool) preg_match('#^calendars/[^/]+/events#', $path) => [CalendarApi::EVENTS, CalendarApi::EVENTS_READONLY, CalendarApi::READONLY, CalendarApi::FULL],
            $method === 'GET' && (bool) preg_match('#^calendars/[^/]+$#', $path) => [CalendarApi::READONLY, CalendarApi::FULL],
            default => [CalendarApi::OWN, CalendarApi::FULL],
        };
        if (array_intersect($needs, $granted) === []) {
            return self::error(403, 'insufficientPermissions');
        }
        if ($method === 'GET' && $path === 'users/me/calendarList') {
            $all = array_values(array_map(fn ($c) => $c['entry'], array_filter($this->calendars, fn ($c) => ! ($c['away'] ?? false))));
            $offset = (int) ($query['pageToken'] ?? 0);
            $page = array_slice($all, $offset, $this->listPageSize);
            $next = $offset + $this->listPageSize < count($all) ? (string) ($offset + $this->listPageSize) : null;

            return Http::response(['kind' => 'calendar#calendarList', 'items' => $page] + ($next !== null ? ['nextPageToken' => $next] : ['nextSyncToken' => 'list-sync']));
        }
        if ($method === 'GET' && preg_match('#^users/me/calendarList/(.+)$#', $path, $m)) {
            $id = $m[1] === 'primary' ? $this->primaryId() : $m[1];

            return $id !== null && isset($this->calendars[$id]) ? Http::response($this->calendars[$id]['entry']) : self::notFound();
        }
        if ($method === 'GET' && preg_match('#^calendars/([^/]+)$#', $path, $m)) {
            $id = $m[1] === 'primary' ? $this->primaryId() : $m[1];

            return $id !== null && isset($this->calendars[$id])
                ? Http::response(['kind' => 'calendar#calendar', 'id' => $id, 'summary' => $this->calendars[$id]['entry']['summary'], 'timeZone' => 'Europe/London'])
                : self::notFound();
        }
        if ($method === 'POST' && $path === 'calendars') {
            $id = 'expend'.(++$this->n).'@group.calendar.google.com';
            $this->writes[] = ['method' => 'POST', 'path' => 'calendars', 'body' => $body];
            $this->calendar($id, (string) ($body['summary'] ?? ''), false, 'owner', array_filter(['description' => $body['description'] ?? null]));

            return Http::response(['kind' => 'calendar#calendar', 'id' => $id] + $body);
        }
        if ($method === 'DELETE' && preg_match('#^calendars/([^/]+)$#', $path, $m)) {
            $this->writes[] = ['method' => 'DELETE', 'path' => $path, 'body' => null];
            if (! isset($this->calendars[$m[1]])) {
                return self::notFound();
            }
            $this->dropCalendar($m[1]);

            return Http::response('', 204);
        }
        if ($method === 'GET' && preg_match('#^calendars/([^/]+)/events$#', $path, $m)) {
            return $this->events($m[1] === 'primary' ? ($this->primaryId() ?? 'primary') : $m[1], $query);
        }

        return Http::response(['error' => ['code' => 400, 'message' => 'Not faked: '.$method.' '.$path]], 400);
    }

    /** events.list: scripted pages first, else a full read (no syncToken) or the changes since a sync token. */
    private function events(string $calendarId, array $query): mixed
    {
        if (! isset($this->calendars[$calendarId])) {
            return self::notFound();
        }
        if (($this->script[$calendarId] ?? []) !== []) {
            $answer = array_shift($this->script[$calendarId]);

            return isset($answer['status']) && is_int($answer['status']) ? Http::response($answer['body'] ?? [], $answer['status']) : Http::response($answer);
        }
        if (isset($query['fields']) && ($query['maxResults'] ?? null) === '1') {
            return Http::response(['summary' => $this->calendars[$calendarId]['entry']['summary'], 'items' => []]);
        }
        $size = $this->pageSize ?? (int) ($query['maxResults'] ?? 250);
        // A page token carries where the read started (its change number), its offset and its kind.
        if (isset($query['pageToken'])) {
            $state = json_decode((string) base64_decode($query['pageToken']), true);
            if (! is_array($state)) {
                return Http::response(['error' => ['code' => 400, 'message' => 'Invalid pageToken', 'errors' => [['reason' => 'invalid']]]], 400);
            }
        } elseif (isset($query['syncToken'])) {
            $since = (int) preg_replace('/\D/', '', $query['syncToken']);
            if ($since < $this->tokenFloor) {
                return Http::response(['error' => ['code' => 410, 'message' => 'Sync token is no longer valid, a full sync is required.',
                    'errors' => [['domain' => 'calendar', 'reason' => 'fullSyncRequired', 'message' => 'Sync token is no longer valid, a full sync is required.']]]], 410);
            }
            $state = ['since' => $since, 'at' => $this->change, 'offset' => 0];
        } else {
            $state = ['since' => null, 'at' => $this->change, 'offset' => 0];
        }
        $items = [];
        foreach ($this->calendars[$calendarId]['items'] as $id => $item) {
            $at = $this->changedAt[$calendarId][$id] ?? 0;
            if ($state['since'] === null) {
                if (($item['status'] ?? '') === 'cancelled') {
                    continue; // a full read leaves cancelled entries out
                }
            } elseif ($at <= $state['since']) {
                continue;
            }
            if (isset($query['iCalUID']) && ($item['iCalUID'] ?? '') !== $query['iCalUID']) {
                continue;
            }
            if (isset($query['privateExtendedProperty'])) {
                [$k, $v] = array_pad(explode('=', $query['privateExtendedProperty'], 2), 2, '');
                if ((string) data_get($item, 'extendedProperties.private.'.$k) !== $v) {
                    continue;
                }
            }
            $items[] = $item;
        }
        $page = array_slice($items, $state['offset'], $size);
        $answer = ['kind' => 'calendar#events', 'summary' => $this->calendars[$calendarId]['entry']['summary'], 'timeZone' => 'Europe/London', 'items' => $page];
        if (count($items) > $state['offset'] + $size) {
            $answer['nextPageToken'] = base64_encode(json_encode(['offset' => $state['offset'] + $size] + $state));
        } else {
            $answer['nextSyncToken'] = 'sync'.$state['at'];
        }

        return Http::response($answer);
    }

    /** A Calendar batch: each part answered as its own request would be (writes only: to events of one calendar). */
    private function batch(Request $request): mixed
    {
        $type = $request->header('Content-Type')[0] ?? '';
        if (! preg_match('/boundary=([^;\s]+)/', $type, $m)) {
            return Http::response(['error' => ['code' => 400, 'message' => 'No boundary']], 400);
        }
        $boundary = trim($m[1], '"');
        $out = '';
        $responseBoundary = 'batch_answer';
        foreach (explode('--'.$boundary, $request->body()) as $chunk) {
            $chunk = ltrim($chunk, "\r\n");
            if ($chunk === '' || str_starts_with($chunk, '--')) {
                continue;
            }
            [$partHeaders, $http] = array_pad(preg_split("/\r?\n\r?\n/", $chunk, 2), 2, '');
            preg_match('/Content-ID:\s*<([^>]+)>/i', $partHeaders, $cid);
            [$head, $json] = array_pad(preg_split("/\r?\n\r?\n/", $http, 2), 2, '');
            preg_match('#^(GET|POST|PUT|PATCH|DELETE) (\S+)#', $head, $line);
            $method = $line[1] ?? 'GET';
            $path = (string) strtok($line[2] ?? '', '?');
            $body = json_decode(trim($json), true);
            [$status, $answer] = $this->write($method, rawurldecode($path), is_array($body) ? $body : null);
            $out .= '--'.$responseBoundary."\r\nContent-Type: application/http\r\nContent-ID: <response-".($cid[1] ?? '').">\r\n\r\n"
                ."HTTP/1.1 {$status} ".($status < 300 ? 'OK' : 'Error')."\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n"
                .($answer === null ? '' : json_encode($answer))."\r\n";
        }
        $out .= '--'.$responseBoundary."--\r\n";

        return Http::response($out, 200, ['Content-Type' => 'multipart/mixed; boundary='.$responseBoundary]);
    }

    /** @return array{0:int, 1:?array} */
    private function write(string $method, string $path, ?array $body): array
    {
        $this->writes[] = ['method' => $method, 'path' => $path, 'body' => $body];
        if (array_intersect([CalendarApi::OWN, CalendarApi::FULL], (array) Setting::get('google_scopes')) === []) {
            return [403, ['error' => ['code' => 403, 'message' => 'Request had insufficient authentication scopes.', 'errors' => [['reason' => 'insufficientPermissions']]]]];
        }
        foreach ($this->partFailures as $i => $failure) {
            if ($failure['times'] > 0 && (str_contains((string) ($body['summary'] ?? ''), $failure['match']) || str_contains($path, $failure['match']))) {
                $this->partFailures[$i]['times']--;
                $reason = $failure['reason'] ?? match ($failure['status']) {
                    429 => 'rateLimitExceeded', 404 => 'notFound', 409 => 'duplicate', default => 'backendError',
                };

                return [$failure['status'], ['error' => ['code' => $failure['status'], 'message' => 'HTTP '.$failure['status'], 'errors' => [['reason' => $reason]]]]];
            }
        }
        if (! preg_match('#^/calendar/v3/calendars/([^/]+)/events(?:/([^/]+))?$#', $path, $m) || ! isset($this->calendars[$m[1]])) {
            return [404, ['error' => ['code' => 404, 'message' => 'Not Found', 'errors' => [['reason' => 'notFound']]]]];
        }
        $calendarId = $m[1];
        $eventId = $m[2] ?? ($body['id'] ?? null);
        if ($method === 'DELETE') {
            if ($eventId === null || ! isset($this->calendars[$calendarId]['items'][$eventId]) || ($this->calendars[$calendarId]['items'][$eventId]['status'] ?? '') === 'cancelled') {
                return [410, ['error' => ['code' => 410, 'message' => 'Resource has been deleted', 'errors' => [['reason' => 'deleted']]]]];
            }
            $this->cancel($calendarId, $eventId);

            return [204, null];
        }
        if ($method === 'POST' && $eventId !== null && isset($this->calendars[$calendarId]['items'][$eventId])
            && ($this->calendars[$calendarId]['items'][$eventId]['status'] ?? '') !== 'cancelled') {
            return [409, ['error' => ['code' => 409, 'message' => 'The requested identifier already exists.', 'errors' => [['reason' => 'duplicate']]]]];
        }
        if ($method === 'PUT' && ($eventId === null || ! isset($this->calendars[$calendarId]['items'][$eventId]))) {
            return [404, ['error' => ['code' => 404, 'message' => 'Not Found', 'errors' => [['reason' => 'notFound']]]]];
        }

        return [200, $this->event($calendarId, ['id' => $eventId] + (array) $body)];
    }

    private function drive(string $path, array $query): mixed
    {
        $export = str_ends_with($path, '/export');
        $id = $export ? substr($path, 0, -7) : $path;
        $file = $this->files[$id] ?? null;
        if ($file === null) {
            return Http::response(['error' => ['code' => 404, 'message' => 'File not found: '.$id.'.', 'errors' => [['reason' => 'notFound']]]], 404);
        }
        if ($export) {
            return Http::response('%PDF-1.4 exported '.$file['name'], 200, ['Content-Type' => 'application/pdf']);
        }
        if (($query['alt'] ?? null) === 'media') {
            return $file['canDownload'] ? Http::response($file['bytes'], 200, ['Content-Type' => $file['mimeType']])
                : self::error(403, 'cannotDownloadFile');
        }

        return Http::response(['id' => $id, 'name' => $file['name'], 'mimeType' => $file['mimeType'], 'size' => (string) $file['size'],
            'modifiedTime' => $file['modifiedTime'], 'capabilities' => ['canDownload' => $file['canDownload']]]);
    }

    private function primaryId(): ?string
    {
        foreach ($this->calendars as $id => $c) {
            if ($c['entry']['primary'] ?? false) {
                return $id;
            }
        }

        return null;
    }

    private static function error(int $status, ?string $reason = null, ?string $message = null): mixed
    {
        $reason ??= match ($status) {
            429 => 'rateLimitExceeded',
            403 => 'insufficientPermissions',
            404 => 'notFound',
            410 => 'fullSyncRequired',
            default => 'backendError',
        };
        $message ??= match (true) {
            $reason === 'accessNotConfigured' => 'Google Calendar API has not been used in project 123 before or it is disabled. Enable it by visiting the API library, then retry.',
            $reason === 'insufficientPermissions' => 'Request had insufficient authentication scopes.',
            default => 'HTTP '.$status,
        };

        return Http::response(['error' => ['code' => $status, 'message' => $message, 'errors' => [['domain' => 'global', 'reason' => $reason, 'message' => $message]],
            'status' => $status === 403 ? 'PERMISSION_DENIED' : null]], $status);
    }

    private static function notFound(): mixed
    {
        return Http::response(['error' => ['code' => 404, 'message' => 'Not Found', 'errors' => [['domain' => 'global', 'reason' => 'notFound', 'message' => 'Not Found']]]], 404);
    }
}
