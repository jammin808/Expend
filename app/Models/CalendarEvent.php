<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An entry from your calendar: read from Google's own calendar reading (a calendar you ticked, source_id) or from the
 * secret-address feed. Times are stored in UTC; all-day entries are dates. Use localStart(), localEnd() and day() for UK
 * time.
 *
 * The fields Google's reading adds (Stage C) are empty on rows the feed (or the release before) wrote, and empty reads as
 * before: status confirmed, event type default, organised by you, no files.
 */
class CalendarEvent extends Model
{
    public const TZ = 'Europe/London';

    /** Google's word for an entry it copied from an email (a hotel, a flight): shown, never a job. */
    public const FROM_GMAIL = 'fromGmail';

    protected $fillable = [
        'uid', 'recurrence_id', 'event_key', 'starts_at', 'ends_at', 'all_day', 'summary', 'location',
        'source_id', 'google_id', 'google_recurring_id', 'status', 'event_type', 'organiser_domain', 'organiser_self', 'guest_domains',
        'my_response', 'description', 'attachments_count', 'sequence', 'google_updated_at', 'seen_at', 'version_id',
    ];

    protected $casts = [
        'starts_at' => 'datetime', 'ends_at' => 'datetime', 'all_day' => 'boolean',
        'guest_domains' => 'array', 'google_updated_at' => 'datetime', 'seen_at' => 'datetime', 'sequence' => 'integer',
    ];

    protected static function booted(): void
    {
        // The key is kept with the entry so it can be found by it (CalendarSync sets it on the rows it loads).
        static::saving(function (CalendarEvent $event) {
            if ($event->isDirty(['uid', 'recurrence_id']) && ! $event->isDirty('event_key') && filled($event->uid)) {
                $event->event_key = self::keyFor($event->uid, $event->recurrence_id);
            }
        });
    }

    /**
     * A key that stays the same when the feed is reloaded and when the entry is moved: the UID for a one-off entry,
     * the UID and original start (RECURRENCE-ID) for an occurrence of a repeating one. Google's own reading uses the
     * same UID (its iCalUID) and the same original start (Calendar\CalendarKeys::rid), so both give one key.
     */
    public function key(): string
    {
        return self::keyFor($this->uid, $this->recurrence_id);
    }

    public static function keyFor(string $uid, ?string $recurrenceId): string
    {
        return sha1($uid.'|'.($recurrenceId ?? ''));
    }

    /** confirmed or tentative (rows the feed wrote: confirmed). */
    protected function status(): Attribute
    {
        return Attribute::make(get: fn (?string $value) => $value ?? 'confirmed');
    }

    /** default, or fromGmail (rows the feed wrote: default). */
    protected function eventType(): Attribute
    {
        return Attribute::make(get: fn (?string $value) => $value ?? 'default');
    }

    /** Whether you organised it (rows the feed wrote: yes, the feed can't say). */
    protected function organiserSelf(): Attribute
    {
        return Attribute::make(get: fn ($value) => $value === null ? true : (bool) $value);
    }

    /** How many files are attached (rows the feed wrote: none). */
    protected function attachmentsCount(): Attribute
    {
        return Attribute::make(get: fn ($value) => (int) ($value ?? 0));
    }

    /** A hotel or flight Google copied into your calendar from an email: shown, never a job. */
    public function isFromGmail(): bool
    {
        return $this->event_type === self::FROM_GMAIL;
    }

    /** @return BelongsTo<CalendarSource, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(CalendarSource::class, 'source_id');
    }

    /** @return BelongsTo<CalendarEventVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(CalendarEventVersion::class, 'version_id');
    }

    /** @return HasMany<CalendarAttachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(CalendarAttachment::class, 'event_key', 'event_key');
    }

    public function localStart(): CarbonInterface
    {
        return $this->all_day ? $this->starts_at->copy() : $this->starts_at->copy()->setTimezone(self::TZ);
    }

    public function localEnd(): ?CarbonInterface
    {
        return $this->ends_at ? ($this->all_day ? $this->ends_at->copy() : $this->ends_at->copy()->setTimezone(self::TZ)) : null;
    }

    /** The UK date it starts on. */
    public function day(): string
    {
        return $this->localStart()->format('Y-m-d');
    }

    /** The last UK date the entry covers (an all-day entry ends at midnight the day after). */
    public function lastDay(): CarbonInterface
    {
        $start = $this->localStart();
        $end = $this->localEnd();
        if (! $end || $end->lte($start)) {
            return $start->copy()->startOfDay();
        }

        return ($end->format('H:i:s') === '00:00:00' ? $end->copy()->subDay() : $end)->startOfDay();
    }

    public function text(): string
    {
        return trim($this->summary."\n".$this->location);
    }
}
