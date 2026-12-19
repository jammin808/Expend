<?php

namespace App\Domain\Calendar;

use App\Domain\Audit\AuditLog;
use App\Domain\Clients\ClientDomains;
use App\Domain\Google\CalendarApi;
use App\Domain\Google\GoogleAuth;
use App\Domain\Google\GoogleError;
use App\Jobs\FindJobs;
use App\Models\CalendarSource;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Reads your calendar (Stage C). With Google's permission to read calendars it reads the calendars you ticked straight
 * from Google, every 15 minutes, only what changed (sync tokens); otherwise it reads the secret-address feed hourly, as
 * before (CalendarSync). Only one writes calendar_events at a time: the whole run holds Cache::lock('calendar:sync'),
 * which the feed's load() and Sync now share.
 *
 * Google's way: a full read the first time (from the start of the year four years back), then only changes, page by
 * page. An incremental sync token is stored only after the last page (a run cut short repeats from the old one, and
 * every write is by key, so repeating is harmless); a full read stores its page token after each page, so a big first
 * read carries on over several runs. 410 means "read everything again": the links stay (same keys). Expend never writes
 * to your calendars here (law 4): it only reads.
 *
 * Writes that change nothing aren't made: an entry Google sends again unchanged isn't written, versions seen again only
 * move last_seen_at on, and the run's own bookkeeping (tokens, last_ok_at) never touches updated_at. So the to-do list's
 * cache, which watches these tables, is emptied only when your calendar really changed.
 */
final class CalendarReader
{
    public const LOCK = 'calendar:sync';

    public const LOCK_SECONDS = 120;

    /** Seconds a queued run reads for (checked between pages); Sync now in the web request reads for less. */
    public const BUDGET = 45;

    public const BUTTON_BUDGET = 20;

    /** The feed is read hourly: a 15-minute run skips it until this many minutes have passed. */
    public const FEED_EVERY_MINUTES = 55;

    /** How often an unchanged result is written again (calendar_synced_at, calendar_last_result). */
    public const WRITE_EVERY_MINUTES = 55;

    /** The calendar list is read at most this often (and on every Sync now). */
    public const LIST_EVERY_MINUTES = 60;

    public const LISTED_KEY = 'calendar:listed';

    /** Set while the feed stands in for a Calendar API that isn't switched on (read hourly meanwhile). */
    public const FEED_FALLBACK_KEY = 'calendar:feed-fallback';

    /** Google's own calendars that are never yours to read as work. */
    public const SKIPPED = ['#holiday@group.v.calendar.google.com', '#contacts@group.v.calendar.google.com', '#weather@group.v.calendar.google.com'];

    public const BUSY = 'Expend is checking your calendar right now. Try again in a minute.';

    public const ENDED = 'Google ended Expend’s connection. Press '.GoogleAuth::BUTTON.' in Settings › Integrations.';

    public const STOPPED = 'Google stopped letting Expend read your calendar. '.GoogleAuth::BUTTON.' in Settings › Integrations.';

    public const SWITCHED_OFF = 'Google Calendar isn’t switched on for Expend’s Google project. Switch on “Google Calendar API” in Google Cloud (APIs & Services), then press Sync now.';

    public const SLOW = 'Google asked Expend to slow down; it’ll try again in 15 minutes.';

    public const NO_ANSWER = 'Google’s calendar didn’t answer; it’ll try again in 15 minutes.';

    public const GONE = 'This calendar has gone from your Google account.';

    /** When a run started (last_ok_at of each calendar it read to the end). */
    private CarbonImmutable $started;

    private CarbonImmutable $deadline;

    /** Rows added, changed or removed in this run. */
    private int $changed = 0;

    /** Entries left out because another ticked calendar has them too. */
    private int $twice = 0;

    /** Calendars read to the end in this run. */
    private int $done = 0;

    /** Every ticked calendar was read to the end. */
    private bool $complete = true;

    /** The first error in this run (words for you) and Google's reason. */
    private ?string $error = null;

    private ?string $reason = null;

    /** Ticked calendars, best first (the main one, then the oldest): id => rank. */
    private array $rank = [];

    /**
     * Keys taken off as cancelled or gone in this run while another ticked calendar may still hold the same entry (an
     * invitation copied onto a shared crew calendar is kept once, from the calendar that comes first): key => {uid, from}.
     * adoptCopies() asks those calendars before the entry is treated as gone.
     */
    private array $orphans = [];

    private ?string $ownDomain = null;

    /** api when Google lets Expend read your calendars; ics when only the secret address is saved; off otherwise. */
    public static function mode(): string
    {
        if (CalendarApi::canRead()) {
            return 'api';
        }

        return Setting::get('calendar_ics_url') ? 'ics' : 'off';
    }

    /** Whether the hourly feed read is due (the 15-minute schedule skips it until then). */
    public static function feedDue(): bool
    {
        $last = null;
        foreach ([Setting::get('calendar_synced_at'), data_get(Setting::get('calendar_last_result'), 'at')] as $at) {
            try {
                $at = is_string($at) && $at !== '' ? CarbonImmutable::parse($at) : null;
            } catch (Throwable) {
                $at = null;
            }
            if ($at !== null && ($last === null || $at->gt($last))) {
                $last = $at;
            }
        }

        return $last === null || $last->lte(CarbonImmutable::now()->subMinutes(self::FEED_EVERY_MINUTES));
    }

