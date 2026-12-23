<?php

namespace App\Domain\Statements;

use App\Domain\Audit\AuditLog;
use App\Models\Account;
use App\Models\StatementRead;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Which of your accounts a PDF statement is for. Only an account whose number ends as the statement's does is ever
 * picked for you, and only when exactly one does; the bank's name only puts an account nearer the top. Otherwise
 * nothing is picked and Import waits until you choose.
 */
final class StatementAccount
{
    public const STERLING = 'Only sterling bank statements can be imported from PDF for now.';

    /**
     * @return array{chosen:?int, reason:?string, by:?string, list:list<array{id:int, name:string, provider:?string, last4:?string, why:?string}>}
     */
    public static function candidates(StatementRead $r): array
    {
        $accounts = self::eligible();
        $last4 = $r->account_last4;
        // Picked for you only on its last four digits and when the bank doesn't say otherwise (a Barclays statement is
        // never put in a Starling account because both end 4321).
        $strong = $last4 ? $accounts->filter(fn (Account $a) => $a->last4 === $last4 && ! self::otherBank($a, $r->bank))->values() : collect();
        $weak = fn (Account $a) => self::fromBank($a, $r->bank);

        $list = $accounts->sortBy(fn (Account $a) => ($a->last4 !== null && $a->last4 === $last4 ? 0 : ($weak($a) ? 1 : 2)).'|'.$a->name)->values()
            ->map(fn (Account $a) => ['id' => $a->id, 'name' => $a->name, 'provider' => $a->provider, 'last4' => $a->last4,
                'why' => $last4 !== null && $a->last4 === $last4
                    ? "Its account number ends {$last4}, like the statement.".(self::otherBank($a, $r->bank) ? " But the statement is from {$r->bank}." : '')
                    : ($weak($a) ? 'Same bank as the statement.' : null)])
            ->all();

        $chosen = null;
        $reason = null;
        $by = null;
        if ($r->account_id && $accounts->contains('id', $r->account_id)) {
            [$chosen, $by] = [$r->account_id, $r->account_chosen_by ?? 'you'];
            $reason = $by === 'rule' ? self::because($accounts->firstWhere('id', $r->account_id), $last4) : null;
        } elseif ($strong->count() === 1) {
            [$chosen, $by] = [$strong->first()->id, 'rule'];
            $reason = self::because($strong->first(), $last4);
        }

        return ['chosen' => $chosen, 'reason' => $reason, 'by' => $by, 'list' => $list];
    }

    /**
     * Your open sterling bank accounts (not a currency pocket): the ones a PDF statement can go into.
     *
     * @return Collection<int, Account>
     */
    public static function eligible(): Collection
    {
        return Account::query()->where('is_active', true)->where('kind', 'bank')->whereNull('parent_account_id')->orderBy('name')->get()
            ->filter(fn (Account $a) => ! $a->isForeign())->values();
    }

    /** The account is at the bank the statement names: by its provider or its name. */
    public static function fromBank(Account $a, ?string $bank): bool
    {
        if ($bank === null || trim($bank) === '') {
            return false;
        }
        $provider = $a->provider ? str_replace('_', ' ', mb_strtolower((string) $a->provider)) : null;

        return self::namesBank($a->name, $bank) || ($provider !== null && $provider !== 'other' && (self::namesBank($provider, $bank) || self::namesBank($bank, $provider)));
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
        foreach (StatementTextParser::BANKS as $longer) {
            if (mb_strlen($longer) > mb_strlen($bank) && preg_match($word($bank), $longer) && preg_match($word($longer), $words)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Your other accounts at the statement's bank (open, sterling) that could hold its lines: not one whose number
     * ends differently from the statement's, which is plainly another account.
     *
     * @return Collection<int, Account>
     */
    public static function sameBank(StatementRead $r, ?int $except = null): Collection
    {
        return self::eligible()->filter(fn (Account $a) => $a->id !== $except && self::fromBank($a, $r->bank)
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
        $provider = $a->provider ? str_replace('_', ' ', mb_strtolower((string) $a->provider)) : null;
        if ($bank === null || $provider === null || $provider === 'other') {
            return false;
        }
        $bank = mb_strtolower($bank);

        return ! str_contains($bank, $provider) && ! str_contains($provider, $bank);
    }

    private static function because(?Account $a, ?string $last4): ?string
    {
        return $a && $last4 ? "Picked because its account number ends {$last4}, like {$a->name}. Change it if that’s wrong." : null;
    }

    /** Why this account can't take a PDF statement's lines, in words; null when it can. */
    public static function refusal(Account $a): ?string
    {
        if ($a->isCard()) {
            return StatementReads::CARD;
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
        if ($refusal = self::refusal($a)) {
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
