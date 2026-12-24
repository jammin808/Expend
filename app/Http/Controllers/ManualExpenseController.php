<?php

namespace App\Http\Controllers;

use App\Domain\Fx\ExchangeRates;
use App\Domain\Fx\RateUnavailable;
use App\Domain\Invoices\InvoiceDraftSync;
use App\Domain\Jobs\JobCostRule;
use App\Domain\Ledger\ManualExpenses;
use App\Models\Allocation;
use App\Models\Invoice;
use App\Models\ManualExpense;
use App\Support\Money;
use App\Support\UkTaxYear;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Cash spending, receipts paid abroad, and anything else that never went through an imported account.
 * Other currencies are converted with the document's own sterling figure if it has one, otherwise HMRC's monthly rate.
 */
class ManualExpenseController extends Controller
{
    public function __construct(private ExchangeRates $fx, private ManualExpenses $expenses) {}

    public function rate(Request $request): JsonResponse
    {
        $data = $request->validate(['currency' => 'required|string|size:3', 'date' => 'required|date', 'amount' => 'nullable|string']);
        try {
            $date = CarbonImmutable::parse($data['date']);
            $rate = $this->fx->rateFor($data['currency'], $date);
            $converted = null;
            if (! empty($data['amount'])) {
                $minor = $this->minor($data['amount'], $data['currency']);
                $converted = $this->fx->toPence($minor, $data['currency'], $date)['pence'];
            }

            return response()->json(['ok' => true, 'rate' => $rate, 'pence' => $converted]);
        } catch (RateUnavailable|\InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['ok' => false, 'message' => "The exchange rate couldn't be looked up just now. Enter the rate yourself, or the sterling amount from the document."], 422);
        }
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'spent_on' => 'required|date',
            'description' => 'required|string|max:500',
            'direction' => 'required|in:out,in',
            'amount' => 'required|string',
            'currency' => 'required|string|size:3',
            'sterling_from_document' => 'nullable|string',
            'manual_rate' => 'nullable|numeric|min:0.000001',
            'paid_with' => 'required|in:cash,personal_card,other',
            'kind' => ['required', Rule::in(array_keys(Allocation::KINDS))],
            'category_id' => 'nullable|integer|exists:categories,id',
            'work_job_id' => 'nullable|integer|exists:work_jobs,id',
            'business_pct' => 'nullable|integer|min:1|max:100',
            'note' => 'nullable|string|max:500',
        ]);

        $currency = strtoupper($data['currency']);
        $date = CarbonImmutable::parse($data['spent_on']);
        $label = UkTaxYear::fromDate($date)->label();
        if (ManualExpenses::locked($label)) {
            return back()->with('error', "Tax year {$label} is locked. Unlock it before adding to it.");
        }
        if (in_array($data['kind'], Allocation::NEEDS_CATEGORY, true) && empty($data['category_id'])) {
            return back()->with('error', 'Choose an HMRC category.');
        }
        $sign = $data['direction'] === 'out' ? -1 : 1;

        try {
            $minor = abs($this->minor($data['amount'], $currency)) * $sign;
            $sterling = ! empty($data['sterling_from_document']) && $currency !== 'GBP' ? Money::parse($data['sterling_from_document']) : null;
            // Converted before anything is written (it may ask HMRC for the month's rate).
            $converted = $this->expenses->convert($minor, $currency, $date, $sterling, ! empty($data['manual_rate']) ? (string) $data['manual_rate'] : null);
        } catch (RateUnavailable|\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        try {
            $made = $this->expenses->create($data, $converted);
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }
        // Personal yet on a job: kept as you said, and listed for you (a cost on a job is a business expense, your rule).
        JobCostRule::flagPersonalOnJob($made);
        $pence = $converted['pence'];

        return back()->with('success', 'Added '.Money::format(abs($pence)).($currency !== 'GBP' ? " ({$currency} converted)" : '').'.');
    }

    /**
     * Change a hand-added expense from a job's cost sheet: its amount (the whole expense, in its own currency), date and
     * description (ManualExpenses::correct, audited manual_expense.corrected as yours). Its lines follow, keeping their
     * job, category and business share, so the job's totals do; and the drafts it's on (or its jobs' drafts) are brought
     * up to date. Refused in a locked year (the one it's in, or the one a new date would move it to), and for the amount
     * or tax year of one split into parts of your own. A bank line's amount never changes: it isn't one of these.
     */
    public function update(Request $request, ManualExpense $expense, InvoiceDraftSync $sync): RedirectResponse
    {
        $data = $request->validate([
            'amount' => 'nullable|string|max:20',
            'spent_on' => 'nullable|date_format:Y-m-d',
            'description' => 'nullable|string|max:500',
        ], [
            'spent_on.date_format' => 'Pick the date it was paid.',
            'description.max' => 'The description is too long (500 characters at most).',
            'amount.max' => 'That amount is too long: check it.',
        ]);
        $currency = strtoupper((string) ($expense->original_currency ?: 'GBP'));
        $minorNow = abs((int) ($expense->original_currency !== null ? $expense->original_amount_minor : $expense->amount_pence));
        $changes = [];
        if (isset($data['amount']) && trim($data['amount']) !== '') {
            if (str_starts_with(trim($data['amount']), '-')) {
                return back()->withErrors(['amount' => 'Type the amount you paid, without a minus, like 12.50.']);
            }
            try {
                $minor = abs($this->minor($data['amount'], $currency));
            } catch (\InvalidArgumentException|\TypeError|\ValueError) {
                return back()->withErrors(['amount' => 'Type the amount, like 12.50.']);
            }
            if ($minor > 1_000_000_000) {
                return back()->withErrors(['amount' => 'That’s too big: check the amount.']);
            }
            if ($minor !== $minorNow) {
                $changes['amount_minor'] = $minor;
            }
        }
        if (! empty($data['spent_on']) && $data['spent_on'] > now()->format('Y-m-d')) {
            return back()->withErrors(['spent_on' => 'That date is in the future: pick the day it was paid.']);
        }
        if (! empty($data['spent_on']) && $data['spent_on'] !== $expense->spent_on->format('Y-m-d')) {
            $changes['spent_on'] = $data['spent_on'];
        }
        if (isset($data['description']) && trim($data['description']) !== '' && trim($data['description']) !== $expense->description) {
            $changes['description'] = trim($data['description']);
        }
        if ($changes === []) {
            return back()->with('success', 'Nothing changed.');
        }
        $jobs = $expense->allocations()->whereNotNull('work_job_id')->pluck('work_job_id');
        try {
            $expense = $this->expenses->correct($expense, $changes, 'you', 'Changed on the job’s cost sheet');
        } catch (RateUnavailable|\InvalidArgumentException $e) {
            $message = str_starts_with($e->getMessage(), 'It’s split into parts') ? 'It’s split into parts of your own, so its amount and tax year stay: open it to change the parts.' : $e->getMessage();

            return back()->withErrors([isset($changes['amount_minor']) ? 'amount' : (isset($changes['spent_on']) ? 'spent_on' : 'description') => $message]);
        }
        $jobs = $jobs->merge($expense->allocations()->whereNotNull('work_job_id')->pluck('work_job_id'))->unique()->values();
        $ref = 'exp:'.$expense->id.'#';
        $drafts = Invoice::query()->where('status', 'draft')
            ->where(fn ($q) => $q->whereIn('work_job_id', $jobs->all() ?: [0])->orWhereHas('lines', fn ($q) => $q->where('source_ref', 'like', $ref.'%')))
            ->orderBy('id')->get();
        foreach ($drafts as $draft) {
            try {
                $sync->sync($draft);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return back()->with('success', 'Saved.'.($drafts->isNotEmpty() ? ' Its draft invoice follows, unless you typed that line’s amount yourself.' : ''));
    }

    /** An amount as typed, in the currency's own minor units (Money::parseIn: none for yen, three places for dinars). */
    private function minor(string $amount, string $currency): int
    {
        $minor = Money::parseIn($amount, strtoupper($currency));
        if ($minor === null || $minor === 0) {
            throw new \InvalidArgumentException('Enter an amount.');
        }

        return $minor;
    }
}
