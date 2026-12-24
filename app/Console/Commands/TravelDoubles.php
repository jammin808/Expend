<?php

namespace App\Console\Commands;

use App\Domain\Audit\AuditLog;
use App\Domain\Travel\TravelDays;
use App\Domain\Travel\TravelMatcher;
use App\Domain\Travel\TravelReader;
use App\Models\CostCharge;
use App\Models\Document;
use App\Models\InvoiceLine;
use App\Models\JobFind;
use App\Models\LinkProvenance;
use App\Models\TodoDismissal;
use App\Models\TravelItem;
use App\Models\Verification;
use App\Models\Veto;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;
use ZBateson\MailMimeParser\MailMimeParser;

/**
 * Tidies the journeys found before Dec 2026, in three steps (each safe to run again):
 *
 *  1. Times: the booking data gives a journey's time in UTC (07:32Z is 08:32 in London in summer), and it was taken
 *     as written. Each journey from booking data is read again from its email and its date and time corrected.
 *  2. Doubles: the same journey saved twice, once from the booking data of one email and once read by AI from another
 *     (same provider, kind, date, time, from and to). One is kept (one you decided; else the one from booking data or
 *     with a reference; else the first) and the other deleted, its useful details moved to the kept one if it has none.
 *     Copies for different people or on different references are left alone. A copy you decided is never deleted, nor
 *     one with a payment, a job you linked, a "not this", a charge decision or a line on an invoice.
 *  3. Suggestions: every journey you haven't decided is lined up again, so the "Check" rule (TravelDays::journey) applies.
 *
 * Without --apply it only shows what it would do. Never changes a journey you've decided.
 */
class TravelDoubles extends Command
{
    protected $signature = 'ledger:travel-doubles {--apply : Make the changes (without it, only shows what it would do)}';

    protected $description = 'Correct journey times read without their time zone, merge journeys saved twice, and suggest them again';

    /** @var array<int, array{starts_on:string, start_time:?string}> corrected date and time by journey, for a dry run */
    private array $corrected = [];

    /** @var array<int, true> journeys merged into another (or that would be, in a dry run) */
    private array $mergedIds = [];

    /** @var array<int, ?string> each journey's suggestion before this run, so --apply and a dry run count alike */
    private array $wasSuggested = [];

    public function handle(TravelMatcher $matcher, TravelDays $days): int
    {
        $apply = (bool) $this->option('apply');
        $this->info($apply ? 'Making the changes.' : 'Dry run: nothing is changed. Run with --apply to make the changes.');

        $this->wasSuggested = TravelItem::query()->whereIn('kind', TravelItem::JOURNEYS)->get()
            ->mapWithKeys(fn (TravelItem $t) => [$t->id => $t->suggestion['decision'] ?? null])->all();
        $fixed = $this->correctTimes($apply);
        [$groups, $merged, $skipped] = $this->mergeDoubles($apply, $matcher);
        [$checked, $toReview] = $this->suggestAgain($apply, $matcher, $days);

        $this->newLine();
        $this->info(($apply ? '' : 'Would have: ')."times corrected {$fixed}; doubles found {$groups}; merged {$merged}; skipped ".count($skipped)
            ."; journeys suggested again {$checked}, of which personal → check {$toReview}.");
        foreach (array_count_values($skipped) as $reason => $n) {
            $this->line("  skipped {$n}: {$reason}");
        }

        return self::SUCCESS;
    }

