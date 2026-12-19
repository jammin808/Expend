<?php

namespace App\Domain\Calendar;

use App\Domain\Documents\DocumentIntake;
use App\Domain\Google\CalendarApi;
use App\Models\CalendarEvent;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * One event from Google Calendar's events list, as a calendar_events row. The key is the feed's: the event's iCalUID
 * (never its id: every occurrence has its own) and, for an occurrence of a repeating entry, its original start through
 * CalendarKeys (the same function the feed uses), so the feed and Google's own reading give one key for one entry.
 *
 * Times: dateTime in UTC; an all-day date as that date at midnight (Google's end date is the day after, as the feed's
 * DTEND). Guests' addresses are never kept: only their domains (Guests::domains), and the description is masked.
 */
final class ApiEventMapper
{
    /** The longest description kept. */
    public const DESCRIPTION_CHARS = 4000;

    /** Event types kept: ordinary entries, and the ones Google copied from your email (shown, never a job). */
    public const KEPT_TYPES = ['default', CalendarEvent::FROM_GMAIL];

    /** Whether this is one of Expend's own events (copied into another calendar): never read back as yours. */
    public static function isExpends(array $item): bool
    {
        return (string) data_get($item, 'extendedProperties.private.expend') === '1';
    }

    /** Whether the reader keeps this kind of event at all (birthdays, focus time, out of office and working places aren't). */
    public static function keptType(array $item): bool
    {
        return in_array((string) ($item['eventType'] ?? 'default'), self::KEPT_TYPES, true);
    }

    /**
     * The row for a live (not cancelled) event, or null when it can't be one (no iCalUID or no start). The row's
     * 'attachments' are Google's files on it ({fileId, title, mimeType, fileUrl}); everything else is a column.
     *
     * @return array<string, mixed>|null
     */
    public static function map(array $item, int $sourceId, ?string $ownDomain): ?array
    {
        $uid = trim((string) ($item['iCalUID'] ?? ''));
        $start = self::when($item['start'] ?? null);
        if ($uid === '' || $start === null) {
            return null;
        }
        $end = self::when($item['end'] ?? null);
        $original = is_array($item['originalStartTime'] ?? null) ? $item['originalStartTime'] : null;
        try {
            $rid = $original ? CalendarKeys::rid($original) : null;
        } catch (Throwable) {
            return null;
        }

        $organiser = is_array($item['organizer'] ?? null) ? $item['organizer'] : [];
        $organiserSelf = (bool) ($organiser['self'] ?? false);
        $organiserEmail = (string) ($organiser['email'] ?? '');
        $organiserDomain = $organiserSelf || $organiserEmail === '' || CalendarApi::isCalendarId($organiserEmail) ? null : Guests::domainOf($organiserEmail);

        $attendees = array_values(array_filter((array) ($item['attendees'] ?? []), 'is_array'));
        $me = collect($attendees)->first(fn (array $a) => (bool) ($a['self'] ?? false));
        $files = [];
        foreach ((array) ($item['attachments'] ?? []) as $file) {
            if (is_array($file) && ($file['fileId'] ?? '') !== '') {
                $files[] = [
                    'fileId' => mb_substr((string) $file['fileId'], 0, 200),
                    'title' => mb_substr((string) ($file['title'] ?? 'File'), 0, 250) ?: 'File',
                    'mimeType' => isset($file['mimeType']) ? mb_substr((string) $file['mimeType'], 0, 120) : null,
                    'fileUrl' => isset($file['fileUrl']) ? mb_substr((string) $file['fileUrl'], 0, 500) : null,
                ];
            }
        }
        $description = trim((string) ($item['description'] ?? ''));
        $description = $description === '' ? null : mb_substr(Guests::strip(trim(DocumentIntake::htmlText($description))), 0, self::DESCRIPTION_CHARS);
        $status = in_array($item['status'] ?? null, ['confirmed', 'tentative'], true) ? $item['status'] : 'confirmed';

        return [
            'uid' => mb_substr($uid, 0, 255),
            'recurrence_id' => $rid,
            'event_key' => CalendarEvent::keyFor($uid, $rid),
            'starts_at' => $start['at'],
            'ends_at' => $end['at'] ?? null,
            'all_day' => $start['all_day'],
            'summary' => mb_substr((string) ($item['summary'] ?? ''), 0, 250),
            'location' => mb_substr((string) ($item['location'] ?? ''), 0, 250) ?: null,
            'source_id' => $sourceId,
            'google_id' => mb_substr((string) ($item['id'] ?? ''), 0, 255) ?: null,
            'google_recurring_id' => isset($item['recurringEventId']) ? mb_substr((string) $item['recurringEventId'], 0, 255) : null,
            'status' => $status,
            'event_type' => mb_substr((string) ($item['eventType'] ?? 'default'), 0, 20),
            'organiser_domain' => $organiserDomain !== null ? mb_substr($organiserDomain, 0, 100) : null,
            'organiser_self' => $organiserSelf,
            'guest_domains' => Guests::domains($attendees, $ownDomain),
            'my_response' => $me !== null && isset($me['responseStatus']) ? mb_substr((string) $me['responseStatus'], 0, 12) : null,
            'description' => $description,
            'attachments_count' => min(255, count($files)),
            'sequence' => isset($item['sequence']) ? (int) $item['sequence'] : null,
            'google_updated_at' => self::utc($item['updated'] ?? null),
            'attachments' => $files,
        ];
    }

    /**
     * A start or end: dateTime in UTC, or an all-day date at midnight.
     *
     * @return array{at:string, all_day:bool}|null
     */
    private static function when(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }
        try {
            if (isset($value['date'])) {
                return ['at' => CarbonImmutable::createFromFormat('!Y-m-d', substr((string) $value['date'], 0, 10), 'UTC')->format('Y-m-d H:i:s'), 'all_day' => true];
            }
            if (isset($value['dateTime'])) {
                return ['at' => CarbonImmutable::parse((string) $value['dateTime'], $value['timeZone'] ?? 'UTC')->utc()->format('Y-m-d H:i:s'), 'all_day' => false];
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    private static function utc(mixed $value): ?string
    {
        try {
            return is_string($value) && $value !== '' ? CarbonImmutable::parse($value)->utc()->format('Y-m-d H:i:s') : null;
        } catch (Throwable) {
            return null;
        }
    }
}
