<?php

namespace App\Domain\Intel\Backfills;

use App\Domain\Travel\TravelPrices;
use App\Models\Setting;

/**
 * Prices for journeys saved before their emails' payment details were read (Trainline's booking data has none, so they
 * showed on jobs as £0): each stored email read again for its "Total amount", for free (no AI, no Gmail), audited
 * travel.priced (actor system). A price you set is never touched. Works through the emails in order, $chunk at a time,
 * keeping its place in settings travel_prices_backfill_after; done once it reaches the end. Journeys read since are
 * priced as they're read (TravelReader). By hand: ledger:travel-prices (a dry run; --apply).
 */
final class TravelPricesBackfill implements Backfill
{
    public const NAME = 'travel_prices';

    private const AFTER = 'travel_prices_backfill_after';

    public function name(): string
    {
        return self::NAME;
    }

    /** @return array{changed:int, done:bool} */
    public function run(int $chunk = 500): array
    {
        $r = TravelPrices::backfill(true, (int) Setting::get(self::AFTER, 0), $chunk);
        if ($r['last'] !== null) {
            Setting::put(self::AFTER, $r['last']);
        }

        return ['changed' => $r['changed'], 'done' => $r['done']];
    }
}
