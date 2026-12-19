<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An entry in a calendar invitation that came by email (one row per entry in the .ics), read exactly, never by AI. Its
 * event_key is the calendar's own key for the entry, so the email and the entry meet on the same job.
 */
class CalendarInvite extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'sequence' => 'integer', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'all_day' => 'boolean', 'received_at' => 'datetime',
    ];

    /** @return BelongsTo<Document, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    /** @return BelongsTo<Document, $this> */
    public function email(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'email_document_id');
    }

    /** @return BelongsTo<WorkJob, $this> */
    public function job(): BelongsTo
    {
        return $this->belongsTo(WorkJob::class, 'work_job_id');
    }
}
