<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What a cost was before linking it to a job made it a business expense (App\Domain\Jobs\JobCostRule): put back when
 * it's taken off that job, but only while it still says what the rule wrote ($after). Only metadata, never a second
 * record of the decision.
 *
 * @property string $subject_ref tx:12, exp:3, travel:7 or trip:7 (a mileage trip)
 * @property int $work_job_id
 * @property array|null $before
 * @property array $after
 * @property string $by who linked it: you, or system (the backfill, by your rule)
 */
class JobLinkRestore extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['work_job_id' => 'integer', 'before' => 'array', 'after' => 'array'];
}