    /** Step 1: each undecided journey from booking data, read again from its email with the time zone. */
    private function correctTimes(bool $apply): int
    {
        $fixed = 0;
        $items = TravelItem::query()->whereIn('kind', TravelItem::JOURNEYS)->where('source', 'structured_data')
            ->whereNull('decided_at')->whereNotNull('document_id')->orderBy('id')->get()->groupBy('document_id');
        foreach ($items as $documentId => $journeys) {
            $legs = $this->legs((int) $documentId);
            if ($legs === null) {
                continue;
            }
            foreach ($journeys as $item) {
                $leg = collect($legs)->first(fn ($l) => $l['literal']['kind'] === $item->kind && $l['literal']['reference'] === $item->reference
                    && TravelReader::norm($l['literal']['place']) === TravelReader::norm($item->place)
                    && $l['literal']['starts_on'] === $item->starts_on->format('Y-m-d') && $l['literal']['start_time'] === $item->start_time);
                if (! $leg) {
                    continue;
                }
                $before = ['starts_on' => $item->starts_on->format('Y-m-d'), 'start_time' => $item->start_time];
                $after = ['starts_on' => $leg['zoned']['starts_on'], 'start_time' => $leg['zoned']['start_time']];
                if ($before === $after) {
                    continue;
                }
                $fixed++;
                $this->line("  time: journey {$item->id} {$item->place} → {$item->destination}: {$before['starts_on']} {$before['start_time']} → {$after['starts_on']} {$after['start_time']}");
                $this->corrected[$item->id] = $after;
                if ($apply) {
                    DB::transaction(function () use ($item, $before, $after) {
                        $item->update($after);
                        AuditLog::record('travel.corrected', $item, $before, $after, 'The booking data gives the time in UTC: now read as London time', 'system');
                    });
                }
            }
        }

        return $fixed;
    }

    /**
     * The journeys in a document's booking data, each read as before (literal) and with its time zone (zoned).
     *
     * @return list<array{literal:array, zoned:array}>|null null when the email isn't stored
     */
    private function legs(int $documentId): ?array
    {
        $document = Document::query()->find($documentId);
        if (! $document || ! $document->stored_path || ! Storage::disk('local')->exists($document->stored_path)) {
            return null;
        }
        try {
            $html = (string) (new MailMimeParser)->parse((string) Storage::disk('local')->get($document->stored_path), false)->getHtmlContent();
        } catch (Throwable) {
            return null;
        }
        $provider = TravelReader::providerFrom((string) $document->email_from);
        $literal = TravelReader::fromStructuredData($html, $provider, true);
        $zoned = TravelReader::fromStructuredData($html, $provider);
        // Both skip the same nodes (a node with no date), so they line up one for one.
        if (count($literal) !== count($zoned)) {
            return null;
        }

        return array_map(fn ($l, $z) => ['literal' => $l, 'zoned' => $z], $literal, $zoned);
    }

    /** @return array{0:int, 1:int, 2:list<string>} groups, merged, reasons skipped */
    private function mergeDoubles(bool $apply, TravelMatcher $matcher): array
    {
        $groups = $merged = 0;
        $skipped = [];
        $journeys = TravelItem::query()->whereIn('kind', TravelItem::JOURNEYS)->orderBy('id')->get();
        $key = function (TravelItem $t) {
            $when = $this->corrected[$t->id] ?? ['starts_on' => $t->starts_on->format('Y-m-d'), 'start_time' => $t->start_time];
            $place = TravelReader::norm($t->place);
            $destination = TravelReader::norm($t->destination);

            return $when['start_time'] && $place && $destination
                ? implode('|', [mb_strtolower($t->provider), $t->kind, $when['starts_on'], $when['start_time'], $place, $destination])
                : null;
        };
        $doubles = $journeys->groupBy(fn (TravelItem $t) => $key($t) ?? 'none:'.$t->id)->filter(fn (Collection $g) => $g->count() > 1);

        foreach ($doubles as $group) {
            $groups++;
            $first = $group->first();
            $when = $this->corrected[$first->id] ?? ['starts_on' => $first->starts_on->format('Y-m-d'), 'start_time' => $first->start_time];
            $this->line("  double: {$when['starts_on']} {$when['start_time']} {$first->place} → {$first->destination}: "
                .$group->map(fn (TravelItem $t) => "{$t->id} ({$t->source}".($t->reference ? ", ref {$t->reference}" : '').($t->decided_at ? ', decided' : '').')')->implode(', '));

            $refs = $group->pluck('reference')->filter()->unique();
            $reason = match (true) {
                $group->whereNotNull('decided_at')->count() > 1 => 'more than one copy decided by you',
                $refs->count() > 1 => 'different booking references (two bookings)',
                $this->otherPeople($group) => 'booked for different people',
                $group->pluck('status')->unique()->count() > 1 => 'one copy is cancelled and the other isn’t',
                default => null,
            };
            if ($reason) {
                $skipped[] = $reason;
                $this->line("    skipped: {$reason}");

                continue;
            }

            $keep = $group->sortBy(fn (TravelItem $t) => [$t->decided_at ? 0 : 1, $t->source === 'structured_data' ? 0 : 1, $t->reference ? 0 : 1, $t->id])->first();
            foreach ($group->reject(fn (TravelItem $t) => $t->id === $keep->id) as $extra) {
                if ($why = $this->held($extra)) {
                    $skipped[] = $why;
                    $this->line("    keeps {$extra->id}: {$why}");

                    continue;
                }
                $merged++;
                $this->mergedIds[$extra->id] = true;
                $this->line("    merge {$extra->id} into {$keep->id}");
                if ($apply) {
                    $this->merge($keep, $extra);
                }
            }
            if ($apply && ! $keep->fresh()?->decided_at) {
                $matcher->suggest($keep->fresh());
            }
        }

        return [$groups, $merged, $skipped];
    }

