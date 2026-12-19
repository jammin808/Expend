<?php

namespace App\Domain\Google;

use App\Models\Setting;
use LogicException;
use Throwable;

/**
 * Google Calendar, through the one Google sign-in (GoogleAuth::request: its deadlines inside within(), its waits after
 * "too many", its tries again after no answer on a read). Reading: the calendar list and events. Writing: only ever to
 * Expend's own "Expend" calendar (own_calendar_id). Any write to another calendar id throws before a request is made
 * (law 4: Expend never changes, moves or deletes your own entries or any calendar but its own).
 */
final class CalendarApi
{
    /** Read your calendars (it also allows edits: Expend's own rule above keeps it to reading them). */
    public const EVENTS = 'https://www.googleapis.com/auth/calendar.events';

    /** See which calendars you have. */
    public const LIST = 'https://www.googleapis.com/auth/calendar.calendarlist.readonly';

    /** Keep its own "Expend" calendar (only calendars this app made). */
    public const OWN = 'https://www.googleapis.com/auth/calendar.app.created';

    /** Older or wider grants that also count (an older consent screen, or a wider tick). */
    public const READONLY = 'https://www.googleapis.com/auth/calendar.readonly';

    public const FULL = 'https://www.googleapis.com/auth/calendar';

    public const EVENTS_READONLY = 'https://www.googleapis.com/auth/calendar.events.readonly';

    public const LIST_FULL = 'https://www.googleapis.com/auth/calendar.calendarlist';

    public const BASE = 'https://www.googleapis.com/calendar/v3/';

    public const BATCH_URL = 'https://www.googleapis.com/batch/calendar/v3';

    /** The most events Google gives on one page here (it allows 2,500). */
    public const PAGE = 1000;

    /** Whether Google lets Expend read your calendar entries (and there's a connection to do it with). */
    public static function canRead(): bool
    {
        return Setting::get('gmail_refresh_token') !== null && GoogleAuth::allows(self::EVENTS);
    }

    /** Whether Google lets Expend see the list of your calendars (the picker). */
    public static function canList(): bool
    {
        return Setting::get('gmail_refresh_token') !== null && GoogleAuth::allows(self::LIST);
    }

    /** Whether Google lets Expend keep its own calendar. */
    public static function canOwn(): bool
    {
        return Setting::get('gmail_refresh_token') !== null && GoogleAuth::allows(self::OWN);
    }

    /**
     * One page of your calendars (calendarList.list, at least reader access).
     *
     * @return array{items: list<array<string, mixed>>, next: ?string}
     */
    public static function calendars(?string $pageToken = null, ?int $timeout = null): array
    {
        $data = self::get('users/me/calendarList', array_filter([
            'minAccessRole' => 'reader',
            'maxResults' => 250,
            'pageToken' => $pageToken,
        ], fn ($v) => $v !== null), $timeout);

        return ['items' => array_values((array) ($data['items'] ?? [])), 'next' => isset($data['nextPageToken']) ? (string) $data['nextPageToken'] : null];
    }

    /**
     * One page of a calendar's events (events.list). $query is sent as given: the reader builds the full or the
     * incremental form (a syncToken can't be sent with timeMin and the rest).
     *
     * @return array<string, mixed> Google's answer (items, nextPageToken, nextSyncToken, summary, timeZone)
     */
    public static function events(string $calendarId, array $query, ?int $timeout = null): array
    {
        return self::get('calendars/'.rawurlencode($calendarId).'/events', $query, $timeout);
    }

    /**
     * The Google account's address, for a sign-in that didn't allow Gmail (so Gmail's profile can't name it). Tried
     * in turn, each with what it needs: the calendar list's main calendar (its id is the address: allowed by "See which
     * calendars you have"), the main calendar's events list (its summary is the address unless you renamed it: allowed
     * by "Read your calendars"), then calendars/primary (allowed only by wider calendar grants). Null when none works.
     */
    public static function account(): ?string
    {
        $tries = [
            fn () => self::get('users/me/calendarList/primary', [], 15)['id'] ?? null,
            fn () => self::get('calendars/primary/events', ['maxResults' => 1, 'fields' => 'summary'], 15)['summary'] ?? null,
            fn () => self::get('calendars/primary', [], 15)['id'] ?? null,
        ];
        foreach ($tries as $try) {
            try {
                $address = trim((string) $try());
            } catch (Throwable) {
                continue;
            }
            if (filter_var($address, FILTER_VALIDATE_EMAIL) && ! self::isCalendarId($address)) {
                return $address;
            }
        }

        return null;
    }

