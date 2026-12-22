<?php

namespace App\Domain\Statements;

use Carbon\CarbonImmutable;

/**
 * One line of a bank statement as read: its date (and the date as printed, which may be on a line above), the
 * statement's own words for it (with its amount), the amount signed as money in (+) or out (−), and the running
 * balance after it where the statement shows one.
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
    ) {}

    /** What the line was for, without its date and amounts: the description an imported line keeps. */
    public function description(): string
    {
        $words = $this->description ?? StatementTextParser::describe($this->text);
        $words = trim((string) preg_replace('/\s+/u', ' ', $words));

        return $words !== '' ? mb_substr($words, 0, 250) : 'Statement line';
    }

    /** @return array{date:string, date_text:string, text:string, description:string, amount_pence:int, balance_pence:?int, page:?int, grounded:bool, note:?string} */
    public function toArray(): array
    {
        return [
            'date' => $this->date->format('Y-m-d'), 'date_text' => $this->dateText, 'text' => $this->text, 'description' => $this->description(),
            'amount_pence' => $this->amountPence, 'balance_pence' => $this->balancePence, 'page' => $this->page,
            'grounded' => $this->grounded, 'note' => $this->note,
        ];
    }

    public static function fromArray(array $a): self
    {
        return new self(CarbonImmutable::parse($a['date']), (string) ($a['date_text'] ?? ''), (string) ($a['text'] ?? ''), (int) $a['amount_pence'],
            isset($a['balance_pence']) ? (int) $a['balance_pence'] : null, isset($a['page']) ? (int) $a['page'] : null,
            isset($a['description']) ? (string) $a['description'] : null, (bool) ($a['grounded'] ?? false), $a['note'] ?? null);
    }
}
