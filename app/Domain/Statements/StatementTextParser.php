<?php

namespace App\Domain\Statements;

use Carbon\CarbonImmutable;

/**
 * Reads a bank or credit card statement's lines from its text layer, without AI. The text has lost its columns
 * (TextExtractor squeezes spaces), so nothing relies on where a figure stood: each line is a date (or the date of the
 * line above), words, and one to three money figures at the end. Which way the money went is worked out from the
 * balances: between two known balances (the opening balance, a balance printed on a line, a balance brought or carried
 * forward, the closing balance) only one choice of in and out may add up, or the run is left unsure and the read is
 * partial.
 *
 * A credit card statement (a credit limit, a minimum payment) is read the same way with what you owe as its balance:
 * its opening and closing balances are the previous and new balance owed (positive owed, negative in credit), and its
 * lines are signed as Expend signs every line: spending negative (it adds to what you owe), a payment or refund
 * positive. A card line is a date (often two: the day you paid and the day it went through), words and its amount
 * (the last figure: a foreign amount before it is part of the words); a credit is marked CR or with a minus, or, where
 * the statement has a credits column the text has lost, worked out from the balances and the line's own words
 * ("PAYMENT RECEIVED", "REFUND") only where that adds up.
 */
final class StatementTextParser
{
    /** A money figure as statements print it: 1,234.56, with a £, a minus or CR/DR/OD where they're given. */
    public const MONEY = '(?<![\d,.])[-−]?\s?£?\s?(?:\d{1,3}(?:,\d{3})+|\d+)\.\d{2}(?![\d])(?:\s?(?:CR|DR|OD)\b)?';

    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

    private const MONTH_WORD = 'jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sept?(?:ember)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?';

    private const OPENING = '/(?:opening|start(?:ing)?|previous)\s+balance|balance\s+brought\s+forward|brought\s+forward|\bb\/f\b/i';

    private const CLOSING = '/(?:closing|end(?:ing)?|new)\s+balance|balance\s+carried\s+forward|carried\s+forward|\bc\/f\b/i';

    /** A card statement's previous and new balance (what you owe), by the words card statements use. */
    private const CARD_OPENING = '/previous\s+(?:statement\s+)?balance|balance\s+(?:from|on)\s+(?:your\s+)?(?:last|previous)\s+statement|opening\s+balance|balance\s+brought\s+forward/i';

    private const CARD_CLOSING = '/new\s+balance|statement\s+balance|closing\s+balance|balance\s+carried\s+forward/i';

    /**
     * A card statement's summary box and payment slip (an undated line with these words is never a transaction, nor
     * more of one's description): the credit limit, the minimum payment, the interest rate, the totals.
     */
    private const CARD_SUMMARY = '/\b(?:credit\s+limit|available\s+(?:credit|to\s+spend)|minimum\s+(?:payment|amount|repayment)|payment\s+due|due\s+date|interest\s+rates?|APR|payments?\s+(?:received|(?:and|&)\s+(?:other\s+)?credits)|new\s+(?:transactions|purchases|spending|charges)|(?:purchases|interest|fees?|charges)\s+(?:charged|this\s+(?:month|period))|estimated\s+interest|total\s+\w+|direct\s+debit\s+(?:will|amount))\b/i';

    /**
     * Words that say a card line is a payment or a refund (money in), not spending: used only where a statement marks
     * neither, and only where the lines then add up from the previous balance to the new one.
     */
    private const CARD_CREDIT = '/\b(?:payment|paid|thank\s*you|refund(?:ed)?|cash\s*back|cashback|reversal|reversed|returned?|credit(?!\s+(?:card|limit)))\b/i';

    /** A credit card statement's own words: a credit limit, a minimum payment, available credit. */
    private const CARD_WORDS = '/\b(?:credit\s+limit|minimum\s+(?:payment|repayment)|credit\s+card\s+statement|available\s+credit)\b/i';

    /** Words that say a sort code is the card provider's, for paying the card: not the statement's own account. */
    private const PAY_SLIP = '/\bto\s+pay\b|\bpay(?:ing)?\s+(?:by|us|online|your|the\s+card)\b|\bbank\s+transfer\b|\bgiro\b|\bpayee\b|\bmake\s+(?:a\s+)?payments?\b|\bpayments?\s+to\s+us\b/i';

