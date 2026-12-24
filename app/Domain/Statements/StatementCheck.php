<?php

namespace App\Domain\Statements;

use App\Support\Money;

/**
 * Does a statement add up? From the opening balance, each line is added in turn: the total must equal every running
 * balance the statement prints and then its closing balance. Statements can list newest first, so that order is tried
 * too. Where the statement gives its total paid in and out, those must match as well.
 *
 * A card statement ($card) gives what you owe: the previous balance owed less the lines (spending is negative, so it
 * adds to what you owe) must be the new balance owed. It's checked as a running balance is, with owed below zero.
 */
final class StatementCheck
{
    /**
     * @param  list<StatementLine>  $lines
     * @return array{status:string, notes:?string, mismatch_line:?int}
     */
    public static function run(?int $opening, ?int $closing, array $lines, ?int $totalIn = null, ?int $totalOut = null, bool $card = false): array
    {
        if ($opening === null || $closing === null) {
            return ['status' => 'not_available', 'notes' => $card
                ? 'Expend couldn’t find the previous and new balance, so it can’t check every line is there.'
                : 'Expend couldn’t find the opening and closing balance, so it can’t check every line is there.', 'mismatch_line' => null];
        }
        [$opening, $closing] = self::asBalances($opening, $closing, $card);
        $first = null;
        foreach ([array_keys($lines), array_reverse(array_keys($lines))] as $order) {
            $result = self::walk($opening, $closing, $lines, $order, $card);
            if ($result === null) {
                return self::totals($lines, $totalIn, $totalOut, $card);
            }
            $first ??= $result;
        }

        return ['status' => 'failed', 'notes' => $first['notes'], 'mismatch_line' => $first['line']];
    }

    /**
     * The one way the unsure lines can go so the statement adds up (by index into $lines: +1 money in, −1 money out),
     * or null when no way does, more than one does, or there are too many lines to try (more than
     * StatementTextParser::MAX_UNSURE). Only ever a suggestion: you press to use it.
     *
     * @param  list<StatementLine>  $lines  the lines checked (as run() takes them)
     * @param  list<int>  $unsure  indexes into $lines whose direction isn't known
     * @return array<int, int>|null
     */
    public static function settle(?int $opening, ?int $closing, array $lines, array $unsure, ?int $totalIn = null, ?int $totalOut = null, bool $card = false): ?array
    {
        $unsure = array_values(array_unique($unsure));
        sort($unsure);
        $n = count($unsure);
        if ($opening === null || $closing === null || $n === 0 || $n > StatementTextParser::MAX_UNSURE) {
            return null;
        }
        [$opening, $closing] = self::asBalances($opening, $closing, $card);
        $position = array_flip($unsure);
        // Each order the statement may list in becomes a few sums: after the first m unsure lines (in that order),
        // their amounts must come to a given figure for every balance printed there (and the closing balance) to hold.
        $orders = [];
        foreach ([array_keys($lines), array_reverse(array_keys($lines))] as $order) {
            [$fixed, $seen, $needs, $seq, $possible] = [0, 0, [], [], true];
            foreach ($order as $k => $i) {
                if (isset($position[$i])) {
                    $seen++;
                    $seq[] = $position[$i];
                } else {
                    $fixed += $lines[$i]->amountPence;
                }
                $target = $lines[$i]->balancePence;
                foreach (array_filter([$target, $k === count($order) - 1 ? $closing : null], fn ($t) => $t !== null) as $t) {
                    $need = $t - $opening - $fixed;
                    if (isset($needs[$seen]) && $needs[$seen] !== $need) {
                        $possible = false;
                    }
                    $needs[$seen] = $need;
                }
            }
            if ($possible) {
                $orders[] = [$seq, $needs];
            }
        }
        if ($orders === []) {
            return null;
        }
        [$fixedIn, $fixedOut] = [0, 0];
        foreach ($lines as $i => $l) {
            if (! isset($position[$i])) {
                $fixedIn += max(0, $l->amountPence);
                $fixedOut += max(0, -$l->amountPence);
            }
        }
        $abs = array_map(fn (int $i) => abs($lines[$i]->amountPence), $unsure);
        $found = null;
        for ($mask = 0; $mask < (1 << $n); $mask++) {
            $vals = [];
            [$in, $out] = [$fixedIn, $fixedOut];
            for ($b = 0; $b < $n; $b++) {
                $vals[$b] = ($mask >> $b) & 1 ? $abs[$b] : -$abs[$b];
                $in += max(0, $vals[$b]);
                $out += max(0, -$vals[$b]);
            }
            if (($totalIn !== null && $totalIn !== $in) || ($totalOut !== null && $totalOut !== $out)) {
                continue;
            }
            $adds = false;
            foreach ($orders as [$seq, $needs]) {
                $prefix = [0];
                foreach ($seq as $k => $b) {
                    $prefix[$k + 1] = $prefix[$k] + $vals[$b];
                }
                $pass = true;
                foreach ($needs as $m => $need) {
                    if ($prefix[$m] !== $need) {
                        $pass = false;
                        break;
                    }
                }
                if ($pass) {
                    $adds = true;
                    break;
                }
            }
            if ($adds) {
                if ($found !== null) {
                    return null;
                }
                $found = $mask;
            }
        }
        if ($found === null) {
            return null;
        }
        $signs = [];
        foreach ($unsure as $b => $i) {
            $signs[$i] = ($found >> $b) & 1 ? 1 : -1;
        }

        return $signs;
    }

