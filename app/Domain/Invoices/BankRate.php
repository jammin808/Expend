<?php

namespace App\Domain\Invoices;

use App\Domain\Audit\AuditLog;
use App\Models\Setting;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * The Bank of England's Bank Rate on the reference dates that set statutory interest on late payments (Late Payment of
 * Commercial Debts (Interest) Act 1998; SI 2002/1675 art 4): 30 June for interest that starts from July to December,
 * 31 December for interest that starts from January to June. The reviewed record is resources/tax/late-payment.json,
 * where each value is confirmed or not. A value not confirmed in the file is confirmed by Expend's daily check
 * (ledger:bank-rate, check()) from the Bank of England's own daily series IUDBEDR, only once the series has a row dated
 * after that day (so nothing announced later can still change it), and kept in the setting bank_rate_checked.
 *
 * check() also compares the file's confirmed values with the series it fetched; a difference is kept in
 * bank_rate_last_check (Health: health.bank_rate) and late-payment charges at that rate are held until the file is put
 * right in a release.
 */
final class BankRate
{
    public const FILE = 'tax/late-payment.json';

    /** The Bank of England database's CSV of one series (it needs a User-Agent). */
    public const URL = 'https://www.bankofengland.co.uk/boeapps/database/_iadb-fromshowcolumns.asp';

    /** {Y-m-d: {pct, row_date, checked_at}}: reference dates the check confirmed. */
    public const CHECKED = 'bank_rate_checked';

    /** {ok, at, error?, mismatch?: list<{date, file, boe}>}: how the last check went. */
    public const LAST_CHECK = 'bank_rate_last_check';

    /** The first reference date the file holds: interest that started before 2023 isn't worked out. */
    public const FIRST = '2022-12-31';

    public const BUSY = 'The Bank of England didn’t answer (busy)';

    public const FORMAT = 'The Bank of England’s data came back in a format Expend doesn’t know';

    private const LOCK = 'bank-rate-check';

    private static ?array $rules = null;

    /** The reviewed file, read once per request (like PenaltyEstimator::rules()). */
    public static function rules(): array
    {
        if (self::$rules === null) {
            $path = resource_path(self::FILE);
            $json = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
            if (! is_array($json)) {
                throw new RuntimeException('The late-payment rates are missing.');
            }
            self::$rules = $json;
        }

        return self::$rules;
    }

    /** The reference date for interest starting on $start: the 31 December before for January to June, else 30 June. */
    public static function referenceDate(CarbonImmutable $start): CarbonImmutable
    {
        $start = CarbonImmutable::parse($start->format('Y-m-d'));

        return $start->month <= 6 ? CarbonImmutable::create($start->year - 1, 12, 31) : CarbonImmutable::create($start->year, 6, 30);
    }

    /**
     * Bank Rate on a reference date: a value confirmed in the file, else one the check confirmed, else the file's
     * provisional value, else null (no value known).
     *
     * @return array{pct:string, confirmed:bool, checked_on:?string, source:string}|null
     */
    public static function on(CarbonImmutable $ref): ?array
    {
        $date = $ref->format('Y-m-d');
        $rules = self::rules();
        $row = collect($rules['reference_rates'] ?? [])->firstWhere('date', $date);
        $fileChecked = $rules['bank_rate']['checked_on'] ?? null;
        if ($row !== null && ($row['confirmed'] ?? false) === true) {
            return ['pct' => self::pct((string) $row['bank_rate']), 'confirmed' => true, 'checked_on' => $fileChecked, 'source' => 'file'];
        }
        $checked = self::checked()[$date] ?? null;
        if (is_array($checked) && isset($checked['pct'])) {
            $at = isset($checked['checked_at']) ? CarbonImmutable::parse((string) $checked['checked_at'])->setTimezone(LateCharges::TZ)->format('Y-m-d') : null;

            return ['pct' => self::pct((string) $checked['pct']), 'confirmed' => true, 'checked_on' => $at, 'source' => 'check'];
        }
        if ($row !== null) {
            return ['pct' => self::pct((string) $row['bank_rate']), 'confirmed' => false, 'checked_on' => $fileChecked, 'source' => 'file'];
        }

        return null;
    }

