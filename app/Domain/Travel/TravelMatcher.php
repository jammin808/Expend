<?php

namespace App\Domain\Travel;

use App\Domain\Audit\AuditLog;
use App\Domain\Intel\Provenance;
use App\Domain\Intel\Vetoes;
use App\Domain\Jobs\JobCostRule;
use App\Domain\Ledger\AllocationWriter;
use App\Domain\Matching\OwnAccounts;
use App\Models\Account;
use App\Models\Allocation;
use App\Models\BankTransaction;
use App\Models\Category;
use App\Models\TaxYear;
use App\Models\TravelItem;
use App\Models\Veto;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Proposes what each stay or journey is: lines it up with your jobs night by night (TravelDays), finds the
 * payment in your statements, and spots client-booked stays. The proposal is saved on the stay and, when a
 * payment is found, as an unconfirmed suggestion on that payment, which never overwrites anything you've
 * decided. Your own decision is applied by decide(). A payment you said isn't a stay's (booked by the client, or
 * "Not this one") is never found for it again (Intel\Vetoes).
 */
final class TravelMatcher
{
    /** How each provider usually appears on statements. */
    private const MERCHANT_WORDS = [
        'Booking.com' => ['BOOKING.COM', 'BOOKING COM'], 'Hotels.com' => ['HOTELS.COM', 'HOTELSCOM', 'EXPEDIA'], 'Expedia' => ['EXPEDIA'],
        'Premier Inn' => ['PREMIER INN', 'PREMIERINN', 'WHITBREAD'], 'Travelodge' => ['TRAVELODGE'],
        'IHG' => ['IHG', 'HOLIDAY INN', 'CROWNE PLAZA', 'HOTEL INDIGO', 'INTERCONTINENTAL'], 'Airbnb' => ['AIRBNB'],
        'Uber' => ['UBER'], 'Bolt' => ['BOLT'], 'FREENOW' => ['FREENOW', 'FREE NOW', 'MYTAXI'], 'Addison Lee' => ['ADDISON LEE'],
        'Trainline' => ['TRAINLINE'], 'LNER' => ['LNER'], 'GWR' => ['GWR', 'GREAT WESTERN'], 'Avanti West Coast' => ['AVANTI'],
        'National Express' => ['NATIONAL EXPRESS'], 'easyJet' => ['EASYJET'], 'British Airways' => ['BRITISH A', 'BA.COM'], 'Ryanair' => ['RYANAIR'],
        'Enterprise' => ['ENTERPRISE'], 'Hertz' => ['HERTZ'], 'Avis' => ['AVIS'], 'Europcar' => ['EUROPCAR'], 'Sixt' => ['SIXT'], 'Zipcar' => ['ZIPCAR'],
        'JustPark' => ['JUSTPARK'], 'RingGo' => ['RINGGO'], 'PayByPhone' => ['PAYBYPHONE'], 'NCP' => ['NCP'],
    ];

    public function __construct(private TravelDays $days, private AllocationWriter $writer) {}