    /** The start of what's kept: the start of the year four years back (London), as the feed. */
    public static function windowStart(?CarbonImmutable $at = null): CarbonImmutable
    {
        return ($at ?? CarbonImmutable::now())->setTimezone('Europe/London')->subYears(4)->startOfYear();
    }

    public static function windowEnd(): CarbonImmutable
    {
        return CarbonImmutable::now()->addYear();
    }

    /**
     * One run: $trigger is schedule, button (Sync now) or full (the weekly full read). Returns how it went: ok, mode,
     * message (words for you), changed (rows), entries (the feed's count), done (every ticked calendar read to the end),
     * calendars (read to the end in this run), busy (another run holds the lock).
     *
     * @return array{ok:bool, mode:string, message:string, changed:int, entries:int, done:bool, calendars:int, busy:bool}
     */
    public function run(string $trigger = 'schedule', int $budget = self::BUDGET): array
    {
        $mode = self::mode();
        if ($mode === 'off') {
            return self::outcome(true, 'off', 'Not connected.');
        }
        if ($mode === 'ics') {
            return $this->runFeed();
        }

        $result = $this->runApi($trigger, $budget);
        // Google Calendar isn't switched on in your Google project: the secret address keeps the calendar going meanwhile.
        // Hourly, as the feed always was (its own clock: the API's tries are written every 15 minutes); Sync now reads it.
        if ($this->reason === 'accessNotConfigured' && Setting::get('calendar_ics_url')
            && ($trigger === 'button' ? Cache::put(self::FEED_FALLBACK_KEY, true, self::FEED_EVERY_MINUTES * 60) : Cache::add(self::FEED_FALLBACK_KEY, true, self::FEED_EVERY_MINUTES * 60))) {
            $feed = $this->runFeed($result['message']);

            return ['ok' => false, 'message' => $result['message']] + $feed;
        }

        return $result;
    }

    /** The secret-address feed, read as before (CalendarSync), with its result kept for Settings and Health. */
    private function runFeed(?string $apiTrouble = null): array
    {
        // A calendar Google's reading had is read in full again once it's back: the feed replaces its entries.
        DB::table('calendar_sources')->where('kind', 'api')->where(fn ($q) => $q->whereNotNull('sync_token')->orWhereNotNull('full_page_token'))
            ->update(['sync_token' => null, 'full_page_token' => null, 'full_started_at' => null]);
        $sync = app(CalendarSync::class);
        try {
            $count = $sync->sync();
        } catch (EmptyFeed $e) {
            // Kept, and not counted as a refresh: if it keeps happening, the to-do list says the calendar isn't updating.
            $this->remember(false, 'ics', $apiTrouble ?? $e->getMessage(), 0, true);

            return self::outcome(false, 'ics', $e->getMessage(), entries: $e->kept);
        } catch (FeedBusy) {
            return self::outcome(false, 'ics', self::BUSY, busy: true);
        } catch (Throwable $e) {
            $this->remember(false, 'ics', $apiTrouble ?? $e->getMessage(), 0, true);

            return self::outcome(false, 'ics', $e->getMessage());
        }
        Setting::put('calendar_synced_at', now()->format('Y-m-d H:i'));
        $message = 'Calendar synced: '.$count.' '.($count === 1 ? 'entry.' : 'entries.')
            .($sync->repeats > 0 ? ' '.$sync->repeats.' '.($sync->repeats === 1 ? 'entry was' : 'entries were').' in the feed twice and kept once.' : '');
        $this->remember($apiTrouble === null, 'ics', $apiTrouble ?? $message, $sync->changed, true, ['repeats' => $sync->repeats]);

        return self::outcome(true, 'ics', $message, $sync->changed, $count);
    }

    private function runApi(string $trigger, int $budget): array
    {
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
        if (! $lock->get()) {
            return self::outcome(false, 'api', self::BUSY, busy: true);
        }
        $this->started = CarbonImmutable::now();
        $this->deadline = $this->started->addSeconds(max(1, $budget));
        $own = (string) (Setting::get('gmail_account') ?? '');
        $this->ownDomain = ClientDomains::domainOf($own);
        try {
            GoogleAuth::within($this->deadline, fn () => $this->readAll($trigger));
        } finally {
            $lock->release();
        }

        if ($this->changed > 0) {
            try {
                CalendarSync::repairKeys();
            } catch (Throwable $e) {
                report($e); // the calendar itself is read
            }
            try {
                FindJobs::dispatch();
            } catch (Throwable $e) {
                report($e); // the nightly run looks for jobs too
            }
        }

        $ok = $this->error === null;
        $message = match (true) {
            ! $ok => (string) $this->error,
            ! $this->complete => 'Calendar checked in part: the rest follows in a few minutes.',
            $this->changed > 0 => 'Calendar checked: '.$this->changed.' '.($this->changed === 1 ? 'change.' : 'changes.'),
            default => 'Calendar checked: nothing changed.',
        };
        // Sync now always writes what it found, so the line under it says when it was checked (the schedule writes an
        // unchanged result once every WRITE_EVERY_MINUTES).
        $button = $trigger === 'button';
        $this->remember($ok, 'api', $message, $this->changed, $button, array_filter(['reason' => $this->reason, 'twice' => $this->twice]));
        if ($ok && $this->complete) {
            $synced = Setting::get('calendar_synced_at');
            $stale = true;
            try {
                $stale = ! is_string($synced) || CarbonImmutable::parse($synced)->lte(CarbonImmutable::now()->subMinutes(self::WRITE_EVERY_MINUTES));
            } catch (Throwable) {
            }
            if ($this->changed > 0 || $stale || $button) {
                Setting::put('calendar_synced_at', now()->format('Y-m-d H:i'));
            }
        }

        return self::outcome($ok, 'api', $message, $this->changed, 0, $this->complete, $this->done);
    }

