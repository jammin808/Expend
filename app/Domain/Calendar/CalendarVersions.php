<?php

namespace App\Domain\Calendar;

use App\Models\CalendarEventVersion;
use App\Models\CalendarSource;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * What each calendar entry said, and since when (calendar_event_versions). A version is the entry's content (dates,
 * title, place, status, your reply, organiser); seeing the same content again only moves last_seen_at on, so the table
 * grows only when something changed. Each key has at most one current version (superseded_at null); one that's gone
 * from the calendar keeps its last version with missing_since and why.
 *
 * "Holds across two checks" (settled): a change counts only once a whole later check of its calendar has seen nothing
 * newer, so an entry moved and moved back between two checks never raises anything.
 *
 * The bulk updates here go through the query builder and never touch updated_at, so the to-do list's cache (which
 * watches this table's newest updated_at) is emptied only when a version is added or changes state.
 */
final class CalendarVersions
{
    /** The columns a version keeps (calendar_events' names). */
    public const FIELDS = ['starts_at', 'ends_at', 'all_day', 'summary', 'location', 'status', 'my_response', 'organiser_domain'];

    /** The content a version is told apart by. */
    public static function sha(array $row): string
    {
        $status = (string) ($row['status'] ?? 'confirmed');

        return sha1(json_encode([
            substr((string) $row['starts_at'], 0, 19),
            $row['ends_at'] !== null && $row['ends_at'] !== '' ? substr((string) $row['ends_at'], 0, 19) : null,
            (bool) ($row['all_day'] ?? false),
            (string) ($row['summary'] ?? ''),
            ($row['location'] ?? null) ?: null,
            $status === '' ? 'confirmed' : $status,
            ($row['my_response'] ?? null) ?: null,
            ($row['organiser_domain'] ?? null) ?: null,
        ], JSON_UNESCAPED_UNICODE));
    }

    /**
     * Record what each entry says now (rows keyed by event_key, calendar_events' columns). Returns each key's current
     * version id; $changed is raised by how many keys got a new (or revived) version.
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @return array<string, int>
     */
    public static function recordMany(array $rows, ?int $sourceId, int &$changed = 0): array
    {
        if ($rows === []) {
            return [];
        }
        $now = CarbonImmutable::now();
        $stamp = $now->format('Y-m-d H:i:s');
        $wanted = [];
        foreach ($rows as $key => $row) {
            $wanted[$key] = self::sha($row);
        }
        // Every version of these keys that's current or has this content.
        $known = [];
        foreach (array_chunk(array_keys($wanted), 500) as $keys) {
            foreach (DB::table('calendar_event_versions')->whereIn('event_key', $keys)
                ->where(fn ($q) => $q->whereNull('superseded_at')->orWhereIn('content_sha1', array_values(array_intersect_key($wanted, array_flip($keys)))))
                ->get(['id', 'event_key', 'content_sha1', 'superseded_at', 'missing_since', 'source_id']) as $v) {
                $known[$v->event_key][] = $v;
            }
        }

        $ids = [];
        $seen = [];      // the same content again: last_seen_at only
        $moved = [];     // the same content now seen from another calendar: last_seen_at and source
        $supersede = []; // other current versions of a key that changed
        foreach ($wanted as $key => $sha) {
            $same = null;
            foreach ($known[$key] ?? [] as $v) {
                if ($v->content_sha1 === $sha) {
                    $same = $v;
                } elseif ($v->superseded_at === null) {
                    $supersede[] = $v->id;
                }
            }
            if ($same !== null && $same->superseded_at === null && $same->missing_since === null) {
                if ($sourceId !== null && (int) $same->source_id !== $sourceId) {
                    $moved[] = $same->id;
                } else {
                    $seen[] = $same->id;
                }
                $ids[$key] = (int) $same->id;

                continue;
            }
            if ($same !== null) {
                // Back to what it said before (moved and back, or back after going): that version is current again.
                DB::table('calendar_event_versions')->where('id', $same->id)->update([
                    'current_since' => $stamp, 'superseded_at' => null, 'missing_since' => null, 'missing_why' => null,
                    'last_seen_at' => $stamp, 'source_id' => $sourceId ?? $same->source_id, 'updated_at' => $stamp,
                ]);
                $ids[$key] = (int) $same->id;
                $changed++;

                continue;
            }
            $row = $rows[$key];
            $ids[$key] = (int) DB::table('calendar_event_versions')->insertGetId([
                'event_key' => $key,
                'source_id' => $sourceId,
                'uid' => mb_substr((string) $row['uid'], 0, 255),
                'google_id' => $row['google_id'] ?? null,
                'sequence' => $row['sequence'] ?? null,
                'status' => ($row['status'] ?? null) ?: 'confirmed',
                'my_response' => $row['my_response'] ?? null,
                'organiser_domain' => $row['organiser_domain'] ?? null,
                'summary' => mb_substr((string) ($row['summary'] ?? ''), 0, 250),
                'location' => $row['location'] ?? null,
                'description' => $row['description'] ?? null,
                'starts_at' => $row['starts_at'],
                'ends_at' => $row['ends_at'] ?? null,
                'all_day' => (bool) ($row['all_day'] ?? false),
                'content_sha1' => $sha,
                'first_seen_at' => $stamp, 'last_seen_at' => $stamp, 'current_since' => $stamp,
                'created_at' => $stamp, 'updated_at' => $stamp,
            ]);
            $changed++;
        }
        foreach (array_chunk($supersede, 500) as $chunk) {
            DB::table('calendar_event_versions')->whereIn('id', $chunk)->update(['superseded_at' => $stamp, 'updated_at' => $stamp]);
        }
        foreach (array_chunk($seen, 500) as $chunk) {
            DB::table('calendar_event_versions')->whereIn('id', $chunk)->update(['last_seen_at' => $stamp]);
        }
        foreach (array_chunk($moved, 500) as $chunk) {
            DB::table('calendar_event_versions')->whereIn('id', $chunk)->update(['last_seen_at' => $stamp, 'source_id' => $sourceId]);
        }

        return $ids;
    }

