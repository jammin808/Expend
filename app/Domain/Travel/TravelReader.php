<?php

namespace App\Domain\Travel;

use App\Domain\Ai\AiClient;
use App\Domain\Ai\AnswerForm;
use App\Domain\Audit\AuditLog;
use App\Domain\Documents\AiConfig;
use App\Domain\Documents\Grounding;
use App\Domain\Gmail\GmailScanner;
use App\Models\Document;
use App\Models\TravelItem;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;
use ZBateson\MailMimeParser\MailMimeParser;

/**
 * Turns a booking or receipt email into stays and journeys.
 *
 * First choice is the structured booking data (schema.org markup) that booking sites embed for Gmail's
 * booking cards: exact, and no AI needed. Otherwise Claude reads the email, and every date, amount and
 * reference must come with a quote that's checked against the email's own text. Anything that can't be
 * checked is marked for you; nothing here decides anything.
 */
final class TravelReader
{
    private const KIND_BY_TYPE = [
        'LodgingReservation' => 'hotel', 'TrainReservation' => 'rail', 'BusReservation' => 'coach', 'FlightReservation' => 'flight',
        'RentalCarReservation' => 'car_hire', 'TaxiReservation' => 'taxi',
    ];

    private const PROVIDERS = [
        'booking.com' => 'Booking.com', 'hotels.com' => 'Hotels.com', 'premierinn.com' => 'Premier Inn', 'travelodge.co.uk' => 'Travelodge',
        'ihg.com' => 'IHG', 'expedia.com' => 'Expedia', 'airbnb.com' => 'Airbnb', 'uber.com' => 'Uber', 'bolt.eu' => 'Bolt',
        'free-now.com' => 'FREENOW', 'addisonlee.com' => 'Addison Lee', 'veezu.co.uk' => 'Veezu', 'trainline.com' => 'Trainline', 'thetrainline.com' => 'Trainline', 'lner.co.uk' => 'LNER', 'gwr.com' => 'GWR',
        'avantiwestcoast.co.uk' => 'Avanti West Coast', 'nationalexpress.com' => 'National Express', 'easyjet.com' => 'easyJet', 'ba.com' => 'British Airways',
        'ryanair.com' => 'Ryanair', 'enterprise.co.uk' => 'Enterprise', 'enterprise.com' => 'Enterprise', 'hertz.co.uk' => 'Hertz', 'hertz.com' => 'Hertz',
        'avis.co.uk' => 'Avis', 'europcar.co.uk' => 'Europcar', 'sixt.co.uk' => 'Sixt', 'zipcar.com' => 'Zipcar', 'justpark.com' => 'JustPark',
        'ringgo.co.uk' => 'RingGo', 'paybyphone.co.uk' => 'PayByPhone', 'ncp.co.uk' => 'NCP',
    ];

    /** Which detail each piece of evidence is for. */
    private const EVIDENCE_FIELD = ['amount' => 'amount_minor'];

    public function __construct(private AiClient $ai, private TravelMatcher $matcher) {}

    /**
     * @return list<TravelItem>|null the stays and journeys found (empty if it isn't a booking), or null if
     *                               it needs AI to read and AI is off
     */
    public function read(Document $document): ?array
    {
        $raw = (string) Storage::disk('local')->get($document->stored_path);
        $html = (string) (new MailMimeParser)->parse($raw, false)->getHtmlContent();
        $provider = self::providerFrom((string) $document->email_from);

        $found = self::fromStructuredData($html, $provider);
        if (! $found) {
            if (! self::looksLikeBooking((string) $document->text)) {
                return [];
            }
            if (! GmailScanner::canUseAi()) {
                return null;
            }
            $found = $this->fromAi($document, $provider);
        }

        // The email's own payment details (Trainline's booking data has no price): the order's total on its first
        // journey, the others paid with it. Grounded in the email's text; no AI.
        // A journey left to be paid with the first isn't matched to a payment until it's marked so (it has none of its
        // own: the order's payment is the first's).
        $price = TravelPrices::fromEmail($document, $html);
        $found = TravelPrices::onRead($found, $price, (int) $document->id);
        $items = [];
        $waiting = [];
        foreach ($found as $data) {
            $withFirst = (bool) ($data[TravelPrices::WITH_FIRST] ?? false);
            unset($data[TravelPrices::WITH_FIRST]);
            $item = $this->save($data, $document, ! $withFirst);
            $items[] = $item;
            if ($withFirst) {
                $waiting[] = $item;
            }
        }
        if ($price !== null) {
            TravelPrices::suggestAfter($this->matcher, [...$waiting, ...TravelPrices::apply($items, $price, (int) $document->id)]);
            $items = array_map(fn (TravelItem $i) => $i->fresh() ?? $i, $items);
        }

        return $items;
    }