    /**
     * A card line's foreign amount on the line under it ("UNITED STATES DOLLAR 25.00", "USD 25.00 @ 1.2310"): more of
     * that line's words, not a line of its own. A fee on it ("NON-STERLING TRANSACTION FEE 0.56") is a line.
     */
    private const CURRENCY = '/\b(?:USD|EUR|AUD|CAD|CHF|JPY|NZD|SEK|NOK|DKK|PLN|CZK|HUF|TRY|ZAR|HKD|SGD|INR|CNY|AED|THB|MXN|BRL|ISK|dollars?|euros?|yen|francs?|kron[aeo]r?|zloty|rand|exchange\s+rate|conversion\s+rate|rate\s+of\s+exchange)\b|@|[€$¥]/iu';

    /** Words that say a card line is a charge even if it mentions a payment ("LATE PAYMENT FEE", "INTEREST"). */
    private const CARD_CHARGE = '/\b(?:fee|interest|charge|protection|cash\s+advance)\b/i';

    private const TOTALS = '/\btotal\s+(?:paid|money|payments|deposits|withdrawals|credits|debits|in|out)\b|\b(?:payments|money)\s+(?:in|out)\s+total\b/i';

    /** UK banks by the name their statements carry: for showing and matching an account only. */
    public const BANKS = [
        'Starling', 'Monzo', 'Barclays', 'HSBC', 'Lloyds', 'NatWest', 'Santander', 'Nationwide', 'Halifax', 'TSB', 'Metro Bank',
        'Co-operative Bank', 'Tide', 'Revolut', 'Virgin Money', 'Royal Bank of Scotland', 'Bank of Scotland', 'First Direct',
        'Mettle', 'Coutts', 'Clydesdale', 'Yorkshire Bank', 'Danske', 'Ulster Bank', 'Wise', 'Cater Allen', 'Handelsbanken',
        'Allica', 'ANNA', 'Cashplus', 'Chase',
    ];

    /**
     * Card providers by the name their statements carry, looked for before the banks on a card statement (a
     * Barclaycard statement names Barclays Bank in its small print).
     */
    public const CARD_ISSUERS = [
        'American Express', 'Amex', 'Barclaycard', 'Capital One', 'MBNA', 'Tesco Bank', 'Vanquis', 'Aqua', 'Marbles', 'NewDay', 'Jaja', 'Zopa',
        'John Lewis', 'Virgin Money',
    ];

    /** Most lines without a balance between two known balances whose in and out are worked out (2^16 tries). */
    public const MAX_UNSURE = 16;

    /**
     * Raised whenever a change to this reader can read a statement differently, so a statement read from its text by an
     * older one is read again (never one you've imported). 2: footer words no longer run on to the last line. 3: credit
     * card statements are read (they were refused).
     */
    public const VERSION = 3;

