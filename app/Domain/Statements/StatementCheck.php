<?php

namespace App\Domain\Statements;

use App\Support\Money;

/**
 * Does a statement add up? From the opening balance, each line is added in turn: the total must equal every running
 * balance the statement prints and then its closing balance. Statements can list newest first, so that order is tried
 * too. Where the statement gives its total paid in and out, those must match as well.
 */
final class StatementCheck
{
    /**
     * @param  list<StatementLine>  $lines
     * @return array{status:string, notes:?string, mismatch_line:?int}
     */
    public static function run(?int $opening, ?int $closing, array $lines, ?int $totalIn = null, ?int $totalOut = null): array
    {
        if ($opening === null || $closing === null) {
            return ['status' => 'not_available', 'notes' => 'Expend couldn’t find the opening and closing balance, so it can’t check every line is there.', 'mismatch_line' => null];
        }
        $first = null;
        foreach ([array_keys($lines), array_reverse(array_keys($lines))] as $order) {
            $result = self::walk($opening, $closing, $lines, $order);
            if ($result === null) {
                return self::totals($lines, $totalIn, $totalOut);
            }
            $first ??= $result;
        }

        return ['status' => 'failed', 'notes' => $first['notes'], 'mismatch_line' => $first['line']];
    }

    /** @return array{notes:string, line:?int}|null null when it adds up */
    private static function walk(int $opening, int $closing, array $lines, array $order): ?array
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
        if ($running !== $closing) {
            $sum = $running - $opening;

            return ['notes' => 'Opening '.Money::format($opening).' plus the lines ('.Money::format($sum).') comes to '.Money::format($running)
                .', but the statement’s closing balance is '.Money::format($closing).' ('.Money::format(abs($running - $closing), signed: false).' apart). A line may be missing or misread.', 'line' => null];
        }

        return null;
    }

    private static function totals(array $lines, ?int $totalIn, ?int $totalOut): array
    {
        $in = array_sum(array_filter(array_map(fn (StatementLine $l) => $l->amountPence, $lines), fn ($a) => $a > 0));
        $out = -array_sum(array_filter(array_map(fn (StatementLine $l) => $l->amountPence, $lines), fn ($a) => $a < 0));
        if ($totalIn !== null && $totalIn !== $in) {
            return ['status' => 'failed', 'notes' => 'The statement says '.Money::format($totalIn).' was paid in, but the lines read come to '.Money::format($in).'.', 'mismatch_line' => null];
        }
        if ($totalOut !== null && $totalOut !== $out) {
            return ['status' => 'failed', 'notes' => 'The statement says '.Money::format($totalOut).' was paid out, but the lines read come to '.Money::format($out).'.', 'mismatch_line' => null];
        }

        return ['status' => 'passed', 'notes' => null, 'mismatch_line' => null];
    }

    private static function name(StatementLine $l): string
    {
        return mb_substr($l->description(), 0, 40);
    }
}
