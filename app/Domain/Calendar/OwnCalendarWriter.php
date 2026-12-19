<?php

namespace App\Domain\Calendar;

use App\Domain\Audit\AuditLog;
use App\Domain\Gmail\GmailClient;
use App\Domain\Google\Batch;
use App\Domain\Google\CalendarApi;
use App\Domain\Google\GoogleAuth;
use App\Domain\Google\GoogleError;
use App\Models\OwnCalendarEvent;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Writes Expend's own "Expend" calendar in Google (Stage C6): what OwnCalendarPlan says it should hold, compared with
 * what was written before (own_calendar_events, a hash per event), and only the difference sent, in batches of at most
 * 50 (Google\Batch), at most 200 changes a run (the rest next run), within 60 seconds.
 *
 * Law 4: this is the only place Expend writes to a calendar, and it writes only to the calendar it made itself
 * (Google\CalendarApi refuses any other id before a request is made). Every event carries a fixed id and a hidden mark
 * (expend=1): with nothing recorded here (a first run on a calendar made before, a restored backup) the calendar's
 * events are listed by that mark and taken back first, so nothing is written twice. Nobody is ever emailed
 * (sendUpdates=none). The reader never reads this calendar as jobs.
 *
 * Only when "Expend's own calendar" is on and Google allowed Expend to keep its own calendar; otherwise nothing is sent.
 * If you delete the calendar in Google, Expend doesn't make it again: it switches the feature off and says so in
 * Settings. Connecting another Google account makes that account its own calendar; the calendar made in each account is
 * remembered (own_calendar_ids), so going back to an account picks its calendar up again (ResetCalendarSync), and before
 * making one Expend looks in your calendar list for one it made earlier (an answer lost on the way back).
 */
final class OwnCalendarWriter
{
    public const LOCK = 'calendar:own';

    public const LOCK_SECONDS = 600;

    /** Seconds a run writes for (checked between batches). */
    public const BUDGET = 60;

    /** The most changes sent in one run. */
    public const MAX_CHANGES = 200;

    /** How often a run that changed nothing writes its result again (it's watched by the to-do list's cache). */
    public const WRITE_EVERY_MINUTES = 55;

    public const NAME = 'Expend';

    public const DESCRIPTION = 'Written by Expend: your jobs, bills, invoice due dates and tax dates. No amounts. Expend never reads this calendar as jobs.';

    public const REMOVED = 'You removed the Expend calendar in Google, so Expend stopped writing to it. Turn it on again here to make a new one.';

    /** Switched on, but Google hasn't let Expend keep its own calendar (yet): nothing is written, and nothing is wrong. */
    public const NOT_ALLOWED = 'Waits for Google: press '.GoogleAuth::BUTTON.' and tick “Keep its own Expend calendar”.';

    /** Before the Google sign-in is set up (no client id and secret saved), there's no button to press yet. */
    public const NOT_SET_UP = 'Waits for Google: set up the Google sign-in under Gmail first.';

    /** Switched off by "Remove the Expend calendar from Google": it's gone from Google with everything in it. */
    public const REMOVED_BY_YOU = 'Removed from Google. Switch it on to make a new Expend calendar.';

    public const STOPPED = 'Google stopped letting Expend keep its own calendar. Press '.GoogleAuth::BUTTON.' in Settings › Integrations.';

    public const SLOW = 'Google asked Expend to slow down; it’ll write the rest in 15 minutes.';

    public const NO_ANSWER = 'Google’s calendar didn’t answer; Expend tries again in 15 minutes.';

    public const FAILED = 'Google refused some changes to the Expend calendar; Expend tries them again in 15 minutes.';

    private CarbonImmutable $deadline;

    private string $calendarId = '';

    /** @var array{inserted:int, updated:int, deleted:int, failed:int, waiting:int} */
    private array $counts = ['inserted' => 0, 'updated' => 0, 'deleted' => 0, 'failed' => 0, 'waiting' => 0];

    /** @var list<string> refs written this run (for the audit) */
    private array $refs = [];

