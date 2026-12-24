<?php

namespace App\Http\Controllers;

use App\Domain\Ai\AiUsage;
use App\Domain\Documents\AiConfig;
use App\Domain\Gmail\GmailClient;
use App\Domain\Gmail\GmailScanner;
use App\Domain\Google\GoogleAuth;
use App\Domain\Invoices\InvoiceDraftSync;
use App\Domain\Matching\Suggester;
use App\Domain\Quick\QuickEntries;
use App\Domain\Travel\TravelMatcher;
use App\Domain\Travel\TravelPrices;
use App\Jobs\ReadTravelEmail;
use App\Jobs\ScanGmail;
use App\Models\BankTransaction;
use App\Models\GmailMessage;
use App\Models\Invoice;
use App\Models\Setting;
use App\Models\TravelItem;
use App\Models\Verification;
use App\Models\WorkJob;
use App\Support\Money;
use App\Support\UkTaxYear;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Throwable;

/** Hotel stays and journeys found in Gmail, lined up with your jobs, for you to decide. */
class TravelController extends Controller
{
    public function index(Request $request): Response
    {
        $label = UkTaxYear::fromLabel($request->query('year') ?: UkTaxYear::fromDate(now())->label())->label();
        $year = UkTaxYear::fromLabel($label);
        $from = $year->startsOn()->format('Y-m-d');
        $to = $year->endsOn()->format('Y-m-d');

        $items = TravelItem::query()->with(['document', 'transaction.account', 'job'])
            ->whereBetween('starts_on', [$from, $to])->orderBy('starts_on')->get();

        $checks = Verification::forMany('travel_item', $items->pluck('id'));
        $messages = GmailMessage::query()->whereBetween('sent_at', [$year->startsOn()->subMonths(2), $year->endsOn()->addMonth()->endOfDay()]);

        return Inertia::render('travel/index', [
            'year' => $label,
            'gmail' => [
                'configured' => GmailClient::configured(), 'connected' => GmailClient::connected(), 'account' => Setting::get('gmail_account'),
                'progress' => ScanGmail::progress($label), 'searches' => array_map(fn ($s) => $s['label'], GmailScanner::SEARCHES),
                // Only bookings waiting to be read: emails kept by a work search (a job's, the hourly check's, a PO
                // search's) aren't read as travel unless a hotels or travel search found them too (then their search
                // says so).
                'waiting' => (clone $messages)->where('status', 'stored')->whereNotIn('search', GmailScanner::JOB_SEARCHES)->count(),
                // Every year's, as one press reads them all again.
                'failed' => self::failedReads()->count(),
                // Booking emails of any year waiting to be read (after that press), so the page follows them.
                'queued' => GmailMessage::query()->where('status', 'stored')->whereNotNull('document_id')->whereNotIn('search', GmailScanner::JOB_SEARCHES)->count(),
            ],
            'aiReady' => AiConfig::ready() && Setting::get('ai_extraction') !== 'off',
            'items' => $items->map(fn (TravelItem $i) => self::row($i) + ['check' => $checks[$i->id] ?? null])->values(),
            'jobs' => WorkJob::query()->whereBetween('starts_on', [$year->startsOn()->subMonth(), $year->endsOn()->addMonth()])
                ->orderBy('starts_on')->get(['id', 'title', 'starts_on'])->map(fn ($j) => ['id' => $j->id, 'title' => $j->title, 'starts_on' => $j->starts_on->format('Y-m-d')]),
            'log' => (clone $messages)->latest('sent_at')->limit(200)->get()->map(fn (GmailMessage $m) => [
                'id' => $m->id, 'search' => $m->search, 'from' => $m->email_from, 'subject' => $m->subject,
                'sent_at' => $m->sent_at?->format('Y-m-d'), 'status' => $m->status, 'error' => $m->error, 'document_id' => $m->document_id,
            ]),
            'homePostcode' => Setting::get('home_postcode'),
            'decisions' => TravelItem::DECISIONS,
            'kinds' => TravelItem::KINDS,
        ]);
    }

    /** Start the Gmail searches for a tax year. */
    public function scan(Request $request): RedirectResponse
    {
        $data = $request->validate(['tax_year' => 'required|string|max:7', 'searches' => 'array', 'searches.*' => Rule::in(array_keys(GmailScanner::SEARCHES))]);
        if (! GmailClient::connected()) {
            return back()->with('error', 'Gmail isn’t connected: press '.GoogleAuth::BUTTON.' in Settings › Integrations.');
        }
        $label = UkTaxYear::fromLabel($data['tax_year'])->label();
        foreach ($data['searches'] ?? ['hotels', 'travel'] as $search) {
            ScanGmail::save($label, $search, ['found' => 0, 'new' => 0, 'state' => 'queued', 'error' => null, 'updated_at' => now()->toIso8601String()]);
            ScanGmail::dispatch($search, $label);
        }

        return back()->with('success', "Searching Gmail for {$label}. Results appear here as each email is read, usually within a few minutes.");
    }

