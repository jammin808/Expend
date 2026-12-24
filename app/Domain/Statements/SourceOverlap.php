<?php

namespace App\Domain\Statements;

use App\Models\Account;
use App\Models\BankTransaction;
use Carbon\CarbonImmutable;

/**
 * Which of a PDF statement's lines are already in Expend from another source (a CSV, the Starling feed, Revolut, an
 * earlier PDF), whatever words each source gives them. The same amount on the same day is the same payment (unless
 * both sides show a running balance and the balances differ); the same amount within three days may be, and is left
 * for you to tick. Each line in Expend stands for one statement line, so three £3.20 coffees on the statement against
 * two in Expend leave one new. A card line printed with two dates (the day you paid, the day it went through) is
 * matched on either, against either date a line in Expend has.
 */
final class SourceOverlap
{
    public const NEAR_DAYS = 3;

    /**
     * @param  list<StatementLine>  $lines  the statement's lines (only grounded ones are matched; the indexes are theirs)
     * @return array{new:list<int>, same:list<array{row:int, tx:int}>, maybe:list<array{row:int, tx:int, days:int}>, missing:list<int>, held:int}
     */
    public static function match(Account $a, array $lines, ?CarbonImmutable $start = null, ?CarbonImmutable $end = null): array
    {
        $out = ['new' => [], 'same' => [], 'maybe' => [], 'missing' => [], 'held' => 0];
        $rows = array_filter($lines, fn (StatementLine $l) => $l->grounded);
        $dates = [];
        foreach ($rows as $l) {
            array_push($dates, ...array_filter([$l->date, $l->postedDate]));
        }
        // The period, widened to every date a line prints (a card line made before the period that went through in it).
        $start = $dates ? min(array_filter([$start, min($dates)])) : $start;
        $end = $dates ? max(array_filter([$end, max($dates)])) : $end;
        if ($start === null || $end === null) {
            return $out;
        }
        $from = $start->subDays(self::NEAR_DAYS)->format('Y-m-d');
        $to = $end->addDays(self::NEAR_DAYS)->format('Y-m-d');
        $window = fn ($q) => $q->whereBetween('posted_on', [$from, $to])->orWhereBetween('transaction_on', [$from, $to]);
        $existing = BankTransaction::query()->where('account_id', $a->id)->where($window)->orderBy('id')
            ->get(['id', 'posted_on', 'transaction_on', 'amount_pence', 'balance_after_pence']);
        $out['held'] = BankTransaction::withoutGlobalScope('active')->where('account_id', $a->id)->where('state', 'quarantined')->where($window)->count();

        $used = [];
        $matched = [];
        // Pass 1: the same payment on the same day.
        foreach (self::sameDay($rows, $existing, $used) as $i => $m) {
            $matched[$i] = true;
            $out[$m['same'] ? 'same' : 'maybe'][] = $m['same'] ? ['row' => $i, 'tx' => $m['tx']] : ['row' => $i, 'tx' => $m['tx'], 'days' => 0];
        }
        // Pass 2: the same amount within a few days, nearest first.
        foreach ($rows as $i => $l) {
            if (isset($matched[$i])) {
                continue;
            }
            $best = null;
            foreach ($existing as $tx) {
                if (isset($used[$tx->id]) || (int) $tx->amount_pence !== $l->amountPence) {
                    continue;
                }
                $days = self::apart($l, $tx);
                if ($days <= self::NEAR_DAYS && ($best === null || $days < $best[1])) {
                    $best = [$tx, $days];
                }
            }
            if ($best) {
                $used[$best[0]->id] = true;
                $matched[$i] = true;
                $out['maybe'][] = ['row' => $i, 'tx' => $best[0]->id, 'days' => $best[1]];
            } else {
                $out['new'][] = $i;
            }
        }
        $period = [$start->format('Y-m-d'), $end->format('Y-m-d')];
        foreach ($existing as $tx) {
            $day = $tx->posted_on->format('Y-m-d');
            if (! isset($used[$tx->id]) && $day >= $period[0] && $day <= $period[1]) {
                $out['missing'][] = $tx->id;
            }
        }
        sort($out['new']);

        return $out;
    }