    /** Words for a run that stopped (null: it went fine). */
    private ?string $error = null;

    private bool $removed = false;

    /** Google stopped letting Expend write its calendar during this run. */
    private bool $stopped = false;

    /**
     * One run. $trigger is schedule (after a calendar read), check (the daily check: every event in Google compared with
     * what Expend wrote, and any that drifted rewritten) or button. Returns how it went.
     *
     * @return array{ran:bool, ok:bool, busy:bool, message:?string, inserted:int, updated:int, deleted:int, failed:int, waiting:int}
     */
    public function run(string $trigger = 'schedule'): array
    {
        if (! Setting::get('own_calendar_on') || ! CalendarApi::canOwn()) {
            return ['ran' => false, 'ok' => true, 'busy' => false, 'message' => null] + $this->counts;
        }
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
        if (! $lock->get()) {
            return ['ran' => false, 'ok' => true, 'busy' => true, 'message' => null] + $this->counts;
        }
        $this->deadline = CarbonImmutable::now()->addSeconds(self::BUDGET);
        try {
            GoogleAuth::within($this->deadline, fn () => $this->write($trigger));
        } catch (GoogleError $e) {
            $this->trouble($e);
        } catch (ConnectionException) {
            $this->error ??= self::NO_ANSWER;
        } finally {
            $lock->release();
        }
        $written = $this->counts['inserted'] + $this->counts['updated'] + $this->counts['deleted'];
        if ($written + $this->counts['failed'] > 0 && ! $this->removed) {
            AuditLog::record('calendar.own_written', 'Settings', null, $this->counts + ['refs' => array_slice($this->refs, 0, 50)], null, 'system');
        }
        if ($this->error === null && $this->counts['failed'] > 0) {
            $this->error = self::FAILED;
        }
        $this->remember($written);

        return ['ran' => true, 'ok' => $this->error === null && ! $this->removed, 'busy' => false, 'message' => $this->removed ? self::REMOVED : $this->error] + $this->counts;
    }

    /**
     * What Settings says about Expend's calendar: switched off, not allowed, removed in Google, the last trouble, or
     * when it was last written.
     */
    public static function status(): string
    {
        $result = Setting::get('own_calendar_result');
        $result = is_array($result) ? $result : [];
        if (! Setting::get('own_calendar_on')) {
            return match (true) {
                (bool) ($result['removed_by_you'] ?? false) => self::REMOVED_BY_YOU,
                (bool) ($result['removed'] ?? false) => self::REMOVED,
                default => 'Switched off: Expend doesn’t write its calendar. Anything it wrote stays in Google.',
            };
        }
        if (! CalendarApi::canOwn()) {
            // The button's own words: "Connect Google" before the first connection; no button before the sign-in is set up.
            return GmailClient::configured() ? str_replace(GoogleAuth::BUTTON, GoogleAuth::button(), self::NOT_ALLOWED) : self::NOT_SET_UP;
        }
        if ($result === []) {
            // Just switched on (the toast said the same), or never written yet.
            return Setting::get('own_calendar_id') !== null
                ? 'Expend brings its calendar up to date within the next few minutes.'
                : 'Expend makes its calendar in Google within the next 15 minutes.';
        }
        if (($result['ok'] ?? true) === false) {
            return (string) ($result['message'] ?? self::FAILED);
        }
        if (! empty($result['written_at'])) {
            $n = (int) ($result['changes'] ?? 0);

            return 'Last written '.self::when((string) $result['written_at']).': '.$n.' '.($n === 1 ? 'change.' : 'changes.')
                .(($result['waiting'] ?? 0) > 0 ? ' More follow in the next few minutes.' : '');
        }

        return 'Up to date: nothing has needed writing yet.';
    }