    /**
     * The opening and closing balance as a running balance goes: as they are for a bank, and for a card what you owe
     * below zero (the convention of a card export's running balance, and of StatementLine::$balancePence).
     *
     * @return array{0:int, 1:int}
     */
    public static function asBalances(int $opening, int $closing, bool $card): array
    {
        return $card ? [-$opening, -$closing] : [$opening, $closing];
    }

    /** "£640.10 owed", "£20.00 in credit" or "nothing owed": a card's running balance (owed below zero) in words. */
    public static function owedWords(int $running): string
    {
        return match (true) {
            $running < 0 => Money::format(-$running).' owed',
            $running > 0 => Money::format($running).' in credit',
            default => 'nothing owed',
        };
    }

    /** @return array{notes:string, line:?int}|null null when it adds up */
    private static function walk(int $opening, int $closing, array $lines, array $order, bool $card = false): ?array
    {
        $running = $opening;
        foreach ($order as $i) {
            $l = $lines[$i];
            $running += $l->amountPence;
            if ($l->balancePence !== null && $running !== $l->balancePence) {
                return ['notes' => 'After '.self::name($l).' on '.$l->date->format('j M').' the statement shows '.Money::format($l->balancePence)
                    .', but the lines come to '.Money::format($running).'.', 'line' => $i + 1];
            }
        }
        if ($running !== $closing && $card) {
            return ['notes' => 'Previous balance '.self::owedWords($opening).', with the lines ('.Money::format($running - $opening).'), comes to '.self::owedWords($running)
                .', but the statement’s new balance is '.self::owedWords($closing).' ('.Money::format(abs($running - $closing), signed: false).' apart). A line may be missing or misread.', 'line' => null];
        }
        if ($running !== $closing) {
            $sum = $running - $opening;

            return ['notes' => 'Opening '.Money::format($opening).' plus the lines ('.Money::format($sum).') comes to '.Money::format($running)
                .', but the statement’s closing balance is '.Money::format($closing).' ('.Money::format(abs($running - $closing), signed: false).' apart). A line may be missing or misread.', 'line' => null];
        }

        return null;
    }

    private static function totals(array $lines, ?int $totalIn, ?int $totalOut, bool $card = false): array
    {
        $in = array_sum(array_filter(array_map(fn (StatementLine $l) => $l->amountPence, $lines), fn ($a) => $a > 0));
        $out = -array_sum(array_filter(array_map(fn (StatementLine $l) => $l->amountPence, $lines), fn ($a) => $a < 0));
        [$inWords, $outWords] = $card ? ['of payments and credits', 'of spending'] : ['was paid in', 'was paid out'];
        if ($totalIn !== null && $totalIn !== $in) {
            return ['status' => 'failed', 'notes' => 'The statement says '.Money::format($totalIn).' '.$inWords.', but the lines read come to '.Money::format($in).'.', 'mismatch_line' => null];
        }
        if ($totalOut !== null && $totalOut !== $out) {
            return ['status' => 'failed', 'notes' => 'The statement says '.Money::format($totalOut).' '.$outWords.', but the lines read come to '.Money::format($out).'.', 'mismatch_line' => null];
        }

        return ['status' => 'passed', 'notes' => null, 'mismatch_line' => null];
    }

    private static function name(StatementLine $l): string
    {
        return mb_substr($l->description(), 0, 40);
    }
}