    /**
     * How many of the statement's lines are already in each of these other accounts, as the same payment on the same
     * day (pass 1 of match(), "same" only): one query for them all. Account id => count, only those with any.
     *
     * @param  list<int>  $accountIds
     * @param  list<StatementLine>  $lines
     * @return array<int, int>
     */
    public static function sameIn(array $accountIds, array $lines, ?CarbonImmutable $start = null, ?CarbonImmutable $end = null): array
    {
        $rows = array_filter($lines, fn (StatementLine $l) => $l->grounded);
        $dates = [];
        foreach ($rows as $l) {
            array_push($dates, ...array_filter([$l->date, $l->postedDate]));
        }
        // The period, widened to every date a line prints (a card line made before the period that went through in it).
        $start = $dates ? min(array_filter([$start, min($dates)])) : $start;
        $end = $dates ? max(array_filter([$end, max($dates)])) : $end;
        if ($accountIds === [] || $rows === [] || $start === null || $end === null) {
            return [];
        }
        // To the day after its last (a day kept with its time, as SQLite keeps it, still falls inside).
        [$from, $to] = [$start->format('Y-m-d'), $end->addDay()->format('Y-m-d')];
        $found = BankTransaction::query()->whereIn('account_id', $accountIds)
            ->where(fn ($q) => $q->whereBetween('posted_on', [$from, $to])->orWhereBetween('transaction_on', [$from, $to]))
            ->whereIn('amount_pence', array_values(array_unique(array_map(fn (StatementLine $l) => $l->amountPence, $rows))))
            ->orderBy('id')->get(['id', 'account_id', 'posted_on', 'transaction_on', 'amount_pence', 'balance_after_pence']);
        $counts = [];
        foreach ($found->groupBy('account_id') as $accountId => $existing) {
            $used = [];
            $n = count(array_filter(self::sameDay($rows, $existing, $used), fn (array $m) => $m['same']));
            if ($n > 0) {
                $counts[(int) $accountId] = $n;
            }
        }
        arsort($counts);

        return $counts;
    }

    /**
     * The same payment on the same day: each statement line against the first unused line in Expend of its amount
     * dated that day; "same" unless both show a running balance and the balances differ.
     *
     * @param  array<int, StatementLine>  $rows
     * @param  iterable<BankTransaction>  $existing
     * @param  array<int, bool>  $used  the lines in Expend already matched (added to)
     * @return array<int, array{tx:int, same:bool}>
     */
    private static function sameDay(array $rows, iterable $existing, array &$used): array
    {
        $out = [];
        foreach ($rows as $i => $l) {
            $days = $l->days();
            foreach ($existing as $tx) {
                if (isset($used[$tx->id]) || (int) $tx->amount_pence !== $l->amountPence) {
                    continue;
                }
                if (! in_array($tx->posted_on?->format('Y-m-d'), $days, true) && ! in_array($tx->transaction_on?->format('Y-m-d'), $days, true)) {
                    continue;
                }
                $used[$tx->id] = true;
                $out[$i] = ['tx' => $tx->id, 'same' => $l->balancePence === null || $tx->balance_after_pence === null || (int) $tx->balance_after_pence === $l->balancePence];
                break;
            }
        }

        return $out;
    }

    /** The fewest days between any of the statement line's dates and any of the line in Expend's. */
    private static function apart(StatementLine $l, BankTransaction $tx): int
    {
        $theirs = array_map(fn ($d) => CarbonImmutable::parse($d->format('Y-m-d')), array_filter([$tx->posted_on, $tx->transaction_on]));
        $gaps = [];
        foreach (array_filter([$l->date, $l->postedDate]) as $mine) {
            foreach ($theirs as $d) {
                $gaps[] = (int) abs($mine->diffInDays($d));
            }
        }

        return $gaps ? min($gaps) : PHP_INT_MAX;
    }
}