    private function readAll(string $trigger): void
    {
        if ($trigger === 'full') {
            $this->readAllAgain();
        }
        // A calendar you unticked loses its place: ticked again, it's read in full (its rows go in sweepLeftovers).
        DB::table('calendar_sources')->where('kind', 'api')->where('selected', false)->where(fn ($q) => $q->whereNotNull('sync_token')->orWhereNotNull('full_page_token'))
            ->update(['sync_token' => null, 'full_page_token' => null, 'full_started_at' => null]);
        try {
            $none = ! CalendarSource::query()->api()->exists();
            if ($none || $trigger === 'button' || Cache::add(self::LISTED_KEY, true, self::LIST_EVERY_MINUTES * 60)) {
                $this->refreshSources();
            }
        } catch (GoogleError $e) {
            if (! $this->listRefused($e)) {
                if ($this->fatal($e)) {
                    return;
                }
                report($e); // the calendars already known are read as they are
            }
        } catch (ConnectionException $e) {
            report($e);
        }

        $this->afterOldCode();
        $sources = CalendarSource::query()->api()->ticked()->orderByDesc('is_primary')->orderBy('id')->get();
        $this->rank = $sources->pluck('id')->flip()->all();
        foreach ($sources as $source) {
            if (! $this->timeLeft()) {
                $this->complete = false;

                break;
            }
            if ($this->syncSource($source) === 'stop') {
                break;
            }
        }
        if ($this->complete && $this->error === null) {
            $this->sweepLeftovers();
        }
    }

    /**
     * Rows with no calendar written after Google's reading last finished a full read: only the release before Stage C
     * writes those (its hourly feed load replaces every row), so this release is back after a code-only rollback.
     * Read for changes only, Google would give nothing back for them and they'd be swept as leftovers, leaving the
     * calendar empty until the weekly full read: every ticked calendar is read in full again now instead (each row is
     * found again by its key, so links to jobs stay).
     */
    private function afterOldCode(): void
    {
        $since = CalendarSource::query()->api()->ticked()->whereNotNull('sync_token')->min('last_full_at');
        if ($since === null || ! DB::table('calendar_events')->whereNull('source_id')->where('created_at', '>', $since)->exists()) {
            return;
        }
        $ids = CalendarSource::query()->api()->ticked()->whereNotNull('sync_token')->pluck('id')->all();
        DB::table('calendar_sources')->whereIn('id', $ids)->update(['sync_token' => null, 'full_page_token' => null, 'full_started_at' => null]);
        AuditLog::record('calendar.sync_reset', 'Settings', null, ['calendars' => count($ids), 'reason' => 'earlier_release'],
            'Your calendar was read by the earlier release meanwhile: read in full again', 'system');
    }

    /** The weekly full read (and the command's --full): every ticked calendar is read in full again on this run. */
    private function readAllAgain(): void
    {
        $ids = CalendarSource::query()->api()->ticked()->whereNotNull('sync_token')->pluck('id')->all();
        if ($ids !== []) {
            DB::table('calendar_sources')->whereIn('id', $ids)->update(['sync_token' => null]);
            AuditLog::record('calendar.sync_reset', 'Settings', null, ['calendars' => count($ids)], 'The weekly full read of your calendars', 'system');
        }
    }

