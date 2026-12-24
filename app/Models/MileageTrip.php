<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string|null $decision business, personal, or null (as before: counted)
 * @property string|null $decided_by you or system
 */
class MileageTrip extends Model
{
    /** Business or personal. Null (no decision) counts, as every trip did before you could mark one personal. */
    public const DECISIONS = ['business' => 'Business', 'personal' => 'Personal'];

    protected $fillable = ['vehicle_id', 'work_job_id', 'trip_on', 'tax_year', 'from_place', 'to_place', 'miles', 'purpose', 'decision', 'decided_by', 'decided_at'];

    protected $casts = ['trip_on' => 'date', 'miles' => 'decimal:1', 'decided_at' => 'datetime'];

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(WorkJob::class, 'work_job_id');
    }

    /** Whether it counts in the mileage claim: anything but a trip you marked personal. */
    public function counts(): bool
    {
        return $this->decision !== 'personal';
    }

    /** Trips that count in the mileage claim (not personal). */
    public function scopeCounted(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('mileage_trips.decision')->orWhere('mileage_trips.decision', '!=', 'personal'));
    }
}
