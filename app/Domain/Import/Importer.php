<?php

namespace App\Domain\Import;

use App\Domain\Audit\AuditLog;
use App\Domain\Intel\AuditContext;
use App\Domain\Intel\Cycle\CycleRunner;
use App\Domain\Ledger\AllocationWriter;
use App\Domain\Matching\MerchantKey;
use App\Domain\Matching\Suggester;
use App\Domain\Matching\TransferPairer;
use App\Domain\Quick\ReceiptAttacher;
use App\Domain\Statements\SourceOverlap;
use App\Domain\Statements\StatementImport;
use App\Models\Account;
use App\Models\Allocation;
use App\Models\BankTransaction;
use App\Models\ImportBatch;
use App\Models\StatementBalance;
use App\Models\TaxYear;
use App\Support\UkTaxYear;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class Importer
{
    public function __construct(private Suggester $suggester, private TransferPairer $pairer, private AllocationWriter $writer) {}

    /**
     * Read a file with a profile and report what importing it would do, without changing anything.
     *
     * @return array{rows:list<NormalizedRow>, errors:list<string>, new:int, duplicates:int, balance:array, first:?string, last:?string, sample:list<array>}
     */
    public function preview(Account $account, string $path, ImportProfile $profile, bool $includeNearPdf = false): array
    {
        $csv = CsvReader::read($path);
        $problems = $profile->problems($csv['headers']);
        if ($problems) {
            throw new RuntimeException(implode(' ', $problems));
        }

        ['rows' => $rows, 'errors' => $errors] = RowNormalizer::normalize($profile, $csv['rows']);
        $plan = $this->plan($account, $rows, skipNearPdf: ! $includeNearPdf);
        $dates = array_map(fn (NormalizedRow $r) => $r->effectiveDate()->format('Y-m-d'), $rows);
        $errors = array_merge($errors, $plan['locked'] ? ["{$plan['locked']} rows fall in a locked tax year (".implode(', ', $plan['locked_years']).'). Unlock it first, or import a file without those dates.'] : []);
        sort($dates);

        return [
            'rows' => $rows,
            'errors' => $errors,
            'new' => count($plan['new']),
            'duplicates' => $plan['duplicates'],
            'locked' => $plan['locked'],
            // Lines like a line already imported from a PDF statement, a day or a few apart: skipped unless you tick them.
            'near_pdf' => count($plan['near']),
            'near_pdf_rows' => array_map(fn (array $n) => [
                'date' => $n['row']->effectiveDate()->format('Y-m-d'), 'description' => $n['row']->description, 'amount_pence' => $n['row']->amountPence,
                'pdf_date' => $n['day'],
            ], array_slice($plan['near'], 0, 20)),
            'balance' => BalanceCheck::run($rows),
            'first' => $dates[0] ?? null,
            'last' => $dates ? end($dates) : null,
            'sample' => array_map(fn (NormalizedRow $r) => [
                'date' => $r->effectiveDate()->format('Y-m-d'),
                'description' => $r->description,
                'amount_pence' => $r->amountPence,
                'balance_pence' => $r->balanceAfterPence,
                'currency' => $r->originalCurrency,
                'original_minor' => $r->originalAmountMinor,
                'duplicate' => ! in_array($r, $plan['new'], true),
            ], array_slice($rows, 0, 12)),
        ];
    }

    /**
     * @param  bool  $includeNearPdf  import too the lines like a PDF statement's line a few days apart (your tick);
     *                                otherwise they're skipped as the same payment
     */
    public function commit(Account $account, string $path, string $originalName, ImportProfile $profile, bool $includeNearPdf = false): ImportBatch
    {
        $preview = $this->preview($account, $path, $profile, $includeNearPdf);
        if ($preview['errors']) {
            throw new RuntimeException('Fix these rows first: '.implode(' ', array_slice($preview['errors'], 0, 5)));
        }
        $batch = $this->store($account, $preview['rows'], $path, $originalName, $profile->toArray(), $preview['balance'], $preview['first'], $preview['last'],
            skipNearPdf: ! $includeNearPdf);
        if ($batch->status !== 'quarantined') {
            $this->afterImport($batch);
        }

        return $batch;
    }

    /**
     * Save normalised rows from a file into one account as one batch (new rows only). A statement whose running
     * balance doesn't add up is held back: its rows are kept but count nowhere until you accept it (with a reason)
     * or discard it.
     *
     * A PDF statement (StatementImport) passes no profile, so the account's saved CSV layout is left as it is, and its
     * document: the lines it already matched in Expend from another source ($matchedElsewhere) count as duplicates.
     *
     * With $skipNearPdf (a CSV you previewed), a row like a PDF statement's line a few days apart is skipped too, as
     * the preview said; a sync or other import without a preview imports it.
     *
     * @param  list<NormalizedRow>  $rows
     */
    public function store(Account $account, array $rows, string $path, string $originalName, ?array $profile, array $balance, ?string $first, ?string $last, ?int $documentId = null, int $matchedElsewhere = 0, bool $skipNearPdf = false): ImportBatch
    {
        $sha = hash_file('sha256', $path);
        $stored = 'imports/'.$sha.(strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) === 'pdf' ? '.pdf' : '.csv');
        Storage::disk('local')->put($stored, file_get_contents($path));
        $quarantine = $balance['status'] === 'failed';

        return DB::transaction(function () use ($account, $rows, $sha, $stored, $originalName, $profile, $quarantine, $balance, $first, $last, $documentId, $matchedElsewhere, $skipNearPdf) {
            // A PDF's lines were matched against every source already (SourceOverlap); anything else is also checked
            // against lines imported from a PDF statement.
            $plan = $this->plan($account, $rows, againstPdf: $documentId === null, skipNearPdf: $skipNearPdf);

            $batch = ImportBatch::create([
                'account_id' => $account->id,
                'document_id' => $documentId,
                'source' => $documentId !== null ? 'pdf' : null,
                'original_filename' => $originalName,
                'file_sha256' => $sha,
                'stored_path' => $stored,
                'row_count' => count($rows) + $matchedElsewhere,
                'imported_count' => count($plan['new']),
                'duplicate_count' => $plan['duplicates'] + count($plan['near']) + $matchedElsewhere,
                'first_date' => $first,
                'last_date' => $last,
                'balance_check' => $balance['status'],
                'balance_check_notes' => $balance['notes'],
                'status' => $quarantine ? 'quarantined' : 'committed',
            ]);

            foreach ($plan['new'] as $index => $row) {
                BankTransaction::create([
                    'account_id' => $account->id,
                    'import_batch_id' => $batch->id,
                    'posted_on' => $row->postedOn,
                    'transaction_on' => $row->transactionOn,
                    'tax_year' => UkTaxYear::fromDate($row->effectiveDate())->label(),
                    'description' => $row->description,
                    'counterparty' => $row->counterparty,
                    'reference' => $row->reference,
                    'merchant_key' => MerchantKey::from($row->description, $row->counterparty),
                    'amount_pence' => $row->amountPence,
                    'balance_after_pence' => $row->balanceAfterPence,
                    'original_amount_minor' => $row->originalAmountMinor,
                    'original_currency' => $row->originalCurrency,
                    'balance_after_minor' => $row->nativeAmountMinor !== null ? $row->nativeBalanceMinor : null,
                    'fx_units_per_gbp' => $row->fxUnitsPerGbp,
                    'fx_rate_date' => $row->fxRateDate,
                    'fx_source' => $row->fxSource,
                    'fee_minor' => $row->feeMinor,
                    // The currency the shop charged, where it isn't the account's own ($90.00 paid from a euro account).
                    'merchant_amount_minor' => $row->merchantAmountMinor,
                    'merchant_currency' => $row->merchantCurrency,
                    'bank_category' => $row->bankCategory,
                    'raw' => $row->raw,
                    ...self::details($row),
                    'fingerprint' => $row->fingerprint($account->id),
                    'occurrence' => $plan['occurrences'][$index],
                    'state' => $quarantine ? 'quarantined' : 'active',
                    'live' => $quarantine ? null : true,
                ]);
            }

            if ($profile !== null) {
                $account->forceFill(['import_profile' => $profile])->save();
            }

            AuditLog::record($quarantine ? 'import.quarantined' : 'import.committed', $batch, null, [
                'account' => $account->name, 'file' => $originalName, 'imported' => count($plan['new']),
                'duplicates' => $plan['duplicates'] + count($plan['near']) + $matchedElsewhere, 'balance_check' => $balance['status'],
            ] + ($plan['near'] ? ['like_pdf_lines_skipped' => count($plan['near'])] : []) + ($documentId !== null ? ['source' => 'pdf', 'document_id' => $documentId, 'matched_elsewhere' => $matchedElsewhere] : []));

            return $batch;
        });
    }

    /**
     * What happens after an import, in this order, so nothing overrides what should win:
     *  1. your rules and the specific matchers (an invoice of the same amount, HMRC, travel): what you've told it, and
     *     what it can tell for sure;
     *  2. money moving between your accounts where both sides are imported, never over 1;
     *  3. guesses from your past decisions and common merchants, for what's still undecided;
     *  4. lines that are your own money moving even though the other side isn't imported.
     */
    public function afterImport(ImportBatch ...$batches): void
    {
        $ids = array_map(fn (ImportBatch $b) => $b->id, $batches);
        $rows = fn () => BankTransaction::query()->whereIn('import_batch_id', $ids ?: [0])->orderBy('id')->get();
        $this->suggester->suggestFor($rows(), guess: false);
        $this->pairer->pairAll($ids);
        // Business-card receipts from your phone waiting for these lines (a transfer is never one): before the guesses,
        // so your receipt's choices are what the line offers.
        AuditContext::with('matcher', fn () => app(ReceiptAttacher::class)->forLines($rows()));
        $this->suggester->suggestFor($rows(), match: false);
        $this->pairer->suggestOneSided(batchIds: $ids);
    }

    /**
     * Accept a held statement anyway, with your reason. Rows that have since been imported from another
     * statement are left reversed rather than duplicated.
     */
    public function accept(ImportBatch $batch, string $reason): int
    {
        $this->assertStatus($batch, 'quarantined');
        $rows = $this->rows($batch, 'quarantined');
        $this->assertUnlocked($rows);

        $activated = DB::transaction(function () use ($batch, $rows, $reason) {
            $activated = 0;
            // A PDF statement's lines may have come in from another source while it was held (a Starling sync, a CSV),
            // and a CSV's or sync's lines from a PDF statement: the same payments under other words, so they're left
            // reversed rather than doubled.
            $elsewhere = $this->otherSourcePartners($batch, $rows);
            foreach ($rows as $tx) {
                $taken = isset($elsewhere[$tx->id])
                    || BankTransaction::query()->where('account_id', $tx->account_id)->where('fingerprint', $tx->fingerprint)->where('occurrence', $tx->occurrence)->exists();
                $tx->forceFill($taken ? ['state' => 'reversed', 'live' => null] : ['state' => 'active', 'live' => true])->saveQuietly();
                $activated += $taken ? 0 : 1;
            }
            $batch->update(['status' => 'committed', 'imported_count' => $activated, 'review_note' => 'Accepted despite the balance check: '.$reason]);
            AuditLog::record('import.accepted', $batch, ['status' => 'quarantined'], ['status' => 'committed', 'activated' => $activated], $reason);

            return $activated;
        });
        $this->suggestHeldExchanges($batch);
        $this->afterImport($batch);

        return $activated;
    }

    /**
     * Lines of this import that are the same payment as a line now counting from the other kind of source: for a PDF
     * statement's import, any other import's line (pdfPartners); for a CSV, sync or Revolut import, a PDF statement's
     * line with the same amount on the same day. Each counting line pairs with one of these.
     *
     * @param  Collection<int, BankTransaction>  $rows
     * @return array<int, true> the ids of this import's lines that are already counting from elsewhere
     */
    private function otherSourcePartners(ImportBatch $batch, $rows): array
    {
        if ($batch->source === 'pdf') {
            return $this->pdfPartners($batch, $rows);
        }
        $account = Account::query()->find($batch->account_id);
        $pdfLines = $account ? self::pdfLines($account) : [];
        $paired = [];
        foreach ($pdfLines ? $rows : [] as $tx) {
            if (self::takePdf($pdfLines, (int) $tx->amount_pence, array_filter([$tx->posted_on?->format('Y-m-d'), $tx->transaction_on?->format('Y-m-d')]))) {
                $paired[$tx->id] = true;
            }
        }

        return $paired;
    }

    /**
     * Held lines of a PDF statement that are the same payment as a line now counting from another import: the same
     * account, amount and day (as posted, or as made). Each counting line pairs with one held line.
     *
     * @param  Collection<int, BankTransaction>  $rows
     * @return array<int, true> the held lines' ids
     */
    private function pdfPartners(ImportBatch $batch, $rows): array
    {
        if ($rows->isEmpty()) {
            return [];
        }
        $from = min($rows->min('posted_on'), $rows->min(fn ($tx) => $tx->transaction_on ?? $tx->posted_on))->format('Y-m-d');
        $to = $rows->max('posted_on')->format('Y-m-d');
        $active = BankTransaction::query()->where('account_id', $batch->account_id)->where('import_batch_id', '!=', $batch->id)
            ->where(fn ($q) => $q->whereBetween('posted_on', [$from, $to])->orWhereBetween('transaction_on', [$from, $to]))
            ->orderBy('id')->get(['id', 'posted_on', 'transaction_on', 'amount_pence']);
        $used = [];
        $paired = [];
        foreach ($rows as $tx) {
            // A card line from a statement printing two dates is matched on either.
            $days = array_filter([$tx->posted_on->format('Y-m-d'), $tx->transaction_on?->format('Y-m-d')]);
            foreach ($active as $other) {
                if (isset($used[$other->id]) || (int) $other->amount_pence !== (int) $tx->amount_pence) {
                    continue;
                }
                if (in_array($other->posted_on?->format('Y-m-d'), $days, true) || in_array($other->transaction_on?->format('Y-m-d'), $days, true)) {
                    $used[$other->id] = true;
                    $paired[$tx->id] = true;
                    break;
                }
            }
        }

        return $paired;
    }

    /**
     * A currency exchange whose sides were paired while one was held (RevolutImport links them, but only suggests
     * what's active): now both sides count, suggested as the exchange, before anything else guesses at them.
     */
    private function suggestHeldExchanges(ImportBatch $batch): void
    {
        $done = [];
        $legs = BankTransaction::query()->where('import_batch_id', $batch->id)->whereNotNull('transfer_pair_id')->whereDoesntHave('allocations')->orderBy('id')->get();
        foreach ($legs as $tx) {
            $partner = BankTransaction::query()->find($tx->transfer_pair_id);
            if (! $partner || $partner->transfer_pair_id !== $tx->id || isset($done[$tx->id]) || ! self::isExchange($tx) || ! self::isExchange($partner)) {
                continue;
            }
            $done[$tx->id] = $done[$partner->id] = true;
            [$out, $in] = $tx->amount_pence < 0 ? [$tx, $partner] : [$partner, $tx];
            app(RevolutImport::class)->suggestExchange($out, $in, RevolutImport::exchangeFee($out, $in));
        }
    }

    private static function isExchange(BankTransaction $tx): bool
    {
        return (bool) preg_match('/^\s*exchange\s*$/i', (string) ($tx->raw['Type'] ?? $tx->raw['type'] ?? ''));
    }

    /**
     * Discard a held statement. Its rows are kept, reversed, for the record. Lines in other statements paired with
     * them (the other side of a currency exchange) are freed, so a corrected statement can pair them again, and a
     * suggestion that rested on the pair is taken back for you to decide.
     */
    public function discard(ImportBatch $batch, string $reason): void
    {
        $this->assertStatus($batch, 'quarantined');
        $freed = DB::transaction(function () use ($batch, $reason) {
            $ids = BankTransaction::withoutGlobalScope('active')->where('import_batch_id', $batch->id)->where('state', 'quarantined')->pluck('id');
            $partners = BankTransaction::query()->whereIn('transfer_pair_id', $ids->all() ?: [0])->with('allocations')->get();
            foreach ($partners as $partner) {
                $was = $partner->transfer_pair_id;
                $partner->forceFill(['transfer_pair_id' => null])->saveQuietly();
                AuditLog::record('transfer.unpaired', $partner, ['transfer_pair_id' => $was], ['transfer_pair_id' => null], 'Its other side was in a statement you discarded', 'matcher');
                $pairOnly = $partner->allocations->isNotEmpty() && $partner->allocations->every(fn (Allocation $a) => $a->decided_by === 'matcher' && ! $a->is_manual
                    && $a->confirmed_at === null && str_contains((string) $a->reason, 'between your own pockets'));
                if ($pairOnly && ! $this->isLocked($partner)) {
                    $this->writer->clear($partner, 'Its other side was in a statement you discarded, so it’s back for you to decide', 'matcher');
                }
            }
            $count = BankTransaction::withoutGlobalScope('active')->whereIn('id', $ids->all() ?: [0])->update(['state' => 'reversed', 'live' => null]);
            $batch->update(['status' => 'discarded', 'review_note' => $reason]);
            AuditLog::record('import.discarded', $batch, ['status' => 'quarantined'], ['status' => 'discarded', 'rows_kept_reversed' => $count], $reason);

            return $partners->pluck('import_batch_id')->unique()->values()->all();
        });
        if ($freed) {
            // Still your own money moving (an exchange between your pockets), even with its other side gone.
            app(TransferPairer::class)->suggestOneSided(batchIds: $freed);
        }
    }

    private function isLocked(BankTransaction $tx): bool
    {
        return TaxYear::query()->where('label', $this->writer->taxYearOf($tx))->whereNotNull('locked_at')->exists();
    }

    /** Bring an undone import back: its rows and your decisions on them, except rows imported again since. */
    public function restore(ImportBatch $batch, string $reason): int
    {
        $this->assertStatus($batch, 'reverted');
        $rows = $this->rows($batch, 'reversed');
        $this->assertUnlocked($rows);

        $this->leftOut = 0;
        $restored = DB::transaction(function () use ($batch, $rows, $reason) {
            $restored = 0;
            // Imported since from the other kind of source (a PDF statement for a CSV, a CSV or sync for a PDF), under
            // other words: that copy stays, and this one stays undone.
            $elsewhere = $this->otherSourcePartners($batch, $rows);
            foreach ($rows as $tx) {
                if (isset($elsewhere[$tx->id])
                    || BankTransaction::query()->where('account_id', $tx->account_id)->where('fingerprint', $tx->fingerprint)->where('occurrence', $tx->occurrence)->exists()) {
                    $this->leftOut++;

                    continue; // imported again from another statement since: that copy stays
                }
                // Re-pair a card bill or transfer with the same partner, if it's still free; otherwise the pairer looks
                // again. A currency exchange's sides differ by its fee (or by the rate a side was converted at), so
                // they're known as the two sides of one exchange instead.
                $partner = $tx->transfer_pair_id ? BankTransaction::query()->find($tx->transfer_pair_id) : null;
                $repair = $partner && $partner->transfer_pair_id === null
                    && ($partner->amount_pence === -$tx->amount_pence || self::sameExchange($tx, $partner));
                $tx->forceFill(['state' => 'active', 'live' => true, 'transfer_pair_id' => $repair ? $partner->id : null])->saveQuietly();
                if ($repair) {
                    $partner->forceFill(['transfer_pair_id' => $tx->id])->saveQuietly();
                }
                Allocation::withoutGlobalScope('not_voided')->where('bank_transaction_id', $tx->id)->whereNotNull('voided_at')->update(['voided_at' => null]);
                $restored++;
            }
            app(TransferPairer::class)->pairAll([$batch->id]);
            $batch->update(['status' => 'committed', 'review_note' => 'Restored: '.$reason]);
            AuditLog::record('import.restored', $batch, ['status' => 'reverted'], ['status' => 'committed', 'restored' => $restored, 'left_out' => $this->leftOut], $reason);

            return $restored;
        });
        // A PDF statement's balances, taken away when it was undone, are back with it.
        if ($batch->source === 'pdf' && ($read = $batch->document?->statementRead) && ($account = Account::query()->find($batch->account_id))) {
            StatementImport::balances($read, $account, $batch);
            // Imported again, so no longer one you marked as already all in Expend (never both at once).
            if ($read->covered_at !== null) {
                StatementImport::uncover($read, 'The import was brought back');
            }
        }

        return $restored;
    }

    /** How many lines the last restore left undone, because they're in Expend from another import since. */
    public int $leftOut = 0;

    /** The two sides of one currency exchange: both exchanges, the same start time or Revolut ID, moving opposite ways. */
    private static function sameExchange(BankTransaction $a, BankTransaction $b): bool
    {
        if (! self::isExchange($a) || ! self::isExchange($b) || ($a->amount_pence < 0) === ($b->amount_pence < 0) || $a->account_id === $b->account_id) {
            return false;
        }
        foreach (['Started Date', 'ID'] as $key) {
            if (($a->raw[$key] ?? '') !== '' && ($a->raw[$key] ?? null) === ($b->raw[$key] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /** @return Collection<int, BankTransaction> */
    private function rows(ImportBatch $batch, string $state)
    {
        return BankTransaction::withoutGlobalScope('active')->where('import_batch_id', $batch->id)->where('state', $state)->orderBy('id')->get();
    }

    /**
     * Refused in words when the import isn't where the press expects it (decided already, in another tab or a moment
     * ago): where it is now, and nothing is changed.
     */
    private function assertStatus(ImportBatch $batch, string $status): void
    {
        if ($batch->status !== $status) {
            $now = match ($batch->status) {
                'reverted' => 'has already been undone',
                'discarded' => 'has already been discarded',
                'quarantined' => 'is still held for its balance check',
                'committed' => 'already counts',
                default => 'has changed since the page loaded',
            };
            throw new RuntimeException("This import {$now}, so that can’t be done. Reload the page to see how it stands now.");
        }
    }

    private function assertUnlocked($rows): void
    {
        $locked = TaxYear::query()->whereNotNull('locked_at')->pluck('label');
        $touched = $rows->pluck('tax_year')->unique()->intersect($locked);
        if ($touched->isNotEmpty()) {
            throw new RuntimeException('This import includes transactions in a locked tax year ('.$touched->implode(', ').'). Unlock it first.');
        }
    }

    /**
     * Undo an import. Nothing is deleted: its transactions are reversed and your decisions on them voided, so
     * they count nowhere but stay on record, and the import can be restored.
     */
    public function revert(ImportBatch $batch, string $reason): void
    {
        $this->assertStatus($batch, 'committed');
        $lockedYears = TaxYear::query()->whereNotNull('locked_at')->pluck('label');
        $touched = $batch->transactions()->whereIn('tax_year', $lockedYears)->distinct()->pluck('tax_year');
        if ($touched->isNotEmpty()) {
            throw new RuntimeException('This import includes transactions in a locked tax year ('.$touched->implode(', ').'). Unlock it first.');
        }

        DB::transaction(function () use ($batch, $reason) {
            $ids = $batch->transactions()->pluck('id');
            $confirmed = Allocation::query()->whereIn('bank_transaction_id', $ids)->whereNotNull('confirmed_at')->count();
            BankTransaction::withoutGlobalScope('active')->whereIn('transfer_pair_id', $ids)->update(['transfer_pair_id' => null]);
            Allocation::query()->whereIn('bank_transaction_id', $ids)->update(['voided_at' => now()]);
            // The undone rows keep their pair link on record (so a restore can re-pair them); their partners are freed.
            BankTransaction::withoutGlobalScope('active')->whereIn('id', $ids)->update(['state' => 'reversed', 'live' => null]);
            $batch->update(['status' => 'reverted', 'review_note' => $reason]);
            AuditLog::record('import.reverted', $batch, ['transactions' => $ids->count(), 'confirmed_decisions_voided' => $confirmed], null, $reason);
            // The balances a PDF statement's import added go with it (they'd check the account against the wrong
            // statement if it was the wrong account); a restore adds them again.
            foreach (StatementBalance::query()->where('import_batch_id', $batch->id)->get() as $b) {
                $b->delete();
                AuditLog::record('account.balance_removed', 'Account', ['as_of' => $b->as_of->format('Y-m-d'), 'balance_pence' => (int) $b->balance_pence, 'note' => $b->note],
                    null, 'Its statement’s import was undone: '.$reason, null, $b->account_id);
            }
        });
    }

    /** @param list<NormalizedRow> $rows @return array{new:int, duplicates:int} */
    public function planCounts(Account $account, array $rows): array
    {
        $plan = $this->plan($account, $rows);

        return ['new' => count($plan['new']), 'duplicates' => $plan['duplicates']];
    }

    /**
     * Decide which rows are new. Identical rows within one file are numbered (occurrence 1, 2, ...), so two genuine
     * £3.20 coffees on the same day both survive, but the same coffee in two overlapping statements is skipped.
     *
     * A line already imported from a PDF statement has the bank's words as printed, which differ from a CSV's or the
     * Starling feed's, so with $againstPdf a row is also a duplicate when a PDF line in the account has its amount and
     * day (each PDF line standing for one row). Rows from another PDF never are: SourceOverlap matched those.
     *
     * A row with a PDF line's amount a few days from it (a card payment dated when it was made on one, and when it
     * cleared on the other) may be the same payment: with $skipNearPdf it's left out as one ('near', which the preview
     * shows for you to tick), otherwise it's new.
     *
     * @param  list<NormalizedRow>  $rows
     * @return array{new: list<NormalizedRow>, occurrences: list<int>, duplicates:int, locked:int, locked_years:list<string>, near:list<array{row:NormalizedRow, day:string}>}
     */
    private function plan(Account $account, array $rows, bool $againstPdf = true, bool $skipNearPdf = false): array
    {
        $counts = [];
        $new = [];
        $occurrences = [];
        $duplicates = 0;
        $locked = 0;
        $near = [];
        $lockedYears = TaxYear::query()->whereNotNull('locked_at')->pluck('label')->all();
        $hitYears = [];
        $pdfLines = $againstPdf ? self::pdfLines($account) : [];

        // Pass 1: already in Expend (the same row, or a PDF line on the same day).
        $seen = [];
        foreach ($rows as $i => $row) {
            $fp = $row->fingerprint($account->id);
            $counts[$fp] = ($counts[$fp] ?? 0) + 1;
            $exists = BankTransaction::query()
                ->where('account_id', $account->id)->where('fingerprint', $fp)->where('occurrence', $counts[$fp])->exists();
            if (! $exists && $pdfLines) {
                $exists = self::takePdfLine($pdfLines, $row);
            }
            $seen[$i] = [$exists, $counts[$fp]];
        }
        // Pass 2: like a PDF line left over, a few days apart.
        $nearDays = [];
        foreach ($rows as $i => $row) {
            if (! $seen[$i][0] && $pdfLines && ($day = self::takeNearPdfLine($pdfLines, $row)) !== null) {
                $nearDays[$i] = $day;
            }
        }

        foreach ($rows as $i => $row) {
            [$exists, $occurrence] = $seen[$i];
            if ($exists) {
                $duplicates++;
            } elseif (isset($nearDays[$i]) && $skipNearPdf) {
                $near[] = ['row' => $row, 'day' => $nearDays[$i]];
            } elseif (in_array($year = UkTaxYear::fromDate($row->effectiveDate())->label(), $lockedYears, true)) {
                $locked++;
                $hitYears[$year] = true;
            } else {
                $new[] = $row;
                $occurrences[] = $occurrence;
            }
        }

        return ['new' => $new, 'occurrences' => $occurrences, 'duplicates' => $duplicates, 'locked' => $locked, 'locked_years' => array_keys($hitYears), 'near' => $near];
    }

    /**
     * The account's counting lines that came from a PDF statement, by amount: [amount => [[id, day, made day], ...]]
     * (the made day is a card line's first date, where its statement printed two; otherwise its day).
     *
     * @return array<int, list<array{0:int, 1:string, 2:string}>>
     */
    private static function pdfLines(Account $account): array
    {
        $out = [];
        BankTransaction::query()->where('account_id', $account->id)
            ->whereIn('import_batch_id', ImportBatch::query()->where('source', 'pdf')->select('id'))
            ->orderBy('id')->get(['id', 'posted_on', 'transaction_on', 'amount_pence'])
            ->each(function (BankTransaction $t) use (&$out) {
                $out[(int) $t->amount_pence][] = [$t->id, $t->posted_on->format('Y-m-d'), ($t->transaction_on ?? $t->posted_on)->format('Y-m-d')];
            });

        return $out;
    }

    /** Use up the first PDF line with this row's amount on its posted or made day; true when there was one. */
    private static function takePdfLine(array &$pdfLines, NormalizedRow $row): bool
    {
        return self::takePdf($pdfLines, $row->amountPence, array_filter([$row->postedOn->format('Y-m-d'), $row->transactionOn?->format('Y-m-d')]));
    }

    /** @param list<string> $days */
    private static function takePdf(array &$pdfLines, int $amount, array $days): bool
    {
        foreach ($pdfLines[$amount] ?? [] as $i => [$id, $day, $made]) {
            if (in_array($day, $days, true) || in_array($made, $days, true)) {
                unset($pdfLines[$amount][$i]);

                return true;
            }
        }

        return false;
    }

    /** Use up the nearest PDF line with this row's amount within SourceOverlap::NEAR_DAYS days; its day, or null. */
    private static function takeNearPdfLine(array &$pdfLines, NormalizedRow $row): ?string
    {
        $days = array_filter([$row->postedOn, $row->transactionOn]);
        $best = null;
        foreach ($pdfLines[$row->amountPence] ?? [] as $i => [$id, $day, $made]) {
            $apart = min(array_map(fn ($d) => min((int) abs(CarbonImmutable::parse($d->format('Y-m-d'))->diffInDays(CarbonImmutable::parse($day))),
                (int) abs(CarbonImmutable::parse($d->format('Y-m-d'))->diffInDays(CarbonImmutable::parse($made)))), $days));
            if ($apart <= SourceOverlap::NEAR_DAYS && ($best === null || $apart < $best[1])) {
                $best = [$i, $apart, $day];
            }
        }
        if ($best === null) {
            return null;
        }
        unset($pdfLines[$row->amountPence][$best[0]]);

        return $best[2];
    }

    /**
     * After statements come in, the cycle looks at what they change (an import run: gaps, duplicates, held statements,
     * findings dealt with by the import), in the worker, when it's on or in trial. Never in the way of the import itself.
     *
     * @param  list<ImportBatch>  $batches
     */
    public static function requestCheck(array $batches): void
    {
        $batches = array_values(array_filter($batches, fn ($b) => $b instanceof ImportBatch && $b->id));
        if ($batches === []) {
            return;
        }
        try {
            $scope = [];
            foreach ($batches as $b) {
                $scope[] = 'batch:'.$b->id;
                if ($b->account_id) {
                    $scope[] = 'acct:'.$b->account_id;
                }
            }
            app(CycleRunner::class)->request('import', 'import:batch:'.$batches[0]->id.':'.now()->format('His'), array_values(array_unique($scope)));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** @return array{transacted_time:?string, place:?string, card_last4:?string, payment_type:?string} */
    private static function details(NormalizedRow $row): array
    {
        $d = LineDetails::from($row->raw, $row->description, $row->effectiveDate());

        return ['transacted_time' => $d['time'], 'place' => $d['place'], 'card_last4' => $d['card_last4'], 'payment_type' => $d['payment_type']];
    }
}
