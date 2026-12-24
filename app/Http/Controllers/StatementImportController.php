<?php

namespace App\Http\Controllers;

use App\Domain\Ai\AiUsage;
use App\Domain\Audit\AuditLog;
use App\Domain\Quick\QuickEntries;
use App\Domain\Statements\StatementAccount;
use App\Domain\Statements\StatementAiReader;
use App\Domain\Statements\StatementImport;
use App\Domain\Statements\StatementReads;
use App\Domain\Statements\StatementSpotter;
use App\Jobs\ReadStatement;
use App\Models\Account;
use App\Models\Document;
use App\Models\ImportBatch;
use App\Models\StatementRead;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * A PDF bank or credit card statement's page: what was read from it, which account it's for, what's already in Expend, and the one
 * press that imports it. Nothing is imported anywhere else (not from Telegram, not on its own).
 */
class StatementImportController extends Controller
{
    public function __construct(private StatementReads $reads, private StatementImport $import) {}

    public function show(Document $document): Response
    {
        $read = $document->statementRead;
        // Not read yet, or read from its text by an older reader: read from the text now (free, nothing imported).
        if ((! $read && $document->kind === 'bank_statement') || ($read && StatementReads::stale($read))) {
            $read = $this->reads->prepare($document, false);
        }
        $batch = ImportBatch::query()->with('account')->where('document_id', $document->id)->latest('id')->first();

        return Inertia::render('imports/statement', [
            'document' => ['id' => $document->id, 'name' => $document->original_name, 'kind' => $document->kind],
            'statement' => $read ? $this->import->preview($read, null) + [
                'needs' => StatementReads::needs($read),
                'dismissed' => $read->dismissed_at !== null,
                'hidden' => $read->hidden_at !== null,
            ] : null,
            // Uploaded on Imports but not read as a statement: you can say it is one.
            'looks' => $read !== null || StatementSpotter::looks($document),
            'batch' => $batch ? ['id' => $batch->id, 'status' => $batch->status, 'account' => $batch->account?->name, 'imported' => $batch->imported_count,
                'duplicates' => $batch->duplicate_count, 'at' => $batch->created_at->format('Y-m-d')] : null,
            'ai' => ['allowed' => StatementReads::aiAllowed(), 'about_pence' => StatementAiReader::aboutPence(StatementAiReader::likelyCostUsd($document->text))],
            'providers' => AccountController::PROVIDERS,
        ]);
    }

    /** Read its lines with AI (your press), or read a PDF you say is a statement. */
    public function read(Document $document): RedirectResponse
    {
        if ($document->statementRead?->covered_at && ! $document->statementRead->dismissed_at) {
            return back()->with('error', 'You marked this statement as already in Expend. Press Not done after all first.');
        }
        if (! $document->statementRead || $document->statementRead->dismissed_at) {
            $document->statementRead?->update(['dismissed_at' => null]);
            if ($document->kind !== 'bank_statement') {
                $old = $document->kind;
                $document->update(['kind' => 'bank_statement']);
                AuditLog::record('document.kind_changed', $document, ['kind' => $old], ['kind' => 'bank_statement'], 'You said it’s a bank statement');
            }
            $read = $this->reads->prepare($document->fresh(), StatementReads::aiAllowed());

            return back()->with($read->status === 'read' ? 'success' : 'error', self::readWords($read));
        }
        if (! StatementReads::aiAllowed()) {
            return back()->with('error', StatementReads::AI_OFF.' Turn it on in Settings › AI, or import the CSV from your '
                .($document->statementRead->isCard() ? 'card provider' : 'bank').' instead.');
        }
        $read = $this->reads->readWithAi($document->statementRead);

        return back()->with(in_array($read->status, ['read', 'partial'], true) ? 'success' : 'error', self::readWords($read));
    }

    private static function readWords(StatementRead $r): string
    {
        $n = count($r->lines ?? []);

        return match ($r->status) {
            'read' => "Read {$n} ".($n === 1 ? 'line' : 'lines').'. Check them, then press Import.',
            'partial' => "Read {$n} ".($n === 1 ? 'line' : 'lines').', but it doesn’t all add up. Importing would hold it for you to check.',
            'waiting_budget' => StatementAiReader::BUDGET_WORDS,
            default => $r->error ?: 'Expend couldn’t read its lines.',
        };
    }

