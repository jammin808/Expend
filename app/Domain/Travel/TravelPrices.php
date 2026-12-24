<?php

namespace App\Domain\Travel;

use App\Domain\Audit\AuditLog;
use App\Domain\Documents\DocumentIntake;
use App\Domain\Documents\Grounding;
use App\Models\Document;
use App\Models\TravelItem;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;
use ZBateson\MailMimeParser\MailMimeParser;

/**
 * A journey's price: read from the email's own payment details when its booking data has none, or typed by you.
 *
 * Trainline's booking data (the schema.org markup Gmail reads) carries no price, so a journey read from it had none and
 * showed on a job as £0. Its emails say what was paid near the bottom, under "Payment information": the order lines
 * ("Adult - Off-Peak Single £3.50"), other costs ("Booking Fee No booking fee") and "Total amount: £3.50". fromText()
 * reads that total (or, with no total, adds up the order lines and fees), always with the words it came from, checked
 * against the email's text. Free: no AI.
 *
 * The total is for the whole order, so it goes on one journey: the first to leave. The order's other journeys (the
 * return of a day return) are paid with it (price_with_id) and count once, as part of that one (CostUnits).
 *
 * Which price wins: yours, then a price in the booking data, then the payment details, then an AI read. Your own price
 * (setByYou) is kept in amount_minor, the price everything uses, with amount_by 'you'; what the email said is kept in
 * read_amount_minor, and a later read of the email only ever changes that one. useRead() goes back to it.
 *
 * A refund or change email isn't a journey's price: its total is the money back, or what the change cost. Those are
 * read as such and never priced from; a refund comes back as money in on the bank line (a credit on the job).
 */
final class TravelPrices
{
    /** Where a price read from the email's payment details is marked as coming from (evidence.amount.from). */
    public const FROM_EMAIL = 'payment_details';

    /** A journey paid with another one on the same order (evidence.amount.from). */
    public const FROM_OTHER = 'with';

    /** Marks a journey onRead() leaves to be paid with the order's first (TravelReader doesn't look for its payment). */
    public const WITH_FIRST = '_with_first';

    /** Providers whose emails' payment details are read (by provider name, in small letters). */
    private const PROVIDERS = ['trainline'];

    /** Money in pounds as the payment details write it: £3.50, £1,234.00, GBP 3.50, with a minus for money off. */
    private const MONEY = '(?<sign>[-−–]\s*)?(?:£|GBP\s?)\s?(?<pounds>\d{1,3}(?:,\d{3})+|\d+)\.(?<pence>\d{2})(?!\d)';

    /** The card types whose statements are an account's own (Account.provider). */
    private const CARD_PROVIDERS = ['american express' => 'amex', 'amex' => 'amex'];