    /**
     * Whether reading this email would call the AI: it has no structured booking data and looks like a booking. An
     * email with the data is read exactly, and one that doesn't look like a booking is set aside, both for nothing.
     */
    public static function needsAi(Document $document): bool
    {
        $raw = (string) Storage::disk('local')->get($document->stored_path);
        $html = (string) (new MailMimeParser)->parse($raw, false)->getHtmlContent();

        return ! self::fromStructuredData($html, self::providerFrom((string) $document->email_from))
            && self::looksLikeBooking((string) $document->text);
    }

    /** Cheap check before spending anything on AI: marketing emails from the same senders are skipped. */
    public static function looksLikeBooking(string $text): bool
    {
        return (bool) preg_match('/check[- ]?in|check[- ]?out|(booking|reservation|confirmation|order) (number|no\.?|reference|ref|code)|your\b.{0,40}\b(trip|journey|ride|ticket|e-?ticket|receipt|booking|reservation|rental|parking)|receipt|itinerary|\b(pick-?up|drop-?off)\b|\bfare\b|thanks for (riding|travelling|traveling|booking|choosing)|\btotal\b[^\n]{0,30}[£$€]\s?\d|[£$€]\s?\d[\d,]*\.\d\d[^\n]{0,15}\b(total|paid|charged)\b/iu', $text)
            && (bool) preg_match('/\d{1,2}(st|nd|rd|th)?\s+(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)|\b\d{1,2}[\/.]\d{1,2}[\/.]\d{2,4}\b|\b20\d\d-\d\d-\d\d\b|(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.? \d{1,2}\b/i', $text);
    }

    public static function providerFrom(string $from): string
    {
        $address = strtolower(preg_match('/<([^>]+)>/', $from, $m) ? $m[1] : $from);
        $domain = substr(strrchr($address, '@') ?: '', 1);
        foreach (self::PROVIDERS as $suffix => $name) {
            if ($domain === $suffix || str_ends_with($domain, '.'.$suffix)) {
                return $name;
            }
        }
        $display = trim(preg_replace('/<[^>]*>/', '', $from), " \"'");

        return mb_substr($display !== '' ? $display : ($domain ?: 'Unknown'), 0, 120);
    }

