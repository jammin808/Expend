<?php

namespace App\Console\Commands;

use App\Domain\Jobs\JobBusinessSweep;
use Illuminate\Console\Command;

/**
 * Your rule "a cost linked to a job is a business expense", for what was linked before it: stays and journeys you
 * linked and hadn't decided (or decided personal before linking) are made Business on the job, with their payment,
 * audited as Expend's (actor system). Locked years and your own choices (personal, not a business cost) are kept and
 * listed on the to-do list. Without --apply it only shows what it would do. The same runs on its own, hourly until done,
 * as the job_business backfill (ledger:intel-backfill).
 */
class JobBusinessCommand extends Command
{
    protected $signature = 'ledger:job-business {--apply : Make the changes (without it, only shows what it would do)}';

    protected $description = 'Make costs already linked to a job business expenses (your rule); list locked years and your own choices';

    public function handle(JobBusinessSweep $sweep): int
    {
        $apply = (bool) $this->option('apply');
        $this->info($apply ? 'Making the changes.' : 'Dry run: nothing is changed. Run with --apply to make the changes.');
        $after = [];
        $changed = $listed = 0;
        do {
            $r = $sweep->run($apply, $after, 500, fn (string $line) => $this->line('  '.$line));
            $changed += $r['changed'];
            $listed += $r['listed'];
            $after = $r['after'];
        } while (! $r['done']);
        $this->info(($apply ? '' : 'Would have: ')."made business {$changed}; listed for you {$listed}.");

        return self::SUCCESS;
    }
}