    /** Re-run the checks: stays and journeys you haven't decided, and travel payments with no email (TfL, taxis, parking). */
    public function check(Request $request, TravelMatcher $matcher, Suggester $suggester): RedirectResponse
    {
        $label = UkTaxYear::fromLabel((string) $request->input('tax_year'))->label();
        $year = UkTaxYear::fromLabel($label);
        // Shared hosting stops long requests, so this works within a time budget and says if there's more to do.
        $started = microtime(true);
        $items = TravelItem::query()->whereNull('decided_at')->whereBetween('starts_on', [$year->startsOn(), $year->endsOn()])->get();
        $checked = $failed = 0;
        foreach ($items as $item) {
            if (microtime(true) - $started > 60) {
                break;
            }
            try {
                $matcher->suggest($item);
                $checked++;
            } catch (Throwable $e) {
                $failed++;
                report($e);
            }
        }
        $made = 0;
        if (microtime(true) - $started < 60) {
            $payments = BankTransaction::query()->where('tax_year', $label)->where('review_status', 'unreviewed')->whereDoesntHave('allocations')->limit(2000)->get();
            $made = $suggester->suggestFor($payments);
        }
        $rest = $items->count() - $checked - $failed;

        return back()->with($failed ? 'error' : 'success', "Checked {$checked} stays and journeys against your jobs and made {$made} new payment suggestions for your Inbox."
            .($failed ? " {$failed} couldn’t be checked (see the log)." : '').($rest > 0 ? " {$rest} are left: press it again to carry on." : ''));
    }

