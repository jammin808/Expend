<?php

namespace App\Domain\Statements;

use App\Domain\Audit\AuditLog;
use App\Models\Account;
use App\Models\StatementRead;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Which of your accounts a PDF statement is for. A bank statement goes only into a bank account and a card statement
 * only into a credit card account. Only an account whose number ends as the statement's does (a card's last four
 * digits, for a card) is ever picked for you, and only when exactly one does; the bank's or card provider's name only
 * puts an account nearer the top. Otherwise nothing is picked and Import waits until you choose.
 */
final class StatementAccount
{
    public const STERLING = 'Only sterling statements can be imported from PDF for now.';

    public const NOT_CARD = 'This is a card statement, and that’s a bank account. Choose a credit card account, or add one.';

    public const NOT_BANK = 'This is a bank statement, and that’s a credit card account. Choose a bank account, or add one.';

    /** A provider's other names on statements ("amex" is American Express on its statement). */
    private const PROVIDER_NAMES = ['amex' => ['American Express', 'Amex'], 'capital_one' => ['Capital One']];

    /**
     * @return array{chosen:?int, reason:?string, by:?string, list:list<array{id:int, name:string, provider:?string, last4:?string, why:?string}>}
     */
    public static function candidates(StatementRead $r): array
    {
        $accounts = self::eligible(self::kind($r));
        $last4 = $r->account_last4;
        $number = $r->isCard() ? 'card number' : 'account number';
        // Picked for you only on its last four digits and when the bank doesn't say otherwise (a Barclays statement is
        // never put in a Starling account because both end 4321).
        $strong = $last4 ? $accounts->filter(fn (Account $a) => $a->last4 === $last4 && ! self::otherBank($a, $r->bank))->values() : collect();
        $weak = fn (Account $a) => self::fromBank($a, $r->bank);

        $list = $accounts->sortBy(fn (Account $a) => ($a->last4 !== null && $a->last4 === $last4 ? 0 : ($weak($a) ? 1 : 2)).'|'.$a->name)->values()
            ->map(fn (Account $a) => ['id' => $a->id, 'name' => $a->name, 'provider' => $a->provider, 'last4' => $a->last4,
                'why' => $last4 !== null && $a->last4 === $last4
                    ? "Its {$number} ends {$last4}, like the statement.".(self::otherBank($a, $r->bank) ? " But the statement is from {$r->bank}." : '')
                    : ($weak($a) ? ($r->isCard() ? 'Same card provider as the statement.' : 'Same bank as the statement.') : null)])
            ->all();

        $chosen = null;
        $reason = null;
        $by = null;
        // Its words say card and bank both: nothing is picked for you until you choose (or say which it is).
        $doubt = self::kindInDoubt($r);
        if ($r->account_id && $accounts->contains('id', $r->account_id) && ! ($doubt && ($r->account_chosen_by ?? 'you') === 'rule')) {
            [$chosen, $by] = [$r->account_id, $r->account_chosen_by ?? 'you'];
            $reason = $by === 'rule' ? self::because($accounts->firstWhere('id', $r->account_id), $last4, $number) : null;
        } elseif ($strong->count() === 1 && ! $doubt) {
            [$chosen, $by] = [$strong->first()->id, 'rule'];
            $reason = self::because($strong->first(), $last4, $number);
        }

        return ['chosen' => $chosen, 'reason' => $reason, 'by' => $by, 'list' => $list];
    }

    /**
     * Your open sterling accounts of this kind (not a currency pocket): the ones a PDF statement of that kind can go
     * into (bank accounts for a bank statement, credit card accounts for a card statement).
     *
     * @param  'bank'|'credit_card'  $kind
     * @return Collection<int, Account>
     */
    public static function eligible(string $kind = 'bank'): Collection
    {
        return Account::query()->where('is_active', true)->where('kind', $kind)->whereNull('parent_account_id')->orderBy('name')->get()
            ->filter(fn (Account $a) => ! $a->isForeign())->values();
    }

    /**
     * You haven't said whether it's a bank or a card statement, and its words say both (a card's words and a bank's
     * sort code): read as one, but it may be the other.
     */
    public static function kindInDoubt(StatementRead $r): bool
    {
        if ($r->kind_chosen !== null || $r->document_id === null) {
            return false;
        }
        static $seen = [];
        $text = (string) $r->document?->text;
        $key = sha1($text);

        return $seen[$key] ??= StatementTextParser::kindInDoubt($text);
    }

    /** The kind of account the statement's lines go into: 'credit_card' for a card statement, 'bank' otherwise. */
    public static function kind(?StatementRead $r): string
    {
        return $r?->isCard() ? 'credit_card' : 'bank';
    }

