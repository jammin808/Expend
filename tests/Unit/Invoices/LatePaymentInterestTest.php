<?php

namespace Tests\Unit\Invoices;

use App\Domain\Tax\LatePaymentInterest;
use App\Domain\Tax\PenaltyEstimator;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * Stage T1 test 12: LatePaymentInterest's year_days option (statutory interest on a late commercial payment: every
 * day 1/365 of a year, no split at a year end) leaves HMRC interest exactly as it was: their published £96.89.
 */
class LatePaymentInterestTest extends TestCase
{
    /** The HMRC rates in force over their example (as tests/Feature/PenaltyInterestTest uses). */
    private const HMRC_RATES = [
        ['from' => '2016-08-23', 'pct' => '2.75'],
        ['from' => '2017-11-21', 'pct' => '3.00'],
        ['from' => '2018-08-21', 'pct' => '3.25'],
        ['from' => '2020-03-30', 'pct' => '2.75'],
    ];

    public function test_year_days_option(): void
    {
        $v = PenaltyEstimator::rules()['interest']['unit_test_vector'];
        $due = CarbonImmutable::parse($v['due']);
        $paid = CarbonImmutable::parse($v['paid']);

        // Without the option: HMRC's way, unchanged (five runs, ÷366 in 2020).
        $hmrc = LatePaymentInterest::calculate($v['amount_pence'], $due, $paid, [], self::HMRC_RATES);
        $this->assertSame([9689, 1155, 5], [$hmrc['pence'], $hmrc['days'], count($hmrc['segments'])]);
        $this->assertSame([365, 365, 365, 366, 366], array_column($hmrc['segments'], 'divisor'));
        $this->assertSame($hmrc, LatePaymentInterest::calculate($v['amount_pence'], $due, $paid, [], self::HMRC_RATES, null));

        // With 365: a run only where the rate changes, every day ÷365.
        $flat = LatePaymentInterest::calculate($v['amount_pence'], $due, $paid, [], self::HMRC_RATES, 365);
        $this->assertSame(1155, $flat['days']);
        $this->assertSame([365, 365, 365, 365], array_column($flat['segments'], 'divisor'));
        $this->assertSame(['2017-11-21', '2018-08-21', '2020-03-30'], array_column(array_slice($flat['segments'], 1), 'from'));
        $expected = array_sum(array_map(fn ($s) => intdiv($s['balance_pence'] * (int) round((float) $s['pct'] * 100) * $s['days'], 3650000), $flat['segments']));
        $this->assertSame($expected, $flat['pence']);
    }
}
