<?php

namespace App\Domain\Calendar;

use App\Domain\Clients\ClientDomains;
use App\Domain\Documents\Grounding;
use App\Models\CalendarEvent;

/**
 * Which client a calendar entry is for (Stage C): one its words name, else the client of the organiser's domain, else
 * the one client every guest's domain gives. The domains only pick the client: they never go into a prompt or an
 * answer.
 */
final class EntryClient
{
    /** @var array<string, ?int>|null each domain's one client (ClientDomains::all), read once */
    private ?array $domains = null;

    /** @param  array<int, string>  $clients  id => name */
    public function __construct(private readonly array $clients) {}

    public function for(CalendarEvent $event): ?string
    {
        $text = $event->text();
        foreach ($this->clients as $name) {
            $n = Grounding::normalise(preg_replace('/\b(ltd|limited|plc|llp|the)\b/i', '', $name));
            if (mb_strlen($n) >= 3 && str_contains(Grounding::normalise($text), $n)) {
                return $name;
            }
        }
        $id = $this->fromDomains($event);

        return $id !== null ? ($this->clients[$id] ?? null) : null;
    }

    /** The client the organiser's domain gives, else the one client all the guests' domains give. */
    public function fromDomains(CalendarEvent $event): ?int
    {
        if (! $event->organiser_domain && ! $event->guest_domains) {
            return null;
        }
        $this->domains ??= ClientDomains::all()['domains'];
        $id = $event->organiser_domain ? ($this->domains[mb_strtolower($event->organiser_domain)] ?? null) : null;
        if ($id === null && $event->guest_domains) {
            $ids = array_values(array_unique(array_map(fn ($d) => $this->domains[mb_strtolower((string) $d)] ?? null, (array) $event->guest_domains)));
            $id = count($ids) === 1 ? $ids[0] : null;
        }

        return $id;
    }
}