    /**
     * @param  'bank'|'credit_card'|null  $kind  what you said it is (a bank or a card statement), over what its words say
     */
    public static function parse(string $text, ?CarbonImmutable $hint = null, ?string $kind = null): ParsedStatement
    {
        $p = new ParsedStatement;
        self::header($text, $p, $kind);
        $items = self::items($text, $p, $hint);
        $lines = array_values(array_filter($items, fn ($i) => $i instanceof StatementLine));
        if ($lines === []) {
            $p->problems[] = 'No dated lines with amounts were found in its text.';

            return $p;
        }
        self::sign($items, $p);
        $p->lines = array_values(array_filter($items, fn ($i) => $i instanceof StatementLine));
        foreach ($p->lines as $l) {
            if ($p->card && $l->description === null) {
                $l->description = self::describe($l->text, card: true);
            }
        }
        if ($p->periodStart === null) {
            // Without a printed period: from its first date to the last day a line went through (a card line made on
            // 28 April that went through on 29 April is in the period, and so on the balance at its end).
            $p->periodStart = $p->lines[0]->date;
            $p->periodEnd = $p->lines[0]->postedOn();
            foreach ($p->lines as $l) {
                $p->periodStart = $l->date->lt($p->periodStart) ? $l->date : $p->periodStart;
                $p->periodEnd = $l->postedOn()->gt($p->periodEnd) ? $l->postedOn() : $p->periodEnd;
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

    /**
     * A line's words without its date and its money figures at the end. A card line ($card) loses its two dates where
     * it prints two, and only its amount (its last figure): a foreign amount before it ("USD 25.00") stays in its words.
     */
    public static function describe(string $text, bool $card = false): string
    {
        $text = trim($text);
        $date = '/^(?:'.self::dateWordPattern($card).'|'.self::dateNumberPattern().')\s*/iu';
        $text = preg_replace($date, '', $text) ?? $text;
        if ($card) {
            $text = preg_replace($date, '', $text) ?? $text;
            $text = preg_replace('/\s*'.self::MONEY.'\s*$/iu', '', $text) ?? $text;

            return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        }
        $text = preg_replace('/(?:\s*'.self::MONEY.')+\s*$/iu', '', $text) ?? $text;
        // A figure in the middle that ended one source line (a description after its amounts).
        $text = preg_replace('/\s'.self::MONEY.'(?=\s)/iu', ' ', $text) ?? $text;

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    /** The account's details, period, balances and totals, from anywhere in the text. */
    private static function header(string $text, ParsedStatement $p, ?string $kind = null): void
    {
        $p->sortCode = self::sortCode($text);
        // You said which it is: that wins over its words.
        $p->kindChosen = $kind !== null;
        $p->card = $kind !== null ? $kind === 'credit_card' : self::isCard($text) && $p->sortCode === null;
        if ($p->card && ($last4 = self::cardLast4(self::undatedText($text)) ?? self::cardLast4($text)) !== null) {
            $p->last4 = $last4;
        } elseif (preg_match('/account\s*(?:no\.?|number)\D{0,12}(\d{8})\b/i', $text, $m)) {
            $p->last4 = substr($m[1], -4);
        } elseif (preg_match('/\bGB\d{2}\s?[A-Z]{4}((?:\s?\d){14})\b/', $text, $m)) {
            $p->last4 = substr(preg_replace('/\D/', '', $m[1]), -4);
        }
        // A card's provider by the words around its lines first (a purchase at John Lewis isn't a John Lewis card).
        foreach ($p->card ? [self::undatedText($text), $text] : [$text] as $words) {
            foreach ($p->card ? [...self::CARD_ISSUERS, ...self::BANKS] : self::BANKS as $bank) {
                if (preg_match('/\b'.preg_quote($bank, '/').'\b/i', $words)) {
                    $p->bank = $bank;
                    break 2;
                }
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

        $d = '(\d{1,2}(?:st|nd|rd|th)?\s+(?:'.self::MONTH_WORD.')\.?,?\s+\d{4}|\d{1,2}[\/.]\d{1,2}[\/.]\d{4})';
        if (preg_match('/'.$d.'\s*(?:to|-|–|until)\s*'.$d.'/iu', $text, $m)) {
            $start = self::looseDate($m[1]);
            $end = self::looseDate($m[2]);
            if ($start && $end && $start->lte($end)) {
                [$p->periodStart, $p->periodEnd, $p->periodQuote] = [$start, $end, $m[0]];
            }
        }

        $lines = preg_split('/\n/', $text) ?: [];
        if ($p->card) {
            self::cardHeader($lines, $text, $p);

            return;
        }
        // The opening balance: an explicit one first, then the first brought forward; the closing: an explicit one,
        // then the last carried forward.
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
     * A card line's two dates, where its words start with two ("02 Apr 03 Apr TESCO 12.50"), for a line read with
     * AI: the day it was made and the day it went through (the later, whichever is printed first), each with the words
     * it's printed as. Printed without a year, each is the one nearest the line's own date.
     *
     * @return array{made:array{0:CarbonImmutable, 1:string}, posted:array{0:CarbonImmutable, 1:string}}|null
     */
    public static function twoDates(string $text, CarbonImmutable $near): ?array
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        $p = new ParsedStatement(periodStart: $near, periodEnd: $near, card: true);
        $lead = self::leadingDate($text, $p, null);
        $second = $lead && $lead['date'] !== null ? self::leadingDate(trim(mb_substr($text, $lead['length'])), $p, null) : null;
        if ($second === null || $second['date'] === null) {
            return null;
        }
        $dates = [[$lead['date'], $lead['text']], [$second['date'], $second['text']]];
        if ($dates[1][0]->lt($dates[0][0])) {
            $dates = array_reverse($dates);
        }

        return ['made' => $dates[0], 'posted' => $dates[1]];
    }

    /**
     * Its own words say it's a credit card statement, outside its transaction lines (a bank's "BARCLAYCARD MINIMUM
     * PAYMENT" direct debit says nothing about the statement): a card named (the word card, a card provider or a card
     * number) with a credit limit, a minimum payment or available credit; or, for a charge card paid in full (no
     * limit, no minimum), a card provider or card number with a previous and a new balance.
     */
    public static function isCard(string $text): bool
    {
        $words = self::undatedText($text);
        $issuer = self::issuerIn($words) !== null || self::cardLast4($words) !== null;
        if (! $issuer && ! preg_match('/\bcard\b/i', $words)) {
            return false;
        }

        return (bool) preg_match(self::CARD_WORDS, $words)
            || ($issuer && preg_match(self::CARD_OPENING, $words) && preg_match('/\bnew\s+balance\b/i', $words));
    }

    /**
     * A card statement's words and a bank's sort code both: Expend reads it as a bank statement but doesn't pick an
     * account for it, and asks you which it is.
     */
    public static function kindInDoubt(string $text): bool
    {
        return self::sortCode($text) !== null && preg_match(self::CARD_WORDS, self::undatedText($text)) && preg_match('/\bcard\b/i', self::undatedText($text));
    }

    /** The first card provider named in these words. */
    private static function issuerIn(string $words): ?string
    {
        foreach (self::CARD_ISSUERS as $issuer) {
            if (preg_match('/\b'.preg_quote($issuer, '/').'\b/i', $words)) {
                return $issuer;
            }
        }

        return null;
    }

    /** Its lines that don't start with a date: its headings, summary and small print, not its transactions. */
    public static function undatedText(string $text): string
    {
        $lines = array_map(fn ($l) => trim((string) preg_replace('/\s+/u', ' ', $l)), preg_split('/\n/', $text) ?: []);

        return implode("\n", array_filter($lines, fn (string $l) => ! preg_match('/^(?:'.self::dateWordPattern(true).'|'.self::dateNumberPattern().')/iu', $l)));
    }

    /**
     * The statement's own sort code: after the words "sort code" (or on the line under them, where the details are a
     * table), but not on a transaction line nor in a card statement's "pay by bank transfer" slip.
     */
    public static function sortCode(string $text): ?string
    {
        $code = '(\d{2})(?:\s*[-–]\s*|\s)?(\d{2})(?:\s*[-–]\s*|\s)?(\d{2})(?![\d-])';
        $lines = array_values(array_map(fn ($l) => trim((string) preg_replace('/\s+/u', ' ', $l)), preg_split('/\n/', $text) ?: []));
        foreach ($lines as $i => $line) {
            if (! preg_match('/sort\s*code/i', $line) || preg_match('/^(?:'.self::dateWordPattern().'|'.self::dateNumberPattern().')/iu', $line)) {
                continue;
            }
            $around = implode(' ', array_slice($lines, max(0, $i - 2), min(3, $i + 1)));
            if (preg_match(self::PAY_SLIP, $around)) {
                continue;
            }
            if (preg_match('/sort\s*code\D{0,12}'.$code.'/iu', $line, $m)
                || (isset($lines[$i + 1]) && ! preg_match('/\d/', (string) preg_replace('/^.*?sort\s*code/i', '', $line)) && preg_match('/^\D{0,12}'.$code.'/u', $lines[$i + 1], $m))) {
                return "{$m[1]}-{$m[2]}-{$m[3]}";
            }
        }

        return null;
    }

    /**
     * The last four digits of a card's number, as card statements print them: "Card ending 4242", "Account number
     * ending in 1005", or masked ("xxxx-xxxxxx-x1005", "**** **** **** 4242").
     */
    public static function cardLast4(string $text): ?string
    {
        if (preg_match('/\b(?:card|account)(?:\s+(?:number|no\.?))?\s+(?:ending|ends)(?:\s+(?:in|with))?\D{0,6}(\d{4})(?!\d)/i', $text, $m)) {
            return $m[1];
        }
        if (preg_match('/(?<![\p{L}\p{N}])(?:[x*•]{2,}[\s-]?){2,}[x*•]*(\d{4,5})(?!\d)/iu', $text, $m)) {
            return substr($m[1], -4);
        }

        return null;
    }

    /**
     * What you owe, from a balance figure on a card statement: CR, or a minus, is in credit (owed below zero).
     */
    public static function owed(string $token): ?int
    {
        $pence = self::money($token);
        if ($pence === null) {
            return null;
        }

        return preg_match('/^\s*[-−]|\bCR\b/iu', $token) ? -abs($pence) : abs($pence);
    }

    /**
     * A card statement's previous and new balance (owed, the first money figure after its words, so a summary line
     * printing several still gives the right one) and its total of payments and credits where printed.
     *
     * @param  list<string>  $lines
     */
    private static function cardHeader(array $lines, string $text, ParsedStatement $p): void
    {
        foreach ($lines as $line) {
            $opening = preg_match(self::CARD_OPENING, $line) ? self::owedAfter($line, self::CARD_OPENING) : null;
            if ($opening !== null && $p->openingPence === null) {
                [$p->openingPence, $p->openingQuote] = [$opening, trim($line)];
            }
            // "Previous statement balance" is the previous balance, not the new one.
            $rest = $opening !== null ? (string) preg_replace(self::CARD_OPENING, '', $line, 1) : $line;
            if ($p->closingPence === null && preg_match(self::CARD_CLOSING, $rest) && ($closing = self::owedAfter($rest, self::CARD_CLOSING)) !== null) {
                [$p->closingPence, $p->closingQuote] = [$closing, trim($line)];
            }
        }
        if (preg_match('/^\s*(?:total\s+)?(?:payments\s+(?:and|&)\s+(?:other\s+)?credits|credits)\b\D{0,20}('.self::MONEY.')/imu', $text, $m) && ($v = self::money($m[1])) !== null) {
            $p->totalInPence = abs($v);
        }
        if (preg_match('/^\s*total\s+(?:debits|new\s+(?:transactions|spending))\b\D{0,20}('.self::MONEY.')/imu', $text, $m) && ($v = self::money($m[1])) !== null) {
            $p->totalOutPence = abs($v);
        }
    }

    /** What you owe from the first money figure after these words on the line. */
    private static function owedAfter(string $line, string $words): ?int
    {
        if (! preg_match($words, $line, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $rest = self::apart(substr($line, $m[0][1] + strlen($m[0][0])));
        if (! preg_match('/'.self::MONEY.'/iu', $rest, $money, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        return self::owedWithWords($money[0][0], substr($rest, $money[0][1] + strlen($money[0][0])));
    }

    /** What you owe from a figure and the words after it: "£12.50 in credit" (or "£12.50 credit") is in credit. */
    private static function owedWithWords(string $token, string $after): ?int
    {
        $owed = self::owed($token);

        return $owed !== null && preg_match('/^\s*(?:in\s+)?credit\b(?!\s+limit)/i', $after) ? -abs($owed) : $owed;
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
        $posted = null; // a card line's second date (the day it went through) and the words it's printed as
        [$opening, $closing] = $p->card ? [self::CARD_OPENING, self::CARD_CLOSING] : [self::OPENING, self::CLOSING];
        $pending = null; // a dated line with words but no amount: the start of the next line's description
        $undated = 0;
        $pairs = []; // a card line's last two figures, by index: its amount and what's owed after it, if it prints that
        foreach ($pages as $page => $lines) {
            $last = null; // the index of the last line read on this page, for a description running on
            foreach ($lines as $line) {
                if ($line === '' || preg_match('/^page\s+\d+(\s+of\s+\d+)?$/i', $line) || ($p->periodQuote !== null && str_contains($line, $p->periodQuote))) {
                    $pending = null;

                    continue;
                }
                if (self::isAnchor($line, $opening, $closing, $p)) {
                    // A balance brought or carried forward: a check between lines, never a line itself. On a card it's
                    // what you owe, kept as a card's running balance is (owed below zero).
                    $v = $p->card ? (($owed = self::lastMoney($line, true)) === null ? null : -$owed) : self::lastMoney($line);
                    if ($v !== null) {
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
                if ($p->card && ! $lead && preg_match(self::CARD_SUMMARY, $line)) {
                    // The card's summary box or payment slip: neither a line nor more of one.
                    [$pending, $last] = [null, null];

                    continue;
                }
                $second = $p->card && $lead ? self::leadingDate($rest, $p, $hint) : null;
                if ($second && $second['date'] !== null) {
                    $rest = trim(mb_substr($rest, $second['length']));
                }
                $money = self::trailingMoney($rest);

                if ($lead) {
                    $date = $lead['date'];
                    $dateText = $lead['text'];
                    $posted = $second && $second['date'] !== null ? [$second['date'], $second['text']] : null;
                    // Of a card line's two dates the later is the day it went through, whichever is printed first
                    // ("Received by us, Transaction date" layouts print it first).
                    if ($posted !== null && $posted[0]->lt($date)) {
                        [$date, $dateText, $posted] = [$posted[0], $posted[1], [$date, $dateText]];
                    }
                }
                if ($p->card && ! $lead && $pending === null && $last !== null && $money !== null
                    && preg_match(self::CURRENCY, $rest) && ! preg_match(self::CARD_CHARGE, $rest)) {
                    // A card line's foreign amount on the line under it: more of its words, not a line of its own.
                    $items[$last]->description = ($items[$last]->description ?? self::describe($items[$last]->text, true)).' '.$line;
                    $items[$last]->text .= ' '.$line;

                    continue;
                }
                if ($money === null) {
                    if ($lead) {
                        $pending = $line;
                        $last = null;
                    } elseif ($pending !== null) {
                        $pending .= ' '.$line;
                    } elseif ($last !== null && self::runsOn($line)) {
                        if ($p->card) {
                            $items[$last]->description = ($items[$last]->description ?? self::describe($items[$last]->text, true)).' '.$line;
                        }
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
                $pair = null;
                if ($p->card) {
                    // A card line's amount is its last figure (no running balance; a foreign amount before it is words),
                    // unless every line's last two figures turn out to be its amount and what's owed after it.
                    $pair = count($tokens) >= 2 ? array_slice($tokens, -2) : null;
                    $tokens = [end($tokens)];
                    if ($pair !== null && self::money($tokens[0]) === 0) {
                        $tokens = [$pair[0]]; // nothing owed after it: its amount is the figure before
                    }
                }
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
                // On a card a credit (a payment, a refund) is marked CR or with a minus, and is money in; DR is spending.
                $hinted = $p->card
                    ? (preg_match('/^\s*[-−]|CR\b/u', $amountToken) ? 1 : (preg_match('/DR\b/', $amountToken) ? -1 : 0))
                    : (preg_match('/^\s*[-−]|DR\b|OD\b/u', $amountToken) ? -1 : (preg_match('/CR\b/', $amountToken) ? 1 : 0));
                $source = ($pending !== null && ! $lead ? $pending.' ' : '').$line;
                $items[] = new StatementLine($date, (string) $dateText, $source, $hinted === 0 ? abs($amount) : $hinted * abs($amount), $balance, $page,
                    note: $hinted === 0 ? 'unsigned' : null, postedDate: $posted[0] ?? null, postedText: $posted[1] ?? null);
                $last = array_key_last($items);
                $pairs[$last] = $pair;
                $pending = null;
            }
        }
        if ($p->card) {
            self::owedColumn($items, $pairs, $p);
        }
        if ($undated > 0) {
            $p->problems[] = $undated === 1 ? 'One date has no year, and the statement’s period wasn’t found to give it one.' : "{$undated} dates have no year, and the statement’s period wasn’t found to give them one.";
        }

        return $items;
    }

    /**
     * A balance brought or carried forward (or a card's previous or new balance). On a card, a line starting with a
     * date is one only where its words start with those words ("01 Apr PREVIOUS BALANCE 512.30"): a payment "FULL
     * STATEMENT BALANCE" is a transaction.
     */
    private static function isAnchor(string $line, string $opening, string $closing, ParsedStatement $p): bool
    {
        if (! preg_match($opening, $line) && ! preg_match($closing, $line)) {
            return false;
        }
        if (! $p->card) {
            return true;
        }
        $date = '/^(?:'.self::dateWordPattern(true).'|'.self::dateNumberPattern().')\s*/iu';
        $words = preg_replace($date, '', $line, 1, $dated) ?? $line;
        if ($dated === 0) {
            return true;
        }
        $words = preg_replace($date, '', $words, 1) ?? $words;

        return (preg_match($opening, $words, $m, PREG_OFFSET_CAPTURE) && $m[0][1] === 0) || (preg_match($closing, $words, $m, PREG_OFFSET_CAPTURE) && $m[0][1] === 0);
    }

    /**
     * A card statement with a column of what's owed after each line ("EXAMPLE SHOP 50.00 350.00"): where every line
     * prints two figures and each step from the previous balance is the line's amount (and the last is the new
     * balance), the first figure is the amount and the change in what's owed its direction (owed more: spending). The
     * owed figure only settles that: a card line keeps no running balance.
     *
     * @param  list<StatementLine|array{anchor:int}>  $items
     * @param  array<int, ?list<string>>  $pairs
     */
    private static function owedColumn(array $items, array $pairs, ParsedStatement $p): void
    {
        $lines = array_filter($items, fn ($i) => $i instanceof StatementLine);
        if ($lines === [] || $p->openingPence === null || count(array_filter($pairs)) !== count($lines)) {
            return;
        }
        $owed = $p->openingPence;
        $steps = [];
        foreach ($lines as $i => $l) {
            [$amount, $after] = [self::money($pairs[$i][0]), self::owed($pairs[$i][1])];
            if ($amount === null || $after === null || $amount === 0 || abs($after - $owed) !== abs($amount)) {
                return;
            }
            $steps[$i] = [abs($amount), $after > $owed ? -1 : 1];
            $owed = $after;
        }
        if ($p->closingPence !== null && $owed !== $p->closingPence) {
            return;
        }
        foreach ($steps as $i => [$amount, $sign]) {
            [$items[$i]->amountPence, $items[$i]->note, $items[$i]->balancePence] = [$sign * $amount, null, null];
            $items[$i]->description ??= trim((string) preg_replace('/\s*'.self::MONEY.'\s*$/iu', '', self::describe($items[$i]->text, true)));
        }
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
        return (bool) preg_match('/^(?:(?:transaction|trans\.?|posting|posted|process(?:ed)?)\s+)?date\b/i', $line) && (bool) preg_match('/\b(description|details|transaction|type|balance|paid|money)\b/i', $line)
            && ! preg_match('/'.self::MONEY.'/u', $line);
    }

    /** A short line under a statement line: more of its description (a place, a reference), not a note or a footer. */
    private static function runsOn(string $line): bool
    {
        return mb_strlen($line) <= 40 && count(preg_split('/\s+/', $line) ?: []) <= 5 && ! str_contains($line, ':')
            && (preg_match('/\p{L}{2}/u', $line) === 1 || preg_match('~^[A-Z0-9/-]*\d{4,}[A-Z0-9/-]*$~i', $line) === 1)
            && ! preg_match('~(www\.|https?://|\.(com|co\.uk|org)\b|%)~i', $line);
    }

    private static function dateWordPattern(bool $card = false): string
    {
        // On a card, a two-digit year isn't the day of a second date ("29 Mar 01 Apr": made 29 March, went through 1
        // April). On a bank statement it's a year ("02 Apr 24 MAY AND CO").
        $year = $card ? '\d{4}|\d{2}(?!\s?(?:'.self::MONTH_WORD.')\b)' : '\d{4}|\d{2}';

        return '(\d{1,2})(?:st|nd|rd|th)?\s?('.self::MONTH_WORD.')\.?(?:\s?('.$year.')(?![\d.,]))?(?=\s|$)';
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
        if (preg_match('/^'.self::dateWordPattern($p->card).'/iu', $line, $m)) {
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

    /** The last money figure on a line, signed: a minus, DR or OD is negative (with $owed, what a card's figure says you owe). */
    private static function lastMoney(string $line, bool $owed = false): ?int
    {
        $line = self::apart($line);
        preg_match_all('/'.self::MONEY.'/iu', $line, $m, PREG_OFFSET_CAPTURE);
        if (! $m[0]) {
            return null;
        }
        [$token, $at] = end($m[0]);

        return $owed ? self::owedWithWords($token, substr($line, $at + strlen($token))) : self::money($token);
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
        // A card's balances are what you owe: as a running balance, owed is below zero.
        [$opening, $closing] = $p->card
            ? [$p->openingPence === null ? null : -$p->openingPence, $p->closingPence === null ? null : -$p->closingPence]
            : [$p->openingPence, $p->closingPence];
        $guess = $p->card ? self::cardSigns($items, $p, $opening, $closing) : [];
        $forward = self::solveAll($items, $opening, $closing);
        $problems = $forward['problems'];
        $signs = $forward['signs'];
        if ($problems) {
            $reversed = self::solveAll(array_reverse($items), $opening, $closing);
            if (count($reversed['problems']) < count($problems)) {
                $problems = $reversed['problems'];
                $n = count($items);
                $signs = [];
                foreach ($reversed['signs'] as $i => $s) {
                    $signs[$n - 1 - $i] = $s;
                }
            }
        }
        if ($guess !== [] && ! self::totalsAgree($items, $signs, $p)) {
            // A card has no running balance: the balances alone are one sum, and a misread line (a foreign amount
            // taken as a line, a line the text lost) can make it add up the wrong way round. So the way they'd add up
            // is only a suggestion, for you to use or not, unless the statement's printed totals agree with it too.
            foreach (array_keys($guess) as $i) {
                if (isset($signs[$i])) {
                    unset($signs[$i]);
                    $problems[] = 'Expend couldn’t tell from the words which lines were spending and which were payments or refunds. The balances suggest one way: check it before you use it.';
                }
            }
        }
        foreach ($items as $i => $item) {
            if ($item instanceof StatementLine && $item->note === 'unsigned') {
                if (isset($signs[$i])) {
                    $item->amountPence = $signs[$i] * abs($item->amountPence);
                    $item->note = null;
                } else {
                    // Shown as money out until it's worked out (on a card, as its words suggest).
                    $item->amountPence = ($guess[$i] ?? -1) * abs($item->amountPence);
                    $item->note = StatementReads::UNSURE;
                }
            }
        }
        if ($p->card && $problems) {
            $problems = [match (true) {
                $opening === null || $closing === null => 'Expend couldn’t find the previous and new balance, so it couldn’t tell spending from payments and refunds.',
                str_contains(implode(' ', $problems), 'The balances suggest one way') => 'Expend couldn’t tell from the words which lines were spending and which were payments or refunds. The balances suggest one way: check it before you use it.',
                default => 'Expend couldn’t tell from the balances which lines were spending and which were payments or refunds.',
            }];
        }
        foreach (array_unique($problems) as $problem) {
            $p->problems[] = $problem;
        }
    }

    /**
     * A card statement's unmarked lines. Where any line is marked as a credit (CR or a minus), the statement marks its
     * credits, so every unmarked line is spending. Where none is (a credits column the text has lost), each line is
     * taken as its words say (a payment or refund is money in, the rest spending) only if the lines then go from the
     * previous balance to the new one (and match the statement's totals where it prints them); otherwise they're left
     * for the balances to settle, or for you. Returns the words' guess for each line still unsigned (by index).
     *
     * @param  list<StatementLine|array{anchor:int}>  $items
     * @return array<int, int>
     */
    private static function cardSigns(array $items, ParsedStatement $p, ?int $opening, ?int $closing): array
    {
        $lines = array_filter($items, fn ($i) => $i instanceof StatementLine);
        $unsigned = array_filter($lines, fn (StatementLine $l) => $l->note === 'unsigned');
        if ($unsigned === []) {
            return [];
        }
        if (array_filter($lines, fn (StatementLine $l) => $l->note === null && $l->amountPence > 0)) {
            foreach ($unsigned as $l) {
                [$l->amountPence, $l->note] = [-abs($l->amountPence), null];
            }

            return [];
        }
        $guess = array_map(fn (StatementLine $l) => preg_match(self::CARD_CREDIT, $l->text) && ! preg_match(self::CARD_CHARGE, $l->text) ? 1 : -1, $unsigned);
        $sum = 0;
        [$in, $out] = [0, 0];
        foreach ($lines as $i => $l) {
            $amount = isset($guess[$i]) ? $guess[$i] * abs($l->amountPence) : $l->amountPence;
            $sum += $amount;
            $amount > 0 ? $in += $amount : $out -= $amount;
        }
        $adds = $opening !== null && $closing !== null && $opening + $sum === $closing
            && ($p->totalInPence === null || $p->totalInPence === $in) && ($p->totalOutPence === null || $p->totalOutPence === $out);
        if ($adds) {
            foreach ($unsigned as $i => $l) {
                [$l->amountPence, $l->note] = [$guess[$i] * abs($l->amountPence), null];
            }

            return [];
        }

        return $guess;
    }

    /**
     * The card statement prints its total of payments and credits or of spending, and the lines signed this way match
     * every total it prints.
     *
     * @param  list<StatementLine|array{anchor:int}>  $items
     * @param  array<int, int>  $signs
     */
    private static function totalsAgree(array $items, array $signs, ParsedStatement $p): bool
    {
        if ($p->totalInPence === null && $p->totalOutPence === null) {
            return false;
        }
        [$in, $out] = [0, 0];
        foreach ($items as $i => $l) {
            if ($l instanceof StatementLine) {
                $amount = $l->note === 'unsigned' ? ($signs[$i] ?? 0) * abs($l->amountPence) : $l->amountPence;
                $amount > 0 ? $in += $amount : $out -= $amount;
            }
        }

        return ($p->totalInPence === null || $p->totalInPence === $in) && ($p->totalOutPence === null || $p->totalOutPence === $out);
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