    /** Whether this provider's emails' payment details are read. */
    public static function reads(string $provider): bool
    {
        $name = mb_strtolower($provider);
        foreach (self::PROVIDERS as $p) {
            if (str_contains($name, $p)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What the email's payment details say the order cost, or null when it says nothing this can read.
     *
     * kind: 'paid' (a booking: its price), 'refund' (money back) or 'change' (what changing a ticket cost). Only 'paid'
     * prices a journey. how: 'total' (the email's total) or 'lines' (its order lines and fees added up).
     *
     * @return array{kind:string, amount_minor:int, currency:string, quote:string, verified:bool, note:string, card:?string, how:string}|null
     */
    public static function fromText(string $text, string $provider, ?string $subject = null): ?array
    {
        if (! self::reads($provider) || trim($text) === '') {
            return null;
        }
        $clean = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $text);
        $clean = preg_replace('/[ \t]+/u', ' ', $clean) ?? $clean;
        // The payment details: from the last "Payment information" heading with a total after it (a footer's "we never
        // ask for your payment details" has none), else from the first heading, else the whole email.
        $block = $clean;
        if (preg_match_all('/\bpayment (?:information|details|summary)\b/iu', $clean, $m, PREG_OFFSET_CAPTURE)) {
            $starts = array_map(fn (array $h) => (int) $h[1], $m[0]);
            $at = null;
            foreach (array_reverse($starts) as $start) {
                if (self::total(substr($clean, $start)) !== null) {
                    $at = $start;
                    break;
                }
            }
            $block = substr($clean, $at ?? $starts[0]);
        }

        // The stored text starts with the email's headers.
        $subject ??= preg_match('/^Subject:[ \t]*(.*)$/mu', $clean, $s) ? $s[1] : '';
        $kind = match (true) {
            self::isRefund($clean, $subject) => 'refund',
            self::isChange($clean, $subject) => 'change',
            default => 'paid',
        };
        $cardPattern = '/\bcard type\s*:?\s*\n?\s*([A-Za-z][A-Za-z .\-]{1,40}?)\s*(?:\n|$|\bpayment type\b)/iu';
        $card = preg_match($cardPattern, $block, $c) || preg_match($cardPattern, $clean, $c) ? trim($c[1]) : null;

        $found = self::total($block) ?? self::total($clean) ?? self::lines($block) ?? self::lines($clean);
        if ($found === null) {
            return null;
        }

        return $found + ['kind' => $kind, 'currency' => 'GBP', 'card' => $card];
    }

    /** The email's own payment details, from its stored text, or from its HTML when the text part doesn't have them. */
    public static function fromEmail(Document $document, ?string $html = null): ?array
    {
        $provider = TravelReader::providerFrom((string) $document->email_from);
        if (! self::reads($provider)) {
            return null;
        }
        $price = self::fromText((string) $document->text, $provider, $document->email_subject);
        if ($price !== null) {
            return $price;
        }
        if ($html === null && $document->stored_path && Storage::disk('local')->exists($document->stored_path)) {
            try {
                $html = (string) (new MailMimeParser)->parse((string) Storage::disk('local')->get($document->stored_path), false)->getHtmlContent();
            } catch (Throwable) {
                $html = null;
            }
        }

        return $html ? self::fromText(DocumentIntake::htmlText($html), $provider, (string) $document->email_subject) : null;
    }

    /**
     * Before a read email's journeys are saved: the order's total goes on its first journey (when it has no price of its
     * own from the booking data), and an AI read that put the total on every journey keeps it on the first only. The
     * journeys come back first to leave first, so the priced one is saved (and its payment found) first.
     *
     * @param  list<array>  $found  TravelReader's journeys and stays
     * @return list<array>
     */
    public static function onRead(array $found, ?array $price, ?int $documentId = null): array
    {
        if ($price === null || $price['kind'] !== 'paid' || $found === []) {
            return $found;
        }
        usort($found, fn (array $a, array $b) => self::order($a['starts_on'], $a['start_time'] ?? null) <=> self::order($b['starts_on'], $b['start_time'] ?? null));
        $first = null;
        foreach ($found as $i => $data) {
            if ($data['status'] === 'cancelled') {
                continue;
            }
            $found[$i]['card'] = $price['card'];
            if ($first === null) {
                $first = $i;
                if ($data['amount_minor'] === null || $data['source'] === 'ai') {
                    $found[$i]['amount_minor'] = $price['amount_minor'];
                    $found[$i]['currency'] = $price['currency'];
                    $found[$i]['evidence']['amount'] = self::evidence($price, $documentId);
                }
            } elseif ($data['source'] === 'ai' && $data['amount_minor'] !== null) {
                // The email's total is for the whole order: an AI price on a later journey (the total again, or its own
                // ticket's line) gives way, so the order is never counted more than once.
                $found[$i]['amount_minor'] = null;
                unset($found[$i]['evidence']['amount']);
            }
            if ($first !== $i && ! $found[$i]['amount_minor']) {
                // Paid with the first (apply() marks it once saved): no payment of its own to look for meanwhile.
                $found[$i][self::WITH_FIRST] = true;
            }
            $found[$i]['unverified_count'] = count(array_filter((array) $found[$i]['evidence'], fn ($e) => is_array($e) && ! ($e['verified'] ?? false)));
        }

        return $found;
    }

    /**
     * After they're saved (and for journeys saved before, by the travel_prices backfill): the order's total on its first
     * journey, and its other journeys marked as paid with it. Never your own price (only what the email said, kept
     * beside it), nor a price from the booking data, nor one another email's payment details gave (that email's total
     * stays; a different one is noted on the journey to check, travel.price_differs). Each change is audited as Expend's
     * (travel.priced). Each journey is read again under a lock before it's changed, so a price you set meanwhile wins.
     *
     * @param  iterable<TravelItem>  $items  the journeys on the order
     * @param  int|null  $documentId  the email the price was read from
     * @return list<TravelItem> the ones changed, as they are now
     */
    public static function apply(iterable $items, ?array $price, ?int $documentId = null): array
    {
        if ($price === null || $price['kind'] !== 'paid') {
            return [];
        }
        $legs = collect($items)->filter(fn (TravelItem $t) => $t->status !== 'cancelled' && in_array($t->kind, TravelItem::JOURNEYS, true))
            ->unique('id')->sortBy(fn (TravelItem $t) => self::order($t->starts_on->format('Y-m-d'), $t->start_time).'|'.str_pad((string) $t->id, 12, '0', STR_PAD_LEFT))->values();
        if ($legs->isEmpty()) {
            return [];
        }
        $first = $legs->first();
        $changed = [];
        if ($done = self::priceFirst($first, $price, $documentId)) {
            $changed[] = $done;
        }
        foreach ($legs->slice(1) as $leg) {
            if ($done = self::paidWith($leg, $first, $price, $documentId)) {
                $changed[] = $done;
            }
        }

        return $changed;
    }

    /**
     * After apply(): the changed journeys' payments looked for again. The ones paid with another go first (each lets go
     * of a payment the matcher had found for it: that's the order's), then the ones that carry the price, and the
     * journey each is paid with (so it can take that payment).
     *
     * @param  list<TravelItem>  $items
     */
    public static function suggestAfter(TravelMatcher $matcher, array $items): void
    {
        $items = collect($items)->unique('id');
        $with = $items->filter(fn (TravelItem $t) => TravelMatcher::paidWithOther($t));
        $payers = TravelItem::query()->whereIn('id', $with->pluck('price_with_id')->unique()->all() ?: [0])->get();
        foreach ($with->concat($items->reject(fn (TravelItem $t) => TravelMatcher::paidWithOther($t)))->concat($payers)->unique('id') as $t) {
            try {
                $fresh = $t->fresh();
                if ($fresh) {
                    $matcher->suggest($fresh);
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * Journeys saved before their emails' payment details were read (no price, or £0): each one's stored email read
     * again for its price, for free (no AI, no Gmail), and the order's journeys priced as a new read would (apply()). A
     * price you set is never touched. Without $apply it only says what it would do (the changes are made and rolled back).
     * $afterDocument and $limit work through the emails in order (the travel_prices backfill).
     *
     * @param  callable(string):void|null  $say  each change, in words
     * @return array{documents:int, changed:int, last:?int, done:bool}
     */
    public static function backfill(bool $apply, int $afterDocument = 0, int $limit = 500, ?callable $say = null): array
    {
        $documents = TravelItem::query()->whereIn('kind', TravelItem::JOURNEYS)->whereNotNull('document_id')->where('document_id', '>', $afterDocument)
            ->where(fn ($q) => $q->whereNull('amount_minor')->orWhere('amount_minor', 0))->whereNull('price_with_id')
            ->where(fn ($q) => $q->whereNull('amount_by')->orWhere('amount_by', '!=', 'you'))
            ->where(function ($q) {
                foreach (self::PROVIDERS as $p) {
                    $q->orWhere('provider', 'like', '%'.$p.'%');
                }
            })
            ->distinct()->orderBy('document_id')->limit(max(1, $limit))->pluck('document_id')->map(fn ($id) => (int) $id);
        $changed = 0;
        $matcher = app(TravelMatcher::class);
        foreach ($documents as $id) {
            $document = Document::query()->find($id);
            $price = $document ? self::fromEmail($document) : null;
            if ($price === null || $price['kind'] !== 'paid') {
                continue;
            }
            $legs = TravelItem::query()->whereIn('kind', TravelItem::JOURNEYS)->where('document_id', $id)->get();
            $refs = $legs->pluck('reference')->filter()->unique()->values();
            if ($refs->isNotEmpty()) {
                $legs = $legs->concat(TravelItem::query()->whereIn('kind', TravelItem::JOURNEYS)->whereIn('provider', $legs->pluck('provider')->unique())
                    ->whereIn('reference', $refs)->get())->unique('id');
            }
            DB::beginTransaction();
            try {
                $done = self::apply($legs, $price, (int) $id);
                foreach ($done as $t) {
                    if ($say) {
                        $say("journey {$t->id} ({$t->starts_on->format('Y-m-d')} {$t->place} → {$t->destination}): "
                            .($t->amount_minor !== null ? 'priced '.Money::format($t->amount_minor, $t->currency ?: 'GBP') : 'paid with journey '.$t->price_with_id)
                            .' from “'.$price['quote'].'”');
                    }
                }
                $apply ? DB::commit() : DB::rollBack();
            } catch (Throwable $e) {
                DB::rollBack();
                report($e);

                continue;
            }
            $changed += count($done);
            if ($apply) {
                self::suggestAfter($matcher, $done);
            }
        }

        return ['documents' => $documents->count(), 'changed' => $changed, 'last' => $documents->last(), 'done' => $documents->count() < max(1, $limit)];
    }

    /**
     * Your own price for a booking: kept apart from the email's (which stays in read_amount_minor), and never changed by
     * a later read. Audited as yours (travel.price_set).
     */
    public static function setByYou(TravelItem $item, int $minor): TravelItem
    {
        return DB::transaction(function () use ($item, $minor) {
            AuditLog::lockHead();
            $item = TravelItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            if ($item->priceIsYours() && $item->amount_minor === $minor) {
                return $item;
            }
            $before = ['amount_minor' => $item->amount_minor, 'amount_by' => $item->amount_by, 'read_amount_minor' => $item->readAmount()];
            $item->update(['read_amount_minor' => $item->readAmount(), 'amount_minor' => $minor, 'amount_by' => 'you']);
            AuditLog::record('travel.price_set', $item, $before, ['amount_minor' => $minor, 'amount_by' => 'you', 'read_amount_minor' => $item->read_amount_minor], null, 'you');

            return $item;
        });
    }

    /** Back to the price the email gave (none, if it gave none). Audited as yours (travel.price_reset). */
    public static function useRead(TravelItem $item): TravelItem
    {
        return DB::transaction(function () use ($item) {
            AuditLog::lockHead();
            $item = TravelItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            if (! $item->priceIsYours()) {
                return $item;
            }
            $before = ['amount_minor' => $item->amount_minor, 'amount_by' => 'you', 'read_amount_minor' => $item->read_amount_minor];
            $item->update(['amount_minor' => $item->read_amount_minor, 'amount_by' => null, 'read_amount_minor' => null]);
            AuditLog::record('travel.price_reset', $item, $before, ['amount_minor' => $item->amount_minor, 'amount_by' => null], 'Back to the email’s price', 'you');

            return $item;
        });
    }

    /** Whether the price in use came from the booking data itself (no quote: it's the markup's own figure). */
    public static function fromBookingData(TravelItem $t): bool
    {
        $amount = (array) ($t->evidence['amount'] ?? []);

        return ! $t->priceIsYours() && $t->source === 'structured_data' && $t->amount_minor !== null && $t->amount_minor !== 0 && $t->price_with_id === null
            && ! isset($amount['from']) && empty($amount['quote']);
    }

    /**
     * Where a booking's price came from, for its cost sheet: 'you', 'email' (its payment details), 'booking' (the
     * booking data), 'ai' (read by AI), 'with' (paid with another journey) or null (none).
     */
    public static function origin(TravelItem $t): ?string
    {
        $from = $t->evidence['amount']['from'] ?? null;

        return match (true) {
            $t->priceIsYours() => 'you',
            $t->amount_minor === null && $t->price_with_id !== null => 'with',
            $t->amount_minor === null => null,
            $from === self::FROM_EMAIL => 'email',
            self::fromBookingData($t) => 'booking',
            default => 'ai',
        };
    }

    /**
     * For each booking among a job's (or client's) costs, its price for the cost sheet: where it came from, what the
     * email said (for "Read: £x" and "Use the email's price"), and the other journeys it covers.
     *
     * @param  list<array<string, mixed>>  $units  CostUnits
     * @return array<string, array{item_id:int, by:?string, read_minor:?int, currency:string, covers:int, with:?string}> by the cost's ref
     */
    public static function forCosts(array $units): array
    {
        $ids = [];
        foreach ($units as $u) {
            if (($u['kind'] ?? null) === 'booking' && preg_match('/^travel:(\d+)$/', (string) $u['ref'], $m)) {
                $ids[(string) $u['ref']] = (int) $m[1];
            }
        }
        if ($ids === []) {
            return [];
        }
        $items = TravelItem::query()->with('pricedWith')->whereIn('id', array_values($ids))->get()->keyBy('id');
        $out = [];
        foreach ($units as $u) {
            $item = isset($ids[(string) $u['ref']]) ? $items[$ids[(string) $u['ref']]] ?? null : null;
            if ($item === null) {
                continue;
            }
            $with = $item->amount_minor === null && $item->pricedWith ? self::journeyWords($item->pricedWith) : null;
            $out[(string) $u['ref']] = [
                'item_id' => (int) $item->id, 'by' => self::origin($item), 'read_minor' => $item->readAmount(), 'currency' => strtoupper($item->currency ?: 'GBP'),
                'covers' => count(array_filter((array) $u['aliases'], fn ($a) => str_starts_with((string) $a, 'travel:'))), 'with' => $with,
                // What to look at about its price (no price, or paid with a journey on another job), in words.
                'why' => $u['flags']['no_amount'] ?? $u['flags']['check'] ?? null,
            ];
        }

        return $out;
    }

    /** A journey in words, to tell one leg of a day return from the other: "the 08:32 Leeds to York on 3 Jun". */
    public static function journeyWords(TravelItem $t): string
    {
        $route = $t->place && $t->destination ? $t->place.' to '.$t->destination : null;

        return 'the '.trim(($t->start_time ? $t->start_time.' ' : '').($route ?? 'journey')).' on '.$t->starts_on->format('j M');
    }

    /** The account provider whose statements a card type is on ("American Express" is amex), or null when unknown. */
    public static function cardProvider(?string $card): ?string
    {
        return $card === null ? null : (self::CARD_PROVIDERS[mb_strtolower(trim($card))] ?? null);
    }

    /** The order's first journey: the email's total on it. Read again under a lock, so a price you set meanwhile wins. */
    private static function priceFirst(TravelItem $item, array $price, ?int $documentId): ?TravelItem
    {
        return DB::transaction(function () use ($item, $price, $documentId) {
            AuditLog::lockHead();
            $t = TravelItem::query()->whereKey($item->id)->lockForUpdate()->first();
            if ($t === null) {
                return null;
            }
            $evidence = (array) ($t->evidence ?? []);
            $evidence['amount'] = self::evidence($price, $documentId);
            if ($t->priceIsYours()) {
                if ($t->read_amount_minor === $price['amount_minor'] || self::fromOtherEmail($t, $documentId)) {
                    return null;
                }
                $before = ['read_amount_minor' => $t->read_amount_minor];
                $t->update(['read_amount_minor' => $price['amount_minor'], 'evidence' => $evidence, 'card' => $t->card ?? $price['card']]);
                AuditLog::record('travel.priced', $t, $before, ['read_amount_minor' => $price['amount_minor']],
                    'Read from the email’s payment details. Your own price is kept', 'system');

                return $t;
            }
            if (self::fromBookingData($t)) {
                return null;
            }
            if ($t->amount_minor === $price['amount_minor'] && $t->price_with_id === null && ($t->evidence['amount']['from'] ?? null) === self::FROM_EMAIL) {
                if ($t->card === null && $price['card'] !== null) {
                    $t->update(['card' => $price['card']]);
                }

                return null;
            }
            if (self::fromOtherEmail($t, $documentId)) {
                // Another email's payment details priced it already: its total stays, and this one's is noted to check
                // (an extra the booking cost, or a resend that says something else), never put over it.
                $other = (array) ($t->evidence ?? []);
                if (($other['amount_other']['quote'] ?? null) === $price['quote']) {
                    return null;
                }
                $other['amount_other'] = ['quote' => $price['quote'], 'verified' => false, 'from' => self::FROM_EMAIL, 'doc' => $documentId,
                    'note' => 'Another email about this booking says '.Money::format($price['amount_minor'], $price['currency']).': check whether it’s an extra cost'];
                $t->update(['evidence' => $other, 'unverified_count' => self::unverified($other)]);
                AuditLog::record('travel.price_differs', $t, ['amount_minor' => $t->amount_minor], ['other_amount_minor' => $price['amount_minor'], 'document_id' => $documentId],
                    'Another email about this booking gives another total: the first one’s kept, to check', 'system');

                return $t;
            }
            $before = ['amount_minor' => $t->amount_minor, 'price_with_id' => $t->price_with_id];
            $t->update(['amount_minor' => $price['amount_minor'], 'currency' => $price['currency'], 'price_with_id' => null, 'card' => $t->card ?? $price['card'],
                'evidence' => $evidence, 'unverified_count' => self::unverified($evidence)]);
            AuditLog::record('travel.priced', $t, $before, ['amount_minor' => $price['amount_minor'], 'price_with_id' => null],
                'Read from the email’s payment details: '.$price['quote'], 'system');

            return $t;
        });
    }

    /**
     * Another journey on the order: paid with the first, unless it has a price of its own (yours, the booking data's, or
     * another email's). Read again under a lock, as priceFirst().
     */
    private static function paidWith(TravelItem $item, TravelItem $first, array $price, ?int $documentId): ?TravelItem
    {
        return DB::transaction(function () use ($item, $first, $price, $documentId) {
            AuditLog::lockHead();
            $leg = TravelItem::query()->whereKey($item->id)->lockForUpdate()->first();
            if ($leg === null || $leg->priceIsYours() || self::fromBookingData($leg) || ($leg->price_with_id === (int) $first->id && $leg->amount_minor === null)) {
                return null;
            }
            // A price of its own from another email stays (a ticket bought apart). The order's total read onto it, an AI
            // read of this same email (its ticket's line: the total covers it), a £0, or none, is the first journey's.
            if ($leg->amount_minor !== null && $leg->amount_minor !== 0 && $leg->amount_minor !== $price['amount_minor'] && ! self::fromThisEmail($leg, $documentId)) {
                return null;
            }
            $evidence = (array) ($leg->evidence ?? []);
            $evidence['amount'] = ['quote' => null, 'verified' => true, 'from' => self::FROM_OTHER,
                'note' => 'Paid with '.self::journeyWords($first).': the email’s total is for both'];
            $before = ['amount_minor' => $leg->amount_minor, 'price_with_id' => $leg->price_with_id];
            $leg->update(['amount_minor' => null, 'price_with_id' => $first->id, 'card' => $leg->card ?? $price['card'],
                'evidence' => $evidence, 'unverified_count' => self::unverified($evidence)]);
            AuditLog::record('travel.priced', $leg, $before, ['amount_minor' => null, 'price_with_id' => (int) $first->id],
                'The email’s total is for the whole order: it’s on '.self::journeyWords($first), 'system');

            return $leg;
        });
    }

    /** The email whose payment details gave a journey its price (null when they didn't). */
    public static function priceDocument(TravelItem $t): ?int
    {
        $amount = (array) ($t->evidence['amount'] ?? []);
        if (($amount['from'] ?? null) !== self::FROM_EMAIL) {
            return null;
        }

        return isset($amount['doc']) ? (int) $amount['doc'] : ($t->document_id !== null ? (int) $t->document_id : null);
    }

    /** Priced from another email's payment details than this one. */
    private static function fromOtherEmail(TravelItem $t, ?int $documentId): bool
    {
        $doc = self::priceDocument($t);

        return $documentId !== null && $doc !== null && $doc !== $documentId && ($t->priceIsYours() ? $t->read_amount_minor : $t->amount_minor) !== null;
    }

    /** Its price was read from this same email (by AI, or its payment details). */
    private static function fromThisEmail(TravelItem $t, ?int $documentId): bool
    {
        return $documentId !== null && (int) ($t->evidence['amount']['doc'] ?? $t->document_id) === $documentId;
    }

    private static function evidence(array $price, ?int $documentId = null): array
    {
        return ['quote' => $price['quote'], 'verified' => $price['verified'], 'from' => self::FROM_EMAIL, 'doc' => $documentId, 'note' => $price['verified']
            ? ($price['how'] === 'total' ? 'From the email’s payment details' : 'Added up from the email’s order lines')
            : 'Couldn’t be checked against the email.'];
    }

    private static function unverified(array $evidence): int
    {
        return count(array_filter($evidence, fn ($e) => is_array($e) && ! ($e['verified'] ?? false)));
    }

    private static function order(?string $date, ?string $time): string
    {
        return ($date ?? '9999-99-99').' '.($time ?? '99:99');
    }

    /**
     * A refund email: its subject says so, or it states the money back ("Refund amount: £3.50"). "Need to change or refund
     * your booking?" in a confirmation doesn't make one.
     */
    private static function isRefund(string $text, string $subject): bool
    {
        return (bool) preg_match('/\brefund/iu', $subject)
            || (bool) preg_match('/\b(?:refund (?:amount|total)|total refund(?:ed)?|amount refunded|refunded amount|refund due)\b\s*:?\s*'.self::MONEY.'/iu', $text);
    }

    /** A change email (its subject says the booking was changed or amended): its total is what the change cost. */
    private static function isChange(string $text, string $subject): bool
    {
        return (bool) preg_match('/\b(?:chang(?:e|ed|ing)|amend(?:ed|ment)?)\b/iu', $subject)
            || (bool) preg_match('/\b(?:(?:journey|booking|ticket|tickets)\s+(?:has|have)\s+been\s+(?:changed|amended)|amount paid for (?:the|this|your) change)\b/iu', $text);
    }

    /** "Total amount: £3.50" (the last one, the payment details' own), with the words it's in. */
    private static function total(string $text): ?array
    {
        $label = '\b(?:total(?:\s+(?:amount|paid|cost|price|to pay|charged|refund(?:ed)?))?|refund (?:amount|total)|amount refunded)\b\s*:?[ \t]*(?:\n[ \t]*){0,2}';
        if (! preg_match_all('/'.$label.self::MONEY.'/iu', $text, $m, PREG_SET_ORDER)) {
            return null;
        }
        $last = end($m);
        $minor = self::minor($last);
        $quote = trim(preg_replace('/\s+/u', ' ', $last[0]) ?? $last[0]);

        return ['amount_minor' => abs($minor), 'quote' => $quote, 'verified' => Grounding::amountInQuote($minor, $quote) && Grounding::amountInText($text, $quote, $minor), 'how' => 'total'];
    }

    /**
     * No total: the order lines and other costs under "Order details" added up ("Adult - Off-Peak Single £3.50",
     * "Railcard discount -£1.15", "Booking Fee No booking fee" is £0). At least one line with a price.
     */
    private static function lines(string $text): ?array
    {
        if (! preg_match('/\border details\b/iu', $text, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $after = substr($text, (int) $m[0][1] + strlen($m[0][0]));
        $rows = array_values(array_filter(array_map('trim', explode("\n", $after)), fn ($r) => $r !== ''));
        // A price on a line of its own goes with the words before it (a table cell read onto the next line).
        $joined = [];
        foreach ($rows as $row) {
            if ($joined && preg_match('/^(?:\(?\s*'.self::MONEY.'\s*\)?|no booking fee|free)$/iu', $row) && ! preg_match('/'.self::MONEY.'/u', end($joined))) {
                $joined[count($joined) - 1] .= ' '.$row;
            } else {
                $joined[] = $row;
            }
        }
        $sum = 0;
        $quotes = [];
        $verified = true;
        $priced = false;
        foreach (array_slice($joined, 0, 20) as $row) {
            if (preg_match('/^(?:total|payment|card type|transaction|invoice|need to|manage)/iu', $row)) {
                break;
            }
            // Table cells can run together ("Booking FeeNo booking fee").
            if (preg_match('/no booking fee\b|booking fee\s*:?\s*(?:free|none)\b/iu', $row)) {
                $quotes[] = $row;

                continue;
            }
            // Money off is taken off, however it's written: "-£4.10", "(£4.10)", or a discount's own line ("Railcard
            // discount £4.10").
            if (preg_match('/^(?<label>.*\p{L}.*?)\s*(?<open>\(\s*)?'.self::MONEY.'(?(open)\s*\))\s*$/u', $row, $line)) {
                $minor = self::minor($line);
                if (($line['open'] ?? '') !== '' || preg_match('/\b(?:discount|voucher|promo(?:tion)?|saving|money off|reduction)\b/iu', $line['label'])) {
                    $minor = -abs($minor);
                }
                $sum += $minor;
                $priced = $priced || $minor > 0;
                $quotes[] = $row;
                $verified = $verified && Grounding::amountInText($text, $row, $minor);
            }
        }
        if (! $priced || $sum <= 0) {
            return null;
        }

        return ['amount_minor' => $sum, 'quote' => mb_substr(implode('; ', $quotes), 0, 500), 'verified' => $verified, 'how' => 'lines'];
    }

    /** @param  array<string, string>  $m  a MONEY match */
    private static function minor(array $m): int
    {
        $minor = (int) str_replace(',', '', $m['pounds']) * 100 + (int) $m['pence'];

        return trim((string) ($m['sign'] ?? '')) !== '' ? -$minor : $minor;
    }
}
