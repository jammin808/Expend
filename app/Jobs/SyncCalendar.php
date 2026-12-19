<?php

namespace App\Jobs;

use App\Domain\Calendar\AttachmentFetcher;
use App\Domain\Calendar\CalendarReader;
use App\Domain\Google\CalendarApi;
use App\Domain\Intel\AuditContext;
use App\Models\Setting;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Reads your calendar (CalendarReader): every 15 minutes from Google, or hourly from the secret-address feed, on the
 * default queue, so the scheduler never waits for Google. Only one waits or runs at a time (one unique id); two runs
 * at once are stopped by the calendar lock inside. A run reads for 45 seconds and stops between pages: an incremental
 * read keeps its old place (read again next time), a big first read carries on from its saved page.
 *
 * After a run: the files on entries are fetched (FetchCalendarAttachments) and Expend's own calendar is written
 * (WriteOwnCalendar), each queued on "reads", never here.
 */
class SyncCalendar implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    /** The unique lock is let go after this many seconds even if the job never ran (a worker that was down). */
    public int $uniqueFor = 900;

    /** @param  string  $trigger  schedule, button (Sync now's rest) or full (the weekly full read) */
    public function __construct(public string $trigger = 'schedule') {}

    public function uniqueId(): string
    {
        return 'calendar-sync';
    }

    public function handle(): void
    {
        $result = AuditContext::with('system', fn () => (new CalendarReader)->run($this->trigger, CalendarReader::BUDGET), 'schedule');
        if (! ($result['busy'] ?? false)) {
            self::after((string) ($result['mode'] ?? 'off'), $this->trigger === 'button');
        }
    }

    /**
     * What follows a calendar run, each queued on "reads":
     * the files waiting on entries read from Google (or to try again), and once an hour those left for later (an entry
     * not work yet, Drive not allowed yet, a file to look at again), and Expend's own calendar while it's on and allowed.
     * $pressed (Sync now): files wait no longer for Drive being switched on (the words say to press Sync now after).
     */
    public static function after(string $mode, bool $pressed = false): void
    {
        if ($pressed) {
            Cache::forget(AttachmentFetcher::OFF);
        }
        if ($mode === 'api' && (AttachmentFetcher::due() || (AttachmentFetcher::due(true) && Cache::add('calendar:files:recheck', true, 3600)))) {
            FetchCalendarAttachments::dispatch()->onQueue('reads');
        }
        if (Setting::get('own_calendar_on') && CalendarApi::canOwn()) {
            WriteOwnCalendar::dispatch();
        }
    }
}
