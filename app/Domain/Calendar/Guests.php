<?php

namespace App\Domain\Calendar;

use App\Domain\Clients\ClientDomains;
use App\Domain\Google\CalendarApi;
use App\Domain\Text\Addresses;

/**
 * The people on a calendar entry, kept to what Expend needs: their domains (to tell whose entry it is), never their
 * addresses. strip() is the one address masker (Text\Addresses) for calendar text on its way to the AI or the assistant.
 */
final class Guests
{
    /** The most guest domains kept for one entry. */
    public const MAX_DOMAINS = 20;

    /** Every email address in the text becomes "[email]" (Text\Addresses::mask, the one masker). */
    public static function strip(string $text): string
    {
        return Addresses::mask($text);
    }

    /** The domain of an address, small letters; null when there's none. */
    public static function domainOf(?string $address): ?string
    {
        return ClientDomains::domainOf($address);
    }

    /**
     * The domains of an entry's guests: leaving out you (self), rooms and equipment (resource), calendars, your own
     * domain and free mail (anyone can have an address there). Unique, at most 20. Addresses are never kept.
     *
     * @param  list<array<string, mixed>>  $attendees  Google's attendees
     * @return list<string>
     */
    public static function domains(array $attendees, ?string $own): array
    {
        $own = $own !== null ? mb_strtolower($own) : null;
        $out = [];
        foreach ($attendees as $guest) {
            if (! is_array($guest) || ($guest['self'] ?? false) || ($guest['resource'] ?? false)) {
                continue;
            }
            $address = (string) ($guest['email'] ?? '');
            if (CalendarApi::isCalendarId($address)) {
                continue;
            }
            $domain = self::domainOf($address);
            if ($domain === null || $domain === $own || ClientDomains::freeMail($domain)) {
                continue;
            }
            $out[$domain] = true;
            if (count($out) >= self::MAX_DOMAINS) {
                break;
            }
        }

        return array_keys($out);
    }
}
