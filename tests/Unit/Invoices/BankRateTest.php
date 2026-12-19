<?php

namespace Tests\Unit\Invoices;

use App\Domain\Invoices\BankRate;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Stage T1 tests 1–3: Bank Rate on the reference dates (30 June and 31 December) that fix late-payment interest
 * (SI 2002/1675 art 4), from resources/tax/late-payment.json.
 */
class BankRateTest extends TestCase
{
    use RefreshDatabase;

    private function ref(string $start): string
    {
        return BankRate::referenceDate(CarbonImmutable::parse($start))->format('Y-m-d');
    }

    public function test_reference_date(): void
    {
        $this->assertSame('2026-12-31', $this->ref('2027-01-01'));
        $this->assertSame('2025-12-31', $this->ref('2026-06-30'));
        $this->assertSame('2026-06-30', $this->ref('2026-07-01'));
        $this->assertSame('2026-06-30', $this->ref('2026-12-31'));
        $this->assertSame('2023-12-31', $this->ref('2024-03-15'));
    }

    public function test_file_agrees_with_itself(): void
    {
        $rules = BankRate::rules();
        $changes = collect($rules['bank_rate']['changes'])->sortBy('from')->values();
        $this->assertNotEmpty($rules['reference_rates']);
        foreach ($rules['reference_rates'] as $r) {
            $inForce = $changes->filter(fn ($c) => $c['from'] <= $r['date'])->last();
            $this->assertNotNull($inForce, $r['date']);
            $this->assertSame(BankRate::pct((string) $inForce['pct']), BankRate::pct((string) $r['bank_rate']), 'Reference date '.$r['date']);
        }
        // The research dates the brief gave: checked 19 Dec 2026, the series known to 17 Dec 2026.
        $this->assertSame(['2026-12-19', '2026-12-17'], [$rules['bank_rate']['checked_on'], $rules['bank_rate']['known_to']]);
        $this->assertSame('8', (string) $rules['uplift_pct']);
        $this->assertSame(365, $rules['year_days']);
    }

    public function test_table_values(): void
    {
        $expected = [
            '2022-12-31' => '3.50', '2023-06-30' => '5.00', '2023-12-31' => '5.25', '2024-06-30' => '5.25',
            '2024-12-31' => '4.75', '2025-06-30' => '4.25', '2025-12-31' => '3.75', '2026-06-30' => '3.75',
        ];
        foreach ($expected as $date => $pct) {
            $on = BankRate::on(CarbonImmutable::parse($date));
            $this->assertSame([$pct, true], [$on['pct'], $on['confirmed']], $date);
        }
        $dec = BankRate::on(CarbonImmutable::parse('2026-12-31'));
        $this->assertSame(['4.00', false, 'file'], [$dec['pct'], $dec['confirmed'], $dec['source']], '31 Dec 2026 is provisional until the series passes it');
        $this->assertNull(BankRate::on(CarbonImmutable::parse('2027-06-30')));

        // What the daily check looks for: nothing before 31 Dec 2026; that day from then on.
        $this->assertSame([], BankRate::needed(CarbonImmutable::parse('2026-12-30')));
        $this->assertSame(['2026-12-31'], BankRate::needed(CarbonImmutable::parse('2027-01-04')));
    }
}