    /** A calendar's own id (a shared or resource calendar), not a person's address. */
    public static function isCalendarId(string $address): bool
    {
        return (bool) preg_match('/@(group|resource|group\.v)\.calendar\.google\.com$/i', $address);
    }

    /**
     * One page of the events Expend wrote to its own calendar (privateExtendedProperty expend=1, the only filter ever
     * sent: Google's pages disagree on how several combine). Only Expend's own calendar can be listed here: the reader
     * reads your calendars, and never this one.
     *
     * @return array{items: list<array<string, mixed>>, next: ?string}
     */
    public static function ownEvents(string $calendarId, ?string $pageToken = null, ?int $timeout = null): array
    {
        self::guard($calendarId);
        $data = self::get('calendars/'.rawurlencode($calendarId).'/events', array_filter([
            'privateExtendedProperty' => 'expend=1',
            'maxResults' => 250,
            'pageToken' => $pageToken,
        ], fn ($v) => $v !== null), $timeout);

        return ['items' => array_values((array) ($data['items'] ?? [])), 'next' => isset($data['nextPageToken']) ? (string) $data['nextPageToken'] : null];
    }

    /** Expend's own calendar's details (to tell whether you deleted it in Google). */
    public static function ownCalendar(string $calendarId, ?int $timeout = null): array
    {
        self::guard($calendarId);

        return self::get('calendars/'.rawurlencode($calendarId), [], $timeout);
    }

    /** Make Expend's own calendar (calendars.insert). Returns Google's answer (its id). */
    public static function createOwnCalendar(array $body): array
    {
        return GoogleAuth::request('POST', self::BASE.'calendars', [], $body)->json() ?? [];
    }

    /** Delete Expend's own calendar and everything in it (a separate press, after a sheet). */
    public static function deleteOwnCalendar(string $calendarId): void
    {
        self::guard($calendarId);
        GoogleAuth::request('DELETE', self::BASE.'calendars/'.rawurlencode($calendarId));
    }

    /**
     * One part of a batch that writes to Expend's own calendar: insert (POST, the event with its fixed id), update (PUT)
     * or delete (DELETE). Every part has sendUpdates=none: nobody is ever emailed.
     *
     * @return array{id:string, method:string, path:string, body:?array}
     */
    public static function writePart(string $partId, string $calendarId, string $method, ?string $eventId, ?array $body = null): array
    {
        self::guard($calendarId);
        $method = strtoupper($method);
        if (! in_array($method, ['POST', 'PUT', 'DELETE'], true) || ($method !== 'POST' && ($eventId === null || $eventId === ''))) {
            throw new LogicException('A write to Expend’s calendar is an insert, an update or a delete of one event.');
        }
        $path = '/calendar/v3/calendars/'.rawurlencode($calendarId).'/events'.($method === 'POST' ? '' : '/'.rawurlencode((string) $eventId)).'?sendUpdates=none';

        return ['id' => $partId, 'method' => $method, 'path' => $path, 'body' => $method === 'DELETE' ? null : $body];
    }

    /**
     * Send writes to Expend's own calendar as one batch (Google\Batch). Every part must be one writePart() built for
     * that calendar: anything else throws before the batch is sent.
     *
     * @param  list<array{id:string, method:string, path:string, body:?array}>  $parts
     * @return array<string, array{status:int, body:mixed, reason:?string}>
     */
    public static function batch(string $calendarId, array $parts, ?int $timeout = null): array
    {
        self::guard($calendarId);
        $prefix = '/calendar/v3/calendars/'.rawurlencode($calendarId).'/events';
        foreach ($parts as $part) {
            $path = (string) ($part['path'] ?? '');
            if (! in_array($part['method'] ?? '', ['POST', 'PUT', 'DELETE'], true) || ($path !== $prefix.'?sendUpdates=none' && ! str_starts_with($path, $prefix.'/'))) {
                throw new LogicException('Expend writes only to its own calendar.');
            }
        }

        return Batch::send(self::BATCH_URL, $parts, $timeout);
    }

    /**
     * Law 4: Expend writes to one calendar only, its own: the one it made (Google gives a calendar made that way an id
     * ending @group.calendar.google.com), never your main calendar or your account's address.
     */
    public static function guard(string $calendarId): void
    {
        $own = (string) Setting::get('own_calendar_id');
        if ($own === '' || $calendarId !== $own || ! str_ends_with(strtolower($own), '@group.calendar.google.com')
            || strcasecmp($own, (string) Setting::get('gmail_account')) === 0) {
            throw new LogicException('Expend writes only to its own calendar.');
        }
    }

    private static function get(string $path, array|string $query = [], ?int $timeout = null): array
    {
        return GoogleAuth::request('GET', self::BASE.$path, $query, null, [], $timeout)->json() ?? [];
    }
}
