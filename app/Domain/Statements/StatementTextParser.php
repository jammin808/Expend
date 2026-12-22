<?php

namespace App\Domain\Statements;

use Carbon\CarbonImmutable;

/**
 * Reads a bank statement's lines from its text layer, without AI. The text has lost its columns (TextExtractor
 * squeezes spaces), so nothing relies on where a figure stood: each line is a date (or the date of the line above),
 * words, and one to three money figures at the end. Which way the money went is worked out from the balances: between
 * two known balances (the opening balance, a balance printed on a line, a balance brought or carried forward, the
 * closing balance) only one choice of in and out may add up, or the run is left unsure and the read is partial.
 */
final class StatementTextParser
{
    /** A money figure as statements print it: 1,234.56, with a £, a minus or CR/DR/OD where they're given. */
    public const MONEY = '(?<![\d,.])[-−]?\s?£?\s?(?:\d{1,3}(?:,\d{3})+|\d+)\.\d{2}(?![\d])(?:\s?(?:CR|DR|OD)\b)?';

    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

    private const MONTH_WORD = 'jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sept?(?:ember)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?';

    private const OPENING = '/(?:opening|start(?:ing)?|previous)\s+balance|balance\s+brought\s+forward|brought\s+forward|\bb\/f\b/i';

    private const CLOSING = '/(?:closing|end(?:ing)?|new)\s+balance|balance\s+carried\s+forward|carried\s+forward|\bc\/f\b/i';

    private const TOTALS = '/\btotal\s+(?:paid|money|payments|deposits|withdrawals|credits|debits|in|out)\b|\b(?:payments|money)\s+(?:in|out)\s+total\b/i';

    /** UK banks by the name their statements carry: for showing and matching an account only. */
    public const BANKS = [
        'Starling', 'Monzo', 'Barclays', 'HSBC', 'Lloyds', 'NatWest', 'Santander', 'Nationwide', 'Halifax', 'TSB', 'Metro Bank',
        'Co-operative Bank', 'Tide', 'Revolut', 'Virgin Money', 'Royal Bank of Scotland', 'Bank of Scotland', 'First Direct',
        'Mettle', 'Coutts', 'Clydesdale', 'Yorkshire Bank', 'Danske', 'Ulster Bank', 'Wise', 'Cater Allen', 'Handelsbanken',
        'Allica', 'ANNA', 'Cashplus', 'Chase',
    ];

    /** Most lines without a balance between two known balances whose in and out are worked out (2^16 tries). */
    public const MAX_UNSURE = 16;

    /**
     * Raised whenever a change to this reader can read a statement differently, so a statement read from its text by an
     * older one is read again (never one you've imported). 2: footer words no longer run on to the last line.
     */
    public const VERSION = 2;

    public static function parse(string $text, ?CarbonImmutable $hint = null): ParsedStatement
    {
        $p = new ParsedStatement;
        self::header($text, $p);
        $items = self::items($text, $p, $hint);
        $lines = array_values(array_filter($items, fn ($i) => $i instanceof StatementLine));
        if ($lines === []) {
            $p->problems[] = 'No dated lines with amounts were found in its text.';

            return $p;
        }
        self::sign($items, $p);
        $p->lines = array_values(array_filter($items, fn ($i) => $i instanceof StatementLine));
        if ($p->periodStart === null) {
            $p->periodStart = $p->lines[0]->date;
            $p->periodEnd = end($p->lines)->date;
            foreach ($p->lines as $l) {
                $p->periodStart = $l->date->lt($p->periodStart) ? $l->date : $p->periodStart;
                $p->periodEnd = $l->date->gt($p->periodEnd) ? $l->date : $p->periodEnd;
            }
        }

        return $p;
    }

    /** The month a file name gives ("monthly-statement-2024-04.pdf"), used only to work out years. */
    public static function hintFromName(?string $name): ?CarbonImmutable
    {
        if ($name !== null && preg_match('/(20\d{2})[-_.]?(0[1-9]|1[0-2])(?!\d)/', $name, $m)) {
            return CarbonImmutable::create((int) $m[1], (int) $m[2], 1);
        }

        return null;
    }