    /**
     * Which calendars you have (calendarList), at most hourly and on Sync now. A new one starts unticked, except your
     * main calendar. Google's holiday, contacts and weather calendars, Expend's own calendar and calendars you can only
     * see free/busy for are left out. One gone from the list is unticked and its entries removed (as "source": no
     * to-do item comes from that). Without permission to see the list, Expend reads your main calendar only.
     */
    private function refreshSources(): void
    {
        if (! CalendarApi::canList()) {
            if (! CalendarSource::query()->api()->exists()) {
                $source = CalendarSource::query()->create(['kind' => 'api', 'google_calendar_id' => 'primary', 'name' => CalendarSource::PRIMARY_NAME,
                    'is_primary' => true, 'selected' => true]);
                AuditLog::record('calendar.source_added', $source, null, ['name' => $source->name, 'selected' => true], null, 'system');
            }

            return;
        }
        $items = [];
        $token = null;
        do {
            if (! $this->timeLeft()) {
                return; // a part of the list changes nothing
            }
            $page = CalendarApi::calendars($token);
            array_push($items, ...$page['items']);
            $token = $page['next'];
        } while ($token !== null);

        $own = (string) Setting::get('own_calendar_id');
        $mine = array_values(OwnCalendarWriter::remembered());
        $existing = CalendarSource::query()->api()->get()->keyBy('google_calendar_id');
        $primary = collect($items)->first(fn ($i) => is_array($i) && ($i['primary'] ?? false));
        // The main calendar read before the list was allowed ("primary") is the same calendar under its own id.
        if ($primary !== null && isset($existing['primary']) && ! isset($existing[(string) $primary['id']])) {
            $existing['primary']->update(['google_calendar_id' => (string) $primary['id']]);
            $existing = CalendarSource::query()->api()->get()->keyBy('google_calendar_id');
        }

        $listed = [];
        foreach ($items as $item) {
            $id = is_array($item) ? (string) ($item['id'] ?? '') : '';
            // Expend's own calendars (this account's, one made in it before, or one it can tell it made) are never read.
            if ($id === '' || ($item['deleted'] ?? false) || $id === $own || in_array($id, $mine, true) || OwnCalendarWriter::madeByExpend($item)
                || ($item['accessRole'] ?? '') === 'freeBusyReader'
                || collect(self::SKIPPED)->contains(fn ($suffix) => str_ends_with(mb_strtolower($id), $suffix))) {
                continue;
            }
            $listed[$id] = true;
            $colour = (string) ($item['backgroundColor'] ?? '');
            $attrs = [
                'name' => mb_substr((string) (($item['summaryOverride'] ?? '') ?: ($item['summary'] ?? '') ?: $id), 0, 150),
                'colour' => preg_match('/^#[0-9a-f]{6}$/i', $colour) ? strtolower($colour) : null,
                'access_role' => mb_substr((string) ($item['accessRole'] ?? ''), 0, 20) ?: null,
                'is_primary' => (bool) ($item['primary'] ?? false),
            ];
            if ($source = $existing[$id] ?? null) {
                $source->fill($attrs);
                if ($source->isDirty()) {
                    $source->save();
                }

                continue;
            }
            $source = CalendarSource::query()->create(['kind' => 'api', 'google_calendar_id' => $id, 'selected' => $attrs['is_primary']] + $attrs);
            AuditLog::record('calendar.source_added', $source, null, ['name' => $source->name, 'selected' => $source->selected], null, 'system');
        }
        foreach ($existing as $id => $source) {
            if (! isset($listed[$id]) && $id !== 'primary' && ($source->selected || $source->events()->exists())) {
                $this->gone($source);
            }
        }
    }

    /**
     * Calendars you unticked in Settings: their entries come off the calendar page at once (as "source": no to-do item
     * comes from that) and the links to your jobs stay. A read going on meanwhile adds nothing to them (apply() checks
     * the tick), and the next full read's sweep takes off anything left. Returns the entries removed.
     *
     * @param  list<int>  $sourceIds
     */
    public static function untick(array $sourceIds): int
    {
        if ($sourceIds === []) {
            return 0;
        }
        $reader = new self;
        DB::transaction(function () use ($reader, $sourceIds) {
            DB::table('calendar_sources')->whereIn('id', $sourceIds)->update(['selected' => false, 'sync_token' => null, 'full_page_token' => null, 'full_started_at' => null]);
            $reader->removeRows(DB::table('calendar_events')->whereIn('source_id', $sourceIds), 'source');
        });

        return $reader->changed;
    }

    /** A calendar gone from your Google account: unticked, its entries removed (no to-do item comes from that). */
    private function gone(CalendarSource $source): void
    {
        DB::transaction(function () use ($source) {
            $this->removeRows(DB::table('calendar_events')->where('source_id', $source->id), 'source');
            $source->update(['selected' => false, 'sync_token' => null, 'full_page_token' => null, 'last_error' => self::GONE, 'last_error_at' => now()]);
        });
        AuditLog::record('calendar.source_removed', $source, null, ['name' => $source->name], self::GONE, 'system');
    }

