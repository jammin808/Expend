<?php

namespace App\Jobs;

use App\Domain\Calendar\OwnCalendarWriter;
use App\Domain\Intel\AuditContext;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Writes Expend's own calendar in Google (Calendar\OwnCalendarWriter) on the "reads" queue, so a Telegram press never
 * waits behind it: queued after each calendar read (every 15 minutes) and by the daily check (ledger:own-calendar
 * --check). Only one waits at a time for each kind (the daily check has its own place, so a waiting run never swallows
 * it); the writer's lock stops two running at once, and a check that meets one running comes back two minutes later.
 */
class WriteOwnCalendar implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    /** The unique lock is let go after this many seconds even if the job never ran (a worker that was down). */
    public int $uniqueFor = 900;

    /** @param  string  $trigger  schedule (after a calendar read) or check (the daily check) */
    public function __construct(public string $trigger = 'schedule')
    {
        $this->onQueue('reads');
    }

    public function uniqueId(): string
    {
        return $this->trigger === 'check' ? 'own-calendar-check' : 'own-calendar';
    }

    public function handle(): void
    {
        $result = AuditContext::with('system', fn () => (new OwnCalendarWriter)->run($this->trigger), 'queue');
        if (($result['busy'] ?? false) && $this->trigger === 'check') {
            self::dispatch('check')->delay(now()->addMinutes(2));
        }
    }
}
