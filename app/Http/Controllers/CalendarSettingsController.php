<?php

namespace App\Http\Controllers;

use App\Domain\Audit\AuditLog;
use App\Domain\Calendar\AttachmentFetcher;
use App\Domain\Calendar\CalendarReader;
use App\Domain\Calendar\OwnCalendarWriter;
use App\Domain\Gmail\GmailClient;
use App\Domain\Google\CalendarApi;
use App\Domain\Google\DriveApi;
use App\Domain\Google\GoogleAuth;
use App\Domain\Google\GoogleError;
use App\Jobs\SyncCalendar;
use App\Jobs\WriteOwnCalendar;
use App\Models\AuditEvent;
use App\Models\CalendarEvent;
use App\Models\CalendarSource;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;
use Throwable;

/**
 * Settings › Integrations › Google and Calendar (Stage C, design sections 13 and 14): what Google lets Expend do, the
 * calendars Expend reads (ticked by you), Sync now, the secret address kept as a fallback, and Expend's own calendar
 * (the switch, and removing it from Google after a sheet). The page itself is IntegrationSettingsController::edit(),
 * which takes its "google" and "calendar" props from here.
 */
final class CalendarSettingsController extends Controller
{
    /** The permissions Stage C added: missing any of them after a sign-in from before it shows the banner. */
    private const CALENDAR_SCOPES = [CalendarApi::EVENTS, CalendarApi::LIST, CalendarApi::OWN, DriveApi::READ];

    /**
     * The Google block: each permission in Settings' words and whether the last sign-in allowed it; the banner while a
     * calendar permission is missing from a connection made before Expend asked for them.
     *
     * @return array{connected:bool, button:string, scopes:list<array{key:string, words:string, allowed:bool}>, banner:bool, switches:bool}
     */
    public static function googleProps(): array
    {
        $connected = GoogleAuth::connected();

        return [
            'connected' => $connected,
            'button' => GoogleAuth::button(),
            'scopes' => array_map(fn (string $scope) => ['key' => GoogleAuth::shortName($scope), 'words' => GoogleAuth::WORDS[$scope],
                'allowed' => $connected && GoogleAuth::allows($scope)], GoogleAuth::SCOPES),
            'banner' => self::banner(),
            'switches' => self::switchesWanted($connected),
        ];
    }

    /**
     * Whether the words about switching on the Google Calendar and Drive APIs (in your Google Cloud project) are worth
     * showing: while a calendar or Drive permission is still to be allowed, or Google said one of those APIs is off.
     * Once everything is allowed and working they'd only be noise.
     */
    private static function switchesWanted(bool $connected): bool
    {
        if (! $connected || array_filter(self::CALENDAR_SCOPES, fn (string $s) => ! GoogleAuth::allows($s)) !== []) {
            return true;
        }
        $result = Setting::get('calendar_last_result');
        $own = Setting::get('own_calendar_result');

        return (is_array($result) && (($result['reason'] ?? null) === 'accessNotConfigured' || ($result['message'] ?? null) === CalendarReader::SWITCHED_OFF))
            || (is_array($own) && ($own['message'] ?? null) === CalendarReader::SWITCHED_OFF)
            || AttachmentFetcher::summary()['error'] === AttachmentFetcher::SWITCHED_OFF;
    }

