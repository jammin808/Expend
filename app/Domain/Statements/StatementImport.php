<?php

namespace App\Domain\Statements;

use App\Domain\Audit\AuditLog;
use App\Domain\Import\Importer;
use App\Domain\Import\NormalizedRow;
use App\Models\Account;
use App\Models\BankTransaction;
use App\Models\ImportBatch;
use App\Models\StatementBalance;
use App\Models\StatementRead;
use App\Models\TaxYear;
use App\Support\UkTaxYear;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * A PDF statement's preview, and the one press that imports it. Only lines found in the statement's own text and not
 * already in Expend (from any source) are imported, as one batch, which undoes, accepts, discards and restores like a
 * CSV's. A statement that doesn't add up (or whose balances weren't found, or with a line not found in its text) is
 * held: its lines count nowhere until you accept it with a reason or discard it.
 */
final class StatementImport
{
    public const ALREADY = 'This statement has already been imported. Reload the page to see it.';

    public const CHANGED = 'Something changed since this page loaded, so nothing was imported. Check it again.';

    public function __construct(private Importer $importer) {}

    /** @return list<StatementLine> */
    public static function lines(StatementRead $r): array
    {
        return array_map(fn (array $a) => StatementLine::fromArray($a), $r->lines ?? []);
    }

    /** What importing would do, with nothing changed. */
    public function preview(StatementRead $r, ?Account $a): array
    {
        $lines = self::lines($r);
        $account = StatementAccount::candidates($r);
        $a ??= $account['chosen'] ? Account::query()->find($account['chosen']) : null;
        $refusal = $a ? StatementAccount::refusal($a, $r) : null;
        $overlap = $a && ! $refusal ? SourceOverlap::match($a, $lines, $r->period_start?->toImmutable(), $r->period_end?->toImmutable())
            : ['new' => array_keys(array_filter($lines, fn ($l) => $l->grounded)), 'same' => [], 'maybe' => [], 'missing' => [], 'held' => 0];
        $txs = BankTransaction::query()->with('batch')->whereIn('id', array_merge(array_column($overlap['same'], 'tx'), array_column($overlap['maybe'], 'tx'), $overlap['missing']) ?: [0])->get()->keyBy('id');
        $match = fn (int $id) => ($tx = $txs->get($id)) ? ['id' => $tx->id, 'description' => $tx->description, 'date' => $tx->posted_on->format('Y-m-d'),
            'amount_pence' => (int) $tx->amount_pence, 'source' => self::source($tx)] : null;
        $state = [];
        foreach ($overlap['new'] as $i) {
            $state[$i] = ['state' => 'new', 'match' => null];
        }
        foreach ($overlap['same'] as $s) {
            $state[$s['row']] = ['state' => 'same', 'match' => $match($s['tx'])];
        }
        foreach ($overlap['maybe'] as $s) {
            $state[$s['row']] = ['state' => 'maybe', 'match' => $match($s['tx']) + ['days' => $s['days']]];
        }
        $locked = $this->lockedCount($lines, $overlap['new']);
        $check = ['status' => $r->check_status ?? 'failed', 'notes' => $r->check_notes];
        $keys = StatementReads::keys($lines);
        $directions = (array) ($r->directions ?? []);
        $suggest = StatementReads::suggestions($r);
        $warnings = self::warnings($r, $a, $lines, $account['list']);

        return [
            'ok' => in_array($r->status, ['read', 'partial'], true) && $lines !== [] && ! $refusal,
            'status' => $r->status, 'error' => $r->error, 'refusal' => $refusal, 'kind' => StatementAccount::kind($r),
            'bank' => $r->bank, 'last4' => $r->account_last4, 'sort_code' => $r->sort_code,
            'period' => ['start' => $r->period_start?->format('Y-m-d'), 'end' => $r->period_end?->format('Y-m-d')],
            'method' => $r->method, 'opening' => $r->opening_pence, 'closing' => $r->closing_pence, 'check' => $check,
            'account' => $account + ['selected' => $a?->id],
            'counts' => ['new' => count($overlap['new']), 'same' => count($overlap['same']), 'maybe' => count($overlap['maybe']),
                'ungrounded' => count(array_filter($lines, fn ($l) => ! $l->grounded)), 'missing' => count($overlap['missing']), 'locked' => $locked, 'held' => $overlap['held']],
            'lines' => array_map(fn (StatementLine $l, int $i) => ['index' => $i, 'date' => $l->date->format('Y-m-d'), 'description' => $l->description(),
                'amount_pence' => $l->amountPence, 'balance_pence' => $l->balancePence, 'page' => $l->page, 'posted' => $l->postedDate?->format('Y-m-d'),
                'state' => $l->grounded ? ($state[$i]['state'] ?? 'new') : 'ungrounded', 'note' => $l->note, 'match' => $state[$i]['match'] ?? null,
                // Money in or out, where the text couldn't tell: your choice (kept through re-reads), and Expend's
                // suggestion where the balances settle it.
                'key' => $keys[$i], 'unsure' => $l->grounded && $l->note === StatementReads::UNSURE,
                'direction' => $l->grounded ? ($directions[$keys[$i]] ?? null) : null, 'suggest' => $suggest[$i] ?? null], $lines, array_keys($lines)),
            'missing' => array_values(array_filter(array_map($match, $overlap['missing']))),
            'plan_hash' => self::planHash($r, $a, $overlap),
            'cost_usd' => $r->cost_usd,
            'warnings' => $warnings['words'], 'same_bank' => $warnings['same_bank'], 'elsewhere' => $warnings['elsewhere'],
            'unsure' => count(array_filter($lines, fn (StatementLine $l) => $l->grounded && $l->note === StatementReads::UNSURE)),
            'covered' => $r->covered_at ? ['at' => $r->covered_at->format('Y-m-d'), 'account' => $r->coveredAccount?->name] : null,
        ];
    }

    /**
     * Is this the right account? Your other accounts at the statement's bank (a line already in one of them isn't
     * checked against the account chosen), and how many of its lines are already in another of your accounts. Only
     * ever a warning: Import stays yours to press.
     *
     * @param  list<StatementLine>  $lines
     * @param  list<array{id:int, name:string}>  $list  the accounts it can go into (StatementAccount::candidates)
     * @return array{words:list<string>, same_bank:list<array{id:int, name:string}>, elsewhere:list<array{account_id:int, name:string, count:int}>}
     */
    private static function warnings(StatementRead $r, ?Account $a, array $lines, array $list): array
    {
        $words = [];
        if (StatementAccount::kindInDoubt($r)) {
            $words[] = $r->isCard()
                ? 'It has a bank’s sort code, but reads like a card statement. Check it’s a card statement before you import it.'
                : 'It reads like a card statement, but has a bank’s sort code. Check it’s a bank statement, or press This is a card statement.';
        }
        $same = StatementAccount::sameBank($r);
        $others = $same->reject(fn (Account $o) => $o->id === $a?->id)->values();
        if ($a && $others->isNotEmpty()) {
            $words[] = 'You already have '.StatementAccount::names($others).'. Lines already there won’t be checked against this account.';
        }
        $names = array_column($list, 'name', 'id');
        if ($a) {
            unset($names[$a->id]);
        }
        $elsewhere = [];
        foreach (SourceOverlap::sameIn(array_keys($names), $lines, $r->period_start?->toImmutable(), $r->period_end?->toImmutable()) as $id => $n) {
            $elsewhere[] = ['account_id' => $id, 'name' => $names[$id], 'count' => $n];
            $words[] = ($n === 1 ? '1 of these lines is' : "{$n} of these lines are").' already in '.$names[$id].'.'
                .($a ? ' Is this the right account?' : ' This may be its statement.');
        }

        return ['words' => $words, 'same_bank' => $same->map(fn (Account $o) => ['id' => $o->id, 'name' => $o->name])->all(), 'elsewhere' => $elsewhere];
    }

    /**
     * "Everything's already in Expend": every line of the statement is in the account already (or is a "maybe" you
     * left unticked), so there's nothing to import. Only for a statement that adds up with every line found in its text. It leaves the waiting list and the to-do list, and isn't read again
     * on its own; Not done after all (uncover) puts it back. Refused when there are new lines to import now, or the
     * page is out of date.
     */
    public function cover(StatementRead $r, Account $a, string $planHash): StatementRead
    {
        if ($refusal = StatementAccount::refusal($a, $r)) {
            throw new RuntimeException($refusal);
        }

        return DB::transaction(function () use ($r, $a, $planHash) {
            $r = StatementRead::query()->whereKey($r->id)->lockForUpdate()->firstOrFail();
            if (ImportBatch::query()->where('document_id', $r->document_id)->whereIn('status', StatementReads::LIVE_IMPORT)->exists()) {
                throw new RuntimeException(self::ALREADY);
            }
            if ($r->covered_at !== null) {
                return $r;
            }
            if ($r->dismissed_at !== null || ! in_array($r->status, ['read', 'partial'], true)) {
                throw new RuntimeException('Expend hasn’t read this statement’s lines yet, so it can’t say they’re all in Expend.');
            }
            $lines = self::lines($r);
            // Only a statement that checks out: a line not found in its text was never checked against Expend, and one
            // that doesn't add up may have lines missing.
            if ($n = count(array_filter($lines, fn (StatementLine $l) => ! $l->grounded))) {
                throw new RuntimeException(($n === 1 ? '1 line' : "{$n} lines").' couldn’t be checked against the statement’s text, so Expend can’t say it’s all in. Read it again, or check '.($n === 1 ? 'it' : 'them').' yourself.');
            }
            if ($r->check_status !== 'passed') {
                throw new RuntimeException('This statement doesn’t add up, so Expend can’t say it’s all in. Some lines may be missing: check it first.');
            }
            $overlap = SourceOverlap::match($a, $lines, $r->period_start?->toImmutable(), $r->period_end?->toImmutable());
            if (! hash_equals(self::planHash($r, $a, $overlap), $planHash)) {
                throw new RuntimeException('Something changed since this page loaded, so nothing was marked. Check it again.');
            }
            if ($n = count($overlap['new'])) {
                throw new RuntimeException(($n === 1 ? '1 line on this statement isn’t' : "{$n} lines on this statement aren’t").' in Expend yet, so it isn’t done. Import '.($n === 1 ? 'it' : 'them').' instead.');
            }
            if ($r->account_id !== $a->id) {
                StatementAccount::choose($r, $a, false);
            }
            $r->update(['covered_at' => now(), 'covered_account_id' => $a->id]);
            AuditLog::record('statement.covered', $r, ['covered_at' => null, 'covered_account_id' => null],
                ['covered_at' => $r->covered_at->toIso8601String(), 'covered_account_id' => $a->id, 'account' => $a->name, 'same' => count($overlap['same']), 'maybe' => count($overlap['maybe'])],
                'You said everything on it is already in Expend', 'you');

            return $r->fresh();
        });
    }

    /** "Not done after all": back on the waiting list, to import or check again. */
    public static function uncover(StatementRead $r, string $reason = 'You said it isn’t done after all'): StatementRead
    {
        return DB::transaction(function () use ($r, $reason) {
            $r = StatementRead::query()->whereKey($r->id)->lockForUpdate()->firstOrFail();
            if ($r->covered_at === null) {
                return $r;
            }
            $before = ['covered_at' => $r->covered_at->toIso8601String(), 'covered_account_id' => $r->covered_account_id];
            $r->update(['covered_at' => null, 'covered_account_id' => null]);
            AuditLog::record('statement.uncovered', $r, $before, ['covered_at' => null, 'covered_account_id' => null], $reason, 'you');

            return $r->fresh();
        });
    }

    /** Where a line already in Expend came from, in words: its file, or the bank's feed. */
    private static function source(BankTransaction $tx): string
    {
        $file = (string) $tx->batch?->original_filename;

        return match (true) {
            $file === '' => 'Expend',
            str_starts_with(mb_strtolower($file), 'starling') && ! str_contains($file, '.') => 'Starling',
            default => $file,
        };
    }

    private static function planHash(StatementRead $r, ?Account $a, array $overlap): string
    {
        return sha1(implode('|', [$r->updated_at?->format('Y-m-d H:i:s.u'), $a?->id, json_encode($overlap['new']), json_encode(array_column($overlap['same'], 'row')),
            json_encode(array_column($overlap['maybe'], 'row'))]));
    }

    private function lockedCount(array $lines, array $indexes): int
    {
        $locked = TaxYear::query()->whereNotNull('locked_at')->pluck('label')->all();

        return $locked ? count(array_filter($indexes, fn ($i) => in_array(UkTaxYear::fromDate($lines[$i]->date)->label(), $locked, true))) : 0;
    }

    /**
     * Import the statement's new lines (and the "maybe" lines you ticked) into the account, on your press.
     *
     * @param  list<int>  $include  the indexes of "maybe" lines to import too
     */
    public function commit(StatementRead $r, Account $a, array $include, string $planHash): ImportBatch
    {
        if ($refusal = StatementAccount::refusal($a, $r)) {
            throw new RuntimeException($refusal);
        }
        $batch = DB::transaction(function () use ($r, $a, $include, $planHash) {
            $r = StatementRead::query()->whereKey($r->id)->lockForUpdate()->firstOrFail();
            $doc = $r->document;
            if (ImportBatch::query()->where('document_id', $r->document_id)->whereIn('status', ['committed', 'quarantined'])->exists()) {
                throw new RuntimeException(self::ALREADY);
            }
            if (! in_array($r->status, ['read', 'partial'], true)) {
                throw new RuntimeException('Expend hasn’t read this statement’s lines yet, so there’s nothing to import.');
            }
            if ($r->covered_at !== null) {
                throw new RuntimeException('You marked this statement as already in Expend. Press Not done after all first, then import it.');
            }
            $lines = self::lines($r);
            $overlap = SourceOverlap::match($a, $lines, $r->period_start?->toImmutable(), $r->period_end?->toImmutable());
            if (! hash_equals(self::planHash($r, $a, $overlap), $planHash)) {
                throw new RuntimeException(self::CHANGED);
            }
            $maybe = array_column($overlap['maybe'], 'row');
            $chosen = array_values(array_intersect($maybe, array_map('intval', $include)));
            $take = array_values(array_unique(array_merge($overlap['new'], $chosen)));
            sort($take);
            if ($locked = $this->lockedCount($lines, $take)) {
                throw new RuntimeException(($locked === 1 ? '1 line falls' : "{$locked} lines fall").' in a locked tax year. Unlock it first, or leave this statement.');
            }
            if ($r->account_id !== $a->id) {
                StatementAccount::choose($r, $a, false);
            }

            $read = $r->method === 'ai' ? 'ai' : 'text';
            // A card line printed with two dates went through on the second: posted then, made on the first.
            $rows = array_map(fn (int $i) => new NormalizedRow(
                postedOn: $lines[$i]->postedOn(), transactionOn: $lines[$i]->postedOn()->isSameDay($lines[$i]->date) ? null : $lines[$i]->date, description: $lines[$i]->description(), counterparty: null, reference: null,
                amountPence: $lines[$i]->amountPence, balanceAfterPence: $lines[$i]->balancePence, originalAmountMinor: null, originalCurrency: null, bankCategory: null,
                raw: ['source' => 'pdf', 'document_id' => $doc->id, 'page' => $lines[$i]->page, 'text' => $lines[$i]->text, 'read_by' => $read],
                line: $i + 1,
            ), $take);
            $check = ['status' => $r->check_status === 'passed' ? 'passed' : 'failed',
                'notes' => $r->check_status === 'passed' ? null : ($r->check_notes ?: 'Expend couldn’t check this statement adds up.')];
            $first = $r->period_start?->format('Y-m-d') ?? ($rows ? min(array_map(fn ($row) => ($row->transactionOn ?? $row->postedOn)->format('Y-m-d'), $rows)) : null);
            $last = $r->period_end?->format('Y-m-d') ?? ($rows ? max(array_map(fn ($row) => $row->postedOn->format('Y-m-d'), $rows)) : null);
            $skipped = count($overlap['same']) + count($maybe) - count($chosen);

            return $this->importer->store($a, $rows, Storage::disk('local')->path($doc->stored_path), $doc->original_name, null, $check, $first, $last, $doc->id, $skipped);
        });

        if ($batch->status !== 'quarantined') {
            $this->importer->afterImport($batch);
            self::balances($r->fresh(), $a, $batch);
        }
        Importer::requestCheck([$batch]);

        return $batch;
    }

    /**
     * The statement's opening and closing balances, for checking the account (Reconciler), where it added up. Each is
     * kept with its import, so undoing the import takes them away (Importer::revert) and restoring it adds them again.
     *
     * A card's are what you owe (positive owed, negative in credit), the convention Reconciler checks a card's
     * statement balances in (the change between two is what was spent less what was paid in between) and the one a
     * card statement's read keeps them in, so they're stored as read. A bank's are its balance, as read.
     */
    public static function balances(StatementRead $r, Account $a, ImportBatch $batch): void
    {
        if ($r->check_status !== 'passed' || ! $r->period_start || ! $r->period_end || $r->isCard() !== $a->isCard()) {
            return;
        }
        $name = $r->document?->original_name;
        foreach ([[$r->period_start->subDay()->format('Y-m-d'), $r->opening_pence], [$r->period_end->format('Y-m-d'), $r->closing_pence]] as [$asOf, $pence]) {
            if ($pence === null || StatementBalance::query()->where('account_id', $a->id)->whereDate('as_of', $asOf)->exists()) {
                continue;
            }
            $b = StatementBalance::query()->create(['account_id' => $a->id, 'import_batch_id' => $batch->id, 'as_of' => $asOf, 'balance_pence' => $pence, 'note' => 'From statement '.$name]);
            AuditLog::record('account.balance_added', $a, null, ['as_of' => $asOf, 'balance_pence' => (int) $b->balance_pence, 'note' => $b->note], 'From statement '.$name, 'system');
        }
    }
}