    public function suggest(TravelItem $item): void
    {
        if ($item->decided_at) {
            return;
        }
        if ($item->status === 'cancelled') {
            $item->update(['suggestion' => ['decision' => 'cancelled', 'reasons' => ['Cancelled. If you paid, a refund should follow; anything kept as a cancellation charge goes to your Inbox.']]]);

            return;
        }

        // A journey paid with another on its order (TravelPrices) has no payment of its own: one the matcher linked to it
        // before is the order's, so it's let go for the journey that carries the price.
        if (self::paidWithOther($item) && $item->bank_transaction_id !== null) {
            $this->letGoOfPayment($item);
            $item->refresh();
        }
        $payment = $item->transaction && ! in_array((int) $item->bank_transaction_id, self::notItsPayments($item), true) ? $item->transaction : $this->findPayment($item);
        $verdicts = $item->kind === 'hotel'
            ? $this->days->stayNights($item->nights())
            : [['date' => $item->starts_on->format('Y-m-d')] + $this->days->journey($item)];

        $business = count(array_filter($verdicts, fn ($v) => $v['verdict'] === 'business'));
        $review = count(array_filter($verdicts, fn ($v) => $v['verdict'] === 'review'));
        $personal = count($verdicts) - $business - $review;
        // A stay with no job around any night (TravelDays::stayNights), or a journey with no job that day near a stay or a
        // station you work at (TravelDays::journey): yours to check, but nothing points to a job, even one you linked it
        // to, so its payment stays personal and it isn't taken for client-booked.
        $noJob = $verdicts !== [] && ! array_filter($verdicts, fn ($v) => $v['verdict'] !== 'review' || $v['job']);
        $jobCounts = array_count_values(array_filter(array_map(fn ($v) => $v['job']?->id, $verdicts)));
        arsort($jobCounts);
        $jobId = array_key_first($jobCounts);
        if ($item->job_linked_by === 'you') {
            $jobId = $item->work_job_id; // the job you linked it to (or none, if you unlinked it) is the one used
        }
        $decision = match (true) {
            $review > 0 => 'review',
            $business === count($verdicts) => 'business',
            $business === 0 => 'personal',
            default => 'mixed',
        };
        $reasons = array_map(fn ($v) => ($item->kind === 'hotel' ? 'Night of '.CarbonImmutable::parse($v['date'])->format('D j M').': ' : '')
            .ucfirst($v['verdict'] === 'review' ? 'check' : $v['verdict']).', '.$v['reason'], $verdicts);

        // Client-booked: the email says someone else pays, or nothing was paid long after the stay or flight (for a job:
        // a stay with no job in Expend and no payment found may be one you paid on a card you haven't imported).
        $over = ($item->ends_on ?? $item->starts_on)->copy()->addDays(7)->isPast();
        if (! $payment && $decision !== 'personal' && ($item->payment === 'paid_by_other' || (! $noJob && $over && in_array($item->kind, ['hotel', 'flight'], true) && $item->payment !== 'paid'))) {
            $decision = 'client_booked';
            $reasons[] = $item->payment === 'paid_by_other'
                ? 'The booking says it’s paid by '.($item->booker ?: 'someone else').', so there’s no cost to you'
                : 'No payment found in your statements a week after '.($item->kind === 'hotel' ? 'check-out' : 'the flight').': probably booked by the client. If you paid, import that card’s statement';
        } elseif (! $payment) {
            $reasons[] = $item->payment === 'pay_at_property' && ! $over ? 'Paid at the hotel: the payment should appear after check-out' : 'No matching payment found in your statements yet';
        }
        if ($item->unverified_count > 0) {
            $reasons[] = $item->unverified_count.' detail(s) couldn’t be checked against the email: look at it before deciding';
        }

        // Why: the nights lined up with your job days (its score is the nights for work), the job most of them are for,
        // and the payment found.
        $why = new Provenance('travel.match', ['travel:'.$item->id, $jobId ? 'job:'.$jobId : null, $payment ? 'tx:'.$payment->id : null], $business + $review,
            collect($jobCounts)->keys()->slice(1)->map(fn ($id) => ['ref' => 'job:'.$id, 'score' => $jobCounts[$id]]));
        $foundPayment = $payment !== null && $item->bank_transaction_id === null;
        $linksJob = $item->job_linked_by !== 'you' && ! $item->work_job_id && $jobId;
        DB::transaction(function () use ($item, $payment, $jobId, $decision, $business, $review, $verdicts, $reasons, $why, $foundPayment, $linksJob) {
            $item->update([
                'bank_transaction_id' => $payment?->id,
                // A job you linked (or unlinked) stays as you set it.
                'work_job_id' => $item->job_linked_by === 'you' ? $item->work_job_id : ($item->work_job_id ?? $jobId),
                'job_linked_by' => $item->job_linked_by === 'you' || $item->work_job_id ? $item->job_linked_by : ($jobId ? 'rules' : null),
                'suggestion' => [
                    'decision' => $decision, 'job_id' => $jobId, 'business_nights' => $business + $review, 'nights' => count($verdicts),
                    'reasons' => $reasons, 'at' => now()->toIso8601String(),
                ],
            ]);
            // The links this made on its own, with why (only while they stay as made: see LinkProvenance::current).
            if ($foundPayment) {
                $why->recordLink('travel_payment', 'travel:'.$item->id, 'tx:'.$payment->id);
            }
            if ($linksJob) {
                $why->recordLink('travel_job', 'travel:'.$item->id, 'job:'.$jobId);
            }
        });

        // The same proposal goes on the payment, unconfirmed. "Check" nights are proposed as business, the rest
        // as personal, so a stay with any personal night is split. A stay or journey to check with no job is proposed as personal
        // until you say what it was for (nothing is claimed without a job or your say). Locked years and your own
        // decisions are left alone.
        if ($payment && in_array($decision, ['business', 'personal', 'mixed', 'review'], true) && ! $this->isLocked($payment)) {
            $kind = match (true) {
                $decision === 'personal', $decision === 'review' && (! $jobId || $noJob) => 'personal',
                $decision === 'mixed', $decision === 'review' && $personal > 0 => 'mixed',
                default => 'business',
            };
            $lines = $this->lines($item, $payment->amount_pence, $kind, $jobId, $business + $review);
            $this->writer->decide($payment, $lines, 'matcher', false, $this->summary($item).': '.implode('; ', array_slice($reasons, 0, 3)), null, $why);
        }
    }

