<?php

namespace App\Domain\Travel;

use App\Domain\Jobs\JobDays;
use App\Models\JobDay;
use App\Models\Setting;
use App\Models\TravelItem;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;

/**
 * Lines up a night or a travel day against your jobs, and says business, personal or "needs review", with
 * the reason. The rules and their defaults are in Settings › Ledger:
 *
 *   - a night between two working days is business;
 *   - the night before the first day or after the last depends on distance from home and the job's times:
 *     under 12 miles needs review, 12–40 miles is business with an early start (night before) or late
 *     finish (night after) and otherwise needs review, over 40 miles is business;
 *   - a travel day is business on a working day, and on the day before or after when a stay or the
 *     distance makes it a travel day; days with no job are personal, except that a train, coach or flight
 *     around a hotel stay, or to or from a station you work at, is yours to check (journey()).
 */
final class TravelDays
{
    /**
     * A hotel stay with no job in Expend around any of its nights. Most of your stays are for work (a job you haven't
     * added yet, or one booked by the client), so it's yours to check rather than personal.
     */
    public const NO_JOB_STAY = 'no job in Expend that night or the next. Many of your stays are for work, so check it';

    /** @return array{verdict:string, job:?WorkJob, reason:string} */
    public function night(string $date): array
    {
        $n = CarbonImmutable::parse($date);
        $next = $n->addDay();
        $jobs = $this->jobsAround($n);

        [$tonight, $tomorrow] = [$n->format('Y-m-d'), $next->format('Y-m-d')];
        foreach ($jobs as $job) {
            if ($job->worksOn($tonight) && $job->worksOn($tomorrow)) {
                return $this->result('business', $job, 'between two working days of '.$this->name($job));
            }
        }
        foreach ($jobs as $job) {
            if ($job->worksOn($tomorrow)) {
                return $this->edge($job, 'before', $tomorrow);
            }
        }
        foreach ($jobs as $job) {
            if ($job->worksOn($tonight)) {
                return $this->edge($job, 'after', $tonight);
            }
        }

        return $this->result('personal', null, 'no job that day or the next');
    }

    /**
     * The nights of a hotel stay, as night(), except that a stay with no job around any of its nights is yours to check,
     * not personal: most of your stays are for work. A stay with a job on some nights keeps its other nights personal
     * (an extra night before or after the work), so its payment is split as before.
     *
     * @param  list<string>  $dates
     * @return list<array{date:string, verdict:string, job:?WorkJob, reason:string}>
     */
    public function stayNights(array $dates): array
    {
        $nights = array_map(fn (string $d) => ['date' => $d] + $this->night($d), $dates);
        $noJob = $nights !== [] && ! array_filter($nights, fn ($v) => $v['verdict'] !== 'personal' || $v['job']);

        return $noJob ? array_map(fn ($v) => ['date' => $v['date']] + $this->result('review', null, self::NO_JOB_STAY), $nights) : $nights;
    }

    /**
     * A train, coach or flight's day, as day(), except that one with no job that day is yours to check, not personal,
     * when a hotel stay covers it (the day before check-in, during it, or on check-out day: a stay that isn't cancelled
     * or decided personal) or it starts or ends at a station you work at (Settings › Ledger). A job that day still
     * decides it. Only a suggestion: with no job, nothing points to one, so its payment stays personal until you say.
     *
     * @return array{verdict:string, job:?WorkJob, reason:string}
     */
    public function journey(TravelItem $item): array
    {
        $date = $item->starts_on->format('Y-m-d');
        $day = $this->day($date);
        if ($day['verdict'] !== 'personal' || $day['job'] || ! in_array($item->kind, TravelItem::JOURNEYS, true)) {
            return $day;
        }
        if ($stay = $this->stayAround($date)) {
            $out = $stay->ends_on ?? $stay->starts_on->copy()->addDay();

            return $this->result('review', null, 'no job in Expend that day, but a hotel stay at '.($stay->place ?: $stay->provider)
                .' '.$stay->starts_on->format('j M').'–'.$out->format('j M').': business if the trip was for work');
        }
        foreach (['destination' => 'goes to', 'place' => 'leaves from'] as $field => $words) {
            if ($station = self::workStation($item->{$field})) {
                return $this->result('review', null, "no job in Expend that day, but it {$words} {$station}, where you often work: check it");
            }
        }

        return $day;
    }

    /** The stay around a travel day: checked in by the next day and not checked out before it. */
    private function stayAround(string $date): ?TravelItem
    {
        $d = CarbonImmutable::parse($date);

        return TravelItem::query()->where('kind', 'hotel')->where('status', '!=', 'cancelled')
            ->where(fn ($q) => $q->whereNull('decided_at')->orWhereNull('decision')->orWhere('decision', '!=', 'personal'))
            ->whereDate('starts_on', '<=', $d->addDay()->format('Y-m-d'))
            ->where(fn ($q) => $q->whereDate('ends_on', '>=', $date)->orWhere(fn ($q) => $q->whereNull('ends_on')->whereDate('starts_on', '>=', $d->subDay()->format('Y-m-d'))))
            ->orderBy('starts_on')->orderBy('id')->first();
    }

