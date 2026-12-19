<?php

namespace App\Jobs;

use App\Domain\Intel\AuditContext;
use App\Domain\Invoices\BankRate;
use App\Domain\Invoices\LateCharges;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Asks the Bank of England for Bank Rate on the "reads" queue (Invoices\BankRate::check), so the scheduler never waits
 * on it: queued by the daily ledger:bank-rate only when a reference date (30 June, 31 December) still needs confirming,
 * or the last check found a difference from Expend's file (asked again until it agrees).
 * One waits at a time; BankRate's own lock stops two running at once. A failure is kept in bank_rate_last_check and
 * tried again the next day (Health says so after 7 days).
 */
class ConfirmBankRate implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    /** The unique lock is let go after this many seconds even if the job never ran (a worker that was down). */
    public int $uniqueFor = 3600;

    public function __construct()
    {
        $this->onQueue('reads');
    }

    public function uniqueId(): string
    {
        return 'bank-rate';
    }

    public function handle(): void
    {
        AuditContext::with('system', fn () => BankRate::check(CarbonImmutable::now(LateCharges::TZ)), 'queue');
    }
}
