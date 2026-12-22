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
        $refusal = $a ? StatementAccount::refusal($a) : null;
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

        return [
            'ok' => in_array($r->status, ['read', 'partial'], true) && $lines !== [] && ! $refusal,
            'status' => $r->status, 'error' => $r->error, 'refusal' => $refusal,
            'bank' => $r->bank, 'last4' => $r->account_last4, 'sort_code' => $r->sort_code,
            'period' => ['start' => $r->period_start?->format('Y-m-d'), 'end' => $r->period_end?->format('Y-m-d')],
            'method' => $r->method, 'opening' => $r->opening_pence, 'closing' => $r->closing_pence, 'check' => $check,
            'account' => $account + ['selected' => $a?->id],
            'counts' => ['new' => count($overlap['new']), 'same' => count($overlap['same']), 'maybe' => count($overlap['maybe']),
                'ungrounded' => count(array_filter($lines, fn ($l) => ! $l->grounded)), 'missing' => count($overlap['missing']), 'locked' => $locked, 'held' => $overlap['held']],
            'lines' => array_map(fn (StatementLine $l, int $i) => ['index' => $i, 'date' => $l->date->format('Y-m-d'), 'description' => $l->description(),
                'amount_pence' => $l->amountPence, 'balance_pence' => $l->balancePence, 'page' => $l->page,
                'state' => $l->grounded ? ($state[$i]['state'] ?? 'new') : 'ungrounded', 'note' => $l->note, 'match' => $state[$i]['match'] ?? null], $lines, array_keys($lines)),
            'missing' => array_values(array_filter(array_map($match, $overlap['missing']))),
            'plan_hash' => self::planHash($r, $a, $overlap),
            'cost_usd' => $r->cost_usd,
        ];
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
        if ($refusal = StatementAccount::refusal($a)) {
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
            $rows = array_map(fn (int $i) => new NormalizedRow(
                postedOn: $lines[$i]->date, transactionOn: null, description: $lines[$i]->description(), counterparty: null, reference: null,
                amountPence: $lines[$i]->amountPence, balanceAfterPence: $lines[$i]->balancePence, originalAmountMinor: null, originalCurrency: null, bankCategory: null,
                raw: ['source' => 'pdf', 'document_id' => $doc->id, 'page' => $lines[$i]->page, 'text' => $lines[$i]->text, 'read_by' => $read],
                line: $i + 1,
            ), $take);
            $check = ['status' => $r->check_status === 'passed' ? 'passed' : 'failed',
                'notes' => $r->check_status === 'passed' ? null : ($r->check_notes ?: 'Expend couldn’t check this statement adds up.')];
            $first = $r->period_start?->format('Y-m-d') ?? ($rows ? min(array_map(fn ($row) => $row->postedOn->format('Y-m-d'), $rows)) : null);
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
     */
    public static function balances(StatementRead $r, Account $a, ImportBatch $batch): void
    {
        if ($r->check_status !== 'passed' || ! $r->period_start || ! $r->period_end) {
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