    /**
     * A journey's time in the booking data can carry its time zone (2026-06-08T07:32:00Z is 08:32 in London in summer):
     * it's turned into London time before the date and time are taken. A hotel's dates are taken as written.
     * $literal reads times the old way (as written, whatever the zone), only to find items saved before this changed.
     *
     * @return list<array>
     */
    public static function fromStructuredData(string $html, string $provider, bool $literal = false): array
    {
        preg_match_all('#<script[^>]+type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $html, $m);
        $nodes = [];
        foreach ($m[1] as $json) {
            $data = json_decode(html_entity_decode(trim($json), ENT_QUOTES | ENT_HTML5), true);
            if (is_array($data)) {
                $nodes = array_merge($nodes, self::flatten($data));
            }
        }

        $items = [];
        foreach ($nodes as $node) {
            $type = self::type($node);
            if (! isset(self::KIND_BY_TYPE[$type])) {
                continue;
            }
            $kind = self::KIND_BY_TYPE[$type];
            $for = (array) ($node['reservationFor'] ?? []);
            $currency = null;
            [$start, $end, $place, $destination, $postcode] = match ($kind) {
                'hotel' => [$node['checkinDate'] ?? $node['checkinTime'] ?? null, $node['checkoutDate'] ?? $node['checkoutTime'] ?? null,
                    self::join([$for['name'] ?? null, $for['address']['addressLocality'] ?? null]), null, $for['address']['postalCode'] ?? null],
                'rail', 'coach' => [$for['departureTime'] ?? null, null, $for['departureStation']['name'] ?? $for['departureBusStop']['name'] ?? null,
                    $for['arrivalStation']['name'] ?? $for['arrivalBusStop']['name'] ?? null, null],
                'flight' => [$for['departureTime'] ?? null, null, $for['departureAirport']['name'] ?? $for['departureAirport']['iataCode'] ?? null,
                    $for['arrivalAirport']['name'] ?? $for['arrivalAirport']['iataCode'] ?? null, null],
                'car_hire' => [$node['pickupTime'] ?? null, $node['dropoffTime'] ?? null, $node['pickupLocation']['name'] ?? null, null,
                    $node['pickupLocation']['address']['postalCode'] ?? null],
                default => [$node['pickupTime'] ?? null, null, $node['pickupLocation']['name'] ?? null, null, null],
            };
            $zoned = ! $literal && $kind !== 'hotel';
            $startsOn = self::isoDate($start, $zoned);
            if (! $startsOn) {
                continue;
            }
            $price = $node['totalPrice'] ?? $node['price'] ?? null;
            if (is_array($price)) {
                $currency = $price['priceCurrency'] ?? $price['currency'] ?? null;
                $price = $price['price'] ?? $price['value'] ?? null;
            }
            $status = str_contains(strtolower((string) ($node['reservationStatus'] ?? '')), 'cancel') ? 'cancelled' : 'booked';
            $structured = ['quote' => null, 'verified' => true, 'note' => 'From the booking data in the email'];

            $items[] = [
                'kind' => $kind,
                'provider' => self::clip(is_string($p = $node['provider']['name'] ?? $node['broker']['name'] ?? $for['airline']['name'] ?? null) ? $p : $provider, 120),
                'reference' => self::clip(isset($node['reservationNumber']) ? (string) $node['reservationNumber'] : null, 120),
                'status' => $status,
                'starts_on' => $startsOn,
                'ends_on' => self::isoDate($end, $zoned),
                'start_time' => self::isoTime($start, $zoned),
                'place' => self::clip($place), 'destination' => self::clip(is_string($destination) ? $destination : null), 'postcode' => self::postcode($postcode),
                'amount_minor' => self::minor($price),
                'currency' => self::currency($currency ?? $node['priceCurrency'] ?? null),
                'payment' => 'unknown',
                'booked_for' => self::clip(is_string($n = $node['underName']['name'] ?? null) ? $n : null, 200),
                'booker' => null,
                'source' => 'structured_data',
                'evidence' => ['starts_on' => $structured, 'ends_on' => $structured, 'amount' => $structured, 'reference' => $structured, 'place' => $structured],
                'unverified_count' => 0,
            ];
        }

        return $items;
    }

    /** @return list<array> */
    private function fromAi(Document $document, string $provider): array
    {
        $text = mb_substr((string) $document->text, 0, 60_000);
        $result = $this->ai->send([
            'model' => AiConfig::TRAVEL_MODEL,
            'maxTokens' => 8000,
            'system' => self::system(),
            'messages' => [['role' => 'user', 'content' => "The email was sent by {$document->email_from} on ".($document->received_at?->format('Y-m-d') ?? 'an unknown date')
                .".\nList every hotel stay or journey it confirms, changes, cancels or gives a receipt for. If it's marketing or anything else, return an empty list.\n\n<email>\n{$text}\n</email>"]],
            'outputConfig' => ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => AnswerForm::wire(self::schema())]],
        ]);
        $data = AnswerForm::restore(self::schema(), json_decode($result->text(), true));

