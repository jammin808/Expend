<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TravelItem extends Model
{
    public const KINDS = [
        'hotel' => 'Hotel', 'rail' => 'Train', 'taxi' => 'Taxi or ride', 'flight' => 'Flight', 'car_hire' => 'Car hire',
        'coach' => 'Coach or bus', 'parking' => 'Parking', 'other' => 'Other travel',
    ];

    /** Journeys from one place to another at a set time: one record per journey (TravelReader::save). */
    public const JOURNEYS = ['rail', 'coach', 'flight'];

    /** The ledger category each kind of business travel goes to. */
    public const CATEGORY = [
        'hotel' => 'travel_accommodation', 'rail' => 'travel_rail', 'taxi' => 'travel_taxi', 'flight' => 'travel_flights',
        'car_hire' => 'travel_car_hire', 'coach' => 'travel_local', 'parking' => 'travel_parking', 'other' => 'travel_local',
    ];

    public const DECISIONS = [
        'business' => 'Business', 'personal' => 'Personal', 'mixed' => 'Part business', 'client_booked' => 'Booked and paid by the client',
        'recharge' => 'Business, recharged to the client',
    ];

    protected $fillable = [
        'kind', 'provider', 'reference', 'status', 'starts_on', 'ends_on', 'start_time', 'place', 'destination', 'postcode',
        'amount_minor', 'currency', 'amount_by', 'read_amount_minor', 'price_with_id', 'card', 'payment', 'booked_for', 'booker', 'source', 'evidence', 'unverified_count', 'document_id', 'source_sent_at',
        'bank_transaction_id', 'work_job_id', 'job_linked_by', 'suggestion', 'decision', 'business_nights', 'decided_at', 'note',
    ];

    protected $casts = [
        'starts_on' => 'date', 'ends_on' => 'date', 'amount_minor' => 'integer', 'read_amount_minor' => 'integer', 'price_with_id' => 'integer', 'evidence' => 'array', 'suggestion' => 'array',
        'decided_at' => 'datetime', 'source_sent_at' => 'datetime', 'business_nights' => 'integer', 'unverified_count' => 'integer',
    ];

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    /** The other journey on the same order whose price covers this one (TravelPrices). */
    public function pricedWith(): BelongsTo
    {
        return $this->belongsTo(TravelItem::class, 'price_with_id');
    }

    /** Whether you typed its price yourself (TravelPrices::setByYou): a later read of the email never changes it. */
    public function priceIsYours(): bool
    {
        return $this->amount_by === 'you';
    }

    /** The price the email gave, whoever's price is in use. */
    public function readAmount(): ?int
    {
        return $this->priceIsYours() ? $this->read_amount_minor : $this->amount_minor;
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(BankTransaction::class, 'bank_transaction_id');
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(WorkJob::class, 'work_job_id');
    }

    /**
     * Bookings that say they were paid but have no payment linked yet, a while after the trip: the "No payment found"
     * check. Not when you decided it's personal or the client paid, and not while it's undecided and Expend suggested
     * it's personal (a personal trip's payment isn't looked for; deciding it's business brings the check back).
     */
    public function scopePaymentMissing(Builder $q, int $graceDays = 10): Builder
    {
        return $q->whereNull('bank_transaction_id')->whereNotNull('amount_minor')->where('amount_minor', '!=', 0)->where('status', '!=', 'cancelled')
            ->whereIn('payment', ['paid', 'pay_at_property'])
            ->where(fn ($q) => $q->whereNull('decision')->orWhereNotIn('decision', ['client_booked', 'personal']))
            ->where(fn ($q) => $q->whereNotNull('decision')->orWhereNull('suggestion->decision')->orWhere('suggestion->decision', '!=', 'personal'))
            ->whereDate('starts_on', '<', now()->subDays($graceDays));
    }

    /** The same check for one item already loaded (the connections map), with its own date: the end of the stay. */
    public function paymentMissing(int $graceDays = 10): bool
    {
        return ! $this->bank_transaction_id && $this->amount_minor && $this->status !== 'cancelled' && in_array($this->payment, ['paid', 'pay_at_property'], true)
            && ! in_array($this->decision, ['client_booked', 'personal'], true)
            && ($this->decision !== null || ($this->suggestion['decision'] ?? null) !== 'personal')
            && ($this->ends_on ?? $this->starts_on)->lt(now()->subDays($graceDays));
    }

    /** Nights of a hotel stay (the evening dates), or the single travel day for a journey. */
    public function nights(): array
    {
        $end = $this->ends_on && $this->ends_on->gt($this->starts_on) ? $this->ends_on : $this->starts_on->copy()->addDay();
        $nights = [];
        for ($d = $this->starts_on->copy(); $d->lt($end) && count($nights) < 60; $d->addDay()) {
            $nights[] = $d->format('Y-m-d');
        }

        return $nights;
    }
}