    /**
     * The reference dates on or before today, from 31 December 2022, that neither the file nor the check has confirmed:
     * what the daily check looks for (in practice only the latest, for a few days after 30 June and 31 December).
     *
     * @return list<string> Y-m-d, oldest first
     */
    public static function needed(CarbonImmutable $today): array
    {
        $today = CarbonImmutable::parse($today->format('Y-m-d'));
        $out = [];
        for ($d = CarbonImmutable::parse(self::FIRST); $d->lte($today); $d = self::next($d)) {
            if (! (self::on($d)['confirmed'] ?? false)) {
                $out[] = $d->format('Y-m-d');
            }
        }

        return $out;
    }

    /**
     * The daily series from $from to now, from the Bank of England: {Y-m-d: "4.00"}.
     *
     * @return array<string, string> oldest first
     *
     * @throws RuntimeException with plain words when it doesn't answer, refuses, or the answer isn't the CSV it expects
     */
    public static function fetch(CarbonImmutable $from): array
    {
        try {
            $response = Http::withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; ExpendRateCheck/1.0)', 'Accept' => 'text/csv'])
                ->timeout(20)->retry(2, 2000, throw: false)
                ->get(self::URL, [
                    'csv.x' => 'yes', 'Datefrom' => $from->format('d/M/Y'), 'Dateto' => 'now', 'SeriesCodes' => 'IUDBEDR',
                    'CSVF' => 'TN', 'UsingCodes' => 'Y', 'VPD' => 'Y', 'VFD' => 'N',
                ]);
        } catch (ConnectionException) {
            throw new RuntimeException(self::BUSY);
        }
        $status = $response->status();
        if ($status === 429 || $status >= 500) {
            throw new RuntimeException(self::BUSY);
        }
        if (! $response->successful()) {
            throw new RuntimeException("The Bank of England refused the request ({$status})");
        }
        $lines = array_values(array_filter(array_map(fn ($l) => trim(str_replace('"', '', $l)), preg_split('/\R/', (string) $response->body()) ?: []), fn ($l) => $l !== ''));
        $header = strtoupper((string) preg_replace('/^\x{FEFF}/u', '', $lines[0] ?? ''));
        if (preg_replace('/\s+/', '', $header) !== 'DATE,IUDBEDR') {
            throw new RuntimeException(self::FORMAT);
        }
        $rows = [];
        foreach (array_slice($lines, 1) as $line) {
            $parts = array_map('trim', explode(',', $line));
            if (count($parts) !== 2 || ! is_numeric($parts[1])) {
                continue;
            }
            try {
                $on = CarbonImmutable::createFromFormat('!j M Y', $parts[0]);
            } catch (Throwable) {
                $on = false;
            }
            if ($on === false || $on === null) {
                continue;
            }
            $rows[$on->format('Y-m-d')] = self::pct($parts[1]);
        }
        if ($rows === []) {
            throw new RuntimeException('The Bank of England’s data had no rows');
        }
        ksort($rows);

