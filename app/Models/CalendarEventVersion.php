<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One content a calendar entry has had (M8's calendar_event_versions): its dates, title, place, your reply, and since
 * when it's the current one. superseded_at is set when the entry changes; missing_since and missing_why when it leaves
 * the calendar (gone, cancelled, its calendar unticked or removed: source, the switch from the feed: switch, or out of
 * the window read: window). Written by Calendar\CalendarVersions only; copies, not decisions, so not audited.
 */
class CalendarEventVersion extends Model
{
    /** Why an entry is no longer in the calendar. Only gone and cancelled can ever raise a to-do item. */
    public const MISSING = ['gone', 'cancelled', 'source', 'switch', 'window'];

    protected $guarded = ['id'];

    protected $casts = [
        'starts_at' => 'datetime', 'ends_at' => 'datetime', 'all_day' => 'boolean', 'sequence' => 'integer',
        'first_seen_at' => 'datetime', 'last_seen_at' => 'datetime', 'current_since' => 'datetime', 'superseded_at' => 'datetime',
        'missing_since' => 'datetime',
    ];

    /** @param  Builder<CalendarEventVersion>  $query */
    public function scopeCurrent(Builder $query): void
    {
        $query->whereNull('superseded_at');
    }

    /** @return BelongsTo<CalendarSource, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(CalendarSource::class, 'source_id');
    }

    /** The UK date it starts on (all-day entries are stored as dates, timed ones in UTC), as CalendarEvent::day(). */
    public function day(): string
    {
        return ($this->all_day ? $this->starts_at->copy() : $this->starts_at->copy()->setTimezone(CalendarEvent::TZ))->format('Y-m-d');
    }
}