    /**
     * Your decision on a stay or journey. It's applied to its payment too, as your own confirmed decision,
     * unless you've already decided that payment yourself (then it's left as you set it). What automation put on the
     * payment is replaced by this later decision of yours, even when it's confirmed: a rule that confirms on its own
     * (a learned "always do this"), or a suggestion you accepted. The change is in the payment's history.
     *
     * $by 'system': Expend applying your rule that a cost on a job is a business expense (Jobs\JobCostRule, its
     * backfill), never a choice of its own. Its payment is then written as an automatic decision you allowed ('policy',
     * confirmed, method jobs.business), never over a decision you made or confirmed, and the stay's history names Expend
     * with $reason.
     *
     * @return string what happened to the payment, for the message you see ('refused': $by 'system' and the payment
     *                is someone else's to decide)
     */
    public function decide(TravelItem $item, string $decision, ?int $jobId, ?int $businessNights, ?string $note, string $by = 'you', ?string $reason = null, bool $leavePayment = false): string
    {
        $nights = count($item->nights());
        $businessNights = $decision === 'mixed' ? max(1, min($nights - 1, (int) $businessNights)) : null;
        $payment = $item->transaction;
        if ($payment && $decision !== 'client_booked' && $this->isLocked($payment)) {
            throw new \RuntimeException("Its payment is in a locked tax year ({$payment->tax_year}). Unlock the year to change it.");
        }

        $outcome = DB::transaction(function () use ($item, $decision, $jobId, $businessNights, $note, $nights, $payment, $by, $reason, $leavePayment) {
            $outcome = 'none';
            $existing = $payment?->allocations()->get();
            if ($payment && $leavePayment) {
                // The caller decides the payment itself (Jobs\JobCostRule: a share of your own on it is kept).
                $outcome = 'kept';
            } elseif ($payment && $decision === 'client_booked') {
                // Booked and paid by the client: the payment isn't this stay's. Take back any automatic suggestion:
                // the matcher withdraws its own suggestion (your decision is the stay's, recorded below).
                if ($payment->allocations()->get()->every(fn ($a) => ! $a->is_manual && $a->confirmed_at === null) && ! $this->isLocked($payment)) {
                    $this->writer->clear($payment, 'Not this stay’s payment: booked by the client', 'matcher');
                }
                $item->bank_transaction_id = null;
                // Remembered, so that payment is never found for it again (if you reopen the stay, say).
                Vetoes::record('travel_payment', 'travel:'.$item->id, 'tx:'.$payment->id, reasonCode: 'client_booked');
                $outcome = 'unlinked';
            } elseif ($payment && $existing->contains(fn ($a) => $a->is_manual) && ! self::stayWrote($item, $existing) && ! JobCostRule::wroteForLink($item, $payment, $existing)) {
                // Only a decision you made on the payment itself is kept (see above): not what this stay's own decision
                // wrote on it, nor what linking it to a job wrote (Jobs\JobCostRule), which your later decision replaces.
                $outcome = 'kept';
            } elseif ($payment) {
                $kind = match ($decision) {
                    'personal' => 'personal', 'mixed' => 'mixed', default => 'business',
                };
                $lines = $this->lines($item, $payment->amount_pence, $kind, $jobId, $businessNights ?? $nights,
                    $decision === 'recharge' ? 'Recharged to the client' : $note);
                if ($by === 'you') {
                    $this->writer->decide($payment, $lines, 'you', true, $this->summary($item).': '.(TravelItem::DECISIONS[$decision] ?? $decision));
                    $outcome = 'applied';
                } else {
                    // Your rule, applied by Expend: an automatic decision you allowed, replacing only automatic suggestions,
                    // and what this stay's own earlier decision wrote on its payment (the stay is being decided again).
                    if ($existing->contains(fn ($a) => $a->is_manual || $a->confirmed_at !== null) && self::stayWrote($item, $existing)) {
                        $this->writer->clear($payment, $reason ?? $this->summary($item), $by);
                    }
                    $done = $this->writer->decide($payment, $lines, 'policy', true, $reason ?? $this->summary($item), null,
                        new Provenance('jobs.business', ['travel:'.$item->id, $jobId ? 'job:'.$jobId : null]), true);
                    $outcome = $done ? 'applied' : 'refused';
                }
            }

            $item->fill([
                'decision' => $decision, 'work_job_id' => $decision === 'personal' ? $jobId : ($jobId ?? $item->work_job_id), 'job_linked_by' => 'you',
                'business_nights' => $businessNights, 'decided_at' => now(), 'note' => $note,
            ])->save();
            AuditLog::record('travel.decided', $item, null, ['decision' => $decision, 'job_id' => $jobId, 'business_nights' => $businessNights, 'note' => $note, 'payment' => $outcome],
                $by === 'you' ? null : $reason, $by === 'you' ? null : $by);
            if ($by === 'you' && $decision === 'personal' && $item->work_job_id !== null) {
                // Personal, yet on a job: yours to keep, and listed for you as a possible mismatch (a cost on a job is
                // a business expense, your rule).
                JobCostRule::flag('travel:'.$item->id, (int) $item->work_job_id, 'personal', JobCostRule::travelWords($item));
            }

            return $outcome;
        });
        if ($item->kind === 'hotel') {
            $this->journeysAround($item);
        }

        return $outcome;
    }

