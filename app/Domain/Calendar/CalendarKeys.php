<?php

namespace App\Domain\Calendar;

use App\Models\CalendarEvent;
use Carbon\CarbonImmutable;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Property;

/**
 * The one place a calendar entry's key is made, so the secret-address feed and Google's own calendar reading give the
 * same key for the same entry and every link to a job survives the switch from one to the other.
 *
 * The key is sha1(UID | original start), the original start being the occurrence's RECURRENCE-ID as a UTC
 * 'Y-m-d H:i:s' (empty for a one-off entry): CalendarEvent::keyFor(). Google's private feed uses the entry's iCalUID as
 * its UID, so Google's reading uses the iCalUID (never its own id: every occurrence of a repeating entry has an id of
 * its own) and turns originalStartTime into a RECURRENCE-ID read exactly as the feed's is (rid()). An all-day occurrence
 * (a date, no time) is the risky one: both go through ofProperty(), so a date becomes the same midnight both ways.
 */
final class CalendarKeys
{
    /** A RECURRENCE-ID (or any date property) as the feed keeps it: UTC 'Y-m-d H:i:s'. */
    public static function ofProperty(Property $property): string
    {
        return CarbonImmutable::instance($property->getDateTime())->utc()->format('Y-m-d H:i:s');
    }

    /**
     * Google's originalStartTime ({date: "2026-07-14"} for an all-day occurrence, {dateTime: "2026-10-13T09:00:00+01:00",
     * timeZone} for a timed one) as the feed's RECURRENCE-ID: a one-line property (VALUE=DATE, or a UTC date-time) read
     * by ofProperty().
     *
     * @param  array{date?: string, dateTime?: string, timeZone?: string}  $originalStartTime
     */
    public static function rid(array $originalStartTime): string
    {
        $calendar = new VCalendar;
        if (isset($originalStartTime['date'])) {
            $property = $calendar->createProperty('RECURRENCE-ID', str_replace('-', '', substr((string) $originalStartTime['date'], 0, 10)), ['VALUE' => 'DATE']);
        } else {
            $utc = CarbonImmutable::parse((string) ($originalStartTime['dateTime'] ?? ''))->utc();
            $property = $calendar->createProperty('RECURRENCE-ID', $utc->format('Ymd\THis\Z'));
        }

        return self::ofProperty($property);
    }

    /** The key of an entry from Google's reading: its iCalUID, and its original start when it's an occurrence. */
    public static function forApi(string $iCalUid, ?array $originalStartTime): string
    {
        return CalendarEvent::keyFor($iCalUid, $originalStartTime ? self::rid($originalStartTime) : null);
    }
}
