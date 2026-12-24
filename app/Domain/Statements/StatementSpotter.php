<?php

namespace App\Domain\Statements;

use App\Domain\Audit\AuditLog;
use App\Models\Document;
use App\Models\StatementRead;

/**
 * Spots a bank statement by its words, without AI: a sort code, an account number or IBAN, opening and closing
 * balances, money in and out columns and dated lines with amounts. A credit card statement is spotted by its own
 * words: a credit limit or minimum payment, a previous and new balance, and dated lines with amounts (its payment due
 * date doesn't rule it out, as it does an invoice). A document you said isn't a statement is never spotted again.
 */
final class StatementSpotter
{
    /** The kinds a statement may have been filed under before it was spotted. */
    private const SPOTTABLE = ['other', 'unknown'];

    /**
     * Words that say it's another kind of document with dated amounts and bank details: an invoice (asking to be paid
     * into an account), HMRC's or a supplier's statement of account, a payslip.
     */
    public const NOT_A_BANK_STATEMENT = '/\binvoice\s*(?:no\.?|number|date|#|total)|\btax\s+invoice\b|\bstatement\s+of\s+account\b|\bamount\s+(?:now\s+)?due\b|\bplease\s+pay\b|\bpayment\s+due\b|\bunique\s+taxpayer\s+reference\b|\bUTR\b|\bself\s+assessment\s+statement\b|\bpayslip\b|\bnet\s+pay\b|\bremittance\s+advice\b/i';

    /** An invoice, a statement of account, HMRC's statement, a payslip: never a card statement either. */
    public const NOT_A_CARD_STATEMENT = '/\binvoice\s*(?:no\.?|number|date|#|total)|\btax\s+invoice\b|\bstatement\s+of\s+account\b|\bunique\s+taxpayer\s+reference\b|\bUTR\b|\bself\s+assessment\s+statement\b|\bpayslip\b|\bnet\s+pay\b|\bremittance\s+advice\b|\b(?:payment\s+)?terms\W{0,3}(?:net\s+)?\d{1,3}\s+days\b|\bINV[-\/]?\d{3,}/i';

    public const CARD_BALANCE_WORDS = '/\bprevious\s+(?:statement\s+)?balance\b|\bnew\s+balance\b|\bstatement\s+balance\b/i';

    public const BALANCE_WORDS = '/(?:opening|closing|start(?:ing)?|end(?:ing)?)\s+balance|balance\s+(?:brought|carried)\s+forward|brought\s+forward|carried\s+forward|\b[bc]\/f\b/i';

    public static function score(string $text): int
    {
        $score = 0;
        $score += preg_match('/\bstatement\b/i', $text) ? 1 : 0;
        $score += preg_match('/sort\s*code\D{0,12}\d{2}[-\s]?\d{2}[-\s]?\d{2}/i', $text) ? 2 : 0;
        $score += preg_match('/account\s*(no\.?|number)\D{0,12}\d{8}\b/i', $text) ? 1 : 0;
        $score += preg_match('/GB\d{2}\s?[A-Z]{4}(\s?\d){14}/', $text) ? 2 : 0;
        $score += preg_match(self::BALANCE_WORDS, $text) ? 2 : 0;
        $score += preg_match('/\b(paid|money)\s+(in|out)\b|\bdebits?\b.*\bcredits?\b/is', $text) ? 1 : 0;
        $score += self::datedMoneyLines($text) >= 5 ? 2 : 0;

        return $score;
    }

    /** Lines that start with a date and end with an amount. */
    public static function datedMoneyLines(string $text): int
    {
        return preg_match_all('/^\s*(?:\d{1,2}\s?[A-Za-z]{3,9}\.?(?:\s?\d{2,4})?|\d{1,2}[\/.\-]\d{1,2}[\/.\-]\d{2,4})\s.*\d,?\d*\.\d{2}\s*(?:CR|DR|OD)?\s*$/mi', $text);
    }

    public static function looks(Document $d): bool
    {
        if ($d->text_status !== 'extracted' || $d->text === null) {
            return false;
        }
        if (StatementRead::query()->where('document_id', $d->id)->whereNotNull('dismissed_at')->exists()) {
            return false;
        }
        if ($d->kind === 'bank_statement') {
            return true;
        }
        $spottable = in_array($d->kind, self::SPOTTABLE, true) || ($d->kind === 'email' && $d->parent_id !== null);
        if (! $spottable) {
            return false;
        }
        $text = (string) $d->text;
        if (self::looksLikeCard($text)) {
            return true;
        }

        // A statement's opening or closing balance (or balance brought or carried forward) is needed, and none of the
        // words of an invoice, a statement of account or a payslip.
        return self::score($text) >= 5 && preg_match(self::BALANCE_WORDS, $text) && ! preg_match(self::NOT_A_BANK_STATEMENT, $text);
    }

    /**
     * A credit card statement: a card named with its words (StatementTextParser::isCard: a credit limit or minimum
     * payment, or a charge card's provider or number), a previous or new balance, at least three dated lines with
     * amounts, no sort code of its own, and none of the words of an invoice, a statement of account, a supplier's
     * account (payment terms) or a payslip.
     */
    public static function looksLikeCard(string $text): bool
    {
        return StatementTextParser::isCard($text) && preg_match(self::CARD_BALANCE_WORDS, $text) && self::datedMoneyLines($text) >= 3
            && StatementTextParser::sortCode($text) === null && ! preg_match(self::NOT_A_CARD_STATEMENT, $text);
    }

    /**
     * File it as a statement (a card statement is filed as one too: kind bank_statement), by the rule; true when its
     * kind changed.
     */
    public static function mark(Document $d): bool
    {
        if ($d->kind === 'bank_statement') {
            return false;
        }
        $old = $d->kind;
        $d->update(['kind' => 'bank_statement']);
        AuditLog::record('document.kind_changed', $d, ['kind' => $old], ['kind' => 'bank_statement'],
            self::looksLikeCard((string) $d->text) ? 'Its text reads like a credit card statement' : 'Its text reads like a bank statement', 'rule');

        return true;
    }
}
