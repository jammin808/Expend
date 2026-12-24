<?php

namespace App\Http\Controllers;

use App\Domain\Audit\AuditLog;
use App\Domain\Documents\DocumentIntake;
use App\Domain\Fx\ExchangeRates;
use App\Domain\Import\CsvReader;
use App\Domain\Import\Importer;
use App\Domain\Import\ImportProfile;
use App\Domain\Import\ProfileDetector;
use App\Domain\Import\RevolutImport;
use App\Domain\Statements\StatementAccount;
use App\Domain\Statements\StatementAiReader;
use App\Domain\Statements\StatementCheck;
use App\Domain\Statements\StatementReads;
use App\Domain\Statements\StatementSpotter;
use App\Models\Account;
use App\Models\BankTransaction;
use App\Models\Document;
use App\Models\ExchangeRate;
use App\Models\ImportBatch;
use App\Models\StatementRead;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class ImportController extends Controller
{
    /** A reason typed into the page's prompt (kept in the audit log), refused in plain words. */
    private const REASON_MESSAGES = [
        'reason.required' => 'Say why, in a few words. It’s kept in the audit log.',
        'reason.min' => 'Say why in a few more words (3 characters at least). It’s kept in the audit log.',
        'reason.max' => 'The reason is too long (250 characters at most).',
    ];

    public function __construct(private Importer $importer, private ExchangeRates $rates) {}

    public function index(Request $request): Response
    {
        $pending = $request->session()->get('import');
        $preview = null;

        if ($pending && is_file($pending['path']) && ($pending['revolut'] ?? null)) {
            $account = Account::query()->find($pending['account_id']);
            try {
                $read = app(RevolutImport::class)->read($account, $pending['path'], $pending['main_pocket'] ?? null);
                $pockets = collect($read['pockets']);
                $all = $pockets->flatMap(fn ($p) => $p['rows']);
                $dates = $all->map(fn ($r) => $r->effectiveDate()->format('Y-m-d'))->sort()->values();
                $failed = $pockets->first(fn ($p) => $p['balance']['status'] === 'failed');
                // A few lines from each pocket, so the euro lines can be checked too, each in its own currency.
                $each = max(2, intdiv(12, max(1, $pockets->count())));
                $sample = $pockets->flatMap(fn ($p) => collect($p['rows'])->take($each)->map(fn ($r) => [
                    'date' => $r->effectiveDate()->format('Y-m-d'), 'description' => $r->description, 'amount_pence' => $r->amountPence,
                    'balance_pence' => $r->statementBalance(), 'balance_currency' => $p['currency'], 'native_minor' => $r->nativeAmountMinor,
                    // What it was paid in, where that isn't the account's own currency (not the other side of an exchange).
                    'currency' => $r->merchantCurrency ?? ($r->exchangeKey ? null : $r->originalCurrency),
                    'original_minor' => $r->merchantAmountMinor ?? ($r->exchangeKey ? null : $r->originalAmountMinor), 'duplicate' => false,
                ]));
                $preview = ['ok' => true, 'new' => $pockets->sum('new'), 'duplicates' => $pockets->sum('duplicates'),
                    'errors' => array_slice($read['errors'], 0, 20), 'error_count' => count($read['errors']), 'rows' => $all->count(),
                    'missing_rates' => $read['missing_rates'],
                    'balance' => $failed ? ['status' => 'failed', 'notes' => $failed['label'].': '.$failed['balance']['notes']]
                        : ($pockets->every(fn ($p) => $p['balance']['status'] === 'passed') ? ['status' => 'passed', 'notes' => 'Each currency’s running balance adds up'] : ['status' => 'not_available', 'notes' => null]),
                    'first' => $dates->first(), 'last' => $dates->last(),
                    'family' => $read['root']->id !== $account->id ? $read['root']->name : null,
                    'pockets' => $pockets->map(fn ($p) => ['label' => $p['label'], 'currency' => $p['currency'], 'name' => $p['name'], 'exists' => (bool) $p['account'],
                        'adopt' => $p['adopt'], 'new' => $p['new'], 'duplicates' => $p['duplicates'], 'locked' => $p['locked'], 'balance' => $p['balance']['status'],
                        'first' => $p['first'], 'last' => $p['last']])->values(),
                    'skipped' => $read['skipped'], 'exchanges' => $read['exchanges'],
                    // Which of the statement's accounts is the main account itself, when that isn't clear.
                    'main' => $read['main'] ? $read['main'] + ['none' => RevolutImport::NO_MAIN] : null,
                    'sample' => $sample->values()];
            } catch (Throwable $e) {
                $preview = ['ok' => false, 'message' => $e->getMessage()];
            }
            $preview += ['filename' => $pending['filename'], 'account' => $account->only(['id', 'name', 'kind']), 'headers' => CsvReader::read($pending['path'])['headers'],
                'profile' => ['preset' => 'revolut_'.$pending['revolut']]];
        } elseif ($pending && is_file($pending['path'])) {
            $account = Account::query()->find($pending['account_id']);
            $headers = CsvReader::read($pending['path'])['headers'];
            $profile = ImportProfile::fromArray($pending['profile']);
            try {
                $result = $this->importer->preview($account, $pending['path'], $profile);
                $preview = [
                    'ok' => true, 'new' => $result['new'], 'duplicates' => $result['duplicates'], 'errors' => array_slice($result['errors'], 0, 20),
                    'error_count' => count($result['errors']), 'balance' => $result['balance'], 'first' => $result['first'], 'last' => $result['last'],
                    'sample' => $result['sample'], 'rows' => count($result['rows']),
                    // Lines like a PDF statement's line a few days apart: skipped unless you tick them.
                    'near_pdf' => $result['near_pdf'], 'near_pdf_rows' => $result['near_pdf_rows'],
                ];
            } catch (Throwable $e) {
                $preview = ['ok' => false, 'message' => $e->getMessage()];
            }
            $preview += ['filename' => $pending['filename'], 'account' => $account->only(['id', 'name', 'kind']), 'headers' => $headers, 'profile' => $profile->toArray()];
        }

        return Inertia::render('imports/index', [
            'accounts' => Account::query()->orderBy('name')->get(['id', 'name', 'kind', 'provider']),
            'batches' => ImportBatch::query()->with('account')->latest()->limit(50)->get()->map(fn (ImportBatch $b) => [
                'id' => $b->id, 'account' => $b->account->name, 'file' => $b->original_filename, 'imported' => $b->imported_count,
                'duplicates' => $b->duplicate_count, 'first' => $b->first_date?->format('Y-m-d'), 'last' => $b->last_date?->format('Y-m-d'),
                'balance_check' => $b->balance_check, 'balance_notes' => $b->balance_check_notes, 'status' => $b->status,
                'review_note' => $b->review_note, 'at' => $b->created_at->format('Y-m-d H:i'),
                // From a PDF statement: its document.
                'document_id' => $b->document_id,
                // The first rows of a held statement, so you can see what you'd be accepting.
                'held_rows' => $b->status === 'quarantined'
                    ? BankTransaction::withoutGlobalScope('active')->where('import_batch_id', $b->id)->orderBy('id')->limit(15)
                        ->get(['posted_on', 'description', 'amount_pence', 'balance_after_pence'])
                        ->map(fn ($t) => ['date' => $t->posted_on->format('Y-m-d'), 'description' => $t->description, 'amount_pence' => $t->amount_pence, 'balance_pence' => $t->balance_after_pence])
                    : [],
            ]),
            'preview' => $preview,
            'dateFormats' => ImportProfile::DATE_FORMATS,
            'statements' => self::statements(),
            'aiAllowed' => StatementReads::aiAllowed(),
        ]);
    }

    /** Upload a file (or change how it's read) and show what importing would do. */
    public function preview(Request $request): RedirectResponse
    {
        $pdf = $request->hasFile('file') && self::isPdf($request->file('file'));
        $data = $request->validate([
            'file' => 'nullable|file|mimes:csv,txt,xlsx,pdf|max:20480',
            // A PDF statement's account is chosen on its own page, where Expend may already know it.
            'account_id' => [Rule::requiredIf(! $pdf), 'nullable', 'integer', 'exists:accounts,id'],
            'profile' => 'nullable|array',
            'rates' => 'nullable|array|max:24',
            'rates.*.currency' => 'required|string|size:3|alpha',
            'rates.*.month' => 'required|date_format:Y-m',
            'rates.*.units_per_gbp' => 'required|numeric|gt:0|max:100000000',
            'main_pocket' => 'nullable|string|max:300',
        ], [
            'file.uploaded' => 'That file didn’t upload. Try again, or choose a smaller file.',
            'file.file' => 'That file didn’t upload. Try again, or choose a smaller file.',
            'file.mimes' => 'Expend can’t read that kind of file. Choose a statement saved as CSV, Excel (.xlsx) or PDF.',
            'file.max' => 'That file is too big (20 MB at most).',
            'account_id.required' => 'Choose the account this file is for.',
        ]);
        if ($pdf) {
            return $this->pdf($request);
        }
        $account = Account::query()->findOrFail($data['account_id']);
        $pending = $request->session()->get('import');
        foreach ($data['rates'] ?? [] as $rate) {
            $this->setRate(strtoupper($rate['currency']), CarbonImmutable::createFromFormat('!Y-m', $rate['month']), (string) $rate['units_per_gbp']);
        }

        if ($request->hasFile('file')) {
            $dir = storage_path('app/private/uploads');
            @mkdir($dir, 0700, true);
            $path = $dir.'/'.Str::uuid().'.csv';
            $request->file('file')->move($dir, basename($path));
            $headers = CsvReader::read($path)['headers'];
            if ($revolut = RevolutImport::detect($headers)) {
                // Revolut files can hold several currencies; each goes into its own pocket of this account.
                $pending = ['path' => $path, 'filename' => $request->file('file')->getClientOriginalName(), 'account_id' => $account->id, 'revolut' => $revolut, 'profile' => null];
            } else {
                $saved = $account->import_profile && isset($account->import_profile['dateColumn']) ? ImportProfile::fromArray($account->import_profile) : null;
                $profile = $saved && ! $saved->problems($headers) ? $saved : ProfileDetector::detect($headers, $account->kind);
                $pending = ['path' => $path, 'filename' => $request->file('file')->getClientOriginalName(), 'account_id' => $account->id, 'profile' => $profile->toArray()];
            }
        } elseif ($pending) {
            if ($pending['account_id'] !== $account->id) {
                unset($pending['main_pocket']); // asked about the account chosen before
            }
            $pending['account_id'] = $account->id;
            if (! empty($data['main_pocket'])) {
                $pending['main_pocket'] = $data['main_pocket'];
            }
            if (! empty($data['profile'])) {
                $pending['profile'] = ImportProfile::fromArray($data['profile'])->toArray();
            }
        } else {
            return back()->with('error', 'Choose a CSV file to import.');
        }

        $request->session()->put('import', $pending);

        return to_route('imports.index');
    }

    private static function isPdf(UploadedFile $file): bool
    {
        return strtolower($file->getClientOriginalExtension()) === 'pdf' || $file->getMimeType() === 'application/pdf';
    }

    /**
     * A PDF statement: kept in Documents, read (from its text, and with AI when reading isn't off), and shown on its
     * own page to check and import. Nothing is imported until you press Import there.
     */
    private function pdf(Request $request): RedirectResponse
    {
        $file = $request->file('file');
        try {
            $doc = app(DocumentIntake::class)->store($file->get(), $file->getClientOriginalName(), 'application/pdf', 'upload', ['read' => false]);
        } catch (Throwable $e) {
            return back()->with('error', $file->getClientOriginalName().': '.$e->getMessage());
        }
        if ($doc->statementRead?->dismissed_at) {
            return to_route('imports.statements.show', $doc)->with('error', 'You said this PDF isn’t a '.StatementReads::noun($doc->statementRead).'. Press Read it as a statement anyway if it is one.');
        }
        if (! StatementSpotter::looks($doc)) {
            return to_route('imports.statements.show', $doc)->with('error', $doc->text_status !== 'extracted'
                ? StatementReads::SCAN
                : 'That PDF doesn’t look like a bank or card statement. It’s kept in Documents. Press Read it as a statement anyway if it is one.');
        }
        StatementSpotter::mark($doc);
        $read = app(StatementReads::class)->prepare($doc->fresh(), StatementReads::aiAllowed());

        return to_route('imports.statements.show', $doc)->with($read->status === 'read' ? 'success' : 'error', match ($read->status) {
            'read', 'partial' => 'Read '.count($read->lines ?? []).' lines. Check them, then press Import.',
            'waiting_budget' => StatementAiReader::BUDGET_WORDS,
            default => $read->error ?: 'Expend couldn’t read its lines from the text.',
        });
    }

    /**
     * Statements waiting to import, each with what it needs next, and the gaps between the statements you have: a
     * month missing, or a closing balance that isn't the next statement's opening.
     *
     * @return array{list:list<array>, gaps:list<string>, ai_reads:int, about_pence:int}
     */
    public static function statements(): array
    {
        $waiting = StatementReads::waiting();
        $aiReads = 0;
        $usd = 0.0;
        $list = $waiting->map(function (Document $d) use (&$aiReads, &$usd) {
            $r = $d->statementRead;
            $needs = StatementReads::needs($r);
            if (in_array($needs, ['ai_read', 'budget', 'direction'], true) && ! StatementReads::aiFailed($r)) {
                $aiReads++;
                $usd += StatementAiReader::likelyCostUsd($d->text);
            }
            $chosen = $r ? StatementAccount::candidates($r) : null;

            return ['document_id' => $d->id, 'name' => $d->original_name, 'period' => ['start' => $r?->period_start?->format('Y-m-d'), 'end' => $r?->period_end?->format('Y-m-d')],
                'bank' => $r?->bank, 'last4' => $r?->account_last4, 'kind' => StatementAccount::kind($r),
                'account' => $chosen && $chosen['chosen'] ? Account::query()->whereKey($chosen['chosen'])->value('name') : null,
                'lines' => count($r->lines ?? []), 'check' => $r?->check_status, 'needs' => $needs, 'error' => $r?->error];
        })->values()->all();

        // Gaps, among every statement read (imported or not), account by account.
        $gaps = [];
        $reads = StatementRead::query()->whereNull('dismissed_at')->whereNotNull('period_start')->whereNotNull('period_end')->orderBy('period_start')->get();
        // A card's statements and a bank's are kept apart, even where their numbers end alike.
        foreach ($reads->groupBy(fn (StatementRead $r) => StatementAccount::kind($r).'|'.($r->account_last4 ?? '?'))->values() as $group) {
            $group = $group->values();
            [$card, $last4] = [$group[0]->isCard(), $group[0]->account_last4];
            $label = $last4 !== null ? ' ('.($card ? 'card' : 'account')." ending {$last4})" : '';
            for ($i = 1; $i < $group->count(); $i++) {
                [$a, $b] = [$group[$i - 1], $group[$i]];
                if ($b->period_start->gt($a->period_end->copy()->addDays(5))) {
                    $gaps[] = 'No statement from '.$a->period_end->copy()->addDay()->format('j M Y').' to '.$b->period_start->copy()->subDay()->format('j M Y').$label.'.';
                } elseif ($a->closing_pence !== null && $b->opening_pence !== null && $a->closing_pence !== $b->opening_pence) {
                    $gaps[] = $card
                        ? 'The statement to '.$a->period_end->format('j M Y').' ends with '.StatementCheck::owedWords(-$a->closing_pence).', but the next starts with '.StatementCheck::owedWords(-$b->opening_pence).$label.'.'
                        : 'The statement to '.$a->period_end->format('j M Y').' closes at '.Money::format($a->closing_pence).', but the next opens at '.Money::format($b->opening_pence).$label.'.';
                }
            }
        }

        // Statements you said are already all in Expend: off the waiting list, still shown as done.
        $done = StatementRead::query()->whereNotNull('covered_at')->whereNull('dismissed_at')
            ->whereDoesntHave('document.importBatches', fn ($q) => $q->whereIn('status', StatementReads::LIVE_IMPORT))->with(['document', 'coveredAccount'])->orderByDesc('covered_at')->get()
            ->filter(fn (StatementRead $r) => $r->document !== null)
            ->map(fn (StatementRead $r) => ['document_id' => $r->document_id, 'name' => $r->document->original_name,
                'period' => ['start' => $r->period_start?->format('Y-m-d'), 'end' => $r->period_end?->format('Y-m-d')],
                'account' => $r->coveredAccount?->name, 'at' => $r->covered_at->format('Y-m-d')])->values()->all();

        return ['list' => $list, 'gaps' => $gaps, 'ai_reads' => $aiReads, 'about_pence' => $aiReads ? StatementAiReader::aboutPence($usd) : 0, 'done' => $done];
    }

    /**
     * A rate you enter where HMRC has none (or couldn't be reached): used for every line in that currency and month
     * that has no sterling figure of its own, and recorded in the audit log.
     */
    private function setRate(string $currency, CarbonImmutable $month, string $units): void
    {
        $before = ExchangeRate::query()->where('currency', $currency)->where('source', 'manual')->whereDate('period_start', $month->format('Y-m-d'))->value('units_per_gbp');
        $this->rates->setManual($currency, $month, $units);
        AuditLog::record('fx.manual_rate', 'ExchangeRate', $before !== null ? ['units_per_gbp' => (string) $before] : null,
            ['currency' => $currency, 'month' => $month->format('Y-m'), 'units_per_gbp' => $units],
            "You entered the {$currency} rate for {$month->format('F Y')} while importing a statement");
    }

    public function commit(Request $request): RedirectResponse
    {
        $pending = $request->session()->get('import');
        if (! $pending || ! is_file($pending['path'])) {
            return to_route('imports.index')->with('error', 'Upload the file again.');
        }

        if ($pending['revolut'] ?? null) {
            try {
                $batches = app(RevolutImport::class)->commit(Account::query()->findOrFail($pending['account_id']), $pending['path'], $pending['filename'],
                    $pending['main_pocket'] ?? null, mustChoose: true);
            } catch (Throwable $e) {
                return to_route('imports.index')->with('error', $e->getMessage());
            }
            @unlink($pending['path']);
            $request->session()->forget('import');
            self::check(collect($batches)->all());
            $held = collect($batches)->where('status', 'quarantined');
            $parts = collect($batches)->where('status', '!=', 'quarantined')->map(fn ($b) => $b->imported_count.' into '.$b->account->name)->implode(', ');

            return to_route('imports.index')->with($held->isNotEmpty() ? 'error' : 'success', ($parts ? "Imported {$parts}." : 'Nothing new.')
                .($held->isNotEmpty() ? ' Held for review: '.$held->map(fn ($b) => $b->account->name)->implode(', ').' (the running balance doesn’t add up).' : ''));
        }

        try {
            $batch = $this->importer->commit(Account::query()->findOrFail($pending['account_id']), $pending['path'], $pending['filename'], ImportProfile::fromArray($pending['profile']),
                $request->boolean('include_near_pdf'));
        } catch (Throwable $e) {
            return to_route('imports.index')->with('error', $e->getMessage());
        }

        @unlink($pending['path']);
        $request->session()->forget('import');
        self::check([$batch]);

        if ($batch->status === 'quarantined') {
            return to_route('imports.index')->with('error', "Held for review, not imported: {$batch->balance_check_notes} Check the statement below, then accept it with a reason or discard it.");
        }
        $message = "Imported {$batch->imported_count} transactions".($batch->duplicate_count ? ", skipped {$batch->duplicate_count} already imported" : '').'.';

        return to_route('imports.index')->with('success', $message);
    }

    public function cancel(Request $request): RedirectResponse
    {
        if ($pending = $request->session()->pull('import')) {
            @unlink($pending['path']);
        }

        return to_route('imports.index');
    }

    public function revert(Request $request, ImportBatch $batch): RedirectResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:3|max:250'], self::REASON_MESSAGES);
        try {
            $this->importer->revert($batch, $data['reason']);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', (int) $batch->imported_count === 1
            ? "Undone: the 1 transaction from {$batch->original_filename} no longer counts. It's kept, and the import can be restored."
            : "Undone: the {$batch->imported_count} transactions from {$batch->original_filename} no longer count. They're kept, and the import can be restored.");
    }

    public function accept(Request $request, ImportBatch $batch): RedirectResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:3|max:250'], self::REASON_MESSAGES);
        try {
            $count = $this->importer->accept($batch, $data['reason']);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
        self::check([$batch]);

        return back()->with('success', "Accepted: {$count} ".($count === 1 ? 'transaction' : 'transactions').' imported.');
    }

    public function discard(Request $request, ImportBatch $batch): RedirectResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:3|max:250'], self::REASON_MESSAGES);
        try {
            $this->importer->discard($batch, $data['reason']);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Discarded. Nothing from it counts; the rows are kept for the record.');
    }

    public function restore(Request $request, ImportBatch $batch): RedirectResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:3|max:250'], self::REASON_MESSAGES);
        try {
            $count = $this->importer->restore($batch, $data['reason']);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
        self::check([$batch]);

        $left = $this->importer->leftOut;

        return back()->with('success', ($count === 1 ? 'Restored 1 transaction, with your decision on it.' : "Restored {$count} transactions, with your decisions on them.")
            .($left ? ' '.($left === 1 ? '1 was' : "{$left} were").' left out: '.($left === 1 ? 'it’s' : 'they’re').' in Expend from another import since.' : ''));
    }

    /** The cycle's look at what these imports change (Importer::requestCheck). @param list<ImportBatch> $batches */
    private static function check(array $batches): void
    {
        Importer::requestCheck($batches);
    }
}
