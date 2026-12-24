<?php

namespace App\Domain\Statements;

use Carbon\CarbonImmutable;

/**
 * One line of a bank or card statement as read: its date (and the date as printed, which may be on a line above), the
 * statement's own words for it (with its amount), the amount signed as money in (+) or out (−), and the running
 * balance after it where the statement shows one. On a card, money out is spending and money in a payment or refund,
 * and a running balance is kept as a card export's is (what you owe below zero). A card line printed with two dates
 * (the day you paid and the day it went through) keeps the second as its posted date.
 */
final class StatementLine
{
    public function __construct(
        public CarbonImmutable $date,
        public string $dateText,
        public string $text,
        public int $amountPence,
        public ?int $balancePence = null,
        public ?int $page = null,
        public ?string $description = null,
        public bool $grounded = false,
        public ?string $note = null,
        public ?CarbonImmutable $postedDate = null,
        public ?string $postedText = null,
    ) {}

    /** What the line was for, without its date and amounts: the description an imported line keeps. */
    public function description(): string
    {
        $words = $this->description ?? StatementTextParser::describe($this->text);
        $words = trim((string) preg_replace('/\s+/u', ' ', $words));

        return $words !== '' ? mb_substr($words, 0, 250) : 'Statement line';
    }

    /** The day it went through: its posted date where the statement prints one, otherwise its date. */
    public function postedOn(): CarbonImmutable
    {
        return $this->postedDate ?? $this->date;
    }

    /** @return list<string> its dates, Y-m-d: the date, and the posted date where it's another day */
    public function days(): array
    {
        return array_values(array_unique(array_filter([$this->date->format('Y-m-d'), $this->postedDate?->format('Y-m-d')])));
    }

    /** @return array{date:string, date_text:string, text:string, description:string, amount_pence:int, balance_pence:?int, page:?int, grounded:bool, note:?string, posted:?string, posted_text:?string} */
    public function toArray(): array
    {
        return [
            'date' => $this->date->format('Y-m-d'), 'date_text' => $this->dateText, 'text' => $this->text, 'description' => $this->description(),
            'amount_pence' => $this->amountPence, 'balance_pence' => $this->balancePence, 'page' => $this->page,
            'grounded' => $this->grounded, 'note' => $this->note,
            'posted' => $this->postedDate?->format('Y-m-d'), 'posted_text' => $this->postedText,
        ];
    }

    public static function fromArray(array $a): self
    {
        return new self(CarbonImmutable::parse($a['date']), (string) ($a['date_text'] ?? ''), (string) ($a['text'] ?? ''), (int) $a['amount_pence'],
            isset($a['balance_pence']) ? (int) $a['balance_pence'] : null, isset($a['page']) ? (int) $a['page'] : null,
            isset($a['description']) ? (string) $a['description'] : null, (bool) ($a['grounded'] ?? false), $a['note'] ?? null,
            isset($a['posted']) ? CarbonImmutable::parse($a['posted']) : null, isset($a['posted_text']) ? (string) $a['posted_text'] : null);
    }
}
