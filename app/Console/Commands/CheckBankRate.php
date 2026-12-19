<?php

namespace App\Console\Commands;

use App\Domain\Invoices\BankRate;
use App\Domain\Invoices\LateCharges;
use App\Jobs\ConfirmBankRate;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Daily, 10:17 London: is there a Bank Rate reference date (30 June, 31 December) that late-payment charges need and
 * Expend hasn't confirmed, or one the last check found differs from Expend's file (its charges are held until a check
 * agrees)? On most days there isn't, and nothing is asked. When there is, it queues ConfirmBankRate on
 * "reads" and returns at once, so the scheduler never waits on the Bank of England. --force asks now and says what it
 * found, for a person at the console.
 */
class CheckBankRate extends Command
{
    protected $signature = 'ledger:bank-rate {--force : Ask the Bank of England now and wait for the answer}';

    protected $description = 'Confirm Bank Rate on 30 June and 31 December for late-payment charges (Bank of England)';

    public function handle(): int
    {
        $today = CarbonImmutable::now(LateCharges::TZ);
        $needed = BankRate::needed($today);
        // A difference the last check found holds the charges at that rate: asked again each day, so it clears as soon
        // as the file (a release) or the Bank of England agrees.
        $differs = BankRate::mismatched();
        $words = fn (string $d) => CarbonImmutable::parse($d)->format('j M Y');
        if (! $this->option('force')) {
            if ($needed === [] && $differs === []) {
                $this->line('Nothing to check.');

                return self::SUCCESS;
            }
            ConfirmBankRate::dispatch();
            $this->line('Asking the Bank of England about '.implode(', ', array_map($words, array_values(array_unique([...$needed, ...$differs])))).' (queued).');

            return self::SUCCESS;
        }
        $result = BankRate::check($today);
        foreach ($result['confirmed'] as $d) {
            $this->line($words($d).' confirmed at '.(BankRate::on(CarbonImmutable::parse($d))['pct'] ?? '?').'%.');
        }
        foreach ($result['mismatch'] as $m) {
            $this->warn($words($m['date']).': Expend’s file says '.$m['file'].'% and the Bank of England says '.$m['boe'].'%.');
        }
        if ($result['error'] !== null) {
            $this->error($result['error'].'.');

            return self::FAILURE;
        }
        if ($result['confirmed'] === [] && $result['mismatch'] === []) {
            $this->line($needed === [] ? 'Nothing to check: every rate is confirmed.' : 'Not published yet for '.implode(', ', array_map($words, $needed)).'.');
        }

        return self::SUCCESS;
    }
}
