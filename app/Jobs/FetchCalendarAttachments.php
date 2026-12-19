<?php

namespace App\Jobs;

use App\Domain\Calendar\AttachmentFetcher;
use App\Domain\Intel\AuditContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Fetches the files attached to calendar entries that look like work (Calendar\AttachmentFetcher), on the "reads" queue
 * so a Telegram press never waits behind it. Queued after a calendar run that left files waiting, and by "Try again" on
 * a file that wasn't shared. Only one waits or runs at a time (one unique id); the fetcher's lock stops two at once.
 */
class FetchCalendarAttachments implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    /** The unique lock is let go after this many seconds even if the job never ran (a worker that was down). */
    public int $uniqueFor = 900;

    public function __construct()
    {
        $this->onQueue('reads');
    }

    public function uniqueId(): string
    {
        return 'calendar-files';
    }

    public function handle(): void
    {
        AuditContext::with('system', fn () => (new AttachmentFetcher)->run(), 'queue');
    }
}
