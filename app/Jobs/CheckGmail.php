<?php

namespace App\Jobs;

use App\Domain\Gmail\GmailChangeCheck;
use App\Domain\Intel\AuditContext;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The hourly Gmail check (GmailChangeCheck), on the default queue. Only one hourly run or follow-up waits at a time
 * (one unique id), and the lock is let go when the run starts, so a run can queue its own follow-up. Check now has its
 * own unique id: a follow-up waiting its two minutes never swallows the press, and pressing twice queues one. Two runs
 * at once are stopped by the check's own cache lock. A run keeps to 50 seconds.
 */
class CheckGmail implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    /** The unique lock is let go after this many seconds even if the job never ran (a worker that was down). */
    public int $uniqueFor = 900;

    public function __construct(public string $trigger = 'hourly', public int $round = 0) {}

    public function uniqueId(): string
    {
        return $this->trigger === 'button' ? 'gmail-check-button' : 'gmail-check';
    }

    public function handle(GmailChangeCheck $check): void
    {
        AuditContext::with('system', fn () => $check->run($this->trigger, $this->round), 'schedule');
    }
}
