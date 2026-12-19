<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A file attached to a calendar entry (a call sheet in Google Drive). Fetched into Expend as a document only when the
 * entry looks like work; one your account can't open is not_shared (a to-do item asks you to get it forwarded).
 */
class CalendarAttachment extends Model
{
    public const STATUSES = ['waiting', 'fetched', 'not_shared', 'too_big', 'skipped', 'failed', 'no_access'];

    protected $guarded = ['id'];

    protected $casts = [
        'tries' => 'integer', 'drive_modified_at' => 'datetime', 'first_seen_at' => 'datetime', 'fetched_at' => 'datetime', 'gone_at' => 'datetime',
    ];

    /** @return BelongsTo<Document, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