    /**
     * The Calendar block: how Expend reads your calendar (api, ics or off), how many entries it holds and when it last
     * read them, the calendars it can read with your ticks, the files on calendar entries, Expend's own calendar, and
     * whether a secret address is saved (never the address itself).
     */
    public static function props(): array
    {
        $result = Setting::get('calendar_last_result');
        $result = is_array($result) ? $result : [];
        $own = Setting::get('own_calendar_result');

        $mode = CalendarReader::mode();

        return [
            'mode' => $mode,
            'first_line' => self::firstLine($mode, $result),
            // "Connect Google" before the first connection, "Reconnect Google" after it; none before the sign-in is set up.
            'button' => GoogleAuth::button(),
            'configured' => (bool) GmailClient::configured(),
            'entries' => CalendarEvent::query()->count(),
            'checked' => self::when(Setting::get('calendar_synced_at')),
            'trouble' => ($result['ok'] ?? true) === false ? (string) ($result['message'] ?? '') : null,
            'can_list' => CalendarApi::canList(),
            'sources' => CalendarSource::query()->api()->orderByDesc('is_primary')->orderBy('name')->orderBy('id')->get()
                ->map(fn (CalendarSource $s) => ['id' => $s->id, 'name' => $s->name, 'primary' => (bool) $s->is_primary, 'selected' => (bool) $s->selected,
                    'read_only' => $s->access_role === 'reader'])->values()->all(),
            'files' => AttachmentFetcher::summary(),
            'own' => [
                'on' => (bool) Setting::get('own_calendar_on'),
                'allowed' => CalendarApi::canOwn(),
                'exists' => Setting::get('own_calendar_id') !== null,
                'ok' => ! is_array($own) || ($own['ok'] ?? true) !== false,
                // Removing it needs Google: after Disconnect the Remove button gives way to words saying so.
                'connected' => GoogleAuth::connected(),
                'words' => OwnCalendarWriter::status(),
            ],
            'feed_saved' => Setting::get('calendar_ics_url') !== null,
        ];
    }

    /**
     * The Calendar block's first line: how Expend reads your calendar now. Google lets Expend read it but the Calendar
     * API isn't switched on in your Google project (deploy day): the secret address is what's read meanwhile, and the
     * red line under it says what to switch on.
     */
    private static function firstLine(string $mode, array $result): string
    {
        $press = self::press();

        return match (true) {
            $mode === 'api' && ($result['ok'] ?? true) === false && Setting::get('calendar_ics_url') !== null
                && (($result['reason'] ?? null) === 'accessNotConfigured' || ($result['message'] ?? null) === CalendarReader::SWITCHED_OFF) => 'Expend reads your calendar’s secret address every hour until it can read your Google calendar.',
            $mode === 'api' => 'Expend reads your Google calendar every 15 minutes, only what changed. It never changes your entries.',
            $mode === 'ics' => 'Expend reads your calendar’s secret address every hour. '.$press.' to read it directly: it then sees cancellations and your replies too.',
            default => 'Not connected. '.$press.', or paste your calendar’s secret address below.',
        };
    }

    /** "Press Connect Google"; before the Google sign-in is set up there's no button to press yet, so where to set it up. */
    private static function press(): string
    {
        return GmailClient::configured() ? 'Press '.GoogleAuth::button() : 'Set up the Google sign-in under Gmail, then press '.GoogleAuth::button();
    }

