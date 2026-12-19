<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Something Expend wrote to its own "Expend" calendar in Google (a job, a hold, a bill, an invoice due date, a tax date;
 * never an amount): the fixed event id it went under and a hash of what was sent, so only changes are written again.
 */
class OwnCalendarEvent extends Model
{
    public const STATUSES = ['written', 'deleted', 'failed'];

    protected $guarded = ['id'];

    protected $casts = ['written_at' => 'datetime'];
}