    /**
     * Every statement waiting for an AI read, each read in the worker (one by one, within the month's reading budget),
     * so the page comes back at once. A statement whose AI read already failed isn't read again here: press Read with
     * AI on its own page.
     */
    public function readAll(): RedirectResponse
    {
        if (! StatementReads::aiAllowed()) {
            return back()->with('error', StatementReads::AI_OFF.' Turn it on in Settings › AI.');
        }
        $queued = 0;
        $stopped = false;
        $available = AiUsage::available('reading');
        foreach (StatementReads::waiting() as $doc) {
            $r = $doc->statementRead;
            if ($r !== null && StatementReads::stale($r)) {
                // Read by an older reader: read from its text again first (free), and with AI only if that still needs it.
                $r = $this->reads->prepare($doc, false);
            }
            if (! in_array(StatementReads::needs($r), ['ai_read', 'budget', 'direction'], true) || StatementReads::aiFailed($r)) {
                continue;
            }
            // Only as many as the month's reading budget is likely to cover; each read checks it again before sending.
            $cost = StatementAiReader::likelyCostUsd($doc->text);
            if ($cost > $available) {
                $stopped = true;
                break;
            }
            $available -= $cost;
            ReadStatement::dispatch($doc->id)->onQueue(QuickEntries::READ_QUEUE);
            $queued++;
        }
        $budget = $stopped ? ' '.StatementAiReader::BUDGET_WORDS : '';
        if ($queued === 0) {
            return back()->with('error', $stopped ? trim($budget) : 'No statements need reading. Open one to read it again with AI.');
        }

        return back()->with($stopped ? 'error' : 'success', 'Reading '.$queued.' '.($queued === 1 ? 'statement. It shows' : 'statements. Each shows')
            .' here when it’s done. Reload the page in a minute or two.'.$budget);
    }