    /** Two copies with names of different people on them: two tickets on one train. */
    private function otherPeople(Collection $group): bool
    {
        $names = $group->pluck('booked_for')->filter()->values();

        return $names->contains(fn ($a) => $names->contains(fn ($b) => TravelReader::otherPerson($a, $b)));
    }

    /** Why a copy can't be deleted (something of yours, or a payment, points at it); null when it can. */
    private function held(TravelItem $t): ?string
    {
        $ref = 'travel:'.$t->id;

        return match (true) {
            $t->decided_at !== null => 'decided by you',
            $t->priceIsYours() => 'you set its price',
            $t->bank_transaction_id !== null => 'linked to a payment',
            $t->work_job_id !== null && $t->job_linked_by === 'you' => 'linked to a job by you',
            Veto::query()->active()->where('subject_ref', $ref)->exists() => 'you said “not this” on it',
            CostCharge::query()->where(fn ($q) => $q->where('cost_ref', $ref)->orWhere('subject_ref', $ref)->orWhere('pair_ref', $ref))->exists() => 'you decided how it’s charged',
            JobFind::query()->where('type', 'travel')->where('ref', (string) $t->id)->where('status', 'rejected')->exists() => 'you said it isn’t a job’s',
            InvoiceLine::query()->where(fn ($q) => $q->where('source_ref', $ref)->orWhere('source_ref', 'like', $ref.'#%'))->exists() => 'it’s on an invoice',
            default => null,
        };
    }