    /**
     * A stay decided: the journeys around it you haven't decided are suggested again, so one no longer says
     * "a hotel stay at …" once you've said that stay was personal (TravelDays::journey).
     */
    private function journeysAround(TravelItem $stay): void
    {
        $out = $stay->ends_on ?? $stay->starts_on->copy()->addDay();
        $journeys = TravelItem::query()->whereIn('kind', TravelItem::JOURNEYS)->whereNull('decided_at')->where('status', '!=', 'cancelled')
            ->whereDate('starts_on', '>=', $stay->starts_on->copy()->subDay()->format('Y-m-d'))->whereDate('starts_on', '<=', $out->format('Y-m-d'))
            ->orderBy('id')->get();
        foreach ($journeys as $journey) {
            try {
                $this->suggest($journey);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    private function isLocked(BankTransaction $payment): bool
    {
        return TaxYear::query()->where('label', $payment->tax_year)->whereNotNull('locked_at')->exists();
    }

    /**
     * The payment for a stay or journey: a statement line naming the provider (hotel brand for pay-at-hotel
     * stays) at the same amount, or, abroad, the same original amount and currency; and a sensible date.
     * Without an amount to compare, a match only counts when it's the only one.
     */
    public function findPayment(TravelItem $item): ?BankTransaction
    {
        if (self::paidWithOther($item)) {
            return null; // its order's payment is the journey's that carries the price
        }
        $booked = CarbonImmutable::parse($item->document?->received_at ?? $item->starts_on);
        $from = ($booked->lt($item->starts_on) ? $booked : CarbonImmutable::parse($item->starts_on))->subDays(3);
        $to = CarbonImmutable::parse($item->ends_on ?? $item->starts_on)->addDays(10);
        $locked = TaxYear::query()->whereNotNull('locked_at')->pluck('label');
        $taken = TravelItem::query()->whereNotNull('bank_transaction_id')->where('id', '!=', $item->id)->pluck('bank_transaction_id')
            // and payments you said aren't this one's (Intel\Vetoes)
            ->merge(self::notItsPayments($item));

        // A payment with a part that's spending: a stay paid together with a top-up is still found.
        $base = fn () => OwnAccounts::scopeWithSpendingLines(BankTransaction::query())->where('amount_pence', '<', 0)
            ->whereBetween('posted_on', [$from->format('Y-m-d'), $to->format('Y-m-d')])
            ->whereNotIn('id', $taken)->whereNotIn('tax_year', $locked)
            ->where('description', 'not like', '%UBER%EATS%');
        $sameAmount = function ($q) use ($item) {
            if (! $item->amount_minor) {
                return $q;
            }

            if ($item->currency === 'GBP') {
                return $q->where('amount_pence', -$item->amount_minor);
            }
            // A booking's price is kept in hundredths of its currency; a statement line's other currency in that
            // currency's own units (¥15,000 is 15000). Either the account's own currency (a euro pocket) or the one
            // the shop charged in ($90.00 paid from the euro account).
            $own = Money::fromHundredths($item->amount_minor, $item->currency);

            return $q->where(fn ($q) => $q->where(fn ($q) => $q->where('original_currency', $item->currency)->whereIn('original_amount_minor', [$own, -$own]))
                ->orWhere(fn ($q) => $q->where('merchant_currency', $item->currency)->whereIn('merchant_amount_minor', [$own, -$own])));
        };
        $named = function ($q, array $words) {
            return $q->where(function ($q) use ($words) {
                foreach (array_filter($words) as $word) {
                    $like = '%'.addcslashes($word, '%_\\').'%';
                    $q->orWhere('description', 'like', $like)->orWhere('counterparty', 'like', $like);
                }
            });
        };
        $target = CarbonImmutable::parse($item->payment === 'pay_at_property' ? ($item->ends_on ?? $item->starts_on) : $booked);
        $closest = fn ($candidates) => $candidates->sortBy(fn (BankTransaction $t) => abs($t->effectiveDate()->diffInDays($target)))->first();
        // The card the email says paid ("Card Type: American Express"): of several payments, the ones on that card's
        // account, when you have one.
        // Only among payments that name the provider: a card alone never makes an unnamed payment this one's.
        $cardProvider = TravelPrices::cardProvider($item->card);
        $cardAccounts = $cardProvider ? Account::query()->where('provider', $cardProvider)->pluck('id')->map(fn ($id) => (int) $id)->all() : [];
        $byCard = function ($candidates) use ($cardAccounts) {
            $on = $candidates->filter(fn (BankTransaction $t) => in_array((int) $t->account_id, $cardAccounts, true));

            return $on->isNotEmpty() ? $on->values() : $candidates;
        };

        // 1. Named after the provider (or, for a pay-at-hotel stay, the hotel's own name) at the same amount.
        $words = self::MERCHANT_WORDS[$item->provider] ?? [strtoupper($item->provider)];
        if ($item->kind === 'hotel' && $item->place) {
            $words[] = strtoupper(implode(' ', array_slice(preg_split('/[\s,]+/', $item->place), 0, 2)));
        }
        if ($item->amount_minor) {
            $match = $named($sameAmount($base()), $words)->orderBy('posted_on')->limit(20)->get();
            if ($match->isNotEmpty()) {
                return $closest($byCard($match));
            }
            // 2. The same amount, but the statement doesn't name the provider: only a single exact match counts.
            $match = $sameAmount($base())->limit(2)->get();

            return $match->count() === 1 ? $match->first() : null;
        }

        // 3. No amount to compare: only when exactly one payment names the provider.
        $match = $named($base(), self::MERCHANT_WORDS[$item->provider] ?? [strtoupper($item->provider)])->limit(2)->get();

        return $match->count() === 1 ? $match->first() : null;
    }

    /** A journey paid with another on its order: no price of its own, so no payment of its own (TravelPrices). */
    public static function paidWithOther(TravelItem $item): bool
    {
        return $item->price_with_id !== null && $item->amount_minor === null && ! $item->priceIsYours();
    }

    /**
     * A journey that's paid with another on its order lets go of the payment the matcher found for it (only the matcher
     * links a journey's payment, and only while you haven't decided it), and the matcher takes back its own suggestion on
     * that payment. Audited as Expend's. Not remembered as "not this one": the order's other journey can take it.
     */
    private function letGoOfPayment(TravelItem $item): void
    {
        DB::transaction(function () use ($item) {
            AuditLog::lockHead();
            $item = TravelItem::query()->whereKey($item->id)->lockForUpdate()->first();
            if (! $item || $item->decided_at !== null || $item->bank_transaction_id === null || ! self::paidWithOther($item)) {
                return;
            }
            $txId = (int) $item->bank_transaction_id;
            $item->update(['bank_transaction_id' => null]);
            AuditLog::record('travel.payment_unlinked', $item, ['bank_transaction_id' => $txId], ['bank_transaction_id' => null],
                'Paid with another journey on the same booking: the payment is that one’s', 'system');
            $tx = BankTransaction::query()->with('allocations')->find($txId);
            if ($tx && ! $this->isLocked($tx) && $tx->allocations->isNotEmpty()
                && $tx->allocations->every(fn ($a) => ! $a->is_manual && $a->confirmed_at === null && $a->decided_by === 'matcher')) {
                $this->writer->clear($tx, 'Paid with another journey on the same booking', 'matcher');
            }
        });
    }

    /**
     * You said a payment isn't this stay's or journey's ("Not this one" on the link at /intel/proposals, or on the
     * payment's suggestion in the Inbox): the stay no longer points at it, the matcher takes back its own suggestion on
     * the payment (unless it's gone already, or is yours), and it's remembered, so that payment is never found for it
     * again. Audited, as the surrounding AuditContext's actor ('you' outside one). A stay you've decided is left alone;
     * a payment in a locked year can't be changed (refused, and nothing is unlinked).
     *
     * @return bool whether it was unlinked (false when the stay no longer points at that payment, or is decided)
     */
    public function notItsPayment(TravelItem $item, int $txId, ?string $reasonCode = null, ?string $reason = null): bool
    {
        return DB::transaction(function () use ($item, $txId, $reasonCode, $reason) {
            $item = TravelItem::query()->whereKey($item->id)->lockForUpdate()->first();
            if (! $item || (int) $item->bank_transaction_id !== $txId || $item->decided_at !== null) {
                return false;
            }
            $item->update(['bank_transaction_id' => null]);
            AuditLog::record('travel.payment_unlinked', $item, ['bank_transaction_id' => $txId], ['bank_transaction_id' => null], $reason ?? 'Not its payment');
            $tx = BankTransaction::query()->with('allocations')->find($txId);
            if ($tx && $tx->allocations->isNotEmpty()
                && $tx->allocations->every(fn ($a) => ! $a->is_manual && $a->confirmed_at === null && $a->decided_by === 'matcher')) {
                $this->writer->clear($tx, 'Not the payment for '.($item->place ?: $item->provider), 'matcher');
            }
            Vetoes::record('travel_payment', 'travel:'.$item->id, 'tx:'.$txId, reasonCode: $reasonCode, reason: $reason);

            return true;
        });
    }

    /**
     * The payments you said aren't this stay's or journey's (it was booked by the client, or "Not this one").
     *
     * @return list<int>
     */
    public static function notItsPayments(TravelItem $item): array
    {
        return Veto::query()->active()->where('relation', 'travel_payment')->where('subject_ref', 'travel:'.$item->id)->pluck('object_ref')
            ->map(fn ($r) => preg_match('/^tx:(\d+)$/', (string) $r, $m) ? (int) $m[1] : null)->filter()->values()->all();
    }

    private function lines(TravelItem $item, int $amount, string $kind, ?int $jobId, int $businessNights, ?string $note = null): array
    {
        $category = Category::query()->where('code', TravelItem::CATEGORY[$item->kind] ?? 'travel_local')->value('id');
        if ($kind === 'personal') {
            return AllocationWriter::lines($amount, 'personal', null, null, 100, $note);
        }
        $nights = count($item->nights());
        if ($kind !== 'mixed' || $item->kind !== 'hotel' || $businessNights >= $nights) {
            return AllocationWriter::lines($amount, 'business_expense', $category, $jobId, 100, $note);
        }

        // Split by nights; any odd penny goes to the personal part.
        $businessPart = -intdiv(abs($amount) * max(0, $businessNights), $nights);
        $lines = [];
        if ($businessPart !== 0) {
            $lines[] = ['kind' => 'business_expense', 'category_id' => $category, 'work_job_id' => $jobId, 'amount_pence' => $businessPart, 'business_use_pct' => 100,
                'note' => trim("{$businessNights} of {$nights} nights for work. ".$note)];
        }
        $lines[] = ['kind' => 'personal', 'category_id' => null, 'work_job_id' => null, 'amount_pence' => $amount - $businessPart, 'business_use_pct' => null, 'note' => $note];

        return $lines;
    }

    /**
     * Whether a payment's lines you made or confirmed are what this stay's own decision wrote on it (decide(): its
     * reason starts with the stay in words), rather than a decision you made on the payment itself.
     *
     * @param  Collection<int, Allocation>  $allocations
     */
    public static function stayWrote(TravelItem $item, Collection $allocations): bool
    {
        $decided = $allocations->filter(fn ($a) => $a->is_manual || $a->confirmed_at !== null);
        $prefix = self::summary($item).': ';

        return $decided->isNotEmpty() && $decided->every(fn ($a) => $a->decided_by === 'you' && str_starts_with((string) $a->reason, $prefix));
    }

    private static function summary(TravelItem $item): string
    {
        $when = $item->kind === 'hotel'
            ? count($item->nights()).' night'.(count($item->nights()) === 1 ? '' : 's').' from '.$item->starts_on->format('j M Y')
            : $item->starts_on->format('j M Y');

        return trim(($item->place ?: $item->provider).' ('.(TravelItem::KINDS[$item->kind] ?? $item->kind).', '.$when.')');
    }
}