    /**
     * Delete Expend's calendar from Google with everything in it (a separate press, after a sheet) and switch writing
     * off. Your own calendars aren't touched: CalendarApi deletes only Expend's own. Returns the words for the toast.
     */
    public static function remove(): string
    {
        $id = (string) Setting::get('own_calendar_id');
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw new \RuntimeException('Expend is writing its calendar right now. Try again in a minute.');
        }
        try {
            if ($id !== '') {
                try {
                    CalendarApi::deleteOwnCalendar($id);
                } catch (GoogleError $e) {
                    if (! in_array($e->status, [404, 410], true)) {
                        throw $e; // already gone is fine; anything else is said
                    }
                }
            }
            Setting::put('own_calendar_on', false);
            Setting::put('own_calendar_id', null);
            // Removed by you: the line under the switch says so (not "anything it wrote stays in Google").
            Setting::put('own_calendar_result', ['ok' => true, 'removed_by_you' => true, 'at' => now()->toIso8601String()]);
            self::forget($id);
            OwnCalendarEvent::query()->delete();
        } finally {
            $lock->release();
        }
        AuditLog::record('calendar.own_deleted', 'Settings', ['calendar' => $id !== '' ? $id : null], ['own_calendar_on' => false]);

        return 'Removed the Expend calendar from Google.';
    }

    private function write(string $trigger): void
    {
        $this->calendarId = (string) Setting::get('own_calendar_id');
        $made = false;
        if ($this->calendarId === '') {
            $made = $this->make();
        }
        // Rows written to another calendar (one made before, in another account) are forgotten: that calendar stays as it is.
        OwnCalendarEvent::query()->where('calendar_id', '!=', $this->calendarId)->delete();

        $desired = [];
        foreach ((new OwnCalendarPlan)->desired() as $ref => $item) {
            $payload = OwnCalendarPlan::payload($this->calendarId, $ref, $item);
            $desired[$ref] = ['payload' => $payload, 'sha' => OwnCalendarPlan::sha($payload), 'first' => $item['first']];
        }

        $extra = [];
        if (! $made && ($trigger === 'check' || ! OwnCalendarEvent::query()->exists())) {
            $extra = $this->reconcile($desired);
            if ($this->removed) {
                return;
            }
        }

        $rows = OwnCalendarEvent::query()->get()->keyBy('ref');
        $changes = [...$extra];
        foreach ($desired as $ref => $want) {
            $row = $rows[$ref] ?? null;
            $insert = $row === null || $row->status === 'deleted' || ($row->status === 'failed' && $row->written_at === null);
            if ($insert || $row->content_sha1 !== $want['sha']) {
                $changes[] = ['op' => $insert ? 'insert' : 'update', 'ref' => $ref, 'event' => $want['payload']['id'], 'body' => $want['payload'], 'sha' => $want['sha'],
                    'first' => $want['first'], 'tries' => 0];
            }
        }
        foreach ($rows as $ref => $row) {
            if (isset($desired[$ref]) || $row->status === 'deleted') {
                continue;
            }
            if ($row->written_at === null) {
                $row->delete(); // never reached Google: nothing to take back

                continue;
            }
            $changes[] = ['op' => 'delete', 'ref' => $ref, 'event' => $row->google_event_id, 'body' => null, 'sha' => null, 'first' => null, 'tries' => 0];
        }
        if ($changes === []) {
            return;
        }
        // The nearest dates first, then what's to take off; at most MAX_CHANGES a run.
        $today = CarbonImmutable::now()->setTimezone(OwnCalendarPlan::TZ)->startOfDay();
        usort($changes, fn ($a, $b) => [$a['first'] === null, $a['first'] === null ? 0 : abs($today->diffInDays(CarbonImmutable::parse($a['first']), false))]
            <=> [$b['first'] === null, $b['first'] === null ? 0 : abs($today->diffInDays(CarbonImmutable::parse($b['first']), false))]);
        $this->counts['waiting'] = max(0, count($changes) - self::MAX_CHANGES);
        $queue = array_slice($changes, 0, self::MAX_CHANGES);

        while ($queue !== []) {
            if (CarbonImmutable::now()->gte($this->deadline->subSeconds(5))) {
                $this->counts['waiting'] += count($queue);

                return;
            }
            $batch = array_splice($queue, 0, Batch::MAX_PARTS);
            $parts = [];
            foreach ($batch as $i => $change) {
                $method = ['insert' => 'POST', 'update' => 'PUT', 'delete' => 'DELETE'][$change['op']];
                $parts[] = CalendarApi::writePart('p'.$i, $this->calendarId, $method, $change['op'] === 'insert' ? null : $change['event'], $change['body']);
            }
            $answers = CalendarApi::batch($this->calendarId, $parts);
            foreach ($batch as $i => $change) {
                $again = $this->answered($change, $answers['p'.$i] ?? ['status' => 0, 'body' => null, 'reason' => null]);
                if ($this->removed || $this->stopped) {
                    return;
                }
                if ($again !== null) {
                    $queue[] = $again;
                }
            }
        }
    }

    /**
     * The first run: Expend's calendar is made in Google (summary "Expend", London time). Before that, when Google lets
     * Expend see your calendar list, a calendar Expend made earlier in this account is looked for (the answer to an
     * earlier "make it" lost on the way back, or one made before own_calendar_ids remembered it) and taken back instead,
     * so one account never gets two. Returns true when a new calendar was made (false: one was found, and its events are
     * taken back by reconcile()).
     */
    private function make(): bool
    {
        $found = $this->findMine();
        if ($found !== null) {
            Setting::put('own_calendar_id', $found);
            OwnCalendarEvent::query()->delete();
            $this->calendarId = $found;
            self::rememberFor(self::account(), $found);
            AuditLog::record('calendar.own_found', 'Settings', null, ['name' => self::NAME, 'calendar' => $found], 'Expend’s calendar from before, found in your Google account', 'system');

            return false;
        }
        $made = CalendarApi::createOwnCalendar(['summary' => self::NAME, 'description' => self::DESCRIPTION, 'timeZone' => OwnCalendarPlan::TZ]);
        $id = (string) ($made['id'] ?? '');
        if ($id === '') {
            throw new GoogleError('Google didn’t make the Expend calendar.', 0, 'no_id');
        }
        Setting::put('own_calendar_id', $id);
        OwnCalendarEvent::query()->delete();
        $this->calendarId = $id;
        self::rememberFor(self::account(), $id);
        AuditLog::record('calendar.own_created', 'Settings', null, ['name' => self::NAME, 'calendar' => $id], null, 'system');

        return true;
    }

    /**
     * A calendar Expend made earlier in this account, from your calendar list (only when Google lets Expend see it):
     * the one remembered for this account if it's listed, else the first that madeByExpend() recognises. Null: none.
     */
    private function findMine(): ?string
    {
        if (! CalendarApi::canList()) {
            return null;
        }
        $remembered = self::remembered()[self::account()] ?? null;
        $mine = [];
        $token = null;
        do {
            $page = CalendarApi::calendars($token);
            foreach ($page['items'] as $item) {
                if (is_array($item) && self::madeByExpend($item)) {
                    $mine[] = (string) $item['id'];
                }
            }
            $token = $page['next'];
        } while ($token !== null);

        return $mine === [] ? null : (in_array($remembered, $mine, true) ? $remembered : $mine[0]);
    }

    /**
     * Whether a calendar in your list is one Expend made: yours (owner), called "Expend", with Expend's description, and
     * an id Google gives a calendar made that way. The reader never offers it as a calendar to read.
     */
    public static function madeByExpend(array $listEntry): bool
    {
        $id = (string) ($listEntry['id'] ?? '');

        return $id !== '' && ! ($listEntry['deleted'] ?? false) && ($listEntry['accessRole'] ?? '') === 'owner'
            && str_ends_with(strtolower($id), '@group.calendar.google.com')
            && trim((string) ($listEntry['summary'] ?? '')) === self::NAME
            && str_starts_with(trim((string) ($listEntry['description'] ?? '')), 'Written by Expend');
    }

    /** @return array<string, string> the Expend calendar made in each Google account, by account (lower case) */
    public static function remembered(): array
    {
        $ids = Setting::get('own_calendar_ids');

        return is_array($ids) ? array_filter($ids, fn ($id, $account) => is_string($id) && $id !== '' && is_string($account) && $account !== '', ARRAY_FILTER_USE_BOTH) : [];
    }

    /** Remember $id as the Expend calendar in $account (null: forget that account's). */
    public static function rememberFor(string $account, ?string $id): void
    {
        $account = mb_strtolower(trim($account));
        if ($account === '') {
            return;
        }
        $ids = self::remembered();
        if ($id === null || $id === '') {
            unset($ids[$account]);
        } else {
            $ids[$account] = $id;
        }
        Setting::put('own_calendar_ids', $ids);
    }

    /** Forget a calendar that's gone (removed by you, or deleted in Google), whichever account it was in. */
    private static function forget(string $id): void
    {
        if ($id === '') {
            return;
        }
        $ids = self::remembered();
        $left = array_filter($ids, fn ($one) => $one !== $id);
        if ($left !== $ids) {
            Setting::put('own_calendar_ids', $left);
        }
    }

    /** The Google account Expend is connected to (lower case; '' when not known). */
    private static function account(): string
    {
        return mb_strtolower(trim((string) (Setting::get('gmail_account') ?: Setting::get('gmail_last_account') ?: '')));
    }

    /**
     * The calendar's events carrying Expend's mark, compared with what Expend recorded: an event nothing here knows about
     * is taken back (adopted by its ref), one that no longer says what Expend wrote is written again, one gone from
     * Google is written again, and extra copies of one ref are taken off. Returns those extra deletes.
     *
     * @param  array<string, array{payload:array, sha:string, first:string}>  $desired
     * @return list<array>
     */
    private function reconcile(array $desired): array
    {
        $remote = [];
        $token = null;
        do {
            try {
                $page = CalendarApi::ownEvents($this->calendarId, $token);
            } catch (GoogleError $e) {
                if ($e->status === 404 || $e->status === 410) {
                    $this->gone();

                    return [];
                }

                throw $e;
            }
            array_push($remote, ...$page['items']);
            $token = $page['next'];
        } while ($token !== null);

        $byRef = [];
        $extra = [];
        foreach ($remote as $event) {
            $ref = (string) data_get($event, 'extendedProperties.private.expend_ref', '');
            $id = (string) ($event['id'] ?? '');
            if ($ref === '' || $id === '' || ($event['status'] ?? '') === 'cancelled') {
                continue;
            }
            $fixed = OwnCalendarPlan::eventId($this->calendarId, $ref);
            if (isset($byRef[$ref])) {
                // Two of one: the one under the fixed id stays.
                $drop = $id === $fixed ? $byRef[$ref] : $event;
                if ($id === $fixed) {
                    $byRef[$ref] = $event;
                }
                $extra[] = ['op' => 'delete', 'ref' => null, 'event' => (string) $drop['id'], 'body' => null, 'sha' => null, 'first' => null, 'tries' => 0];

                continue;
            }
            $byRef[$ref] = $event;
        }

        $rows = OwnCalendarEvent::query()->get()->keyBy('ref');
        foreach ($byRef as $ref => $event) {
            $row = $rows[$ref] ?? null;
            $want = $desired[$ref] ?? null;
            $same = $want !== null && OwnCalendarPlan::shape($event) === OwnCalendarPlan::shape($want['payload']) && (string) $event['id'] === $want['payload']['id'];
            $attrs = ['google_event_id' => (string) $event['id'], 'calendar_id' => $this->calendarId, 'status' => 'written', 'error' => null,
                'content_sha1' => $same ? $want['sha'] : str_repeat('0', 40), 'written_at' => $row?->written_at ?? now()];
            if ($want !== null && ! $same && (string) $event['id'] !== $want['payload']['id']) {
                // Taken back under another id: it goes, and the event is written under its fixed id.
                $extra[] = ['op' => 'delete', 'ref' => null, 'event' => (string) $event['id'], 'body' => null, 'sha' => null, 'first' => null, 'tries' => 0];
                $attrs = ['status' => 'deleted', 'google_event_id' => $want['payload']['id']] + $attrs;
            }
            OwnCalendarEvent::query()->updateOrCreate(['ref' => $ref], $attrs);
        }
        // Written before but not in Google any more (deleted there): written again.
        foreach ($rows as $ref => $row) {
            if (! isset($byRef[$ref]) && $row->status === 'written') {
                $row->update(['status' => 'deleted']);
            }
        }

        return $extra;
    }

    /**
     * One part's answer. Returns the change to send again in a later batch: an insert Google already has (409) goes
     * again as an update, an update of an event Google never had (404) goes again as an insert. An insert that meets
     * 404 means the calendar itself is gone.
     */
    private function answered(array $change, array $answer): ?array
    {
        $status = (int) $answer['status'];
        $ref = $change['ref'];
        $row = $ref === null ? null : OwnCalendarEvent::query()->where('ref', $ref)->first();
        $ok = $status >= 200 && $status < 300;

        if ($change['op'] === 'delete') {
            if ($ok || in_array($status, [404, 410], true)) {
                $row?->update(['status' => 'deleted', 'error' => null]);
                $this->counts['deleted']++;
                if ($ref !== null) {
                    $this->refs[] = $ref;
                }

                return null;
            }
        } elseif ($ok) {
            OwnCalendarEvent::query()->updateOrCreate(['ref' => $ref], ['google_event_id' => $change['event'], 'calendar_id' => $this->calendarId,
                'content_sha1' => $change['sha'], 'status' => 'written', 'error' => null, 'written_at' => now()]);
            $this->counts[$change['op'] === 'insert' ? 'inserted' : 'updated']++;
            $this->refs[] = $ref;

            return null;
        } elseif ($change['op'] === 'insert' && $status === 409 && $change['tries'] < 1) {
            return ['op' => 'update', 'tries' => $change['tries'] + 1] + $change;
        } elseif ($change['op'] === 'insert' && $status === 404 && $this->calendarGone()) {
            $this->gone();

            return null;
        } elseif ($change['op'] === 'update' && in_array($status, [404, 410], true) && $change['tries'] < 1) {
            return ['op' => 'insert', 'tries' => $change['tries'] + 1] + $change;
        }

        if ($status === 403 && in_array($answer['reason'], ['insufficientPermissions', 'ACCESS_TOKEN_SCOPE_INSUFFICIENT'], true)) {
            // Taken back in your Google account while writing: the run stops, nothing more is tried until you reconnect.
            $this->trouble(new GoogleError('Google Calendar said: insufficient permissions.', 403, (string) $answer['reason']));
            $this->stopped = true;

            return null;
        }
        if ($status === 429 || ($status === 403 && in_array($answer['reason'], ['rateLimitExceeded', 'userRateLimitExceeded', 'quotaExceeded', 'dailyLimitExceeded'], true))) {
            $this->counts['waiting']++; // left for the next run

            return null;
        }
        $words = $status === 0 ? 'Google didn’t answer for this event.' : 'Google said: '.mb_substr((string) (data_get($answer['body'], 'error.message') ?: 'HTTP '.$status), 0, 250);
        if ($ref !== null) {
            OwnCalendarEvent::query()->updateOrCreate(['ref' => $ref], ($row === null ? ['google_event_id' => $change['event'], 'calendar_id' => $this->calendarId,
                'content_sha1' => str_repeat('0', 40)] : []) + ['status' => 'failed', 'error' => $words]);
        }
        $this->counts['failed']++;

        return null;
    }

    /**
     * An insert Google answered "not found": asked once more whether the calendar itself is still there, so one odd
     * answer never switches the feature off.
     */
    private function calendarGone(): bool
    {
        try {
            CalendarApi::ownCalendar($this->calendarId);

            return false;
        } catch (GoogleError $e) {
            return $e->status === 404 || $e->status === 410;
        }
    }

    /** You deleted the calendar in Google: writing stops, the switch goes off, and it isn't made again. */
    private function gone(): void
    {
        if ($this->removed) {
            return;
        }
        $this->removed = true;
        $id = $this->calendarId;
        Setting::put('own_calendar_on', false);
        Setting::put('own_calendar_id', null);
        self::forget($id);
        OwnCalendarEvent::query()->delete();
        AuditLog::record('calendar.own_removed_in_google', 'Settings', ['calendar' => $id], ['own_calendar_on' => false], self::REMOVED, 'system');
    }

    /** Google's refusal of a whole request: why the run stopped, in words. */
    private function trouble(GoogleError $e): void
    {
        $message = mb_strtolower($e->getMessage());
        $switchedOff = $e->status === 403 && ($e->reason === 'accessNotConfigured' || str_contains($message, 'has not been used') || str_contains($message, 'is disabled'));
        $this->error = match (true) {
            $e->reason === 'invalid_grant' || $e->reason === 'not_connected' => CalendarReader::ENDED,
            $switchedOff => CalendarReader::SWITCHED_OFF,
            $e->status === 403 && in_array($e->reason, ['insufficientPermissions', 'ACCESS_TOKEN_SCOPE_INSUFFICIENT', 'PERMISSION_DENIED', 'forbidden'], true) => self::STOPPED,
            $e->rateLimited => self::SLOW,
            $e->status >= 500 || $e->status === 0 => self::NO_ANSWER,
            default => mb_substr($e->getMessage(), 0, 300),
        };
        if ($this->error === self::STOPPED) {
            // Taken back in your Google account: nothing more is tried until you reconnect, and Settings says why.
            Setting::put('google_scopes', array_values(array_diff((array) Setting::get('google_scopes'), [CalendarApi::OWN, CalendarApi::FULL])));
        }
        if ($this->error !== self::SLOW && $this->error !== self::NO_ANSWER && ! in_array($this->error, [CalendarReader::ENDED, CalendarReader::SWITCHED_OFF, self::STOPPED], true)) {
            report($e);
        }
    }

    /**
     * own_calendar_result for Settings and Health: {ok, message, at, inserted, updated, deleted, failed, waiting,
     * written_at, changes, failing_since, removed}. A run that changes nothing writes it again only when it says
     * something new or it's nearly an hour old.
     */
    private function remember(int $written): void
    {
        $was = Setting::get('own_calendar_result');
        $was = is_array($was) ? $was : [];
        $ok = $this->error === null && ! $this->removed;
        $message = $this->removed ? self::REMOVED : $this->error;
        $old = true;
        try {
            $old = ! isset($was['at']) || CarbonImmutable::parse((string) $was['at'])->lte(CarbonImmutable::now()->subMinutes(self::WRITE_EVERY_MINUTES));
        } catch (Throwable) {
        }
        $same = ($was['ok'] ?? null) === $ok && ($was['message'] ?? null) === $message && (int) ($was['waiting'] ?? 0) === $this->counts['waiting'];
        if ($written === 0 && $this->counts['failed'] === 0 && $same && ! $old) {
            return;
        }
        $now = now()->toIso8601String();
        Setting::put('own_calendar_result', ['ok' => $ok, 'message' => $message, 'at' => $now] + $this->counts + [
            'written_at' => $written > 0 ? $now : ($was['written_at'] ?? null),
            'changes' => $written > 0 ? $written : ($was['changes'] ?? 0),
            // Health says so after two hours of trouble: from the first run that failed, cleared by one that works.
            'failing_since' => $ok ? null : ($was['failing_since'] ?? $now),
            'removed' => $this->removed,
        ]);
    }

    private static function when(string $at): string
    {
        try {
            $time = CarbonImmutable::parse($at)->setTimezone(OwnCalendarPlan::TZ);
        } catch (Throwable) {
            return $at;
        }

        return $time->isSameDay(CarbonImmutable::now()->setTimezone(OwnCalendarPlan::TZ)) ? $time->format('H:i') : $time->format('j M, H:i');
    }
}