    /** The station you work at (Settings › Ledger) that this is, by its whole name in any case; null if none. */
    public static function workStation(?string $name): ?string
    {
        $name = TravelReader::norm($name);
        if ($name === null) {
            return null;
        }
        foreach ((array) Setting::get('travel_work_stations') as $station) {
            if (is_string($station) && TravelReader::norm($station) === $name) {
                return trim($station);
            }
        }

        return null;
    }

    /** @return array{verdict:string, job:?WorkJob, reason:string} */
    public function day(string $date): array
    {
        $d = CarbonImmutable::parse($date);
        $jobs = $this->jobsAround($d);

        foreach ($jobs as $job) {
            if ($job->worksOn($d->format('Y-m-d'))) {
                $kind = $job->dayOn($d->format('Y-m-d'))?->kind;

                return $this->result('business', $job, 'on '.($kind && $kind !== 'work' ? 'the '.mb_strtolower(JobDay::KINDS[$kind]).' day' : 'a working day').' of '.$this->name($job));
            }
        }
        foreach ($jobs as $job) {
            $side = $job->worksOn($d->addDay()->format('Y-m-d')) ? 'before' : ($job->worksOn($d->subDay()->format('Y-m-d')) ? 'after' : null);
            if (! $side) {
                continue;
            }
            $stayed = TravelItem::query()->where('kind', 'hotel')->where('work_job_id', $job->id)->where('status', '!=', 'cancelled')
                ->where(fn ($q) => $q->whereNull('decision')->orWhere('decision', '!=', 'personal'))->exists();
            $miles = $this->milesFromHome($job);
            if ($stayed || ($miles !== null && $miles > $this->far())) {
                return $this->result('business', $job, "the day {$side} ".$this->name($job).($stayed ? ', with a hotel stay for it' : ", {$miles} miles from home"));
            }

            return $this->result('review', $job, "the day {$side} ".$this->name($job).': business if it was travel for the job');
        }

        return $this->result('personal', null, 'no job that day');
    }

    public function milesFromHome(WorkJob $job): ?float
    {
        return Places::miles(Setting::get('home_postcode'), $job->postcode);
    }

    /** Night before the first day or after the last: distance from home plus the job's start or finish time. */
    private function edge(WorkJob $job, string $side, ?string $workDay = null): array
    {
        $day = $workDay ? $job->dayOn($workDay) : null;
        $miles = $this->milesFromHome($job);
        $label = "the night {$side} ".$this->name($job);
        if ($miles === null) {
            return $this->result('review', $job, $label.'. Distance unknown: add your home postcode in Settings › Ledger and the job’s postcode');
        }
        if ($miles > $this->far()) {
            return $this->result('business', $job, "{$label}, {$miles} miles from home");
        }
        if ($miles < $this->near()) {
            return $this->result('review', $job, "{$label}, only {$miles} miles from home: unusual to claim");
        }

        $time = $side === 'before' ? $this->time($day?->start_time ?? $job->start_time) : $this->time($day?->end_time ?? $job->end_time);
        $limit = $side === 'before' ? (string) Setting::get('early_start') : (string) Setting::get('late_finish');
        // A finish in the small hours is later than any evening limit when the work ran past midnight (a gig from 19:00
        // to 01:30), not when it started after midnight (a de-rig from 00:00 to 04:00) or its start isn't known: then
        // it's yours to decide. The start goes with the finish: the day's own, or the job's when the day has no finish
        // of its own (on a job of several days, the job's start is its first day's, not this one's).
        $start = $this->time($day?->end_time !== null
            ? ($day->start_time ?? (count($job->workDates()) === 1 ? $job->start_time : null))
            : $job->start_time);
        $late = $side === 'after' && $time && ($time > $limit || ($time < JobDays::OVERNIGHT_UNTIL && $start !== null && $start > $time));
        if ($time && ($side === 'before' ? $time < $limit : $late)) {
            return $this->result('business', $job, "{$label}, {$miles} miles from home with ".($side === 'before' ? "an early start ({$time})" : "a late finish ({$time})"));
        }

        return $this->result('review', $job, "{$label}, {$miles} miles from home".($time ? " ({$time} ".($side === 'before' ? 'start' : 'finish').')' : '')
            .': business if traffic or the hours made a stay necessary');
    }

    private function jobsAround(CarbonImmutable $day)
    {
        return WorkJob::query()->where('status', '!=', 'cancelled')
            ->whereDate('starts_on', '<=', $day->addDays(2)->format('Y-m-d'))
            ->whereDate('ends_on', '>=', $day->subDays(2)->format('Y-m-d'))
            ->with('days')->orderBy('starts_on')->get();
    }

    private function result(string $verdict, ?WorkJob $job, string $reason): array
    {
        return ['verdict' => $verdict, 'job' => $job, 'reason' => $reason];
    }

    private function name(WorkJob $job): string
    {
        return $job->title.' (job '.$job->id.')';
    }

    private function time(?string $time): ?string
    {
        return $time ? substr($time, 0, 5) : null;
    }

    private function near(): float
    {
        return (float) Setting::get('overnight_near_miles');
    }

    private function far(): float
    {
        return (float) Setting::get('overnight_far_miles');
    }
}