    /** The secret address (saved or removed) and Expend's own calendar switched on or off. */
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'calendar_ics_url' => 'sometimes|nullable|url|max:1000',
            'clear_calendar' => 'sometimes|boolean',
            'own_calendar_on' => 'sometimes|boolean',
        ], [], ['calendar_ics_url' => 'secret address']);
        $after = [];
        $words = [];
        if (! empty($data['calendar_ics_url'])) {
            Setting::put('calendar_ics_url', $data['calendar_ics_url']);
            $after['feed'] = 'saved';
            $words[] = CalendarReader::mode() === 'api'
                ? 'Saved the secret address: Expend uses it only when it can’t read your calendar from Google.'
                : 'Saved the secret address: Expend reads it every hour. Press Sync now to read it now.';
        } elseif ($data['clear_calendar'] ?? false) {
            Setting::put('calendar_ics_url', null);
            $after['feed'] = 'removed';
            $words[] = 'Removed the saved address.';
        }
        if (array_key_exists('own_calendar_on', $data) && (bool) $data['own_calendar_on'] !== (bool) Setting::get('own_calendar_on')) {
            $on = (bool) $data['own_calendar_on'];
            Setting::put('own_calendar_on', $on);
            $after['own_calendar_on'] = $on;
            if ($on) {
                // Starting again: the words about the last time (removed, or the trouble then) are gone.
                Setting::put('own_calendar_result', null);
                if (CalendarApi::canOwn()) {
                    WriteOwnCalendar::dispatch();
                    $words[] = Setting::get('own_calendar_id') === null
                        ? 'On: Expend makes its calendar in Google within the next few minutes.'
                        : 'On: Expend brings its calendar up to date within the next few minutes.';
                } else {
                    $words[] = 'On, but Google hasn’t allowed it yet: press '.GoogleAuth::button().' and tick “Keep its own Expend calendar”.';
                }
            } else {
                $words[] = 'Off: Expend stopped writing its calendar. What it wrote stays in Google.';
            }
        }
        if ($after === []) {
            return back()->with('success', 'Nothing changed.');
        }
        // Never the address itself: it's a secret that lets anyone read your calendar.
        AuditLog::record('settings.calendar_changed', 'Settings', null, $after);

        return back()->with('success', implode(' ', $words));
    }

    /** The calendars Expend reads: your ticks. One unticked comes off the calendar page at once; its links to jobs stay. */
    public function calendars(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'selected' => 'present|array',
            'selected.*' => ['integer', Rule::exists('calendar_sources', 'id')->where('kind', 'api')],
        ]);
        $sources = CalendarSource::query()->api()->get()->keyBy('id');
        $want = array_values(array_unique(array_map('intval', $data['selected'])));
        if ($want === []) {
            return back()->withErrors(['selected' => 'Tick at least one calendar.']);
        }
        $ticked = $sources->filter(fn (CalendarSource $s) => ! $s->selected && in_array($s->id, $want, true))->values();
        $unticked = $sources->filter(fn (CalendarSource $s) => $s->selected && ! in_array($s->id, $want, true))->values();
        if ($ticked->isEmpty() && $unticked->isEmpty()) {
            return back()->with('success', 'Nothing changed.');
        }
        CalendarSource::query()->whereIn('id', $ticked->pluck('id'))->update(['selected' => true]);
        CalendarReader::untick($unticked->pluck('id')->all());
        AuditLog::record('settings.calendar_sources', 'Settings', ['selected' => $sources->where('selected', true)->pluck('name')->values()->all()],
            ['ticked' => $ticked->pluck('name')->all(), 'unticked' => $unticked->pluck('name')->all(), 'selected' => count($want)]);
        if ($ticked->isNotEmpty()) {
            SyncCalendar::dispatch(); // read in the next few minutes, not at the next quarter hour
        }
        $count = count($want);
        $reads = 'Saved: Expend reads '.$count.' '.($count === 1 ? 'calendar' : 'calendars').'. A newly ticked one is read in the next few minutes.';

        return back()->with('success', $unticked->isEmpty() ? $reads
            : 'Saved: Expend stopped reading '.self::names($unticked->pluck('name')->all()).'. Its entries are off the calendar page; your links to jobs are kept.'
                .($ticked->isNotEmpty() ? ' A newly ticked one is read in the next few minutes.' : ''));
    }

    /**
     * Sync now: reads your calendar in this request so you see the answer at once, for at most 20 seconds; what's left is
     * read by a queued run (SyncCalendar) and the message says so. From Google when it lets Expend read your calendars,
     * else from the secret address. Moved here from Settings › Ledger (the route and its name are the same).
     */
    public function sync(): RedirectResponse
    {
        if (CalendarReader::mode() === 'off') {
            return back()->with('error', 'Not connected. '.self::press().', or paste your calendar’s secret address in Settings › Integrations › Calendar.');
        }
        try {
            $result = (new CalendarReader)->run('button', CalendarReader::BUTTON_BUDGET);
        } catch (Throwable $e) {
            report($e);

            return back()->with('error', 'The calendar couldn’t be read just now. Try again in a few minutes.');
        }
        if ($result['busy']) {
            return back()->with('error', CalendarReader::BUSY);
        }
        $finder = fn (string $it) => Setting::get('job_finder_auto')
            ? " Looking for jobs in {$it} now: possible jobs appear on the to-do list in a minute or two."
            : " To look for jobs in {$it}, press Find jobs now in the job finder.";
        if ($result['mode'] === 'ics') {
            if (! $result['ok']) {
                return back()->with('error', $result['message']);
            }

            // The read queues the job finder (CalendarSync::sync), which runs when it's set to look for jobs on its own.
            return back()->with('success', $result['message'].$finder('it'));
        }

        if (! $result['ok']) {
            return back()->with('error', $result['message']);
        }
        if (! $result['done']) {
            SyncCalendar::dispatch('button'); // which queues what follows a run

            return back()->with('success', $result['calendars'] > 0
                ? 'Checked '.$result['calendars'].' '.($result['calendars'] === 1 ? 'calendar' : 'calendars').'; the rest follows in a minute.'
                : 'Started checking your calendar; the rest follows in a minute.');
        }
        SyncCalendar::after('api', true);
        $changed = $result['changed'];

        return back()->with('success', $changed > 0
            ? 'Calendar checked: '.$changed.' '.($changed === 1 ? 'change.' : 'changes.').$finder($changed === 1 ? 'it' : 'them')
            : 'Calendar checked: nothing changed.');
    }

    /** Remove the Expend calendar from Google (after the sheet): only Expend's own; writing switches off. */
    public function removeOwn(): RedirectResponse
    {
        if (! GoogleAuth::connected()) {
            return back()->with('error', 'Expend isn’t connected to Google, so it can’t remove its calendar there. Press '.GoogleAuth::button()
                .' first, or delete the “Expend” calendar in Google Calendar yourself.');
        }
        try {
            return back()->with('success', OwnCalendarWriter::remove());
        } catch (GoogleError $e) { // a RuntimeException too, so first
            if ($e->status === 403 && ! $e->rateLimited) {
                return back()->with('error', 'Google didn’t let Expend remove its calendar. Press '.GoogleAuth::BUTTON.' and tick “Keep its own Expend calendar”, then try again.');
            }
            report($e);

            return back()->with('error', 'Google didn’t answer, so the Expend calendar is still there. Try again in a few minutes.');
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage()); // writing right now
        } catch (Throwable $e) {
            report($e);

            return back()->with('error', 'Google didn’t answer, so the Expend calendar is still there. Try again in a few minutes.');
        }
    }

    /**
     * Connected before Expend asked for the calendar: the last sign-in's audit names no calendar permission, granted or
     * refused, and one of them is missing. Once you've been asked (and left a box unticked), the Google block's
     * "Not allowed yet" rows say so instead.
     */
    private static function banner(): bool
    {
        if (! GoogleAuth::connected() || array_filter(self::CALENDAR_SCOPES, fn (string $s) => ! GoogleAuth::allows($s)) === []) {
            return false;
        }
        $last = AuditEvent::query()->where('action', 'settings.google_connected')->orderByDesc('id')->first(['after']);
        $asked = [...(array) ($last?->after['granted'] ?? []), ...(array) ($last?->after['missing'] ?? [])];

        return array_intersect(array_map(GoogleAuth::shortName(...), self::CALENDAR_SCOPES), $asked) === [];
    }

    /** "14:05" today, else "14 Dec, 14:05" (London). */
    private static function when(mixed $at): ?string
    {
        if (! is_string($at) || $at === '') {
            return null;
        }
        try {
            $time = CarbonImmutable::parse($at, config('app.timezone'))->setTimezone('Europe/London');
        } catch (Throwable) {
            return null;
        }

        return $time->isSameDay(CarbonImmutable::now('Europe/London')) ? $time->format('H:i') : $time->format('j M, H:i');
    }

    /** "Crew", "Crew and Gigs", "Crew, Gigs and Home". */
    private static function names(array $names): string
    {
        $last = array_pop($names);

        return $names === [] ? (string) $last : implode(', ', $names).' and '.$last;
    }
}
