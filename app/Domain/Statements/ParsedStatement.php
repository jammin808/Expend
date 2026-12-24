<?php

namespace App\Domain\Statements;

use Carbon\CarbonImmutable;

/**
 * What was read from a bank or card statement, before it's saved as a StatementRead: the account it's for, its period and
 * balances (each with the words they were read from), its lines, and anything that stopped it being read in full.
 */
final class ParsedStatement
{
    /**
     * @param  list<StatementLine>  $lines
     * @param  list<string>  $problems  in plain words
     */
    public function __construct(
        public ?string $bank = null,
        public ?string $last4 = null,
        public ?string $sortCode = null,
        public ?CarbonImmutable $periodStart = null,
        public ?CarbonImmutable $periodEnd = null,
        public ?int $openingPence = null,
        public ?int $closingPence = null,
        public ?string $openingQuote = null,
        public ?string $closingQuote = null,
        public ?string $periodQuote = null,
        public array $lines = [],
        public string $method = 'text',
        public array $problems = [],
        public ?int $totalInPence = null,
        public ?int $totalOutPence = null,
        public bool $card = false,
        public bool $foreign = false,
        public ?string $model = null,
        public ?float $costUsd = null,
        /** You said whether it's a bank or a card statement: an AI read doesn't change that. */
        public bool $kindChosen = false,
    ) {}
}