    /** One calendar: a full read or only its changes, page by page. Returns done, cut (time or trouble) or stop. */
    private function syncSource(CalendarSource $source): string
    {
        $full = $source->sync_token === null || $source->full_page_token !== null;
        $fullStarted = $full ? ($source->full_page_token !== null && $source->full_started_at ? CarbonImmutable::instance($source->full_started_at) : null) : null;
        if ($full && $fullStarted === null) {
            $fullStarted = $this->started;
            DB::table('calendar_sources')->where('id', $source->id)->update(['full_started_at' => $fullStarted, 'full_page_token' => null]);
            $source->full_page_token = null;
        }
        $pageToken = $full ? $source->full_page_token : null;

        while (true) {
            if (! $this->timeLeft()) {
                $this->complete = false;

                return 'cut';
            }
            $query = ['singleEvents' => 'true', 'maxResults' => CalendarApi::PAGE];
            if ($full) {
                $query['timeMin'] = self::windowStart($fullStarted)->toRfc3339String();
            } else {
                $query['syncToken'] = (string) $source->sync_token;
            }
            if ($pageToken !== null) {
                $query['pageToken'] = $pageToken;
            }
            try {
                $page = CalendarApi::events((string) $source->google_calendar_id, $query);
            } catch (GoogleError $e) {
                return $this->sourceError($source, $e, $full && $pageToken !== null);
            } catch (ConnectionException $e) {
                $this->complete = false;
                if (! $this->timeLeft()) {
                    return 'cut'; // the run's time was up: nothing wrong
                }
                $this->troubled($source, self::NO_ANSWER);
                $this->error ??= self::NO_ANSWER; // as for an answer that's an error (5xx): the run says so

                return 'cut';
            }

            try {
                $this->apply($source, array_values((array) ($page['items'] ?? [])), $fullStarted);
            } catch (SourceGone) {
                return 'cut'; // unticked, or another account, while reading: its entries aren't put back
            }
            $this->adoptCopies();
            $next = isset($page['nextPageToken']) ? (string) $page['nextPageToken'] : null;
            if ($next !== null) {
                $pageToken = $next;
                if ($full) {
                    DB::table('calendar_sources')->where('id', $source->id)->update(['full_page_token' => $next]);
                }

                continue;
            }
            if ($full) {
                $this->sweep($source, $fullStarted);
                $this->adoptCopies();
            }
            // A whole check counts from when it began: a full read over several runs began with its first page, so a
            // change seen on that page needs another whole check after it (CalendarVersions::settled).
            $done = ['sync_token' => isset($page['nextSyncToken']) ? (string) $page['nextSyncToken'] : null, 'full_page_token' => null,
                'last_ok_at' => $full && $fullStarted !== null ? $fullStarted : $this->started, 'last_error' => null, 'last_error_at' => null];
            if ($full) {
                $done += ['last_full_at' => $this->started, 'full_started_at' => null];
            }
            DB::table('calendar_sources')->where('id', $source->id)->update($done);
            $this->done++;

            return 'done';
        }
    }

    /** What Google's refusal means for this calendar and this run. */
    private function sourceError(CalendarSource $source, GoogleError $e, bool $fromSavedPage): string
    {
        $this->complete = false;
        if ($this->fatal($e)) {
            return 'stop';
        }
        if ($e->status === 410 || ($fromSavedPage && in_array($e->status, [400, 404], true) && $e->reason !== 'notFound')) {
            // Google wants everything read again (or a saved page is no longer valid): links stay, the keys don't change.
            DB::table('calendar_sources')->where('id', $source->id)->update(['sync_token' => null, 'full_page_token' => null, 'full_started_at' => null]);
            AuditLog::record('calendar.sync_reset', $source, null, ['reason' => $e->reason ?? (string) $e->status], 'Google asked for a full read of this calendar', 'system');
            $fresh = $source->fresh();
            if ($fresh !== null && $this->timeLeft()) {
                $this->complete = true;

                return $this->syncSource($fresh);
            }

            return 'cut';
        }
        if ($e->status === 404) {
            $this->gone($source);
            $this->complete = true;

            return 'done';
        }
        if ($e->rateLimited) {
            $this->troubled($source, self::SLOW);
            $this->error ??= self::SLOW;

            return 'stop';
        }
        if ($e->status >= 500 || $e->status === 0) {
            $this->troubled($source, self::NO_ANSWER);
            $this->error ??= self::NO_ANSWER;

            return 'cut';
        }
        $words = mb_substr($e->getMessage(), 0, 300);
        $this->troubled($source, $words);
        $this->error ??= $words;
        report($e);

        return 'cut';
    }

    /** Google refused because a permission isn't given (not because the Calendar API is switched off). */
    private static function scopeRefused(GoogleError $e): bool
    {
        return $e->status === 403 && in_array($e->reason, ['insufficientPermissions', 'ACCESS_TOKEN_SCOPE_INSUFFICIENT', 'PERMISSION_DENIED'], true)
            && ! str_contains(mb_strtolower($e->getMessage()), 'has not been used') && ! str_contains(mb_strtolower($e->getMessage()), 'is disabled');
    }

    /**
     * Google refused only the list of your calendars (the permission to see it was taken back, and reading entries
     * still works): that permission alone is taken off, so Settings and the to-do list ask for it again, and the
     * calendars already known (or your main calendar) are still read. Reading entries refused as well is fatal().
     */
    private function listRefused(GoogleError $e): bool
    {
        if (! self::scopeRefused($e)) {
            return false;
        }
        Setting::put('google_scopes', array_values(array_diff((array) Setting::get('google_scopes'), [CalendarApi::LIST, CalendarApi::LIST_FULL])));
        if (CalendarApi::canList()) {
            return false; // allowed by a wider permission Google now refuses: as any other refusal
        }
        if (! CalendarSource::query()->api()->exists()) {
            $this->refreshSources(); // your main calendar, as without the list
        }

        return true;
    }

