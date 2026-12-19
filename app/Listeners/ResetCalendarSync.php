<?php

namespace App\Listeners;

use App\Domain\Audit\AuditLog;
use App\Domain\Calendar\CalendarReader;
use App\Domain\Calendar\OwnCalendarWriter;
use App\Events\GoogleAccountChanged;
use App\Models\CalendarEvent;
use App\Models\CalendarEventVersion;
use App\Models\CalendarSource;
use App\Models\OwnCalendarEvent;
use App\Models\Setting;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A different Google account (Stage C): the calendars Expend read belong to the old account. In one transaction, under
 * the calendar lock, their entries go (their current versions are marked missing as "source", which never raises a
 * to-do item), the calendars themselves go (versions keep their history, with no calendar), and Expend's own calendar
 * is put aside (the old account keeps it, remembered as that account's in own_calendar_ids): the new account's own
 * calendar is the one Expend made there before, if any (its events are taken back by their marks on the next write),
 * else a new one made on the next run. The next calendar run lists the
 * new account's calendars with its main one ticked. Links to jobs stay: they're keyed by the entry, so the same entry
 * seen from the new account keeps them, as after a switch from the feed. The feed's own rows (kind ics) are untouched.
 */
final class ResetCalendarSync
{
    public function handle(GoogleAccountChanged $event): void
    {
        // Wait a little for a run in progress; the reset happens either way (a run checks its calendar is still there
        // before each page, so it can't put the old account's entries back).
        $lock = Cache::lock(CalendarReader::LOCK, CalendarReader::LOCK_SECONDS);
        try {
            $held = $lock->block(10);
        } catch (LockTimeoutException) {
            $held = false;
        }
        try {
            $counts = DB::transaction(function () use ($event) {
                $sources = CalendarSource::query()->api()->pluck('id')->all();
                $now = now();
                $versions = $sources === [] ? 0 : CalendarEventVersion::query()->whereIn('source_id', $sources)->whereNull('superseded_at')->whereNull('missing_since')
                    ->update(['missing_since' => $now, 'missing_why' => 'source']);
                $events = $sources === [] ? 0 : CalendarEvent::query()->whereIn('source_id', $sources)->delete();
                // Versions keep their history; the foreign key sets their calendar to null as the calendars go.
                CalendarSource::query()->whereIn('id', $sources)->delete();
                $own = OwnCalendarEvent::query()->count();
                OwnCalendarEvent::query()->delete();
                $was = (string) Setting::get('own_calendar_id');
                $ownCalendar = $was !== '';
                if ($ownCalendar && trim($event->old) !== '') {
                    OwnCalendarWriter::rememberFor($event->old, $was); // made before own_calendar_ids remembered it
                }
                // Back to an account Expend made its calendar in before: that one again, never a second.
                $back = OwnCalendarWriter::remembered()[mb_strtolower(trim($event->new))] ?? null;
                if ($ownCalendar || $back !== null) {
                    Setting::put('own_calendar_id', $back);
                }

                return ['calendars' => count($sources), 'entries' => $events, 'versions' => $versions, 'own_events' => $own, 'own_calendar' => $ownCalendar,
                    'own_calendar_back' => $back !== null];
            });
        } finally {
            if ($held) {
                $lock->release();
            }
        }
        // Nothing of the old account's calendars was here (the feed only, or Gmail only): nothing changed, nothing to note.
        if ($counts['calendars'] + $counts['entries'] + $counts['versions'] + $counts['own_events'] === 0 && ! $counts['own_calendar'] && ! $counts['own_calendar_back']) {
            return;
        }
        AuditLog::record('calendar.account_changed', 'Settings', null, $counts, 'Connected to a different Google account', 'system');
    }
}