        return $rows;
    }

    /**
     * The daily check: fetch the series from 10 days before the earliest of the dates needed, the file's latest confirmed
     * date and the dates the last check found differ, confirm each needed date the series has passed (it has a row dated after it), at the
     * last row on or before it, and compare the file's confirmed values in that range with the series. Writes bank_rate_checked and bank_rate_last_check; audits each confirmation
     * (bank_rate.confirmed) and each new difference (bank_rate.mismatch). Run again, it writes the same values and
     * audits nothing more.
     *
     * @return array{confirmed:list<string>, mismatch:list<array{date:string, file:string, boe:string}>, error:?string}
     */
    public static function check(CarbonImmutable $today): array
    {
        $lock = Cache::lock(self::LOCK, 90);
        if (! $lock->get()) {
            return ['confirmed' => [], 'mismatch' => [], 'error' => 'Another check of the Bank Rate is running.'];
        }
        try {
            return self::checkNow($today);
        } finally {
            $lock->release();
        }
    }

    /** @return list<string> reference dates the last check found the file disagrees on (their charges are held) */
    public static function mismatched(): array
    {
        $last = Setting::get(self::LAST_CHECK);

        return is_array($last) ? array_values(array_filter(array_map(fn ($m) => is_array($m) ? ($m['date'] ?? null) : null, (array) ($last['mismatch'] ?? [])))) : [];
    }

    /** "4" as "4.00": Bank Rate as a string with two places. */
    public static function pct(string $value): string
    {
        return (string) BigDecimal::of(trim($value))->toScale(2, RoundingMode::HALF_UP);
    }

    /** @return array<string, array{pct?:string, row_date?:string, checked_at?:string}> */
    private static function checked(): array
    {
        $checked = Setting::get(self::CHECKED);

        return is_array($checked) ? $checked : [];
    }

    private static function next(CarbonImmutable $ref): CarbonImmutable
    {
        return $ref->month === 12 ? CarbonImmutable::create($ref->year + 1, 6, 30) : CarbonImmutable::create($ref->year, 12, 31);
    }

    private static function checkNow(CarbonImmutable $today): array
    {
        $needed = self::needed($today);
        $refs = collect(self::rules()['reference_rates'] ?? []);
        // From before the earliest date needed, the file's latest confirmed one and any the last check found differs (so
        // each check compares those again, and a difference clears only once the series agrees).
        $lastConfirmed = $refs->filter(fn ($r) => ($r['confirmed'] ?? false) === true)->pluck('date')->sort()->last();
        $starts = array_values(array_filter([$needed[0] ?? null, $lastConfirmed, ...self::mismatched()]));
        $from = CarbonImmutable::parse($starts === [] ? self::FIRST : min($starts))->subDays(10);
        $before = Setting::get(self::LAST_CHECK);
        $at = now()->toIso8601String();
        try {
            $rows = self::fetch($from);
        } catch (RuntimeException $e) {
            Setting::put(self::LAST_CHECK, ['ok' => false, 'at' => $at, 'error' => $e->getMessage()]
                + (is_array($before) && ! empty($before['mismatch']) ? ['mismatch' => $before['mismatch']] : []));

            return ['confirmed' => [], 'mismatch' => [], 'error' => $e->getMessage()];
        }
        $dates = array_keys($rows);
        $lastRow = end($dates);
        // The last row on or before a day (a weekend or bank holiday takes the business day before), when the series has
        // passed that day; null otherwise.
        $valueOn = function (string $day) use ($rows, $dates, $lastRow, $from): ?array {
            if ($lastRow <= $day || $day < $from->format('Y-m-d')) {
                return null;
            }
            $found = null;
            foreach ($dates as $d) {
                if ($d > $day) {
                    break;
                }
                $found = $d;
            }

            return $found === null ? null : ['pct' => $rows[$found], 'row_date' => $found];
        };

        $checked = self::checked();
        $confirmed = [];
        foreach ($needed as $day) {
            $value = $valueOn($day);
            if ($value === null) {
                continue;
            }
            if (($checked[$day]['pct'] ?? null) === $value['pct'] && ($checked[$day]['row_date'] ?? null) === $value['row_date']) {
                continue; // already confirmed at this value
            }
            $checked[$day] = $value + ['checked_at' => $at];
            Setting::put(self::CHECKED, $checked);
            AuditLog::record('bank_rate.confirmed', 'Settings', null, ['date' => $day] + $value, 'The Bank of England’s Bank Rate on a reference date', 'system');
            $confirmed[] = $day;
        }

        $mismatch = [];
        foreach ($refs->filter(fn ($r) => ($r['confirmed'] ?? false) === true)->sortBy('date') as $r) {
            $value = $valueOn((string) $r['date']);
            if ($value !== null && $value['pct'] !== self::pct((string) $r['bank_rate'])) {
                $mismatch[] = ['date' => (string) $r['date'], 'file' => self::pct((string) $r['bank_rate']), 'boe' => $value['pct']];
            }
        }
        $known = is_array($before) ? (array) ($before['mismatch'] ?? []) : [];
        foreach ($mismatch as $m) {
            if (! in_array($m, $known, true)) {
                AuditLog::record('bank_rate.mismatch', 'Settings', null, $m, 'Expend’s Bank Rate file differs from the Bank of England', 'system');
            }
        }
        Setting::put(self::LAST_CHECK, ['ok' => true, 'at' => $at] + ($mismatch !== [] ? ['mismatch' => $mismatch] : []));

        return ['confirmed' => $confirmed, 'mismatch' => $mismatch, 'error' => null];
    }
}