    /**
     * Trouble that stops reading with Google altogether: the connection ended, Google stopped letting Expend read your
     * calendar (the permission is taken off, so the next run reads the feed), or the Calendar API isn't switched on.
     */
    private function fatal(GoogleError $e): bool
    {
        $words = match (true) {
            $e->reason === 'invalid_grant' || $e->reason === 'not_connected' => self::ENDED,
            self::scopeRefused($e) => self::STOPPED,
            $e->status === 403 && ($e->reason === 'accessNotConfigured' || str_contains(mb_strtolower($e->getMessage()), 'has not been used') || str_contains(mb_strtolower($e->getMessage()), 'is disabled')) => self::SWITCHED_OFF,
            default => null,
        };
        if ($words === null) {
            return false;
        }
        $this->complete = false;
        $this->error = $words;
        $this->reason = $words === self::SWITCHED_OFF ? 'accessNotConfigured' : ($words === self::STOPPED ? 'insufficientPermissions' : 'invalid_grant');
        if ($words === self::STOPPED) {
            // Taken back in your Google account: the next run reads the feed, and Settings and Health say so.
            $off = [CalendarApi::EVENTS, CalendarApi::EVENTS_READONLY, CalendarApi::READONLY, CalendarApi::FULL];
            Setting::put('google_scopes', array_values(array_diff((array) Setting::get('google_scopes'), $off)));
        }

        return true;
    }

    private function troubled(CalendarSource $source, string $words): void
    {
        DB::table('calendar_sources')->where('id', $source->id)->update(['last_error' => mb_substr($words, 0, 300), 'last_error_at' => now()]);
    }

    /**
     * One page of Google's answer, in one transaction: removals, then each entry by key. A key's oldest row is updated
     * (or one is added) and any other row with that key is deleted; an entry another ticked calendar also has is kept
     * once (your main calendar's copy wins, then the older calendar's). Rows a full read sees get seen_at, so the sweep
     * at its end knows what's gone.
     */
    private function apply(CalendarSource $source, array $items, ?CarbonImmutable $fullStarted): void
    {
        DB::transaction(function () use ($source, $items, $fullStarted) {
            if (! DB::table('calendar_sources')->where('id', $source->id)->where('selected', true)->exists()) {
                throw new SourceGone;
            }
            $from = self::windowStart()->utc()->format('Y-m-d H:i:s');
            $to = self::windowEnd()->utc()->format('Y-m-d H:i:s');
            $cancelled = [];
            $silent = [];
            $outside = [];
            $live = [];
            foreach ($items as $item) {
                if (! is_array($item) || ($item['id'] ?? '') === '') {
                    continue;
                }
                $id = (string) $item['id'];
                if (($item['status'] ?? null) === 'cancelled') {
                    $cancelled[] = $id;

                    continue;
                }
                if (ApiEventMapper::isExpends($item) || ! ApiEventMapper::keptType($item)) {
                    $silent[] = $id;

                    continue;
                }
                $row = ApiEventMapper::map($item, $source->id, $this->ownDomain);
                if ($row === null) {
                    continue;
                }
                if ($row['starts_at'] < $from || $row['starts_at'] > $to) {
                    $outside[] = $row['event_key'];
                    unset($live[$row['event_key']]);

                    continue;
                }
                unset($live[$row['event_key']]); // the last copy of a key on the page wins
                $live[$row['event_key']] = $row;
            }

            if ($cancelled !== []) {
                $this->removeRows(DB::table('calendar_events')->where('source_id', $source->id)
                    ->where(fn ($q) => $q->whereIn('google_id', $cancelled)->orWhereIn('google_recurring_id', $cancelled)), 'cancelled');
            }
            if ($silent !== []) {
                $this->removeRows(DB::table('calendar_events')->where('source_id', $source->id)->whereIn('google_id', $silent), 'source');
            }
            if ($outside !== []) {
                $this->removeRows(DB::table('calendar_events')->where('source_id', $source->id)->whereIn('event_key', $outside), 'window');
            }
            if ($live !== []) {
                $this->store($source, $live, $fullStarted);
            }
        });
    }

    /** @param array<string, array<string, mixed>> $live */
    private function store(CalendarSource $source, array $live, ?CarbonImmutable $fullStarted): void
    {
        $stored = [];
        foreach (array_chunk(array_keys($live), 500) as $keys) {
            foreach (DB::table('calendar_events')->whereIn('event_key', $keys)->orderBy('id')->get() as $row) {
                $stored[$row->event_key][] = $row;
            }
        }
        $mine = $this->rank[$source->id] ?? PHP_INT_MAX;
        $keep = [];
        foreach ($live as $key => $row) {
            $holder = $stored[$key][0] ?? null;
            $holderSource = $holder?->source_id !== null ? (int) $holder->source_id : null;
            if ($holderSource !== null && $holderSource !== $source->id && isset($this->rank[$holderSource]) && $this->rank[$holderSource] < $mine) {
                $this->twice++; // the same entry in a calendar that comes first: kept there

                continue;
            }
            $keep[$key] = $row;
        }
        $versions = CalendarVersions::recordMany($keep, $source->id);
        $now = CarbonImmutable::now()->format('Y-m-d H:i:s');
        $seen = [];
        foreach ($keep as $key => $row) {
            $files = $row['attachments'];
            unset($row['attachments']);
            $row['version_id'] = $versions[$key] ?? null;
            $row['guest_domains'] = $row['guest_domains'] === [] ? null : json_encode($row['guest_domains'], JSON_UNESCAPED_UNICODE);
            $row['all_day'] = (bool) $row['all_day'];
            $row['organiser_self'] = (bool) $row['organiser_self'];
            $have = $stored[$key] ?? [];
            $holder = $have[0] ?? null;
            if ($holder === null) {
                $id = DB::table('calendar_events')->insertGetId($row + ['seen_at' => $fullStarted, 'created_at' => $now, 'updated_at' => $now]);
                $this->changed++;
            } else {
                $id = (int) $holder->id;
                if (self::differs($holder, $row)) {
                    DB::table('calendar_events')->where('id', $id)->update($row + ['updated_at' => $now]);
                    $this->changed++;
                }
                $extra = array_map(fn ($r) => (int) $r->id, array_slice($have, 1));
                if ($extra !== []) {
                    // Old feed data could hold one entry twice: the oldest row stays, the rest go.
                    DB::table('calendar_events')->whereIn('id', $extra)->delete();
                    $this->changed++;
                }
                if ($fullStarted !== null) {
                    $seen[] = $id;
                }
            }
            if ($files !== [] || (int) ($holder->attachments_count ?? 0) > 0) {
                $this->files($key, $files);
            }
        }
        foreach (array_chunk($seen, 500) as $chunk) {
            DB::table('calendar_events')->whereIn('id', $chunk)->update(['seen_at' => $fullStarted]);
        }
    }