    public function decide(Request $request, TravelItem $item, TravelMatcher $matcher): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(array_keys(TravelItem::DECISIONS))],
            'job_id' => 'nullable|integer|exists:work_jobs,id',
            'business_nights' => 'nullable|integer|min:1|max:60',
            'note' => 'nullable|string|max:500',
        ]);
        try {
            $outcome = $matcher->decide($item, $data['decision'], $data['job_id'] ?? null, $data['business_nights'] ?? null, $data['note'] ?? null);
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', match ($outcome) {
            'applied' => 'Saved, and applied to its payment.',
            'kept' => 'Saved. You’d already decided its payment yourself, so that was left as you set it.',
            'unlinked' => 'Saved. The payment that had been matched to it is no longer linked.',
            default => 'Saved.',
        });
    }

    public function reopen(TravelItem $item, TravelMatcher $matcher): RedirectResponse
    {
        $item->update(['decision' => null, 'decided_at' => null, 'business_nights' => null]);
        try {
            $matcher->suggest($item->fresh());
        } catch (Throwable $e) {
            report($e);
        }

        return back()->with('success', 'Reopened. Its payment keeps your last decision until you decide again.');
    }

    /**
     * Your own price for a booking (a job's cost sheet): kept apart from the email's, which a later read never changes
     * (TravelPrices::setByYou, audited travel.price_set). Its payment is looked for again at that price (if you haven't
     * decided it), and the drafts it's on follow (a line whose amount you typed keeps yours). Bookings are priced in
     * hundredths of their currency, as invoices are.
     */
    public function price(Request $request, TravelItem $item, TravelMatcher $matcher, InvoiceDraftSync $sync): RedirectResponse
    {
        $data = $request->validate(['amount' => 'required|string|max:20']);
        if ($item->status === 'cancelled') {
            return back()->withErrors(['amount' => 'It’s cancelled, so there’s no price to set.']);
        }
        // Ten digits or more is over 100,000 whatever the rest says (and too big to read safely).
        if (preg_match('/\d{10,}/', str_replace([',', ' ', "\u{00A0}"], '', $data['amount']))) {
            return back()->withErrors(['amount' => 'That’s over 100,000: check the price.']);
        }
        try {
            $minor = Money::parse($data['amount']);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['amount' => $e->getMessage()]);
        } catch (\TypeError|\ValueError) {
            return back()->withErrors(['amount' => 'That’s over 100,000: check the price.']);
        }
        if ($minor === null || $minor <= 0) {
            return back()->withErrors(['amount' => 'Type a price above 0. If it cost you nothing, choose Not charged instead.']);
        }
        if ($minor > 10_000_000) {
            return back()->withErrors(['amount' => 'That’s over 100,000: check the price.']);
        }
        $item = TravelPrices::setByYou($item, $minor);
        self::afterPrice($item, $matcher, $sync);

        return back()->with('success', 'Price saved.');
    }

    /** Back to the price the email gave (TravelPrices::useRead, audited travel.price_reset). */
    public function usePrice(TravelItem $item, TravelMatcher $matcher, InvoiceDraftSync $sync): RedirectResponse
    {
        if (! $item->priceIsYours()) {
            return back()->with('success', 'It already uses the email’s price.');
        }
        $item = TravelPrices::useRead($item);
        self::afterPrice($item, $matcher, $sync);

        return back()->with('success', $item->amount_minor !== null ? 'Back to the email’s price.' : 'Back to no price: the email didn’t give one.');
    }

    /** A price changed: its payment looked for again (only while you haven't decided it), and its drafts brought up to date. */
    private static function afterPrice(TravelItem $item, TravelMatcher $matcher, InvoiceDraftSync $sync): void
    {
        try {
            $matcher->suggest($item->fresh());
        } catch (Throwable $e) {
            report($e);
        }
        $ref = 'travel:'.$item->id;
        $drafts = Invoice::query()->where('status', 'draft')
            ->where(fn ($q) => $q->when($item->work_job_id, fn ($q) => $q->where('work_job_id', $item->work_job_id))
                ->orWhereHas('lines', fn ($q) => $q->where('source_ref', $ref)->orWhere('source_ref', 'like', $ref.'#%')))
            ->orderBy('id')->get();
        foreach ($drafts as $draft) {
            try {
                $sync->sync($draft);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    public function reread(GmailMessage $message): RedirectResponse
    {
        $message->update(['status' => 'stored', 'error' => null]);
        ReadTravelEmail::dispatch($message->id);

        return back()->with('success', 'Reading it again.');
    }

    /**
     * Reads again every booking email that couldn't be read (an error from the AI service, or a cap that was reached),
     * in any year. Their calls are made for reading, so they keep within reading's share of the month's AI budget;
     * one refused for want of budget is left failed again, with the cap in its error.
     */
    public function rereadFailed(): RedirectResponse
    {
        if (! (AiConfig::ready() && Setting::get('ai_extraction') !== 'off')) {
            return back()->with('error', 'Reading with AI is off. Switch on reading documents in Settings › Integrations first.');
        }
        if (AiUsage::available('reading') < 0.01) {
            return back()->with('error', 'This month’s AI budget for reading is used up, so they’d fail again. Raise the monthly cap in Settings › Integrations, or press this next month.');
        }
        $ids = self::failedReads()->orderBy('id')->limit(self::REREAD_AT_ONCE)->pluck('id');
        $queued = 0;
        foreach ($ids as $id) {
            // Only one that's still failed: a press twice, or a read that finished meanwhile, isn't queued again.
            if (GmailMessage::query()->whereKey($id)->where('status', 'failed')->update(['status' => 'stored', 'error' => null])) {
                // On the reads queue, so Telegram presses and imports never wait behind them.
                ReadTravelEmail::dispatch($id)->onQueue(QuickEntries::READ_QUEUE);
                $queued++;
            }
        }
        $rest = self::failedReads()->count();
        if ($queued === 0) {
            return back()->with('success', $rest > 0 ? 'Nothing new to read: they’re already queued.' : 'They’re already being read.');
        }

        return back()->with('success', 'Reading '.$queued.' '.($queued === 1 ? 'email' : 'emails').' again.'
            .($rest > 0 ? " {$rest} more are left: press it again once these are done." : ''));
    }

    /** At most this many emails are queued by one press, so one press can't spend more than a few dollars. */
    public const REREAD_AT_ONCE = 400;

    /** Booking emails (hotels and travel, not the work searches) that couldn't be read and have something to read. */
    private static function failedReads(): Builder
    {
        return GmailMessage::query()->where('status', 'failed')->whereNotNull('document_id')->whereNotIn('search', GmailScanner::JOB_SEARCHES);
    }

    public static function row(TravelItem $i): array
    {
        return [
            'id' => $i->id, 'kind' => $i->kind, 'provider' => $i->provider, 'reference' => $i->reference, 'status' => $i->status,
            'starts_on' => $i->starts_on->format('Y-m-d'), 'ends_on' => $i->ends_on?->format('Y-m-d'), 'nights' => $i->kind === 'hotel' ? count($i->nights()) : null,
            'start_time' => $i->start_time, 'place' => $i->place, 'destination' => $i->destination, 'postcode' => $i->postcode,
            'amount_minor' => $i->amount_minor, 'currency' => $i->currency, 'price_by' => TravelPrices::origin($i), 'read_amount_minor' => $i->readAmount(),
            'payment' => $i->payment, 'booker' => $i->booker, 'booked_for' => $i->booked_for,
            'source' => $i->source, 'evidence' => $i->evidence ?? [], 'unverified_count' => $i->unverified_count,
            'document' => $i->document ? ['id' => $i->document->id, 'subject' => $i->document->email_subject ?: $i->document->original_name] : null,
            'transaction' => $i->transaction ? [
                'id' => $i->transaction->id, 'date' => $i->transaction->effectiveDate()->format('Y-m-d'), 'amount_pence' => $i->transaction->amount_pence,
                'description' => $i->transaction->description, 'account' => $i->transaction->account?->name, 'review_status' => $i->transaction->review_status,
            ] : null,
            'job' => $i->job ? ['id' => $i->job->id, 'title' => $i->job->title, 'starts_on' => $i->job->starts_on->format('Y-m-d')] : null,
            'suggestion' => $i->suggestion, 'decision' => $i->decision, 'business_nights' => $i->business_nights,
            'decided_at' => $i->decided_at?->format('Y-m-d H:i'), 'note' => $i->note,
        ];
    }
}
