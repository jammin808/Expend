<?php

namespace Tests\Feature\Invoices;

use App\Domain\Intel\Cycle\CycleContext;
use App\Domain\Intel\Detectors\Health;
use App\Domain\Intel\Detectors\TodoGroupsDetector;
use App\Domain\Intel\FindingDraft;
use App\Domain\Intel\ToDoOnly;
use App\Domain\Invoices\BankRate;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Stage T1 test 19: Health says when Bank Rate for a reference date still isn't confirmed a week after it (so
 * late-payment charges from then can't go in a reminder), and when Expend's file differs from the Bank of England.
 * On the to-do list only, never a Telegram message.
 */
class HealthBankRateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function item(): ?FindingDraft
    {
        return collect((new Health)->detect(new CycleContext))->first(fn (FindingDraft $d) => $d->code === 'health.bank_rate');
    }

    public function test_unconfirmed_for_more_than_a_week(): void
    {
        $this->assertContains('health.bank_rate', (new Health)->codes());

        // 31 December 2026 not confirmed 6 and 7 days on: quiet.
        $this->travelTo('2027-01-06 12:00:00');
        $this->assertNull($this->item());
        $this->travelTo('2027-01-07 12:00:00');
        $this->assertNull($this->item());

        // 8 days on, never checked.
        $this->travelTo('2027-01-08 12:00:00');
        $item = $this->item();
        $this->assertSame(['health:bank_rate', 'Bank Rate for 31 Dec 2026 not confirmed yet', null, 'set:bank_rate_last_check'], [$item->key, $item->title, $item->href, $item->subjectRef]);
        $this->assertSame('Late-payment charges for interest starting from 1 January 2027 can’t go in a reminder until Expend has checked the Bank of England rate. It hasn’t been able to check yet.', $item->detail);

        // Checked and failed; checked and not published yet.
        Setting::put(BankRate::LAST_CHECK, ['ok' => false, 'at' => '2027-01-08T10:17:03+00:00', 'error' => BankRate::BUSY]);
        $this->assertSame('Late-payment charges for interest starting from 1 January 2027 can’t go in a reminder until Expend has checked the Bank of England rate.'
            .' Last try 8 Jan 2027, 10:17: The Bank of England didn’t answer (busy).', $this->item()->detail);
        Setting::put(BankRate::LAST_CHECK, ['ok' => true, 'at' => '2027-01-08T10:17:03+00:00']);
        $this->assertStringEndsWith(' Last try 8 Jan 2027, 10:17: the Bank of England hadn’t published that day yet.', $this->item()->detail);

        // Confirmed: gone.
        Setting::put(BankRate::CHECKED, ['2026-12-31' => ['pct' => '4.00', 'row_date' => '2026-12-31', 'checked_at' => '2027-01-08T10:17:03+00:00']]);
        $this->assertNull($this->item());
    }

    public function test_a_difference_from_the_bank_of_england(): void
    {
        $this->travelTo('2026-12-19 12:00:00');
        $this->assertNull($this->item());
        Setting::put(BankRate::LAST_CHECK, ['ok' => true, 'at' => '2026-12-19T10:17:03+00:00', 'mismatch' => [['date' => '2026-06-30', 'file' => '3.75', 'boe' => '4.00']]]);
        $item = $this->item();
        $this->assertSame('Bank Rate in Expend doesn’t match the Bank of England', $item->title);
        $this->assertSame('For 30 Jun 2026, Expend’s file says 3.75% and the Bank of England says 4%. Late-payment charges using that rate are held until it’s fixed.', $item->detail);
    }

    public function test_it_is_a_to_do_item_only(): void
    {
        $this->assertSame('health.bank_rate', TodoGroupsDetector::classify('health:bank_rate')['code']);
        $this->assertContains('health.bank_rate', ToDoOnly::CODES);
    }
}