    public function account(Request $request, Document $document): RedirectResponse
    {
        $data = $request->validate(['account_id' => 'required|integer|exists:accounts,id', 'remember' => 'boolean'],
            ['account_id.required' => 'Choose the account this statement is for.', 'account_id.exists' => 'That account is no longer there. Reload the page.']);
        $read = $document->statementRead ?? $this->reads->prepare($document, false);
        try {
            StatementAccount::choose($read, Account::query()->findOrFail($data['account_id']), (bool) ($data['remember'] ?? false));
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Saved.');
    }

    public function newAccount(Request $request, Document $document): RedirectResponse
    {
        $data = $request->validate(AccountController::rules() + ['confirm_same_bank' => 'boolean']);
        $sure = (bool) ($data['confirm_same_bank'] ?? false);
        unset($data['confirm_same_bank']);
        $read = $document->statementRead ?? $this->reads->prepare($document, false);
        // A card statement's lines go into a credit card account, a bank statement's into a bank account.
        if ($data['kind'] !== StatementAccount::kind($read)) {
            return back()->with('error', $read->isCard()
                ? 'This is a card statement, so the new account must be a credit card.'
                : 'This is a bank statement, so the new account must be a bank account.');
        }
        // Another account at the statement's bank already: a new one only when you say so (lines already in that one
        // aren't checked against the new one).
        $same = StatementAccount::sameBank($read);
        if ($same->isNotEmpty() && ! $sure) {
            return back()->with('error', 'You already have '.StatementAccount::names($same).' '.($read->isCard() ? 'from' : 'at').' '.$read->bank.'. Choose '.($same->count() === 1 ? 'it' : 'one of them')
                .' above, or say you want a new account as well.');
        }
        $account = Account::query()->create($data + ['is_active' => true]);
        AuditLog::record('account.created', $account, null, $account->toArray(), 'From statement '.$document->original_name);
        StatementAccount::choose($read, $account, false);

        return back()->with('success', "Added {$account->name}.");
    }

    public function import(Request $request, Document $document): RedirectResponse
    {
        $data = $request->validate([
            'account_id' => 'required|integer|exists:accounts,id', 'include' => 'nullable|array|max:500', 'include.*' => 'integer|min:0', 'plan_hash' => 'required|string|max:64',
        ], ['account_id.required' => 'Choose the account this statement is for first.', 'account_id.exists' => 'That account is no longer there. Reload the page.']);
        $read = $document->statementRead;
        if (! $read) {
            return back()->with('error', 'Expend hasn’t read this statement yet. Reload the page.');
        }
        try {
            $batch = $this->import->commit($read, Account::query()->findOrFail($data['account_id']), $data['include'] ?? [], $data['plan_hash']);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
        $name = $document->original_name;
        if ($batch->status === 'quarantined') {
            return to_route('imports.index')->with('error', "Held for checking, not imported: {$batch->balance_check_notes} Nothing from {$name} counts until you accept it with a reason or discard it.");
        }
        $n = (int) $batch->imported_count;
        $dup = (int) $batch->duplicate_count;

        return to_route('imports.index')->with('success', "Imported {$n} ".($n === 1 ? 'line' : 'lines')." from {$name} into {$batch->account->name}."
            .($dup ? ' '.$dup.' '.($dup === 1 ? 'was' : 'were').' already in Expend.' : ''));
    }

    /** You said which way a line's money went (Money in or Money out), or used Expend's suggestion. */
    public function direction(Request $request, Document $document): RedirectResponse
    {
        $data = $request->validate(['line' => 'required|string|max:64|regex:/^[0-9a-f]{40}-\d{1,4}$/', 'direction' => 'required|in:in,out', 'suggested' => 'boolean'],
            ['line.*' => 'That line isn’t on the statement any more. Reload the page.', 'direction.*' => 'Choose Money in or Money out.']);
        $read = $document->statementRead;
        if (! $read) {
            return back()->with('error', 'Expend hasn’t read this statement yet. Reload the page.');
        }
        try {
            $read = $this->reads->setDirection($read, $data['line'], $data['direction'], (bool) ($data['suggested'] ?? false));
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
        $left = StatementReads::unsure($read);

        return back()->with('success', ($data['direction'] === 'in' ? 'Saved as money in.' : 'Saved as money out.')
            .($left > 0 ? ' '.($left === 1 ? '1 line still needs' : "{$left} lines still need").' you to say.'
                : ($read->check_status === 'passed' ? ' It adds up now.' : ' It doesn’t add up yet: check the lines you set.')));
    }

    /** "Everything's already in Expend – mark it done": nothing new to import, so it leaves the waiting list. */
    public function cover(Request $request, Document $document): RedirectResponse
    {
        $data = $request->validate(['account_id' => 'required|integer|exists:accounts,id', 'plan_hash' => 'required|string|max:64'],
            ['account_id.required' => 'Choose the account this statement is for first.', 'account_id.exists' => 'That account is no longer there. Reload the page.']);
        $read = $document->statementRead;
        if (! $read) {
            return back()->with('error', 'Expend hasn’t read this statement yet. Reload the page.');
        }
        try {
            $this->import->cover($read, Account::query()->findOrFail($data['account_id']), $data['plan_hash']);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Marked done: everything on {$document->original_name} is already in Expend.");
    }

    /** "Not done after all": back on the waiting list. */
    public function uncover(Document $document): RedirectResponse
    {
        $read = $document->statementRead;
        if (! $read?->covered_at) {
            return back()->with('error', 'This statement isn’t marked as done. Reload the page.');
        }
        StatementImport::uncover($read);

        return back()->with('success', "{$document->original_name} is back on the list of statements waiting to import.");
    }

    /**
     * "This is a card statement" / "This is a bank statement": you say which it is, and it's read again from its
     * text as that (free). Kept through every later read.
     */
    public function kind(Request $request, Document $document): RedirectResponse
    {
        $data = $request->validate(['kind' => 'required|in:bank,credit_card'], ['kind.*' => 'Say whether it’s a bank statement or a card statement.']);
        $read = $document->statementRead ?? $this->reads->prepare($document, false);
        try {
            $read = $this->reads->setKind($read, $data['kind']);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
        $noun = $data['kind'] === 'credit_card' ? 'card statement' : 'bank statement';

        return back()->with($read->status === 'read' ? 'success' : 'error', 'Read again as a '.$noun.'. '.self::readWords($read));
    }

    /** "Not a bank statement" ("Not a card statement"): off the waiting list for good, and never spotted again. */
    public function dismiss(Document $document): RedirectResponse
    {
        if (ImportBatch::query()->where('document_id', $document->id)->whereIn('status', ['committed', 'quarantined'])->exists()) {
            return back()->with('error', 'Lines from this statement are imported. Undo the import on the Imports page first.');
        }
        $noun = StatementReads::noun($document->statementRead);
        self::dismissRead($document, 'You said it isn’t a '.$noun);

        return to_route('imports.index')->with('success', "{$document->original_name} is no longer treated as a {$noun}.");
    }

    /**
     * "Take it off this list": a statement that can't be imported from PDF (a scan, or a statement not in sterling)
     * leaves the waiting list and the to-do list. It stays filed as a bank statement.
     */
    public function hide(Document $document): RedirectResponse
    {
        $read = $document->statementRead;
        if (! $read || StatementReads::needs($read) !== 'cannot') {
            return back()->with('error', 'Only a statement that can’t be imported from PDF can be taken off the list. Import it, or press Not a '.StatementReads::noun($read).'.');
        }
        if (! $read->hidden_at) {
            $read->update(['hidden_at' => now()]);
            AuditLog::record('statement.hidden', $read, ['hidden_at' => null], ['hidden_at' => $read->hidden_at->toIso8601String()], 'It can’t be imported from PDF');
        }

        return to_route('imports.index')->with('success', "{$document->original_name} is off the list of statements waiting to import.");
    }

    /** Keep a document off the statements list for good (and give it back its old kind if it was filed as one). */
    public static function dismissRead(Document $document, string $reason): void
    {
        $read = $document->statementRead ?? new StatementRead(['document_id' => $document->id, 'method' => 'text', 'status' => 'failed', 'lines' => []]);
        // Not a statement, so not one that's all in Expend either.
        if ($read->covered_at) {
            StatementImport::uncover($read, $reason);
            $read->refresh();
        }
        $read->fill(['dismissed_at' => now()])->save();
        if ($document->kind === 'bank_statement') {
            $document->update(['kind' => 'other']);
            AuditLog::record('document.kind_changed', $document, ['kind' => 'bank_statement'], ['kind' => 'other'], $reason);
        }
    }
}
