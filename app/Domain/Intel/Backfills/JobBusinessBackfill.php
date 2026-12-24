<?php

namespace App\Domain\Intel\Backfills;

use App\Domain\Jobs\JobBusinessSweep;
use App\Models\Setting;

/**
 * Your rule "a cost linked to a job is a business expense", once, for what was linked before it (Dec 2026): stays and
 * journeys you linked and hadn't decided (or decided personal before linking) are made Business with their payment,
 * audited as Expend's (actor system) with the reason naming your rule; locked years and your own choices (personal,
 * not a business cost, a payment you decided personal) are kept and listed for you on the to-do list
 * (Jobs\JobBusinessSweep). Keeps its place in settings job_business_backfill_after; done once each kind reaches its end.
 * By hand: ledger:job-business (a dry run; --apply).
 */
final class JobBusinessBackfill implements Backfill
{
    public const NAME = 'job_business';

    public const AFTER = 'job_business_backfill_after';

    public function __construct(private JobBusinessSweep $sweep) {}

    public function name(): string
    {
        return self::NAME;
    }

    /** @return array{changed:int, done:bool} */
    public function run(int $chunk = 500): array
    {
        $after = Setting::get(self::AFTER);
        $r = $this->sweep->run(true, is_array($after) ? $after : [], $chunk);
        Setting::put(self::AFTER, $r['after']);

        return ['changed' => $r['changed'], 'done' => $r['done']];
    }
}
