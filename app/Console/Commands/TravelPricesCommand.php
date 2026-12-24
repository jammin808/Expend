<?php

namespace App\Console\Commands;

use App\Domain\Travel\TravelPrices;
use Illuminate\Console\Command;

/**
 * Prices journeys that have none (or £0) from their stored emails' payment details ("Total amount: £3.50"), for free:
 * no AI, no Gmail. The order's total goes on its first journey and its other journeys are paid with it. Audited
 * travel.priced (actor system). A price you set is never touched. Without --apply it only shows what it would do.
 * The same runs on its own, hourly until done, as the travel_prices backfill (ledger:intel-backfill).
 */
class TravelPricesCommand extends Command
{
    protected $signature = 'ledger:travel-prices {--apply : Make the changes (without it, only shows what it would do)}';

    protected $description = 'Price journeys with no price from their stored emails’ payment details (free: no AI)';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $this->info($apply ? 'Making the changes.' : 'Dry run: nothing is changed. Run with --apply to make the changes.');
        $after = 0;
        $documents = $changed = 0;
        do {
            $r = TravelPrices::backfill($apply, $after, 500, fn (string $line) => $this->line('  '.$line));
            $documents += $r['documents'];
            $changed += $r['changed'];
            $after = (int) ($r['last'] ?? $after);
        } while (! $r['done']);
        $this->info(($apply ? '' : 'Would have: ')."emails read {$documents}; journeys changed {$changed}.");

        return self::SUCCESS;
    }
}
