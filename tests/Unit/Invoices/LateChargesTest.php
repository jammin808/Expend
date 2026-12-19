<?php

namespace Tests\Unit\Invoices;

use App\Domain\Invoices\LateCharges;
use App\Domain\Tax\LatePaymentInterest;
use App\Domain\Todo\Fingerprints;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceLateClaim;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Invoices\InvoiceEmailFixtures;
use Tests\Feature\Invoices\LateChargeFixtures;
use Tests\TestCase;

/**
 * Stage T1 tests 4–11: late-payment charges on an overdue invoice to a business, in integer pence. The interest is
 * simple, at 8% over Bank Rate on the reference date before it started (fixed for the debt), each day 1/365 of a year,
 * each run rounded down; the fixed sum by the debt when interest started.
 */
class LateChargesTest extends TestCase
{
    use InvoiceEmailFixtures;
    use LateChargeFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInvoiceEmails();
    }

    private function on(Invoice $invoice, string $today): ?array
    {
        return LateCharges::for($invoice->fresh(), CarbonImmutable::parse($today));
    }

    /** Daily interest on $pence at $pct: pence × pct ÷ 36500, rounded down (the card's "43p a day"). */
    private function daily(int $pence, string $pct): int
    {
        return BigDecimal::of($pence)->multipliedBy($pct)->dividedBy(36500, 0, RoundingMode::DOWN)->toInt();
    }

    public function test_worked_example(): void
    {
        // £1,350.00 due 2 November 2026 (issued and sent 3 October, 30 days), looked at on 12 December 2026.
        $invoice = $this->lateInvoice(135000, '2026-10-03');
        $this->assertSame('2026-11-02', $invoice->due_date->format('Y-m-d'));
        $c = $this->on($invoice, '2026-12-12');

        $this->assertSame('ready', $c['state']);
        $this->assertSame(['3.75', '11.75', '2026-06-30', '2026-11-03', '2026-12-12', '2026-11-02'], [$c['bank_rate'], $c['rate'], $c['ref_date'], $c['from'], $c['to'], $c['due_on']]);
        $this->assertSame(40, $c['days']);
        $this->assertSame([135000, 135000, 1738, 43, 7000, 8738], [$c['owed_minor'], $c['debt_at_start_minor'], $c['interest_minor'], $c['daily_minor'], $c['fixed_minor'], $c['total_minor']]);
        $this->assertSame([['from' => '2026-11-03', 'to' => '2026-12-12', 'days' => 40, 'balance_pence' => 135000, 'pence' => 1738]], $c['segments']);
        $this->assertSame(['id' => Client::query()->where('name', 'Acme Events')->value('id'), 'name' => 'Acme Events', 'client_type' => 'business', 'own_interest_terms' => null], $c['client']);
        $this->assertFalse($c['on']);
        $this->assertNull(LateCharges::forReminder($invoice, CarbonImmutable::parse('2026-12-12')), 'Not ticked: a reminder leaves them out');

        // The reminder's paragraph, exactly as design 3.10 words it.
        $late = ['owed_minor' => 135000, 'interest_minor' => 1738, 'daily_minor' => 43, 'fixed_minor' => 7000, 'rate' => '11.75', 'from' => '2026-11-03', 'to' => '2026-12-12'];
        $this->assertSame('As this invoice is now 40 days overdue, I’m claiming statutory interest and compensation under the Late Payment of Commercial Debts (Interest) Act 1998:'
            .' interest of £17.38 up to 12 December 2026 (11.75% a year, simple; 43p a day until it’s paid), and a fixed sum of £70.00. That’s £87.38 on top of the £1,350.00 still due.',
            LateCharges::paragraph($late, $invoice));
    }

    public function test_reference_rate_fixed_for_debt(): void
    {
        // Interest from 3 November 2026 still counted on 20 January 2027: 30 June 2026's rate throughout (no change at
        // 31 December), and no split at the year end. 79 days.
        $invoice = $this->lateInvoice(135000, '2026-10-03');
        $c = $this->on($invoice, '2027-01-20');
        $this->assertSame(['ready', '11.75', '2026-06-30', 79], [$c['state'], $c['rate'], $c['ref_date'], $c['segments'][0]['days']]);
        $this->assertCount(1, $c['segments']);
        $this->assertSame(intdiv(135000 * 1175 * 79, 3650000), $c['interest_minor']);
        $this->assertSame(3433, $c['interest_minor']);
    }

    public function test_part_payment(): void
    {
        // £2,000.00 due 30 September 2026, £500.00 paid 20 October, looked at on 30 October.
        $invoice = $this->lateInvoice(200000, '2026-08-31');
        $this->assertSame('2026-09-30', $invoice->due_date->format('Y-m-d'));
        $this->income(50000, $this->jobOf($invoice), $invoice, on: '2026-10-20');
        $c = $this->on($invoice, '2026-10-30');

        $this->assertSame('ready', $c['state']);
        $this->assertSame([[20, 200000, 1287], [10, 150000, 482]], array_map(fn ($s) => [$s['days'], $s['balance_pence'], $s['pence']], $c['segments']));
        $this->assertSame([150000, 200000, 1769, 7000, 8769], [$c['owed_minor'], $c['debt_at_start_minor'], $c['interest_minor'], $c['fixed_minor'], $c['total_minor']]);
        $this->assertSame($this->daily(150000, '11.75'), $c['daily_minor'], 'Daily on what is still owed');
    }

    public function test_paid_before_due_lowers_debt(): void
    {
        // £1,200.00 due 2 November 2026, £300.00 paid on 1 November: interest starts on £900.00, and the fixed sum is
        // the one for a debt below £1,000.
        $invoice = $this->lateInvoice(120000, '2026-10-03');
        $this->income(30000, $this->jobOf($invoice), $invoice, on: '2026-11-01');
        $c = $this->on($invoice, '2026-12-12');
        $this->assertSame([90000, 90000, 4000], [$c['owed_minor'], $c['debt_at_start_minor'], $c['fixed_minor']]);
        $this->assertSame(intdiv(90000 * 1175 * 40, 3650000), $c['interest_minor']);
    }

    public function test_fixed_sum_bands(): void
    {
        $this->assertSame([4000, 7000, 7000, 10000], array_map(fn (int $d) => LateCharges::fixedSum($d), [99999, 100000, 999999, 1000000]));
    }

    public function test_leap_year_365(): void
    {
        // 10 days that include 29 February 2028: ÷365 every day gives £11.75; HMRC's way (÷366 in 2028) £11.71.
        $rates = [['from' => '2027-01-01', 'pct' => '11.75']];
        $due = CarbonImmutable::parse('2028-02-24');
        $to = CarbonImmutable::parse('2028-03-05');
        $statutory = LatePaymentInterest::calculate(365000, $due, $to, [], $rates, 365);
        $this->assertSame([1175, 10], [$statutory['pence'], $statutory['days']]);
        $this->assertCount(1, $statutory['segments']);
        $this->assertSame(1171, LatePaymentInterest::calculate(365000, $due, $to, [], $rates)['pence']);
    }

    public function test_other_examples(): void
    {
        // £800.00 at 13.00% (Bank Rate 5.00% on 30 June 2023) for 31 days.
        $small = $this->lateInvoice(80000, '2023-07-01');
        $c = $this->on($small, '2023-08-31');
        $this->assertSame(['ready', '13.00', '2023-06-30', 31], [$c['state'], $c['rate'], $c['ref_date'], $c['days']]);
        $this->assertSame([883, 28, 4000], [$c['interest_minor'], $c['daily_minor'], $c['fixed_minor']]);

        // £12,500.00 at 12.75% (4.75% on 31 December 2024) for 90 days.
        $large = $this->lateInvoice(1250000, '2025-01-01');
        $c = $this->on($large, '2025-05-01');
        $this->assertSame(['ready', '12.75', '2024-12-31', 90], [$c['state'], $c['rate'], $c['ref_date'], $c['days']]);
        $this->assertSame([39297, 436, 10000], [$c['interest_minor'], $c['daily_minor'], $c['fixed_minor']]);
        $this->assertSame('12.75', LateCharges::pctWords('12.75'));
        $this->assertSame(['13', '11.5'], [LateCharges::pctWords('13.00'), LateCharges::pctWords('11.50')]);
    }

    public function test_states(): void
    {
        $invoice = $this->lateInvoice(135000, '2026-10-03');
        $client = Client::query()->where('name', 'Acme Events')->sole();
        $state = fn (?string $today = '2026-12-12') => $this->on($invoice, $today)['state'] ?? null;

        $client->forceFill(['client_type' => null])->save();
        $this->assertSame('ask_type', $state());
        $client->forceFill(['client_type' => 'individual'])->save();
        $this->assertSame('person', $state());
        $client->forceFill(['client_type' => 'business', 'own_interest_terms' => true])->save();
        $this->assertSame('own_terms', $state());
        $client->forceFill(['own_interest_terms' => false])->save();
        $this->assertSame('ready', $state(), 'Own terms "no" is the same as not said');
        $this->assertSame('not_gbp', LateCharges::for($invoice->fresh()->forceFill(['currency' => 'USD']), CarbonImmutable::parse('2026-12-12'))['state']);

        // Ticked: in a reminder only while ready.
        InvoiceLateClaim::query()->create(['invoice_id' => $invoice->id, 'ticked_at' => now(), 'ticked_by' => 'web']);
        $this->assertNotNull(LateCharges::forReminder($invoice, CarbonImmutable::parse('2026-12-12')));
        $client->forceFill(['client_type' => 'individual'])->save();
        $this->assertNull(LateCharges::forReminder($invoice, CarbonImmutable::parse('2026-12-12')));
        $client->forceFill(['client_type' => 'business'])->save();

        // No client on the invoice or its job; and a client whose row was deleted: no figures, no error.
        $job = $this->jobOf($invoice);
        $job->forceFill(['client_id' => null])->save();
        Invoice::query()->whereKey($invoice->id)->update(['client_id' => null]);
        $c = $this->on($invoice, '2026-12-12');
        $this->assertSame('no_client', $c['state']);
        $this->assertArrayNotHasKey('interest_minor', $c);
        $this->assertNull(LateCharges::forReminder($invoice->fresh(), CarbonImmutable::parse('2026-12-12')));
        $gone = Client::query()->create(['name' => 'Gone Events Ltd', 'client_type' => 'business']);
        Invoice::query()->whereKey($invoice->id)->update(['client_id' => $gone->id]);
        $gone->delete();
        $this->assertSame('no_client', $this->on($invoice, '2026-12-12')['state']);
        $this->assertNull(LateCharges::forReminder($invoice->fresh(), CarbonImmutable::parse('2026-12-12')));
        Invoice::query()->whereKey($invoice->id)->update(['client_id' => $client->id]);

        // Not overdue yet, not sent, paid, closed: nothing at all.
        $this->assertNull($this->on($invoice, '2026-11-02'), 'Due today');
        $this->assertNull(LateCharges::for($invoice->fresh()->forceFill(['sent_at' => null]), CarbonImmutable::parse('2026-12-12')));
        $closed = $invoice->fresh()->forceFill(['closed_minor' => 135000, 'closed_reason' => 'wont_chase', 'closed_at' => now()]);
        $this->assertNull(LateCharges::for($closed, CarbonImmutable::parse('2026-12-12')));
        $this->income(135000, $job, $invoice, on: '2026-12-01');
        $this->assertNull($this->on($invoice, '2026-12-12'), 'Paid in full');
    }

    public function test_money_elsewhere_and_provisional_rates(): void
    {
        // Income for the job naming no invoice pays its earlier invoice first: the later one can't tell when its
        // payments came in.
        $first = $this->lateInvoice(65000, '2026-10-03');
        $second = $first->replicate()->forceFill(['number' => 'INV-0099', 'issue_date' => '2026-10-10', 'due_date' => '2026-11-09',
            'sent_at' => '2026-10-10 10:00:00', 'message_id' => null]);
        $second->save();
        $this->income(30000, $this->jobOf($first), null, on: '2026-11-20');
        $this->assertSame('ready', $this->on($first, '2026-12-12')['state']);
        $c = $this->on($second, '2026-12-12');
        $this->assertSame('no_dates', $c['state']);
        $this->assertArrayNotHasKey('interest_minor', $c);

        // Interest starting in January 2027: 31 December 2026's rate, not confirmed until the check sees past it.
        $january = $this->lateInvoice(135000, '2026-12-01');
        $c = $this->on($january, '2027-01-15');
        $this->assertSame(['provisional', '2026-12-31', '4.00', '12.00', '2027-01-01'], [$c['state'], $c['ref_date'], $c['bank_rate'], $c['rate'], $c['from']]);
        InvoiceLateClaim::query()->create(['invoice_id' => $january->id, 'ticked_at' => now(), 'ticked_by' => 'web']);
        $this->assertNull(LateCharges::forReminder($january->fresh(), CarbonImmutable::parse('2027-01-15')), 'Provisional: never in a reminder');
        // No rate known at all (30 June 2027, for interest from July 2027).
        $july = $this->lateInvoice(135000, '2027-06-05');
        $this->assertSame(['no_rate', false], array_values(array_intersect_key($this->on($july, '2027-07-20'), array_flip(['state', 'held']))));
    }

    /** Interest that started before 2023 has no rate in Expend, and never will: a tick is refused in words that don't say "yet". */
    public function test_interest_before_the_first_rate_is_refused_without_a_yet(): void
    {
        $old = $this->lateInvoice(135000, '2022-06-01');
        $this->assertSame(['no_rate', '2022-06-30'], [$this->on($old, '2022-08-01')['state'], $this->on($old, '2022-08-01')['ref_date']]);
        CarbonImmutable::setTestNow('2022-08-01 12:00:00');
        try {
            LateCharges::tick($old->fresh(), true, Fingerprints::of(LateCharges::CODE, (string) $old->id));
            $this->fail('Ticked with no rate');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Expend has Bank of England rates from 31 December 2022 only, so it can’t work out interest that started before 2023.', $e->getMessage());
        } finally {
            CarbonImmutable::setTestNow();
        }
    }
}
