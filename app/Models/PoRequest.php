<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A PO request Expend put in your Gmail drafts for a job: To one address, in the booking conversation when there is
 * one. Expend never sends it; it notices when you did (sent) or deleted it (deleted). One still open when you connect
 * another Google account is old_account: it stays in the other account's drafts, and Expend no longer looks at it.
 */
class PoRequest extends Model
{
    public const STATUSES = ['pending', 'drafted', 'sent', 'deleted', 'failed', 'old_account'];

    protected $guarded = ['id'];

    protected $casts = [
        'work_job_id' => 'integer', 'drafted_at' => 'datetime', 'sent_at' => 'datetime', 'checked_at' => 'datetime',
    ];

    public function job(): BelongsTo
    {
        return $this->belongsTo(WorkJob::class, 'work_job_id');
    }
}