    /** Whether a stored row says something other than the new one (by column, as the database gives them back). */
    private static function differs(object $stored, array $row): bool
    {
        foreach ($row as $column => $value) {
            $was = $stored->{$column} ?? null;
            if (is_bool($value)) {
                $value = (int) $value;
                $was = $was === null ? null : (int) $was;
            }
            if ($value === null || $was === null) {
                if ($value !== $was) {
                    return true;
                }

                continue;
            }
            if (in_array($column, ['starts_at', 'ends_at', 'google_updated_at'], true)) {
                if (substr((string) $was, 0, 19) !== substr((string) $value, 0, 19)) {
                    return true;
                }

                continue;
            }
            if ((string) $was !== (string) $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * The files on an entry (calendar_attachments): new ones wait to be fetched; ones no longer on it are marked gone,
     * and come back if they're put back.
     *
     * @param  list<array{fileId:string, title:string, mimeType:?string, fileUrl:?string}>  $files
     */
    private function files(string $key, array $files): void
    {
        $now = CarbonImmutable::now()->format('Y-m-d H:i:s');
        $existing = DB::table('calendar_attachments')->where('event_key', $key)->get()->keyBy('file_id');
        $on = [];
        foreach ($files as $file) {
            $on[$file['fileId']] = true;
            $row = $existing[$file['fileId']] ?? null;
            if ($row === null) {
                DB::table('calendar_attachments')->insert(['event_key' => $key, 'file_id' => $file['fileId'], 'title' => $file['title'], 'mime' => $file['mimeType'],
                    'file_url' => $file['fileUrl'], 'status' => 'waiting', 'tries' => 0, 'first_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now]);

                continue;
            }
            $changes = array_filter(['title' => $file['title'] !== $row->title ? $file['title'] : null, 'mime' => $file['mimeType'] !== $row->mime ? $file['mimeType'] : null,
                'file_url' => $file['fileUrl'] !== $row->file_url ? $file['fileUrl'] : null], fn ($v) => $v !== null);
            if ($row->gone_at !== null) {
                $changes['gone_at'] = null;
            }
            if ($changes !== []) {
                DB::table('calendar_attachments')->where('id', $row->id)->update($changes + ['updated_at' => $now]);
            }
        }
        foreach ($existing as $fileId => $row) {
            if (! isset($on[$fileId]) && $row->gone_at === null) {
                DB::table('calendar_attachments')->where('id', $row->id)->update(['gone_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    /** After a full read: this calendar's rows it didn't see are gone from it. */
    private function sweep(CalendarSource $source, CarbonImmutable $fullStarted): void
    {
        DB::transaction(fn () => $this->removeRows(DB::table('calendar_events')->where('source_id', $source->id)
            ->where(fn ($q) => $q->whereNull('seen_at')->orWhere('seen_at', '<', $fullStarted->format('Y-m-d H:i:s'))), 'gone'));
    }

    /**
     * Once every ticked calendar has been read in full: rows from the feed (or a calendar no longer ticked) that no
     * calendar has are removed, as a switch (no to-do item comes from it).
     */
    private function sweepLeftovers(): void
    {
        $ticked = array_keys($this->rank);
        if ($ticked === [] || CalendarSource::query()->whereIn('id', $ticked)->where(fn ($q) => $q->whereNull('last_full_at')->orWhereNotNull('full_page_token'))->exists()) {
            return;
        }
        $left = fn () => DB::table('calendar_events')->where(fn ($q) => $q->whereNull('source_id')->orWhereNotIn('source_id', $ticked));
        if (! $left()->exists()) {
            return;
        }
        $feeds = CalendarSource::query()->where('kind', 'ics')->pluck('id')->all();
        DB::transaction(function () use ($left, $feeds) {
            $this->removeRows($left()->where(fn ($q) => $q->whereNull('source_id')->orWhereIn('source_id', $feeds ?: [0])), 'switch');
            $this->removeRows($left(), 'source');
        });
    }

    /**
     * Delete these rows; each one's current version is marked as missing (cancelled: a cancelled copy). A key cancelled
     * or gone here that another ticked calendar may still have is noted for adoptCopies().
     */
    private function removeRows($query, string $why): void
    {
        $rows = (clone $query)->get(['id', 'event_key', 'source_id', 'uid']);
        if ($rows->isEmpty()) {
            return;
        }
        DB::table('calendar_events')->whereIn('id', $rows->pluck('id')->all())->delete();
        $keys = $rows->pluck('event_key')->unique()->values();
        // A key another row still holds (one entry in two places) isn't gone.
        $held = DB::table('calendar_events')->whereIn('event_key', $keys->all())->pluck('event_key')->flip();
        $gone = $keys->reject(fn ($k) => isset($held[$k]))->values()->all();
        if ($why === 'cancelled') {
            foreach ($gone as $key) {
                CalendarVersions::cancelled($key, null);
            }
        } else {
            CalendarVersions::missing($gone, $why);
        }
        if (in_array($why, ['cancelled', 'gone'], true) && count($this->rank) > 1) {
            $byKey = $rows->keyBy('event_key');
            foreach ($gone as $key) {
                $this->orphans[$key] = ['uid' => (string) ($byKey[$key]->uid ?? ''), 'from' => (int) ($byKey[$key]->source_id ?? 0)];
            }
        }
        $this->changed += $rows->count();
    }

    /**
     * One entry in two ticked calendars is kept once (your main calendar's copy wins). When the copy kept is cancelled or
     * deleted, the other ticked calendars are asked for the same entry (events.list by its iCalUID); one that still has
     * it gives the entry back, from that calendar, so it isn't "cancelled in your calendar" (the versions record the
     * change of calendar, and nothing is asked). Only while time is left; anything not asked about stays as it was taken
     * off, and that calendar's next full read brings the entry back.
     */
    private function adoptCopies(): void
    {
        $orphans = $this->orphans;
        $this->orphans = [];
        if ($orphans === []) {
            return;
        }
        $sources = CalendarSource::query()->api()->ticked()->whereIn('id', array_keys($this->rank))->get()
            ->sortBy(fn (CalendarSource $s) => $this->rank[$s->id] ?? PHP_INT_MAX)->values();
        foreach ($orphans as $key => $orphan) {
            if ($orphan['uid'] === '' || DB::table('calendar_events')->where('event_key', $key)->exists()) {
                continue;
            }
            foreach ($sources as $source) {
                if ($source->id === $orphan['from'] || ! $this->timeLeft()) {
                    continue;
                }
                try {
                    $page = CalendarApi::events((string) $source->google_calendar_id, ['iCalUID' => $orphan['uid'], 'singleEvents' => 'true', 'maxResults' => CalendarApi::PAGE]);
                } catch (GoogleError|ConnectionException $e) {
                    report($e);

                    continue;
                }
                $copy = collect((array) ($page['items'] ?? []))->first(fn ($item) => is_array($item) && ($item['status'] ?? '') !== 'cancelled'
                    && ApiEventMapper::keptType($item) && ! ApiEventMapper::isExpends($item)
                    && (ApiEventMapper::map($item, $source->id, $this->ownDomain)['event_key'] ?? null) === $key);
                if ($copy === null) {
                    continue;
                }
                // Seen by that calendar's full read if one is going on, so its sweep doesn't take it straight off again.
                $fullStarted = $source->full_page_token !== null && $source->full_started_at !== null ? CarbonImmutable::instance($source->full_started_at) : null;
                try {
                    $this->apply($source, [$copy], $fullStarted);
                } catch (SourceGone) {
                    continue;
                }
                $this->orphans = []; // what apply() took off belongs to that calendar's own read

                break;
            }
        }
    }

    private function timeLeft(): bool
    {
        return CarbonImmutable::now()->lt($this->deadline->subSecond());
    }

    /**
     * calendar_last_result for Settings and Health: {ok, mode, message, at, changed}. A run that changes nothing writes
     * it again only when it says something else or it's nearly an hour old (it's watched by the to-do list's cache).
     */
    private function remember(bool $ok, string $mode, string $message, int $changed, bool $always, array $extra = []): void
    {
        $was = Setting::get('calendar_last_result');
        $was = is_array($was) ? $was : [];
        $old = true;
        try {
            $old = ! isset($was['at']) || CarbonImmutable::parse((string) $was['at'])->lte(CarbonImmutable::now()->subMinutes(self::WRITE_EVERY_MINUTES));
        } catch (Throwable) {
        }
        $same = ($was['ok'] ?? null) === $ok && ($was['mode'] ?? null) === $mode && ($was['message'] ?? null) === $message;
        if ($always || $changed > 0 || ! $same || $old) {
            Setting::put('calendar_last_result', ['ok' => $ok, 'mode' => $mode, 'message' => $message, 'at' => now()->toIso8601String(), 'changed' => $changed] + $extra);
        }
    }

    private static function outcome(bool $ok, string $mode, string $message, int $changed = 0, int $entries = 0, bool $done = true, int $calendars = 0, bool $busy = false): array
    {
        return ['ok' => $ok, 'mode' => $mode, 'message' => $message, 'changed' => $changed, 'entries' => $entries, 'done' => $done, 'calendars' => $calendars, 'busy' => $busy];
    }
}
