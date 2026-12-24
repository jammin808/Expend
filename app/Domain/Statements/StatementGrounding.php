<?php

namespace App\Domain\Statements;

use App\Domain\Documents\Grounding;

/**
 * Is a statement line really in the statement? Its words (with its amount) must be found in the statement's text, its
 * amount must be one of the figures where those words are, its date must be printed (on its line or the nearest line
 * above), and a running balance given with it must be there too. A line that fails is never imported.
 */
final class StatementGrounding
{
    /** @return array{grounded:bool, note:?string} */
    public static function line(?string $docText, StatementLine $l): array
    {
        if ($docText === null || trim($l->text) === '') {
            return ['grounded' => false, 'note' => 'Not found in the statement’s text.'];
        }
        if (! Grounding::quoteFound($docText, $l->text)) {
            return ['grounded' => false, 'note' => 'Not found in the statement’s text.'];
        }
        if (! Grounding::amountInText($docText, $l->text, $l->amountPence)) {
            return ['grounded' => false, 'note' => 'Its amount isn’t on that line of the statement.'];
        }
        if (! Grounding::quoteFound($docText, $l->dateText) || ! Grounding::dateInQuote($l->date->format('Y-m-d'), $l->dateText)) {
            return ['grounded' => false, 'note' => 'Its date isn’t printed in the statement.'];
        }
        // A card line's second date (the day it went through) must be printed with it too: on its own line, or, for
        // a line printed under another without dates of its own (a fee under a purchase), on the line above as its
        // first date is.
        $own = $l->postedText !== null && Grounding::quoteFound($l->text, $l->postedText);
        $above = $l->postedText !== null && ! Grounding::quoteFound($l->text, $l->dateText)
            && (Grounding::quoteFound($docText, $l->dateText.' '.$l->postedText) || Grounding::quoteFound($docText, $l->postedText.' '.$l->dateText));
        if ($l->postedDate !== null && (! ($own || $above) || ! Grounding::dateInQuote($l->postedDate->format('Y-m-d'), (string) $l->postedText))) {
            return ['grounded' => false, 'note' => 'Its date isn’t printed in the statement.'];
        }
        if ($l->balancePence !== null && ! Grounding::amountInText($docText, $l->text, $l->balancePence)) {
            return ['grounded' => false, 'note' => 'Its balance isn’t on that line of the statement.'];
        }

        return ['grounded' => true, 'note' => null];
    }

    /**
     * Mark every line grounded or not.
     *
     * @param  list<StatementLine>  $lines
     */
    public static function all(?string $docText, array $lines): void
    {
        foreach ($lines as $l) {
            $g = self::line($docText, $l);
            $l->grounded = $g['grounded'];
            if (! $g['grounded']) {
                $l->note = $g['note'];
            }
        }
    }

    /** A balance's figure must be in the words it was read from, and those words in the statement. */
    public static function balance(?string $docText, ?string $quote, ?int $pence): bool
    {
        return $pence !== null && $quote !== null && Grounding::check($docText, 'extracted', $quote, $pence)['verified'];
    }
}
