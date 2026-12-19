<?php

namespace Tests\Feature\Invoices;

use App\Domain\Audit\AuditLog;
use App\Domain\Intel\Cycle\CycleContext;
use App\Domain\Intel\Detectors\Health;
use App\Domain\Intel\FindingDraft;
use App\Domain\Invoices\BankRate;
use App\Jobs\ConfirmBankRate;
use App\Models\AuditEvent;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Stage T1 test 18: the daily Bank Rate check (ledger:bank-rate, ConfirmBankRate, BankRate::check) against the Bank of
 * England's CSV of series IUDBEDR, faked in the shape it answers ("DATE,IUDBEDR", then "01 Oct 2026,3.75" lines with
 * CRLF, a row for each business day). A date is confirmed only once the series has a row after it.
 */
class BankRateCheckTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{0:string, 1:int}> the Bank's next answers (the last one repeats) */
    private array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        // One fake for the whole test (Laravel keeps the first stub that matches): it answers from $answers.
        Http::fake([BankRate::URL.'*' => function () {
            [$body, $status] = count($this->answers) > 1 ? array_shift($this->answers) : ($this->answers[0] ?? ['', 404]);

            return Http::response($body, $status, ['Content-Type' => 'text/csv']);
        }]);
    }

    /**
     * The CSV from $from to $to, a row each weekday, at $rate (a function of the day, or one value).
     *
     * @param  callable(CarbonImmutable): string|string  $rate
     */
    private static function csv(string $from, string $to, callable|string $rate = '4'): string
    {
        $lines = ['DATE,IUDBEDR'];
        for ($d = CarbonImmutable::parse($from); $d->lte(CarbonImmutable::parse($to)); $d = $d->addDay()) {
            if (! $d->isWeekend()) {
                $lines[] = $d->format('d M Y').','.(is_callable($rate) ? $rate($d) : $rate);
            }
        }

        return implode("\r\n", $lines)."\r\n";
    }

    /** Bank Rate as it was: 3.75% until 4 November 2026, 4% from 5 November. */
    private static function actual(CarbonImmutable $d): string
    {
        return $d->format('Y-m-d') < '2026-11-05' ? '3.75' : '4';
    }

    private function answer(string $body, int $status = 200): void
    {
        $this->answers = [[$body, $status]];
    }

    private function check(string $today): array
    {
        return BankRate::check(CarbonImmutable::parse($today));
    }

    public function test_31_december_is_confirmed_only_once_the_series_passes_it(): void
    {
        $this->travelTo('2027-01-02 10:17:00');
        // The series up to 31 December itself: it could still change, so nothing is confirmed.
        $this->answer(self::csv('2026-06-01', '2026-12-31', fn ($d) => self::actual($d)));
        $this->assertSame(['confirmed' => [], 'mismatch' => [], 'error' => null], $this->check('2027-01-02'));
        $this->assertFalse(BankRate::on(CarbonImmutable::parse('2026-12-31'))['confirmed']);
        $this->assertSame([], (array) Setting::get(BankRate::CHECKED));
        $this->assertTrue(Setting::get(BankRate::LAST_CHECK)['ok']);

        // A row dated 4 January 2027: 31 December's value (its own row) is confirmed.
        $this->travelTo('2027-01-05 10:17:00');
        $this->answer(self::csv('2026-06-01', '2027-01-04', fn ($d) => self::actual($d)));
        $this->assertSame(['2026-12-31'], $this->check('2027-01-05')['confirmed']);
        $on = BankRate::on(CarbonImmutable::parse('2026-12-31'));
        $this->assertSame(['4.00', true, 'check', '2027-01-05'], [$on['pct'], $on['confirmed'], $on['source'], $on['checked_on']]);
        $this->assertSame(['pct' => '4.00', 'row_date' => '2026-12-31'], array_intersect_key(Setting::get(BankRate::CHECKED)['2026-12-31'], array_flip(['pct', 'row_date'])));
        $event = AuditEvent::query()->where('action', 'bank_rate.confirmed')->sole();
        $this->assertEquals(['date' => '2026-12-31', 'pct' => '4.00', 'row_date' => '2026-12-31'], $event->after);
        $this->assertSame('system', $event->actor);
        $this->assertSame([], BankRate::needed(CarbonImmutable::parse('2027-01-05')));

        // Run again (twice at once, or the next day): the same values, no second audit row.
        $this->assertSame([], $this->check('2027-01-05')['confirmed']);
        $this->assertSame(1, AuditEvent::query()->where('action', 'bank_rate.confirmed')->count());
        $this->assertTrue(AuditLog::verify()['ok']);

        // The request: the IUDBEDR series as CSV, with a User-Agent (the Bank's database refuses requests without one).
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), BankRate::URL) && $r['SeriesCodes'] === 'IUDBEDR' && $r['csv.x'] === 'yes'
            && str_contains($r->header('User-Agent')[0] ?? '', 'ExpendRateCheck') && $r['Datefrom'] === '20/Jun/2026');
    }

    public function test_a_sunday_reference_date_takes_the_friday_row(): void
    {
        // 31 December 2028 is a Sunday: the rate changed on Friday 29 December.
        $this->travelTo('2029-01-03 10:17:00');
        $this->answer(self::csv('2026-06-01', '2029-01-02', fn ($d) => $d->format('Y-m-d') >= '2028-12-29' ? '4.5' : self::actual($d)));
        $result = $this->check('2029-01-03');
        $this->assertSame(['2026-12-31', '2027-06-30', '2027-12-31', '2028-06-30', '2028-12-31'], $result['confirmed']);
        $this->assertSame(['pct' => '4.50', 'row_date' => '2028-12-29'], array_intersect_key(Setting::get(BankRate::CHECKED)['2028-12-31'], array_flip(['pct', 'row_date'])));
        $this->assertSame('4.00', Setting::get(BankRate::CHECKED)['2028-06-30']['pct']);
    }

    public function test_an_html_page_or_a_busy_bank_confirms_nothing(): void
    {
        $this->travelTo('2027-01-05 10:17:00');
        $this->answer('<!DOCTYPE html><html><body>Sorry, the database is unavailable.</body></html>');
        $this->assertSame(BankRate::FORMAT, $this->check('2027-01-05')['error']);
        $this->assertSame(['ok' => false, 'error' => BankRate::FORMAT], array_intersect_key(Setting::get(BankRate::LAST_CHECK), array_flip(['ok', 'error'])));
        $this->assertFalse(BankRate::on(CarbonImmutable::parse('2026-12-31'))['confirmed']);

        foreach ([429, 500] as $status) {
            $this->answers = [['busy', $status], ['busy', $status], [self::csv('2026-06-01', '2027-01-04'), 200]];
            $this->assertSame(BankRate::BUSY, $this->check('2027-01-05')['error'], "HTTP {$status}");
        }
        // Each tried twice (retry 2), then given up until tomorrow: the HTML page once, then 2 and 2.
        Http::assertSentCount(5);
        $this->assertSame(BankRate::BUSY, Setting::get(BankRate::LAST_CHECK)['error']);
        $this->assertSame(0, AuditEvent::query()->where('action', 'like', 'bank_rate.%')->count());
    }

    public function test_a_difference_from_the_file_is_recorded_once_and_raised(): void
    {
        $this->travelTo('2027-01-05 10:17:00');
        // The Bank says 3.50% on 30 June 2026; the file says 3.75%.
        $this->answer(self::csv('2026-06-01', '2027-01-04', fn ($d) => $d->format('Y-m-d') <= '2026-06-30' ? '3.5' : self::actual($d)));
        $result = $this->check('2027-01-05');
        $this->assertSame([['date' => '2026-06-30', 'file' => '3.75', 'boe' => '3.50']], $result['mismatch']);
        $this->assertSame(['2026-06-30'], BankRate::mismatched());
        $this->assertEquals(['date' => '2026-06-30', 'file' => '3.75', 'boe' => '3.50'], AuditEvent::query()->where('action', 'bank_rate.mismatch')->sole()->after);

        $this->check('2027-01-05');
        $this->assertSame(1, AuditEvent::query()->where('action', 'bank_rate.mismatch')->count(), 'Not audited again');

        $item = collect((new Health)->detect(new CycleContext))->first(fn (FindingDraft $d) => $d->code === 'health.bank_rate');
        $this->assertNotNull($item);
        $this->assertSame('Bank Rate in Expend doesn’t match the Bank of England', $item->title);
        $this->assertSame('For 30 Jun 2026, Expend’s file says 3.75% and the Bank of England says 3.5%. Late-payment charges using that rate are held until it’s fixed.', $item->detail);

        // A failed check later keeps the difference (charges stay held).
        $this->answer('nope', 503);
        $this->check('2027-01-06');
        $this->assertSame(['2026-06-30'], BankRate::mismatched());
    }

    public function test_the_command_queues_the_check_and_never_waits_on_the_bank(): void
    {
        // Nothing needed (before 31 December 2026): no request at all.
        $this->travelTo('2026-12-19 10:17:00');
        Queue::fake();
        $this->artisan('ledger:bank-rate')->expectsOutput('Nothing to check.')->assertSuccessful();
        Http::assertNothingSent();
        Queue::assertNothingPushed();

        // Due: queued on "reads", no request from the command itself; one waits at a time.
        $this->travelTo('2027-01-04 10:17:00');
        $this->artisan('ledger:bank-rate')->expectsOutput('Asking the Bank of England about 31 Dec 2026 (queued).')->assertSuccessful();
        $this->artisan('ledger:bank-rate')->assertSuccessful();
        Http::assertNothingSent();
        Queue::assertPushedOn('reads', ConfirmBankRate::class);
        Queue::assertPushed(ConfirmBankRate::class, 1);
    }

    public function test_the_job_and_force_check_now(): void
    {
        $this->travelTo('2027-01-05 10:17:00');
        $this->answer(self::csv('2026-06-01', '2027-01-04', fn ($d) => self::actual($d)));
        $this->artisan('ledger:bank-rate --force')->expectsOutput('31 Dec 2026 confirmed at 4.00%.')->assertSuccessful();
        $this->artisan('ledger:bank-rate --force')->expectsOutput('Nothing to check: every rate is confirmed.')->assertSuccessful();

        Setting::put(BankRate::CHECKED, []);
        (new ConfirmBankRate)->handle();
        $this->assertTrue(BankRate::on(CarbonImmutable::parse('2026-12-31'))['confirmed']);
        $this->assertSame(['system', 'queue'], [AuditEvent::query()->where('action', 'bank_rate.confirmed')->latest('id')->first()->actor,
            AuditEvent::query()->where('action', 'bank_rate.confirmed')->latest('id')->first()->channel]);
    }
}