    /** Deletes the extra copy, moving what's useful to the kept one (only while you haven't decided it). */
    private function merge(TravelItem $keep, TravelItem $extra): void
    {
        DB::transaction(function () use ($keep, $extra) {
            $keep = TravelItem::query()->whereKey($keep->id)->lockForUpdate()->firstOrFail();
            $extra = TravelItem::query()->whereKey($extra->id)->lockForUpdate()->firstOrFail();
            $filled = [];
            if (! $keep->decided_at) {
                foreach (['reference', 'booked_for', 'booker', 'note', 'amount_minor', 'document_id', 'postcode'] as $field) {
                    // A journey paid with another on its order has no price of its own to fill.
                    if ($keep->{$field} === null && $extra->{$field} !== null && ! ($field === 'amount_minor' && $keep->price_with_id !== null)) {
                        $filled[$field] = $extra->{$field};
                    }
                }
                if ($keep->payment === 'unknown' && $extra->payment !== 'unknown') {
                    $filled['payment'] = $extra->payment;
                }
                if ($filled) {
                    $evidence = (array) ($keep->evidence ?? []);
                    foreach (['reference' => 'reference', 'amount_minor' => 'amount', 'payment' => 'payment'] as $field => $proof) {
                        if (array_key_exists($field, $filled) && isset($extra->evidence[$proof])) {
                            $evidence[$proof] = $extra->evidence[$proof];
                        }
                    }
                    $keep->update($filled + ['evidence' => $evidence,
                        'unverified_count' => count(array_filter($evidence, fn ($e) => is_array($e) && ! ($e['verified'] ?? false)))]);
                }
            }

            // What pointed at the extra copy: Expend's own checks and link notes go with it; a to-do you snoozed or set
            // aside moves to the kept copy, unless that has its own.
            $ref = 'travel:'.$extra->id;
            // A journey paid with the extra copy is paid with the kept one (TravelPrices).
            foreach (TravelItem::query()->where('price_with_id', $extra->id)->where('id', '!=', $keep->id)->lockForUpdate()->get() as $leg) {
                $leg->update(['price_with_id' => $keep->id]);
                AuditLog::record('travel.priced', $leg, ['price_with_id' => (int) $extra->id], ['price_with_id' => (int) $keep->id],
                    'Paid with the journey kept of two copies', 'system');
            }
            Verification::query()->where('subject_type', 'travel_item')->where('subject_id', $extra->id)->delete();
            LinkProvenance::query()->where('subject_ref', $ref)->delete();
            Veto::query()->where('subject_ref', $ref)->whereNotNull('lifted_at')->delete();
            JobFind::query()->where('type', 'travel')->where('ref', (string) $extra->id)->where('status', '!=', 'rejected')->delete();
            foreach (['stay:', 'missing:', 'recharge:'] as $prefix) {
                $mine = TodoDismissal::query()->where('key', $prefix.$extra->id)->first();
                if ($mine && ! TodoDismissal::query()->where('key', $prefix.$keep->id)->exists()) {
                    $mine->update(['key' => $prefix.$keep->id]);
                } elseif ($mine) {
                    $mine->delete();
                }
            }

            // The whole deleted row, so the merge can be undone by hand (its own price and evidence included).
            $before = ['starts_on' => $extra->starts_on?->format('Y-m-d'), 'ends_on' => $extra->ends_on?->format('Y-m-d')] + $extra->attributesToArray();
            $extra->delete();
            AuditLog::record('travel.merged', $keep, $before, ['kept_id' => $keep->id, 'merged_id' => $extra->id, 'filled' => $filled],
                'The same journey saved twice (from two emails): one kept', 'system');
        });
    }

    /**
     * Step 3: every undecided journey lined up again.
     *
     * @return array{0:int, 1:int} checked, and how many went from personal to check
     */
    private function suggestAgain(bool $apply, TravelMatcher $matcher, TravelDays $days): array
    {
        $checked = $toReview = 0;
        $items = TravelItem::query()->whereIn('kind', TravelItem::JOURNEYS)->whereNull('decided_at')->where('status', '!=', 'cancelled')->orderBy('id')->get();
        foreach ($items as $item) {
            if (isset($this->mergedIds[$item->id])) {
                continue;
            }
            $was = array_key_exists($item->id, $this->wasSuggested) ? $this->wasSuggested[$item->id] : ($item->suggestion['decision'] ?? null);
            if (! $apply) {
                // What it would be, without writing anything.
                if (isset($this->corrected[$item->id])) {
                    $item->starts_on = $this->corrected[$item->id]['starts_on'];
                }
                $now = $days->journey($item)['verdict'];
            } else {
                try {
                    $matcher->suggest($item);
                } catch (Throwable $e) {
                    report($e);
                    $this->warn("  journey {$item->id} couldn’t be checked: {$e->getMessage()}");

                    continue;
                }
                $now = $item->fresh()->suggestion['decision'] ?? null;
            }
            $checked++;
            if ($was === 'personal' && $now === 'review') {
                $toReview++;
            }
        }

        return [$checked, $toReview];
    }
}