        $items = [];
        foreach ((array) ($data['items'] ?? []) as $row) {
            $startsOn = self::isoDate($row['starts_on'] ?? null);
            if (! $startsOn || ! isset(TravelItem::KINDS[$row['kind'] ?? ''])) {
                continue;
            }
            $quotes = (array) ($row['quotes'] ?? []);
            $amount = is_int($row['amount_minor'] ?? null) ? $row['amount_minor'] : null;
            $evidence = [
                'starts_on' => self::checkDate($text, $quotes['starts_on'] ?? null, $startsOn),
                'ends_on' => ($endsOn = self::isoDate($row['ends_on'] ?? null)) ? self::checkDate($text, $quotes['ends_on'] ?? null, $endsOn) : null,
                'amount' => $amount !== null ? Grounding::check($text, 'extracted', (string) ($quotes['amount'] ?? ''), $amount) + ['quote' => $quotes['amount'] ?? null] : null,
                'reference' => ($row['reference'] ?? null) ? self::checkContains($text, $quotes['reference'] ?? null, (string) $row['reference']) : null,
                'place' => ($row['place'] ?? null) ? self::checkContains($text, $quotes['place'] ?? null, null) : null,
                'payment' => ($row['payment'] ?? 'unknown') !== 'unknown' ? self::checkContains($text, $quotes['payment'] ?? null, null) : null,
            ];
            $evidence = array_filter($evidence);

            $items[] = [
                'kind' => $row['kind'],
                'provider' => mb_substr((string) (($row['provider'] ?? null) ?: $provider), 0, 120),
                'reference' => ($row['reference'] ?? null) && $evidence['reference']['verified'] ? mb_substr((string) $row['reference'], 0, 120) : null,
                'status' => ($row['status'] ?? '') === 'cancelled' ? 'cancelled' : 'booked',
                'starts_on' => $startsOn,
                'ends_on' => $endsOn,
                'start_time' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) ($row['start_time'] ?? '')) ? $row['start_time'] : null,
                'place' => self::clip($row['place'] ?? null), 'destination' => self::clip($row['destination'] ?? null),
                'postcode' => self::postcode($row['postcode'] ?? null),
                'amount_minor' => $amount,
                'currency' => self::currency($row['currency'] ?? null),
                // "Paid by someone else" is only believed when the email's own words say so.
                'payment' => in_array($row['payment'] ?? '', ['paid', 'pay_at_property', 'paid_by_other'], true) && ($evidence['payment']['verified'] ?? false) ? $row['payment'] : 'unknown',
                'booked_for' => self::clip($row['booked_for'] ?? null, 200),
                'booker' => self::clip($row['booker'] ?? null, 200),
                'source' => 'ai',
                'evidence' => $evidence,
                'unverified_count' => count(array_filter($evidence, fn ($e) => ! $e['verified'])),
            ];
        }

        return $items;
    }

    /**
     * One record per booking: later emails (amendments, receipts, cancellations) update the same stay.
     * A hotel booking is keyed by its reference. A journey is one record however many emails mention it
     * (sameJourney). Gmail lists newest first, so an email older than the one behind the current details is
     * ignored: it can't undo a cancellation or an amendment.
     */
    private function save(array $data, Document $document, bool $suggest = true): TravelItem
    {
        $sentAt = $document->received_at;
        $journey = in_array($data['kind'], TravelItem::JOURNEYS, true);
        $existing = $journey ? self::sameJourney($data) : $this->sameBooking($data);

        if (! $existing) {
            $item = TravelItem::query()->create($data + ['document_id' => $document->id, 'source_sent_at' => $sentAt]);
            // Found in an email by Expend, never by you (a Gmail search, or reading the email again).
            AuditLog::record('travel.found', $item, null, ['kind' => $item->kind, 'provider' => $item->provider, 'starts_on' => $data['starts_on'],
                'amount_minor' => $item->amount_minor], null, 'system');
        } else {
            $item = DB::transaction(fn () => $this->update($existing, $data, $document, $journey));
        }

        if ($suggest) {
            $this->matcher->suggest($item);
        }

        return $item->fresh();
    }

    /**
     * Another email about a saved booking. The booking is read again under a lock first, so a price you set (or a
     * decision you made) a moment ago is what's kept.
     */
    private function update(TravelItem $existing, array $data, Document $document, bool $journey): TravelItem
    {
        AuditLog::lockHead();
        $existing = TravelItem::query()->whereKey($existing->id)->lockForUpdate()->first() ?? $existing;
        $sentAt = $document->received_at;
        $wasPrice = [$existing->amount_minor, $existing->read_amount_minor];
        $older = $sentAt && $existing->source_sent_at && $sentAt->lt($existing->source_sent_at);
        if ($data['status'] === 'cancelled') {
            if (! $older) {
                $existing->update(['status' => 'cancelled', 'source_sent_at' => $sentAt]);
            }
        } elseif ($existing->decided_at) {
            // Once you've decided, a later email only matters if it un-cancels the booking.
            if (! $older) {
                $existing->update(['status' => 'booked', 'source_sent_at' => $sentAt]);
            }
        } elseif ($journey) {
            self::mergeJourney($existing, $data, $document, $older);
        } elseif (! $older) {
            $existing->update(self::keepYourPrice($existing, array_filter($data, fn ($v) => $v !== null)) + ['document_id' => $document->id, 'source_sent_at' => $sentAt]);
        }
        $item = $existing->fresh();
        if ($wasPrice !== [$item->amount_minor, $item->read_amount_minor]) {
            AuditLog::record('travel.priced', $item, ['amount_minor' => $wasPrice[0], 'read_amount_minor' => $wasPrice[1]],
                ['amount_minor' => $item->amount_minor, 'read_amount_minor' => $item->read_amount_minor], 'Read from another email about it', 'system');
        }

        return $item;
    }

    /** A stay, taxi, hire car or parking: keyed by reference, or with none by date and amount. */
    private function sameBooking(array $data): ?TravelItem
    {
        $query = TravelItem::query()->where('provider', $data['provider'])->where('kind', $data['kind']);

        return match (true) {
            $data['reference'] && $data['kind'] === 'hotel' => (clone $query)->where('reference', $data['reference'])->first(),
            (bool) $data['reference'] => (clone $query)->where('reference', $data['reference'])->whereDate('starts_on', $data['starts_on'])->first(),
            default => (clone $query)->whereNull('reference')->whereDate('starts_on', $data['starts_on'])
                ->where(fn ($q) => $q->where('amount_minor', $data['amount_minor'])->orWhereNull('amount_minor'))->first(),
        };
    }

    /**
     * The journey already saved that this one is, on the same day with the same provider:
     *  - the same booking reference from the same station (the outward and return of a day return share a reference
     *    but not a departure; the time may differ, so a corrected time updates the journey). The station may be spelt
     *    another way; and the only leg on that reference that day is it, unless it's another leg of the same trip, so
     *    a cancellation or change is never saved as a journey of its own;
     *  - otherwise the same departure, destination and time, whatever the reference (a ticket email read by AI with no
     *    reference and the booking data of another email), unless both have different references (two bookings) or
     *    are for different people (two tickets on one train);
     *  - with no departure, destination or time to go on, the old way: the same reference, or with none the same
     *    amount, never over a detail both know and disagree on.
     */
    public static function sameJourney(array $data): ?TravelItem
    {
        $candidates = TravelItem::query()->where('provider', $data['provider'])->where('kind', $data['kind'])
            ->whereDate('starts_on', $data['starts_on'])->orderBy('id')->get();
        $ref = $data['reference'] ?? null;
        $place = $data['place'] ?? null;
        $destination = $data['destination'] ?? null;
        $time = $data['start_time'] ?? null;

        if ($ref) {
            $sameRef = $candidates->filter(fn (TravelItem $c) => $c->reference === $ref);
            $byRef = $sameRef->filter(fn (TravelItem $c) => ! self::differ($c->place, $place));
            if ($byRef->isEmpty()) {
                // The same station spelt another way ("Leeds (LDS)"), as a cancellation read by AI may have it.
                $byRef = $sameRef->filter(fn (TravelItem $c) => self::sameStation($c->place, $place));
            }
            if ($byRef->isEmpty() && $sameRef->count() === 1) {
                // The only leg on that reference that day, unless it's another leg of the trip (the return, or the
                // one before a change): it ends where this one starts, or starts where this one ends.
                $only = $sameRef->first();
                $byRef = self::sameStation($only->destination, $place) || self::sameStation($only->place, $destination) ? $byRef : $sameRef;
            }
            $hit = $byRef->first(fn (TravelItem $c) => $c->start_time === $time)
                ?? $byRef->first(fn (TravelItem $c) => self::sameStation($c->destination, $destination)) ?? $byRef->first();
            if ($hit) {
                return $hit;
            }
        }
        $people = $data['booked_for'] ?? null;
        if ($place && $destination && $time) {
            return $candidates->first(fn (TravelItem $c) => ! ($ref && $c->reference && $c->reference !== $ref)
                && ! self::otherPerson($c->booked_for, $people)
                && $c->place && $c->destination && $c->start_time
                && self::same($c->place, $place) && self::same($c->destination, $destination) && $c->start_time === $time);
        }
        if ($ref) {
            return null;
        }

        return $candidates->first(fn (TravelItem $c) => $c->reference === null && ! self::otherPerson($c->booked_for, $people)
            && ($c->amount_minor === null || $c->amount_minor === ($data['amount_minor'] ?? null))
            && ! self::differ($c->place, $place) && ! self::differ($c->destination, $destination) && ! ($c->start_time && $time && $c->start_time !== $time));
    }

    /**
     * Another email about a journey you haven't decided. A copy that's as strong as the one behind the current details
     * (booking data over an AI read; your own entry over both) and not older updates it, as before. A weaker or older
     * one only fills what's missing (a reference, the price, who it's for), so a checked detail is never replaced by an
     * unchecked one. Each detail keeps the evidence of the email it came from.
     */
    private static function mergeJourney(TravelItem $existing, array $data, Document $document, bool $older): void
    {
        $overrides = ! $older && self::strength($data['source']) >= self::strength($existing->source);
        $changes = [];
        foreach ($data as $field => $value) {
            if ($value === null || in_array($field, ['evidence', 'unverified_count', 'source', 'kind', 'provider'], true)) {
                continue;
            }
            $missing = $existing->{$field} === null || ($field === 'payment' && $existing->payment === 'unknown');
            if (($overrides && ! ($field === 'payment' && $value === 'unknown')) || ($missing && $field !== 'status')) {
                $changes[$field] = $value;
            }
        }
        $evidence = (array) ($existing->evidence ?? []);
        foreach ((array) ($data['evidence'] ?? []) as $key => $proof) {
            if (array_key_exists(self::EVIDENCE_FIELD[$key] ?? $key, $changes)) {
                $evidence[$key] = $proof;
            }
        }
        if ($overrides) {
            $changes += ['source' => $data['source'], 'document_id' => $document->id, 'source_sent_at' => $document->received_at];
        }
        // A journey paid with another on its order has no price of its own to fill (TravelPrices), and a price another
        // email's payment details gave isn't put over by this one's (TravelPrices::apply notes a different one, to check).
        if (TravelMatcher::paidWithOther($existing) || self::pricedByOtherEmail($existing, $document)) {
            unset($changes['amount_minor'], $changes['currency']);
            if (array_key_exists('amount', $evidence) && ! array_key_exists('amount_minor', $changes)) {
                $evidence['amount'] = $existing->evidence['amount'] ?? null;
                $evidence = array_filter($evidence, fn ($e) => $e !== null);
            }
        }
        $changes = self::keepYourPrice($existing, $changes);
        if ($changes) {
            $changes['evidence'] = $evidence;
            $changes['unverified_count'] = count(array_filter($evidence, fn ($e) => is_array($e) && ! ($e['verified'] ?? false)));
            $existing->update($changes);
        }
    }

    /** Its price was read from another email's payment details than this one. */
    private static function pricedByOtherEmail(TravelItem $existing, Document $document): bool
    {
        $doc = TravelPrices::priceDocument($existing);

        return $doc !== null && $doc !== (int) $document->id && $existing->amount_minor !== null;
    }

    /**
     * A price you typed is never changed by reading an email: what the email says goes beside it (read_amount_minor,
     * for "Read: £x" and "Use the email's price"), in its own currency.
     */
    private static function keepYourPrice(TravelItem $existing, array $changes): array
    {
        if (! $existing->priceIsYours()) {
            return $changes;
        }
        if (array_key_exists('amount_minor', $changes)) {
            $changes['read_amount_minor'] = $changes['amount_minor'];
        }
        unset($changes['amount_minor'], $changes['currency']);

        return $changes;
    }

    /** How far a source's details can be trusted: your own entry, then booking data, then an AI read. */
    public static function strength(?string $source): int
    {
        return match ($source) {
            'manual' => 3, 'structured_data' => 2, 'ai' => 1, default => 0,
        };
    }

    /** A station, stop or airport name for comparing: small letters, single spaces. */
    public static function norm(?string $value): ?string
    {
        $value = $value === null ? null : trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($value)));

        return $value === '' ? null : $value;
    }

    private static function same(?string $a, ?string $b): bool
    {
        return self::norm($a) !== null && self::norm($a) === self::norm($b);
    }

    /** Both known and not the same. */
    private static function differ(?string $a, ?string $b): bool
    {
        return self::norm($a) !== null && self::norm($b) !== null && self::norm($a) !== self::norm($b);
    }

    /** The same station, ignoring a code in brackets, punctuation and "station" ("Leeds (LDS)" is Leeds). */
    private static function sameStation(?string $a, ?string $b): bool
    {
        $clean = fn (?string $v) => self::norm(preg_replace(['/\([^)]*\)/u', '/[^\p{L}\p{N} ]+/u', '/\b(rail|railway|train)? ?station\b/u'], ' ', (string) self::norm($v)));
        [$a, $b] = [$clean($a), $clean($b)];

        return $a !== null && $a === $b;
    }

    /**
     * Tickets for two different people: both names known and not the same person (another surname, or the same
     * surname with another first initial). Titles such as Mr or Ms are ignored.
     */
    public static function otherPerson(?string $a, ?string $b): bool
    {
        $parts = function (?string $name) {
            $words = array_values(array_filter(explode(' ', (string) preg_replace('/[^\p{L} ]+/u', ' ', (string) self::norm($name))),
                fn ($w) => $w !== '' && ! in_array($w, ['mr', 'mrs', 'ms', 'miss', 'mx', 'dr'], true)));

            return $words ? [end($words), count($words) > 1 ? mb_substr($words[0], 0, 1) : null] : null;
        };
        [$x, $y] = [$parts($a), $parts($b)];
        if (! $x || ! $y) {
            return false;
        }

        return $x[0] !== $y[0] || ($x[1] !== null && $y[1] !== null && $x[1] !== $y[1]);
    }

    private static function system(): string
    {
        return <<<'TXT'
You read booking confirmations, tickets and receipts for a UK self-employed freelancer, to list their hotel stays and journeys. Accuracy matters more than completeness.

Rules:
- Only what the email states. Never infer or fill gaps. A text field that isn't stated takes an empty string ""; a number that isn't stated is null.
- Each quote is copied exactly, character for character, from the email: the shortest passage containing the value.
- Dates as YYYY-MM-DD. For a hotel, starts_on is check-in and ends_on is check-out. For a journey, starts_on is the travel date.
- amount_minor is the total in minor units (pence or cents) in the email's currency, with currency as a 3-letter code.
- payment: "paid" if the email says it's paid or charged; "pay_at_property" if it says you pay at the hotel; "paid_by_other" only if it says a company or someone else paid or is billed; otherwise "unknown".
- booker: the company that made or pays for the booking, only if the email names one.
- Food delivery, promotions and account emails are not journeys: return an empty list.
TXT;
    }

    public static function schema(): array
    {
        $s = ['type' => ['string', 'null']];
        $object = fn (array $props) => ['type' => 'object', 'properties' => $props, 'required' => array_keys($props), 'additionalProperties' => false];

        return $object(['items' => ['type' => 'array', 'items' => $object([
            'kind' => ['type' => 'string', 'enum' => array_keys(TravelItem::KINDS)],
            'provider' => $s, 'reference' => $s,
            'status' => ['type' => 'string', 'enum' => ['booked', 'amended', 'cancelled', 'receipt']],
            'starts_on' => $s, 'ends_on' => $s, 'start_time' => $s, 'place' => $s, 'destination' => $s, 'postcode' => $s,
            'amount_minor' => ['type' => ['integer', 'null']], 'currency' => $s,
            'payment' => ['type' => 'string', 'enum' => ['paid', 'pay_at_property', 'paid_by_other', 'unknown']],
            'booked_for' => $s, 'booker' => $s,
            'quotes' => $object(['starts_on' => $s, 'ends_on' => $s, 'amount' => $s, 'reference' => $s, 'place' => $s, 'payment' => $s]),
        ])]]);
    }

    private static function checkDate(string $text, ?string $quote, string $date): array
    {
        if (! $quote || ! Grounding::quoteFound($text, $quote)) {
            return ['quote' => $quote, 'verified' => false, 'note' => 'The quoted words weren’t found in the email.'];
        }

        return Grounding::dateInQuote($date, $quote)
            ? ['quote' => $quote, 'verified' => true, 'note' => null]
            : ['quote' => $quote, 'verified' => false, 'note' => 'The date isn’t in the quoted words.'];
    }

    private static function checkContains(string $text, ?string $quote, ?string $value): array
    {
        $ok = $quote && Grounding::quoteFound($text, $quote) && ($value === null || Grounding::quoteFound($quote, $value));

        return ['quote' => $quote, 'verified' => (bool) $ok, 'note' => $ok ? null : 'Couldn’t be checked against the email.'];
    }

    private static function flatten(array $data): array
    {
        if (array_is_list($data)) {
            return array_merge(...array_map(fn ($d) => is_array($d) ? self::flatten($d) : [], $data ?: [[]]));
        }
        $out = [$data];
        foreach (['@graph', 'subReservation'] as $key) {
            if (is_array($data[$key] ?? null)) {
                $out = array_merge($out, self::flatten(array_is_list($data[$key]) ? $data[$key] : [$data[$key]]));
            }
        }

        return $out;
    }

    private static function type(array $node): string
    {
        $type = $node['@type'] ?? '';

        return (string) (is_array($type) ? ($type[0] ?? '') : preg_replace('#^https?://schema\.org/#', '', (string) $type));
    }

    private static function isoDate(mixed $value, bool $zoned = false): ?string
    {
        if ($zoned && ($local = self::londonTime($value))) {
            return $local->format('Y-m-d');
        }
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}/', $value)) {
            return null;
        }
        try {
            return CarbonImmutable::parse(substr($value, 0, 10))->format('Y-m-d');
        } catch (Throwable) {
            return null;
        }
    }

    private static function isoTime(mixed $value, bool $zoned = false): ?string
    {
        if ($zoned && ($local = self::londonTime($value))) {
            return $local->format('H:i');
        }

        return is_string($value) && preg_match('/T(\d{2}:\d{2})/', $value, $m) ? $m[1] : null;
    }

    /** A date and time with a zone (Z or +01:00), in London time; null when it has no zone (already local) or isn't one. */
    private static function londonTime(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?\s*(Z|[+-]\d{2}:?\d{2})$/i', trim($value))) {
            return null;
        }
        try {
            return CarbonImmutable::parse(trim($value))->setTimezone('Europe/London');
        } catch (Throwable) {
            return null;
        }
    }

    private static function minor(mixed $price): ?int
    {
        if (! is_numeric($price) && ! (is_string($price) && is_numeric(str_replace(',', '', $price)))) {
            return null;
        }

        return BigDecimal::of(str_replace(',', '', (string) $price))->multipliedBy(100)->toScale(0, RoundingMode::HALF_UP)->toInt();
    }

    private static function currency(mixed $value): string
    {
        return is_string($value) && preg_match('/^[A-Z]{3}$/', strtoupper($value)) ? strtoupper($value) : 'GBP';
    }

    private static function postcode(mixed $value): ?string
    {
        $pc = strtoupper(preg_replace('/\s+/', '', (string) $value));

        return preg_match('/^[A-Z]{1,2}\d[A-Z\d]?\d[A-Z]{2}$/', $pc) ? substr($pc, 0, -3).' '.substr($pc, -3) : null;
    }

    private static function join(array $parts): ?string
    {
        $parts = array_values(array_unique(array_filter(array_map(fn ($p) => is_string($p) ? trim($p) : null, $parts))));

        return $parts ? mb_substr(implode(', ', $parts), 0, 300) : null;
    }

    private static function clip(mixed $value, int $max = 300): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, $max) : null;
    }
}
