<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A calendar Expend reads: one of your Google calendars (kind api; read only while ticked, your main one ticked at first)
 * or the secret-address feed (kind ics). It keeps Google's place in its change list (sync_token), the page a full read
 * stopped at (full_page_token), and when the last run that read every page started (last_ok_at): a change counts once a
 * second whole check has seen nothing newer (Calendar\CalendarVersions::settled).
 */
class CalendarSource extends Model
{
    public const KINDS = ['api', 'ics'];

    /** The name shown for your main calendar when Google won't say which calendars you have. */
    public const PRIMARY_NAME = 'Your calendar';

    /** The name shown for the secret-address feed. */
    public const FEED_NAME = 'Secret address';

    protected $guarded = ['id'];

    protected $hidden = ['sync_token', 'full_page_token'];

    protected $casts = [
        'is_primary' => 'boolean', 'selected' => 'boolean',
        'full_started_at' => 'datetime', 'last_full_at' => 'datetime', 'last_started_at' => 'datetime', 'last_ok_at' => 'datetime',
        'last_error_at' => 'datetime',
    ];

    /** @param  Builder<CalendarSource>  $query */
    public function scopeApi(Builder $query): void
    {
        $query->where('kind', 'api');
    }

    /** @param  Builder<CalendarSource>  $query */
    public function scopeTicked(Builder $query): void
    {
        $query->where('selected', true);
    }

    /** The feed's row, made the first time the feed is read (ticked: the feed is one calendar). */
    public static function feed(): self
    {
        return self::query()->where('kind', 'ics')->orderBy('id')->first()
            ?? self::query()->create(['kind' => 'ics', 'name' => self::FEED_NAME, 'selected' => true]);
    }

    /** @return HasMany<CalendarEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(CalendarEvent::class, 'source_id');
    }

    /** @return HasMany<CalendarEventVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(CalendarEventVersion::class, 'source_id');
    }
}