    /** One entry's version (recordMany for one row). */
    public static function record(array $row, ?int $sourceId): int
    {
        return self::recordMany([(string) $row['event_key'] => $row], $sourceId)[(string) $row['event_key']];
    }

    /**
     * These entries are gone ($why: gone, source, switch or window): each one's current version is marked missing,
     * unless it already is. Returns how many were marked.
     *
     * @param  list<string>  $keys
     */
    public static function missing(array $keys, string $why): int
    {
        $count = 0;
        $stamp = CarbonImmutable::now()->format('Y-m-d H:i:s');
        foreach (array_chunk(array_values(array_unique($keys)), 500) as $chunk) {
            $count += DB::table('calendar_event_versions')->whereIn('event_key', $chunk)->whereNull('superseded_at')->whereNull('missing_since')
                ->update(['missing_since' => $stamp, 'missing_why' => $why, 'updated_at' => $stamp]);
        }

        return $count;
    }

    /**
     * Google says the entry was cancelled (or deleted): its current version is copied as a cancelled one, missing since
     * now, so "cancelled" is a change of its own (a cancelled copy seen before is current again instead).
     */
    public static function cancelled(string $key, ?int $sourceId): void
    {
        $current = CalendarEventVersion::query()->where('event_key', $key)->whereNull('superseded_at')->orderByDesc('id')->first();
        if ($current === null || ($current->status === 'cancelled' && $current->missing_since !== null)) {
            return;
        }
        $row = $current->only(['uid', 'google_id', 'sequence', 'my_response', 'organiser_domain', 'summary', 'location', 'description', 'all_day'])
            + ['starts_at' => $current->getRawOriginal('starts_at'), 'ends_at' => $current->getRawOriginal('ends_at'), 'status' => 'cancelled', 'event_key' => $key];
        self::record($row, $sourceId ?? $current->source_id);
        self::missing([$key], 'cancelled');
    }

    /**
     * Whether a version has held across two checks: it's still current (or still missing), and a whole check of its
     * calendar started after it was seen. A version with no calendar left never settles (no finding comes from it).
     */
    public static function settled(CalendarEventVersion $version, ?CalendarSource $source = null): bool
    {
        if ($version->superseded_at !== null) {
            return false;
        }
        $source ??= $version->source;
        $since = $version->missing_since ?? $version->current_since;
        $checked = $source?->last_ok_at;

        return $since instanceof CarbonInterface && $checked instanceof CarbonInterface && $since->lt($checked);
    }
}