    /** The names the account's provider goes by on statements: its own, and any other ("amex": American Express). */
    private static function providerNames(Account $a): array
    {
        $provider = $a->provider ? mb_strtolower((string) $a->provider) : null;
        if ($provider === null || $provider === 'other') {
            return [];
        }

        return [str_replace('_', ' ', $provider), ...(self::PROVIDER_NAMES[$provider] ?? [])];
    }

    /** The account is at the bank the statement names: by its provider or its name. */
    public static function fromBank(Account $a, ?string $bank): bool
    {
        if ($bank === null || trim($bank) === '') {
            return false;
        }
        if (self::namesBank($a->name, $bank)) {
            return true;
        }
        foreach (self::providerNames($a) as $provider) {
            if (self::namesBank($provider, $bank) || self::namesBank($bank, $provider)) {
                return true;
            }
        }

        return false;
    }

    /**
     * $words name $bank as whole words, and not only as part of a longer bank's name: "Royal Bank of Scotland
     * Business" isn't at Bank of Scotland, and "Joanna savings" isn't at ANNA.
     */
    private static function namesBank(string $words, string $bank): bool
    {
        $word = fn (string $w) => '/(?<![\p{L}\p{N}])'.preg_quote($w, '/').'(?![\p{L}\p{N}])/iu';
        if (! preg_match($word($bank), $words)) {
            return false;
        }
        foreach ([...StatementTextParser::BANKS, ...StatementTextParser::CARD_ISSUERS] as $longer) {
            if (mb_strlen($longer) > mb_strlen($bank) && preg_match($word($bank), $longer) && preg_match($word($longer), $words)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Your other accounts at the statement's bank or card provider (open, sterling, of the statement's kind) that
     * could hold its lines: not one whose number ends differently from the statement's, which is plainly another
     * account.
     *
     * @return Collection<int, Account>
     */
    public static function sameBank(StatementRead $r, ?int $except = null): Collection
    {
        return self::eligible(self::kind($r))->filter(fn (Account $a) => $a->id !== $except && self::fromBank($a, $r->bank)
            && ! ($a->last4 !== null && $r->account_last4 !== null && $a->last4 !== $r->account_last4))->values();
    }

    /** "Starling Alex", "Starling Alex and Starling Joint", "A, B and C". */
    public static function names(Collection $accounts): string
    {
        $names = $accounts->pluck('name')->all();
        $last = array_pop($names);

        return $names ? implode(', ', $names).' and '.$last : (string) $last;
    }

    /** The statement names its bank, the account says its provider, and they aren't the same bank. */
    public static function otherBank(Account $a, ?string $bank): bool
    {
        $names = self::providerNames($a);
        if ($bank === null || $names === []) {
            return false;
        }
        $bank = mb_strtolower($bank);
        foreach ($names as $provider) {
            $provider = mb_strtolower($provider);
            if (str_contains($bank, $provider) || str_contains($provider, $bank)) {
                return false;
            }
        }

        return true;
    }

    private static function because(?Account $a, ?string $last4, string $number = 'account number'): ?string
    {
        return $a && $last4 ? "Picked because its {$number} ends {$last4}, like {$a->name}. Change it if that’s wrong." : null;
    }

    /**
     * Why this account can't take the statement's lines, in words; null when it can. A card statement goes only into
     * a credit card account, a bank statement only into a bank account (without the statement, a bank statement).
     */
    public static function refusal(Account $a, ?StatementRead $r = null): ?string
    {
        if ($r?->isCard() && ! $a->isCard()) {
            return self::NOT_CARD;
        }
        if (! $r?->isCard() && $a->isCard()) {
            return self::NOT_BANK;
        }
        if ($a->isForeign() || $a->parent_account_id !== null) {
            return self::STERLING;
        }
        if (! $a->is_active) {
            return 'That account is closed in Expend. Open it again in Accounts first, or choose another.';
        }

        return null;
    }

    /**
     * You chose the account. With $remember, an account without its last four digits (or with others) is given the
     * statement's, so the next statement from it is matched on its own.
     */
    public static function choose(StatementRead $r, Account $a, bool $remember, string $actor = 'you'): void
    {
        if ($refusal = self::refusal($a, $r)) {
            throw new RuntimeException($refusal);
        }
        $before = ['account_id' => $r->account_id, 'account_chosen_by' => $r->account_chosen_by];
        $r->update(['account_id' => $a->id, 'account_chosen_by' => $actor]);
        if ($before['account_id'] !== $a->id || $before['account_chosen_by'] !== $actor) {
            AuditLog::record('statement.account_chosen', $r, $before, ['account_id' => $a->id, 'account' => $a->name, 'account_chosen_by' => $actor], null, $actor);
        }
        if ($remember && $r->account_last4 && $a->last4 !== $r->account_last4) {
            $old = $a->toArray();
            $a->update(['last4' => $r->account_last4]);
            AuditLog::record('account.updated', $a, $old, $a->fresh()->toArray(), 'From statement '.$r->document?->original_name, $actor);
        }
    }
}
