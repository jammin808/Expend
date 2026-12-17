<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One run of the hourly Gmail check (App\Domain\Gmail\GmailChangeCheck): how it was started (hourly, the Check now
 * button, or a follow-up it queued itself), how it found new mail (Gmail's change log, or a search of the last 14 days),
 * and what it saw, kept and skipped. Skipped mail is counted (skipped_by, by why), never stored.
 */
class MailCheck extends Model
{
    public const TRIGGERS = ['hourly', 'button', 'more'];

    public const STATUSES = ['running', 'done', 'partial', 'blind', 'failed'];

    protected $guarded = ['id'];

    protected $casts = [
        'skipped_by' => 'array', 'seen' => 'integer', 'kept' => 'integer', 'skipped' => 'integer', 'po_jobs' => 'integer',
        'threads' => 'integer', 'labelled' => 'integer', 'unlabelled' => 'integer',
        'started_at' => 'datetime', 'finished_at' => 'datetime',
    ];
}