    /** A line's words without its date and its money figures at the end. */
    public static function describe(string $text): string
    {
        $text = trim($text);
        $text = preg_replace('/^(?:'.self::dateWordPattern().'|'.self::dateNumberPattern().')\s*/iu', '', $text) ?? $text;
        $text = preg_replace('/(?:\s*'.self::MONEY.')+\s*$/iu', '', $text) ?? $text;
        // A figure in the middle that ended one source line (a description after its amounts).
        $text = preg_replace('/\s'.self::MONEY.'(?=\s)/iu', ' ', $text) ?? $text;

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    /** The account's details, period, balances and totals, from anywhere in the text. */
    private static function header(string $text, ParsedStatement $p): void
    {
        if (preg_match('/sort\s*code\D{0,12}(\d{2})[-\s]?(\d{2})[-\s]?(\d{2})\b/i', $text, $m)) {
            $p->sortCode = "{$m[1]}-{$m[2]}-{$m[3]}";
        }
        if (preg_match('/account\s*(?:no\.?|number)\D{0,12}(\d{8})\b/i', $text, $m)) {
            $p->last4 = substr($m[1], -4);
        } elseif (preg_match('/\bGB\d{2}\s?[A-Z]{4}((?:\s?\d){14})\b/', $text, $m)) {
            $p->last4 = substr(preg_replace('/\D/', '', $m[1]), -4);
        }
        foreach (self::BANKS as $bank) {
            if (preg_match('/\b'.preg_quote($bank, '/').'\b/i', $text)) {
                $p->bank = $bank;
                break;
            }
        }
        if ($p->bank === null && preg_match('/\b([A-Z][A-Za-z]+(?:\s[A-Z][A-Za-z]+)?\sBank)\b/', $text, $m)) {
            $p->bank = $m[1];
        }
        // An account in euros or dollars: its currency named as the account's, or its amounts printed in it, and nothing
        // in pounds anywhere. (A sterling statement may show a card payment's dollars on one line: that's not enough.)
        $p->foreign = ! preg_match('/£|\bGBP\b|\bsterling\b/iu', $text)
            && (preg_match('/\bcurrency\W{0,5}(?:EUR|USD)\b|\b(?:EUR|USD|euro|dollar)\s+(?:account|statement|balance)\b/iu', $text)
                || preg_match_all('/[€$]\s?\d[\d,]*\.\d{2}/u', $text) >= 3);
        $p->card = (bool) preg_match('/\b(credit\s+limit|minimum\s+payment|credit\s+card\s+statement)\b/i', $text) && $p->sortCode === null;

        $d = '(\d{1,2}(?:st|nd|rd|th)?\s+(?:'.self::MONTH_WORD.')\.?,?\s+\d{4}|\d{1,2}[\/.]\d{1,2}[\/.]\d{4})';
        if (preg_match('/'.$d.'\s*(?:to|-|–|until)\s*'.$d.'/iu', $text, $m)) {
            $start = self::looseDate($m[1]);
            $end = self::looseDate($m[2]);
            if ($start && $end && $start->lte($end)) {
                [$p->periodStart, $p->periodEnd, $p->periodQuote] = [$start, $end, $m[0]];
            }
        }

        // The opening balance: an explicit one first, then the first brought forward; the closing: an explicit one,
        // then the last carried forward.
        $lines = preg_split('/\n/', $text) ?: [];
        foreach ([[self::OPENING, '/opening|start(?:ing)?\s+balance|previous\s+balance/i', false], [self::CLOSING, '/closing|end(?:ing)?\s+balance|new\s+balance/i', true]] as [$any, $explicit, $last]) {
            $found = null;
            $foundExplicit = null;
            foreach ($lines as $line) {
                if (! preg_match($any, $line) || ($value = self::lastMoney($line)) === null) {
                    continue;
                }
                if (preg_match($explicit, $line) && ($foundExplicit === null || $last)) {
                    $foundExplicit = [$value, trim($line)];
                }
                if ($found === null || $last) {
                    $found = [$value, trim($line)];
                }
            }
            $pick = $foundExplicit ?? $found;
            if ($pick !== null) {
                if ($last) {
                    [$p->closingPence, $p->closingQuote] = $pick;
                } else {
                    [$p->openingPence, $p->openingQuote] = $pick;
                }
            }
        }

        foreach (['in' => '(?:paid\s+in|money\s+in|deposits|credits)', 'out' => '(?:paid\s+out|money\s+out|withdrawals|debits|payments)'] as $way => $words) {
            if (preg_match('/total\s+'.$words.'\D{0,20}('.self::MONEY.')/iu', $text, $m) && ($v = self::money($m[1])) !== null) {
                $way === 'in' ? $p->totalInPence = abs($v) : $p->totalOutPence = abs($v);
            }
        }
    }

    /**
     * The statement's lines in order, with the balances between them (anchors: a balance brought or carried forward
     * between lines).
     *
     * @return list<StatementLine|array{anchor:int}>
     */
    private static function items(string $text, ParsedStatement $p, ?CarbonImmutable $hint): array
    {
        $pages = self::pages($text);
        // A line printed the same on two pages or more is the page's furniture (a header, a footer, an address).
        $seen = [];
        foreach ($pages as $lines) {
            foreach (array_unique($lines) as $line) {
                $seen[$line] = ($seen[$line] ?? 0) + 1;
            }
        }

        $items = [];
        $date = null;
        $dateText = null;
        $pending = null; // a dated line with words but no amount: the start of the next line's description
        $undated = 0;
        foreach ($pages as $page => $lines) {
            $last = null; // the index of the last line read on this page, for a description running on
            foreach ($lines as $line) {
                if ($line === '' || preg_match('/^page\s+\d+(\s+of\s+\d+)?$/i', $line) || ($p->periodQuote !== null && str_contains($line, $p->periodQuote))) {
                    $pending = null;

                    continue;
                }
                if (preg_match(self::OPENING, $line) || preg_match(self::CLOSING, $line)) {
                    // A balance brought or carried forward: a check between lines, never a line itself.
                    if (($v = self::lastMoney($line)) !== null) {
                        $items[] = ['anchor' => $v];
                    }
                    [$pending, $last] = [null, null];

                    continue;
                }
                if (preg_match(self::TOTALS, $line) || ($seen[$line] ?? 0) > 1 || self::isHeading($line)) {
                    [$pending, $last] = [null, null];

                    continue;
                }

                $lead = self::leadingDate($line, $p, $hint);
                $rest = $lead ? trim(mb_substr($line, $lead['length'])) : $line;
                if ($lead && $lead['date'] === null) {
                    $undated++;
                    [$pending, $last] = [null, null];

                    continue;
                }
                $money = self::trailingMoney($rest);

                if ($lead) {
                    $date = $lead['date'];
                    $dateText = $lead['text'];
                }
                if ($money === null) {
                    if ($lead) {
                        $pending = $line;
                        $last = null;
                    } elseif ($pending !== null) {
                        $pending .= ' '.$line;
                    } elseif ($last !== null && self::runsOn($line)) {
                        $items[$last]->text .= ' '.$line;
                    } else {
                        // Anything else (a note, a footer, the interest box) ends the line above: words further down
                        // never run on to it, so its text stays words printed together in the statement.
                        $last = null;
                    }

                    continue;
                }
                if ($date === null) {
                    continue; // money before any date: a summary figure, not a line
                }
                $tokens = $money['tokens'];
                $balance = null;
                if (count($tokens) >= 2) {
                    $balance = self::money(array_pop($tokens));
                }
                if (count($tokens) === 2) {
                    // Two figures before the balance: one column is 0.00, or the first is part of the words.
                    $tokens = self::money($tokens[1]) === 0 ? [$tokens[0]] : [$tokens[1]];
                }
                $amountToken = $tokens[0];
                $amount = self::money($amountToken);
                if ($amount === null || $amount === 0) {
                    continue;
                }
                $hinted = preg_match('/^\s*[-−]|DR\b|OD\b/u', $amountToken) ? -1 : (preg_match('/CR\b/', $amountToken) ? 1 : 0);
                $source = ($pending !== null && ! $lead ? $pending.' ' : '').$line;
                $items[] = new StatementLine($date, (string) $dateText, $source, $hinted === 0 ? abs($amount) : $hinted * abs($amount), $balance, $page,
                    note: $hinted === 0 ? 'unsigned' : null);
                $last = array_key_last($items);
                $pending = null;
            }
        }
        if ($undated > 0) {
            $p->problems[] = $undated === 1 ? 'One date has no year, and the statement’s period wasn’t found to give it one.' : "{$undated} dates have no year, and the statement’s period wasn’t found to give them one.";
        }

        return $items;
    }

    /** @return array<int, list<string>> each page's lines, by page number */
    private static function pages(string $text): array
    {
        $parts = preg_split('/\[page (\d+)\]/', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        $pages = [];
        if (count($parts) === 1) {
            $pages[1] = $parts[0];
        } else {
            if (trim($parts[0]) !== '') {
                $pages[1] = $parts[0];
            }
            for ($i = 1; $i < count($parts); $i += 2) {
                $pages[(int) $parts[$i]] = ($pages[(int) $parts[$i]] ?? '').($parts[$i + 1] ?? '');
            }
        }

        return array_map(fn (string $page) => array_map(fn ($l) => trim((string) preg_replace('/\s+/u', ' ', $l)), preg_split('/\n/', $page) ?: []), $pages);
    }

    /** A table's column headings ("Date Description Paid out Paid in Balance"). */
    private static function isHeading(string $line): bool
    {
        return (bool) preg_match('/^date\b/i', $line) && (bool) preg_match('/\b(description|details|transaction|type|balance|paid|money)\b/i', $line)
            && ! preg_match('/'.self::MONEY.'/u', $line);
    }

    /** A short line under a statement line: more of its description (a place, a reference), not a note or a footer. */
    private static function runsOn(string $line): bool
    {
        return mb_strlen($line) <= 40 && count(preg_split('/\s+/', $line) ?: []) <= 5 && ! str_contains($line, ':')
            && (preg_match('/\p{L}{2}/u', $line) === 1 || preg_match('~^[A-Z0-9/-]*\d{4,}[A-Z0-9/-]*$~i', $line) === 1)
            && ! preg_match('~(www\.|https?://|\.(com|co\.uk|org)\b|%)~i', $line);
    }

    private static function dateWordPattern(): string
    {
        return '(\d{1,2})(?:st|nd|rd|th)?\s?('.self::MONTH_WORD.')\.?(?:\s?(\d{4}|\d{2})(?![\d.,]))?(?=\s|$)';
    }

    private static function dateNumberPattern(): string
    {
        return '(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{4}|\d{2})(?=\s|$)';
    }

    /**
     * The date a line starts with, its year worked out from the period (or the file name's month) when it has none.
     *
     * @return array{date:?CarbonImmutable, text:string, length:int}|null
     */
    private static function leadingDate(string $line, ParsedStatement $p, ?CarbonImmutable $hint): ?array
    {
        if (preg_match('/^'.self::dateWordPattern().'/iu', $line, $m)) {
            $day = (int) $m[1];
            $month = self::MONTHS[strtolower(substr($m[2], 0, 3))];
            $year = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : null;
            $printed = trim($m[1].' '.$m[2].(isset($m[3]) && $m[3] !== '' ? ' '.$m[3] : ''));
        } elseif (preg_match('/^'.self::dateNumberPattern().'/u', $line, $m)) {
            [$day, $month, $year] = [(int) $m[1], (int) $m[2], (int) $m[3]];
            $printed = $m[0];
        } else {
            return null;
        }
        if ($year !== null && $year < 100) {
            $year += 2000;
        }
        $date = self::resolve($day, $month, $year, $p, $hint);
        if ($date === false) {
            return null; // not a real date (31/02): the line is words
        }

        return ['date' => $date, 'text' => $printed, 'length' => mb_strlen($m[0])];
    }

    /** @return CarbonImmutable|null|false null when the year can't be worked out, false when it's no date at all */
    private static function resolve(int $day, int $month, ?int $year, ParsedStatement $p, ?CarbonImmutable $hint): CarbonImmutable|null|false
    {
        if ($month < 1 || $month > 12 || $day < 1 || $day > 31) {
            return false;
        }
        if ($year !== null) {
            return checkdate($month, $day, $year) ? CarbonImmutable::create($year, $month, $day) : false;
        }

        return self::yearFor($day, $month, $p->periodStart, $p->periodEnd, $hint);
    }

    /**
     * The date a day and month printed without a year stand for: the one nearest the middle of the statement's period,
     * or of the month its file name gives. Null when neither is known; false when there's no such day.
     */
    public static function yearFor(int $day, int $month, ?CarbonImmutable $start, ?CarbonImmutable $end, ?CarbonImmutable $hint): CarbonImmutable|null|false
    {
        $reference = $start && $end
            ? $start->addDays(intdiv((int) $start->diffInDays($end), 2))
            : $hint?->addDays(14);
        if ($reference === null) {
            return null;
        }
        $best = null;
        foreach ([$reference->year - 1, $reference->year, $reference->year + 1] as $y) {
            if (checkdate($month, $day, $y)) {
                $c = CarbonImmutable::create($y, $month, $day);
                if ($best === null || abs($c->diffInDays($reference)) < abs($best->diffInDays($reference))) {
                    $best = $c;
                }
            }
        }

        return $best ?? false;
    }

    /** "1 April 2024", "1st Apr 2024" or "01/04/2024". */
    private static function looseDate(string $text): ?CarbonImmutable
    {
        if (preg_match('/^(\d{1,2})(?:st|nd|rd|th)?\s+('.self::MONTH_WORD.')\.?,?\s+(\d{4})$/i', trim($text), $m)) {
            $month = self::MONTHS[strtolower(substr($m[2], 0, 3))];

            return checkdate($month, (int) $m[1], (int) $m[3]) ? CarbonImmutable::create((int) $m[3], $month, (int) $m[1]) : null;
        }
        if (preg_match('/^(\d{1,2})[\/.](\d{1,2})[\/.](\d{4})$/', trim($text), $m)) {
            return checkdate((int) $m[2], (int) $m[1], (int) $m[3]) ? CarbonImmutable::create((int) $m[3], (int) $m[2], (int) $m[1]) : null;
        }

        return null;
    }

    /**
     * The one to three money figures a line ends with. Figures run together by the text layer ("12.50987.50") are
     * read apart.
     *
     * @return array{tokens:list<string>}|null
     */
    private static function trailingMoney(string $rest): ?array
    {
        $rest = self::apart($rest);
        if (! preg_match('/((?:\s*'.self::MONEY.'){1,3})\s*$/iu', ' '.$rest, $m)) {
            return null;
        }
        preg_match_all('/'.self::MONEY.'/iu', $m[1], $all);

        return ['tokens' => array_values(array_slice($all[0], -3))];
    }

    private static function apart(string $text): string
    {
        for ($i = 0; $i < 5; $i++) {
            $next = preg_replace('/(\d\.\d{2})(?=\d{1,3}(?:,\d{3})*\.\d{2}(?!\d))/', '$1 ', $text) ?? $text;
            if ($next === $text) {
                break;
            }
            $text = $next;
        }

        return $text;
    }

    /** The last money figure on a line, signed: a minus, DR or OD is negative. */
    private static function lastMoney(string $line): ?int
    {
        preg_match_all('/'.self::MONEY.'/iu', self::apart($line), $m);

        return $m[0] ? self::money(end($m[0])) : null;
    }

    /** A money figure in pence, signed: a minus, DR or OD is negative. */
    public static function money(string $token): ?int
    {
        if (! preg_match('/((?:\d{1,3}(?:,\d{3})+|\d+))\.(\d{2})/', $token, $m)) {
            return null;
        }
        $pence = (int) str_replace(',', '', $m[1]) * 100 + (int) $m[2];

        return preg_match('/^\s*[-−]|\b(DR|OD)\b/iu', $token) ? -$pence : $pence;
    }

    /**
     * Which way each unsigned line's money went, from the balances around it. The lines are taken in the order printed
     * and, if that doesn't add up, newest first.
     *
     * @param  list<StatementLine|array{anchor:int}>  $items
     */
    private static function sign(array &$items, ParsedStatement $p): void
    {
        $forward = self::solveAll($items, $p->openingPence, $p->closingPence);
        $problems = $forward['problems'];
        $signs = $forward['signs'];
        if ($problems) {
            $reversed = self::solveAll(array_reverse($items), $p->openingPence, $p->closingPence);
            if (count($reversed['problems']) < count($problems)) {
                $problems = $reversed['problems'];
                $n = count($items);
                $signs = [];
                foreach ($reversed['signs'] as $i => $s) {
                    $signs[$n - 1 - $i] = $s;
                }
            }
        }
        foreach ($items as $i => $item) {
            if ($item instanceof StatementLine && $item->note === 'unsigned') {
                if (isset($signs[$i])) {
                    $item->amountPence = $signs[$i] * abs($item->amountPence);
                    $item->note = null;
                } else {
                    $item->amountPence = -abs($item->amountPence); // shown as money out until it's worked out
                    $item->note = 'Expend couldn’t tell whether this was money in or out.';
                }
            }
        }
        foreach (array_unique($problems) as $problem) {
            $p->problems[] = $problem;
        }
    }

    /**
     * @param  list<StatementLine|array{anchor:int}>  $items
     * @return array{signs:array<int, int>, problems:list<string>}
     */
    private static function solveAll(array $items, ?int $opening, ?int $closing): array
    {
        $signs = [];
        $problems = [];
        $prev = $opening;
        $run = [];
        $firstLine = null;
        $lastLine = null;
        foreach ($items as $i => $item) {
            if ($item instanceof StatementLine) {
                $firstLine ??= $i;
                $lastLine = $i;
            }
        }
        $close = function (?int $target) use (&$run, &$prev, &$signs, &$problems, $items) {
            if ($run !== []) {
                $r = self::solve($prev, $target, array_map(fn ($i) => $items[$i], $run));
                if ($r['signs'] !== null) {
                    foreach ($run as $k => $i) {
                        $signs[$i] = $r['signs'][$k];
                    }
                } elseif ($r['problem']) {
                    $problems[] = $r['problem'];
                }
            }
            $run = [];
            $prev = $target;
        };
        foreach ($items as $i => $item) {
            if (is_array($item)) {
                // A balance brought or carried forward only counts between the first line and the last.
                if ($firstLine !== null && $i > $firstLine && $i < $lastLine) {
                    $close($item['anchor']);
                }

                continue;
            }
            $run[] = $i;
            if ($item->balancePence !== null) {
                $close($item->balancePence);
            }
        }
        if ($run !== []) {
            $close($closing);
        }

        return ['signs' => $signs, 'problems' => $problems];
    }

    /**
     * The one way the run's unsigned lines can go so the balance before it plus the lines makes the balance after.
     *
     * @param  list<StatementLine>  $lines
     * @return array{signs:?list<int>, problem:?string}
     */
    private static function solve(?int $before, ?int $after, array $lines): array
    {
        $fixed = 0;
        $unknown = [];
        foreach ($lines as $k => $l) {
            if ($l->note === 'unsigned') {
                $unknown[] = $k;
            } else {
                $fixed += $l->amountPence;
            }
        }
        $signs = array_map(fn (StatementLine $l) => $l->amountPence < 0 ? -1 : 1, $lines);
        if ($unknown === []) {
            return ['signs' => $signs, 'problem' => null];
        }
        if ($before === null || $after === null) {
            return ['signs' => null, 'problem' => 'Some lines have no balance before or after them, so Expend couldn’t tell money in from money out.'];
        }
        if (count($unknown) > self::MAX_UNSURE) {
            return ['signs' => null, 'problem' => 'Too many lines in a row have no balance printed, so Expend couldn’t tell money in from money out.'];
        }
        $need = $after - $before - $fixed;
        $found = null;
        $count = 0;
        $n = count($unknown);
        for ($mask = 0; $mask < (1 << $n); $mask++) {
            $sum = 0;
            for ($b = 0; $b < $n; $b++) {
                $sum += (($mask >> $b) & 1 ? 1 : -1) * abs($lines[$unknown[$b]]->amountPence);
            }
            if ($sum === $need) {
                $count++;
                $found ??= $mask;
                if ($count > 1) {
                    break;
                }
            }
        }
        if ($count === 0) {
            $l = end($lines);

            return ['signs' => null, 'problem' => 'The lines up to '.self::label($l).' don’t add up to the balance shown there.'];
        }
        if ($count > 1) {
            $l = $lines[$unknown[0]];

            return ['signs' => null, 'problem' => 'Around '.self::label($l).' the lines add up either way, so Expend couldn’t tell which were money in.'];
        }
        foreach ($unknown as $b => $k) {
            $signs[$k] = ($found >> $b) & 1 ? 1 : -1;
        }

        return ['signs' => $signs, 'problem' => null];
    }

    private static function label(StatementLine $l): string
    {
        $words = self::describe($l->text);

        return ($words !== '' ? mb_substr($words, 0, 40).' on ' : '').$l->date->format('j M Y');
    }
}
