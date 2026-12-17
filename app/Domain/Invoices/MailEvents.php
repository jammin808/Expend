<?php

namespace App\Domain\Invoices;

use App\Domain\Clients\ClientDomains;
use App\Domain\Clients\ClientIds;
use App\Domain\Gmail\GmailDrafts;
use App\Domain\Gmail\MailSieve;
use App\Domain\Google\GoogleAuth;
use App\Domain\Jobs\Opportunities;
use App\Models\Document;
use App\Models\GmailMessage;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\MailEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Replies to unpaid invoices and remittance emails (Stage M, M9): to-do items only (inv_reply:, remit:), never a
 * Telegram alert (Intel\ToDoOnly::NOT_ALERTED), and nothing is ever written to the ledger from an email: no allocation,
 * payment or invoice status. The bank stays the proof.
 *
 * consider() runs for each email Expend keeps from Gmail, whichever search kept it first (GmailScanner::store: the
 * hourly check, a conversation fetch, a job's PO search…), and for each one taken in from the forwarding mailbox
 * (MailboxFetcher). Its sender is Opportunities::senderOf(): for an email you forwarded, the original sender. Mail from
 * you (or from no one) is never an event.
 *  - A reply: the email is in an unpaid invoice's Gmail conversation, or (mailbox) its In-Reply-To/References name the
 *    invoice's email, and it was written after the invoice went out (a booking conversation holds the client's older
 *    emails). Only the newest reply to an invoice, by when it was written, stays open; one you had already answered in
 *    the conversation when Expend found it is noted as answered and never open.
 *  - A remittance: remittance words in the subject, an attachment's name or what the sender wrote this time (not the
 *    quoted email below it or a signature: ownWords), from a client's address or domain (ClientDomains) or in an
 *    invoice's conversation, and written in the last 60 days. Its invoice: an unpaid invoice's number in what the sender
 *    wrote or an attachment, else the conversation's invoice, else a number in the quoted email, else (when it names no
 *    invoice) the client's only unpaid invoice of exactly the one amount the email gives (its amount, too, is read from
 *    the sender's own words and the attachments first). One that names only invoices already paid, closed or voided, or
 *    is in the conversation of one (and of no unpaid one) is about that invoice: no event.
 *    A remittance in an invoice's conversation is one item (the remittance), not two.
 * sweep() (from the check) closes the ones whose invoice has since been paid, closed or voided.
 */
final class MailEvents
{
    /** The day "I sent it myself" is about is a UK day. */
    private const TZ = 'Europe/London';

    /** A remittance this old is no longer worth looking for. */
    public const REMITTANCE_DAYS = 60;

    /** "£1,380.00", "£1380", "GBP 1,380.00". */
    private const AMOUNT = '/(?:£|\bGBP)\s?((?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d{2})?)(?![\d,]*\.?\d)/i';

    /**
     * The setting that says the catch-up is owed (catchUp): set when the hourly check looks back, cleared once every
     * email it found was considered.
     */
    public const CATCH_UP = 'mail_events_catch_up';

    /** What a look at a conversation's headers costs (threads.get, metadata: GmailQuota). */
    private const THREAD_UNITS = 40;

    /** Gmail units the catch-up leaves for the hourly check's steps after it (the label: NeedsYouLabel). */
    private const LATER_UNITS = 300;

    /** Replies the catch-up left because Gmail couldn't say whether you'd answered them. */
    private static int $undecided = 0;

    /**
     * Whether a kept email is a reply to an unpaid invoice or a remittance, and if so its event (made once per email
     * and kind; the same email again gives the same event).
     */
    public static function consider(Document $doc, ?GmailMessage $msg = null, ?string $reason = null, ?string $raw = null, bool $catchingUp = false): ?MailEvent
    {
        // An email by what it is (an .eml), not by its kind: an AI read gives an email the kind it reads it as (invoice,
        // other…).
        $email = $doc->mime === 'message/rfc822' || str_ends_with(mb_strtolower((string) $doc->original_name), '.eml');
        if ($doc->parent_id !== null || $doc->status === 'held' || ! $email) {
            return null; // an attachment, or mail held from someone not allowed to send to the mailbox
        }
        $sender = Opportunities::senderOf($doc);
        if ($sender === null) {
            return null; // from you, or from no one Expend can name
        }
        $thread = $msg?->thread_id ? (string) $msg->thread_id : null;
        $replyTo = $raw !== null ? self::replyIds($raw) : [];
        $at = self::sentAt($doc, $msg);
        // Only mail written after the invoice went out is about it: a booking conversation holds the client's older emails.
        $conversation = self::invoicesOf($thread, $replyTo, $at);
        $threadInvoice = self::newestUnpaid($conversation);

        $children = Document::query()->where('parent_id', $doc->id)->get(['id', 'original_name', 'text']);
        // Remittance words count in the subject, an attachment's name and what the sender wrote this time: not in the
        // email it answers (quoted below) or in a signature ("Remittance advice is emailed once payment is made").
        $words = implode("\n", [(string) $doc->email_subject, self::ownWords((string) $doc->text), ...$children->pluck('original_name')->map(fn ($n) => (string) $n)->all()]);
        $name = self::displayName($sender['name'] ?? null) ?? self::nameIn($doc->email_from, $sender['email'] ?? null);

        if (MailSieve::remittance($words)) {
            [$fromClient, $client] = self::clientOf($sender['email'] ?? null);
            if (! $fromClient && $threadInvoice === null) {
                return null; // not a client, and not in an invoice's conversation: not trusted as a remittance
            }
            if ($at !== null && $at->lt(now()->subDays(self::REMITTANCE_DAYS))) {
                return null; // too old to look for (an old email a PO search found)
            }
            // The amount and the invoice number come from what the sender wrote and the attachments first: the email it
            // answers, quoted below, has amounts of its own ("Our earlier balance was £1,200.00"). Only when those give
            // none is the whole text read.
            $attached = $children->pluck('text')->map(fn ($t) => (string) $t)->all();
            $own = implode("\n", [(string) $doc->email_subject, self::ownWords((string) $doc->text), ...$attached]);
            $text = implode("\n", [(string) $doc->email_subject, (string) $doc->text, ...$attached]);
            $amount = self::amountIn($own) ?? self::amountIn($text);
            // Its invoice: an unpaid one it names, else its conversation's, else one the email it answers names, else the
            // client's only unpaid invoice owed the amount. Naming only invoices already paid, closed or voided, or in the
            // conversation of one, it's about that one: nothing to look for (never moved onto another of the same amount).
            $named = self::named($own);
            $invoice = self::onlyUnpaid($named);
            if ($invoice === null && $named->isNotEmpty() && self::unpaid($named)->isEmpty()) {
                return null;
            }
            $invoice ??= $threadInvoice;
            if ($invoice === null && $conversation->isNotEmpty()) {
                return null;
            }
            if ($invoice === null) {
                $quoted = self::named($text);
                $invoice = self::onlyUnpaid($quoted);
                if ($invoice === null && $quoted->isNotEmpty() && self::unpaid($quoted)->isEmpty()) {
                    return null;
                }
                $invoice ??= $quoted->isEmpty() && $client !== null && $amount !== null ? self::onlyOfAmount($client, $amount) : null;
            }

            $client = $invoice?->client_id !== null ? ClientIds::resolve((int) $invoice->client_id) : $client;

            return self::make('remittance', $doc, $msg, $thread, $invoice, $client, $name, $amount);
        }

        if ($threadInvoice === null) {
            return null;
        }
        $client = $threadInvoice->client_id !== null ? ClientIds::resolve((int) $threadInvoice->client_id) : self::clientOf($sender['email'] ?? null)[1];
        // Only the newest reply to an invoice is on the list, by when it was written (not when Expend found it): one
        // found after a newer one is closed at once.
        $received = $doc->received_at ?? now();
        $newer = MailEvent::query()->where('kind', 'reply')->where('invoice_id', $threadInvoice->id)->whereNull('resolved_at')
            ->where('document_id', '!=', $doc->id)->where('received_at', '>', $received)->exists();
        // One you've answered already, in Gmail, before Expend saw it (the first check looks back 14 days; a check after
        // an outage catches up), needs nothing from you: noted as answered, and no item. When Gmail can't say, it's an
        // item; in the catch-up (mostly older replies, many answered) it's left for the next check to look again.
        $answered = ! $newer && $msg !== null && $thread !== null && MailEvent::query()->where('kind', 'reply')->where('document_id', $doc->id)->doesntExist()
            ? self::answered($thread, $at ?? CarbonImmutable::parse($received), $catchingUp) : false;
        if ($answered === null) {
            if ($catchingUp) {
                self::$undecided++;

                return null;
            }
            $answered = false;
        }
        $closed = match (true) {
            $newer => ['resolved_at' => now(), 'resolved_why' => 'newer_reply'],
            $answered => ['resolved_at' => now(), 'resolved_why' => 'answered'],
            default => [],
        };
        $event = self::make('reply', $doc, $msg, $thread, $threadInvoice, $client, $name, null, $closed);
        if ($event !== null && $event->wasRecentlyCreated && ! $newer) {
            MailEvent::query()->where('kind', 'reply')->where('invoice_id', $threadInvoice->id)->whereNull('resolved_at')->where('id', '!=', $event->id)
                ->where('received_at', '<=', $event->received_at)
                ->update(['resolved_at' => now(), 'resolved_why' => 'newer_reply']);
        }

        return $event;
    }

    /**
     * The emails kept in the last $days from the Google account read now that have no event: kept before this release
     * (the release before keeps a client's mail with its job searches, and had no replies or remittances) or before a
     * rollback emptied them. Each is considered as if just kept, oldest first. Owed whenever the hourly check looks back
     * (its first run, after a rollback, or when Gmail's change log ran out: CATCH_UP), since the look-back skips mail
     * already kept, and done by the check's later steps until it's finished. Safe to repeat: an email is one event of
     * each kind, and one that isn't an event stays none.
     *
     * It stops at $until, and a reply Gmail can't say you've answered (Gmail busy, or the run's share of its quota or
     * time used) is left without an event: either way it isn't finished, and the next check carries on.
     *
     * @return bool whether every one was considered
     */
    public static function catchUp(int $days, ?CarbonImmutable $until = null): bool
    {
        $since = now()->subDays($days);
        $kept = GmailMessage::query()->thisAccount()->where('status', 'stored')->whereNotNull('document_id')
            ->where(fn ($q) => $q->where('sent_at', '>=', $since)->orWhere(fn ($q) => $q->whereNull('sent_at')->where('created_at', '>=', $since)))
            ->whereNotIn('document_id', MailEvent::query()->whereNotNull('document_id')->select('document_id'))
            ->with('document')->orderBy('sent_at')->orderBy('id')->limit(500)->get();
        self::$undecided = 0;
        foreach ($kept as $msg) {
            if ($until !== null && CarbonImmutable::now()->gte($until)) {
                return false;
            }
            try {
                if ($msg->document !== null) {
                    self::consider($msg->document, $msg, null, null, true);
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return self::$undecided === 0;
    }

    /**
     * What the sender wrote in this email: the body without the header lines Expend puts first, the email it answers
     * (from "On … wrote:", an Outlook "From: … Sent: …" block, "-----Original Message-----", or lines starting ">") and
     * the signature (from "-- ", or a sign-off such as "Kind regards" on a line of its own once they've written
     * something: a "Thanks!" after "Hi Alex," is where their words start, not where they end; "Hi Alex, can you …?" on
     * one line has said something). For an email forwarded
     * (a forward marker above the email it answers, not inside it), the forwarded email's own words, with its subject.
     */
    public static function ownWords(string $text): string
    {
        $text = str_replace("\r\n", "\n", $text);
        // DocumentIntake::emailText(): "From: …\nTo: …\nDate: …\nSubject: …" then a blank line, then the body.
        $body = preg_match('/\A(?:(?:From|To|Cc|Date|Subject):[^\n]*\n)+[ \t]*\n/i', $text, $m) === 1 ? substr($text, strlen($m[0])) : $text;
        $subject = '';
        // A forward marker counts only above the email answered ("> ---------- Forwarded message" inside the quoted
        // history is the earlier email's, not this one's).
        if (preg_match('/^[ \t]*(?:-{2,}[ \t]*Forwarded message[ \t]*-{2,}|Begin forwarded message:)[^\n]*\n/mi', $body, $f, PREG_OFFSET_CAPTURE) === 1
            && $f[0][1] <= self::quoteStart($body, false)) {
            $body = substr($body, $f[0][1] + strlen($f[0][0]));
            if (preg_match('/\A(?:[ \t>*]*(?:From|To|Cc|Date|Sent|Subject):[^\n]*\n|[ \t]*\n)+/i', $body, $h) === 1) {
                if (preg_match('/^[ \t>*]*Subject:([^\n]*)$/mi', $h[0], $sub) === 1) {
                    $subject = trim($sub[1])."\n";
                }
                $body = substr($body, strlen($h[0]));
            }
        }
        $body = substr($body, 0, self::quoteStart($body));
        // A sign-off ends the words once something has been said before it: not as the first line, nor after a greeting
        // only ("Hi Alex,\n\nThanks!\n\nWe have paid INV-0042 …").
        preg_match_all('/^[ \t]*(?:kind regards|best regards|warm regards|many thanks|regards|best wishes|best|thanks|thank you|cheers|yours sincerely|yours faithfully)[ \t]*[,.!]?[ \t]*$/mi', $body, $all, PREG_OFFSET_CAPTURE);
        foreach ($all[0] as [, $at]) {
            if (self::saidSomething(substr($body, 0, $at))) {
                $body = substr($body, 0, $at);
                break;
            }
        }

        return $subject.$body;
    }

    /**
     * Where the email it answers starts, or (with $signature) the signature, as ownWords() cuts it: the body's length
     * when nowhere. A signature ("-- ") can stand above a forward, so it doesn't decide whether a forward is one.
     */
    private static function quoteStart(string $body, bool $signature = true): int
    {
        $end = strlen($body);
        $markers = [
            '/^[ \t]*On\b[^\n]{0,250}(?:\n[^\n]{0,250})?\bwrote:[ \t]*$/mi',
            '/^[ \t]*-{2,}[ \t]*Original Message[ \t]*-{2,}/mi',
            '/^[ \t]*From:[^\n]*\n[ \t]*(?:Sent|Date):/mi',
            '/^[ \t]*_{10,}[ \t]*$/m',
            '/^[ \t]*>/m',
        ];
        foreach ($signature ? [...$markers, '/^-- ?$/m'] : $markers as $marker) {
            if (preg_match($marker, $body, $m, PREG_OFFSET_CAPTURE) === 1) {
                $end = min($end, $m[0][1]);
            }
        }

        return $end;
    }

    /**
     * The shape of a greeting line: the greeting (a comma may follow it, or "there,", "all", "team"…), at most three
     * words of a name joined by spaces, &, /, +, "or" or "and", and an ending such as , ! : or a dash ("Hi Alex,", "Hi,
     * Alex,", "Hi there, Alex,", "Dear Sir/Madam,", "Hi Alex & Sam,", "Good morning Sam!", "Morning all,"). A full stop
     * only ends an initial or a short title ("J.", "Mrs."). greetingOnly() then looks at the name's words.
     */
    private const GREETING = '/^(?:hi|hiya|hello|hey|dear|morning|good\s+(?:morning|afternoon|evening)|afternoon|evening)\b(?:\s*,)?'
        .'(?:\s+(?:there|all|team|everyone|everybody|both|folks|guys)\b\s*,?)?'
        .'(?<names>(?:\s*(?:(?:[&\/+]|\b(?:or|and)\b)\s*)?\p{L}(?:[\p{L}\'’-]{0,2}\.|[\p{L}\'’-]*)){0,3})\s*(?<end>[,!.:;–—-]*)$/iu';

    /** One word of a name, as GREETING reads it. */
    private const NAME_WORD = '/\p{L}(?:[\p{L}\'’-]{0,2}\.|[\p{L}\'’-]*)/u';

    /** Words of a short reply, never of a name after a greeting ("Hi Alex got it.", "Hello, Sorted."). */
    private const NOT_NAMES = ['noted', 'thanks', 'thank', 'cheers', 'received', 'got', 'will', 'ok', 'okay', 'yes', 'no', 'sure', 'done', 'great',
        'perfect', 'paid', 'any', 'can', 'could', 'please', 'just', 'we', 'it', 'see', 'sent', 'settled', 'sorted', 'attached', 'enclosed', 'approved',
        'confirmed', 'actioned', 'processed', 'booked', 'agreed', 'understood', 'fine', 'good', 'lovely', 'brilliant', 'excellent'];

    /**
     * Whether text has a line that isn't blank or only a greeting (greetingOnly). Emoji and other symbols are set aside,
     * and a no-break space counts as a space ("Hi Alex 👋").
     */
    private static function saidSomething(string $text): bool
    {
        foreach (explode("\n", $text) as $line) {
            $line = trim((string) preg_replace(['/[\p{So}\p{Sk}\p{Cf}\x{FE0F}\x{20E3}]+/u', '/[\p{Zs}\t]+/u'], ['', ' '], $line));
            if ($line !== '' && ! self::greetingOnly($line)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A line that is only a greeting (GREETING's shape), by the words of its name. A name word isn't a short reply's word
     * such as Noted, Thanks or Sorted ("Hi Alex got it.", "Hello, Sorted."), except with a capital on a line that ends
     * with a comma ("Hi Will,", "Dear Will Smith,"). It starts with a capital, except on a line that ends with a comma
     * or nothing ("hi alex,", "hello sam", "dear accounts team,"). Anything else has said something: "Hello Sam,
     * thanks.", "Hi Alex, can you add the PO number?", "Hello, received with thanks.", "Hi Alex will do." and "Morning
     * Alex. Noted.".
     */
    private static function greetingOnly(string $line): bool
    {
        if (preg_match(self::GREETING, $line, $m) !== 1) {
            return false;
        }
        $end = trim($m['end']);
        preg_match_all(self::NAME_WORD, $m['names'], $words);
        foreach ($words[0] as $word) {
            if (in_array(mb_strtolower($word), ['or', 'and'], true)) {
                continue; // between names: "Sir or Madam"
            }
            $capital = preg_match('/^\p{Lu}/u', $word) === 1;
            if (! $capital && $end !== ',' && $end !== '') {
                return false;
            }
            if (in_array(mb_strtolower(rtrim($word, '.')), self::NOT_NAMES, true) && ! ($capital && $end === ',')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether you've written in the Gmail conversation since the reply (a message of yours there, sent after it). One
     * look at the conversation's headers (40 units); null when Gmail can't say. In the catch-up Gmail isn't asked once it
     * has said "slow down" in the run, or when the run's time or units left are too few (LATER_UNITS are kept for the
     * label after it).
     */
    private static function answered(string $thread, CarbonImmutable $at, bool $catchingUp = false): ?bool
    {
        if ($catchingUp && ! GoogleAuth::room(self::THREAD_UNITS + self::LATER_UNITS, 2)) {
            return null;
        }
        try {
            $messages = (new GmailDrafts(InvoiceEmails::TIMEOUT))->thread($thread) ?? [];
        } catch (Throwable) {
            return null;
        }

        return collect($messages)->contains(fn (array $m) => in_array('SENT', $m['labels'], true) && ! in_array('DRAFT', $m['labels'], true)
            && $m['at'] > $at->getTimestamp());
    }

    /** Close the open events whose invoice has been paid, closed or voided since. Returns how many were closed. */
    public static function sweep(): int
    {
        $open = MailEvent::query()->whereNull('resolved_at')->get();
        if ($open->isEmpty()) {
            return 0;
        }
        $invoices = Invoice::query()->whereIn('id', $open->pluck('invoice_id')->filter()->unique()->all())->get()->keyBy('id');
        $received = InvoicePayments::received($invoices->where('status', 'issued')->values());
        $closed = 0;
        foreach ($open as $event) {
            $why = null;
            if ($event->invoice_id === null) {
                $why = $event->kind === 'reply' ? 'void' : null; // a reply's invoice was deleted
            } elseif (($invoice = $invoices[$event->invoice_id] ?? null) === null || $invoice->status === 'void') {
                $why = 'void';
            } elseif ($invoice->status !== 'issued') {
                $why = 'paid';
            } else {
                $r = $received[$invoice->id] ?? InvoicePayments::EMPTY;
                $why = match (true) {
                    $r['state'] === 'closed' => 'closed',
                    $r['outstanding'] <= 0 => 'paid',
                    default => null,
                };
            }
            if ($why !== null) {
                $event->update(['resolved_at' => now(), 'resolved_why' => $why]);
                $closed++;
            }
        }

        return $closed;
    }

    /**
     * The events still worth an item: not closed, their invoice (when they have one) still unpaid, and a remittance
     * received in the last 60 days. With each invoice's received() row.
     *
     * @return array{events: Collection<int, MailEvent>, received: array<int, array>}
     */
    public static function open(): array
    {
        $events = MailEvent::query()->whereNull('resolved_at')->with(['invoice', 'client', 'document:id,email_subject,source,received_at'])
            ->orderByDesc('received_at')->orderByDesc('id')->get();
        $since = now()->subDays(self::REMITTANCE_DAYS);
        $events = $events->filter(fn (MailEvent $e) => $e->kind !== 'remittance' || $e->received_at === null || $e->received_at->gte($since))
            ->filter(fn (MailEvent $e) => $e->kind !== 'reply' || $e->invoice !== null);
        $invoices = $events->pluck('invoice')->filter()->unique('id')->values();
        $received = InvoicePayments::received($invoices->where('status', 'issued')->values());
        $events = $events->filter(function (MailEvent $e) use ($received) {
            if ($e->invoice === null) {
                return true;
            }

            return $e->invoice->status === 'issued' && ($received[$e->invoice->id] ?? InvoicePayments::EMPTY)['outstanding'] > 0;
        })->values();

        return ['events' => $events, 'received' => $received];
    }

    /** Who an event is from, in words: the client, else the invoice's name, else the sender's name. */
    public static function who(MailEvent $e, string $none = 'The client'): string
    {
        return $e->client?->name ?: ($e->invoice?->bill_to_name ?: ($e->sender_name ?: $none));
    }

    /** The day an event's email came, as "12 Dec". */
    public static function day(MailEvent $e): string
    {
        return CarbonImmutable::parse($e->received_at ?? $e->created_at)->setTimezone('Europe/London')->format('j M');
    }

    /**
     * The one amount an email gives, in pence: every "£1,380.00", "£1380" and "GBP 1,380.00" in it, kept only when they
     * are all the same amount.
     */
    public static function amountIn(string $text): ?int
    {
        if (preg_match_all(self::AMOUNT, $text, $m) === 0) {
            return null;
        }
        $amounts = array_unique(array_map(fn (string $a) => (int) round(((float) str_replace(',', '', $a)) * 100), $m[1]));
        $amounts = array_values(array_filter($amounts, fn (int $p) => $p > 0));

        return count($amounts) === 1 ? $amounts[0] : null;
    }

    private static function make(string $kind, Document $doc, ?GmailMessage $msg, ?string $thread, ?Invoice $invoice, ?int $client, ?string $name, ?int $amount, array $more = []): ?MailEvent
    {
        $values = [
            'gmail_message_id' => $msg?->message_id, 'thread_id' => $thread, 'invoice_id' => $invoice?->id, 'client_id' => $client,
            'sender_name' => $name, 'amount_minor' => $amount, 'currency' => $amount !== null ? 'GBP' : null,
            'received_at' => $doc->received_at ?? now(),
        ] + $more;
        try {
            return MailEvent::query()->firstOrCreate(['kind' => $kind, 'document_id' => $doc->id], $values);
        } catch (UniqueConstraintViolationException) {
            return MailEvent::query()->where('kind', $kind)->where('document_id', $doc->id)->first(); // made at the same moment by another run
        }
    }

    /** When the email was written: Gmail's date for it, else the document's. */
    private static function sentAt(Document $doc, ?GmailMessage $msg): ?CarbonImmutable
    {
        $at = $msg?->sent_at ?? $doc->received_at;

        return $at !== null ? CarbonImmutable::parse($at) : null;
    }

    /**
     * When the invoice went out: the first time it (or its email) was sent; one still in your drafts counts from when it
     * was put there (you may have sent it since, before Expend's check saw it). "I sent it myself" records when you
     * pressed (or noon on the day you picked), not when it went: it counts from the start of that day (UK time), or from
     * when the invoice was issued if that was later the same day, so a reply written between your sending and your
     * press is still a reply about it.
     */
    private static function wentOut(Invoice $invoice): ?CarbonImmutable
    {
        $emails = InvoiceEmail::query()->where('invoice_id', $invoice->id)->get(['route', 'sent_at', 'drafted_at', 'created_at']);
        $issued = $invoice->issued_at !== null ? CarbonImmutable::parse($invoice->issued_at) : null;
        $sent = collect([$invoice->sent_at])->filter()->map(fn ($t) => CarbonImmutable::parse($t));
        foreach ($emails as $email) {
            if ($email->sent_at === null) {
                continue;
            }
            $at = CarbonImmutable::parse($email->sent_at);
            if ($email->route === 'by_hand') {
                $day = $at->setTimezone(self::TZ)->startOfDay()->setTimezone($at->getTimezone());
                $at = $issued !== null && $issued->gt($day) && $issued->lte($at) ? $issued : $day;
            }
            $sent->push($at);
        }
        $sent = $sent->min();
        if ($sent !== null) {
            return $sent;
        }
        $drafted = $emails->pluck('drafted_at')->filter()->map(fn ($t) => CarbonImmutable::parse($t))->min();

        return $drafted ?? $emails->pluck('created_at')->filter()->map(fn ($t) => CarbonImmutable::parse($t))->min();
    }

    /**
     * The invoices (issued, paid or voided) whose Gmail conversation this is, or whose email the In-Reply-To/References
     * name, that went out before the email was written (a minute's leeway for clocks).
     *
     * @param  array<string, true>  $replyTo
     * @return Collection<int, Invoice>
     */
    private static function invoicesOf(?string $thread, array $replyTo, ?CarbonImmutable $at = null): Collection
    {
        $ids = collect();
        if ($thread !== null) {
            $ids = $ids->merge(InvoiceEmail::query()->where('gmail_thread_id', $thread)->pluck('invoice_id'));
        }
        if ($replyTo !== []) {
            $bare = array_keys($replyTo);
            $ids = $ids->merge(InvoiceEmail::query()->whereNotNull('rfc_message_id')->get(['invoice_id', 'rfc_message_id'])
                ->filter(fn (InvoiceEmail $e) => isset($replyTo[MailSieve::bare((string) $e->rfc_message_id)]))->pluck('invoice_id'))
                ->merge(Invoice::query()->whereNotNull('message_id')->where('status', '!=', 'draft')->get(['id', 'message_id'])
                    ->filter(fn (Invoice $i) => in_array(MailSieve::bare((string) $i->message_id), $bare, true))->pluck('id'));
        }
        $ids = $ids->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return collect();
        }
        $invoices = Invoice::query()->whereIn('id', $ids->all())->where('status', '!=', 'draft')->get();

        return $at === null ? $invoices : $invoices->filter(fn (Invoice $i) => ($out = self::wentOut($i)) === null || $at->gte($out->subMinute()))->values();
    }

    /** @param  Collection<int, Invoice>  $invoices  the unpaid one among them (the newest when more than one) */
    private static function newestUnpaid(Collection $invoices): ?Invoice
    {
        return self::unpaid($invoices)->sortByDesc('id')->first();
    }

    /** @param  Collection<int, Invoice>  $invoices  the unpaid one among them, when exactly one is */
    private static function onlyUnpaid(Collection $invoices): ?Invoice
    {
        $unpaid = self::unpaid($invoices);

        return $unpaid->count() === 1 ? $unpaid->first() : null;
    }

    /** @param  Collection<int, Invoice>  $invoices  @return Collection<int, Invoice> those issued and not paid in full or closed */
    private static function unpaid(Collection $invoices): Collection
    {
        $issued = $invoices->where('status', 'issued')->values();
        if ($issued->isEmpty()) {
            return collect();
        }
        $received = InvoicePayments::received($issued);

        return $issued->filter(fn (Invoice $i) => ($received[$i->id] ?? InvoicePayments::EMPTY)['outstanding'] > 0)->values();
    }

    /**
     * The invoices (issued, paid or voided) whose number the text gives.
     *
     * @return Collection<int, Invoice>
     */
    private static function named(string $text): Collection
    {
        return Invoice::query()->where('status', '!=', 'draft')->whereNotNull('number')->get()
            ->filter(fn (Invoice $i) => preg_match('/(?<![A-Z0-9])'.preg_quote((string) $i->number, '/').'(?![0-9])/i', $text) === 1)->values();
    }

    /** The client's only unpaid invoice still owed exactly this amount. */
    private static function onlyOfAmount(int $client, int $amount): ?Invoice
    {
        $mine = Invoice::query()->where('status', 'issued')->get()->filter(fn (Invoice $i) => $i->client_id !== null && ClientIds::resolve((int) $i->client_id) === $client);
        $issued = $mine->filter(fn (Invoice $i) => strtoupper((string) ($i->currency ?: 'GBP')) === 'GBP')->values();
        if ($issued->isEmpty()) {
            return null;
        }
        $received = InvoicePayments::received($issued);
        $same = $issued->filter(fn (Invoice $i) => ($received[$i->id] ?? InvoicePayments::EMPTY)['outstanding'] === $amount);

        return $same->count() === 1 ? $same->first() : null;
    }

    /**
     * Whether an address is a client's (its own free-mail address, or its domain), and which client: null when more
     * than one client has it.
     *
     * @return array{0: bool, 1: ?int}
     */
    private static function clientOf(?string $email): array
    {
        if ($email === null || $email === '') {
            return [false, null];
        }
        $all = ClientDomains::all();
        $email = mb_strtolower($email);
        if (array_key_exists($email, $all['addresses'])) {
            return [true, $all['addresses'][$email]];
        }
        $domain = ClientDomains::domainOf($email);
        if ($domain === null || ClientDomains::freeMail($domain) || ! array_key_exists($domain, $all['domains'])) {
            return [false, null];
        }

        return [true, $all['domains'][$domain]];
    }

    /** The display name in a From header ("Acme Accounts <accounts@…>") when it's this sender's. */
    private static function nameIn(?string $from, ?string $email): ?string
    {
        if ($from === null || $email === null || ClientDomains::addressOf($from) !== mb_strtolower($email)) {
            return null;
        }

        return self::displayName(trim((string) preg_replace('/<[^>]*>/', '', $from)));
    }

    /** A sender's display name, never an address. */
    private static function displayName(?string $name): ?string
    {
        $name = trim((string) $name, " \t\"'");

        return $name === '' || str_contains($name, '@') ? null : mb_substr($name, 0, 200);
    }

    /** @return array<string, true> the Message-IDs an email's In-Reply-To and References name (bare, small letters) */
    private static function replyIds(string $raw): array
    {
        $head = preg_split('/\r?\n\r?\n/', $raw, 2)[0] ?? '';
        $head = preg_replace('/\r?\n[ \t]+/', ' ', $head) ?? $head; // folded header lines
        preg_match_all('/^(?:In-Reply-To|References):(.*)$/mi', $head, $m);

        return MailSieve::messageIds(implode(' ', $m[1]));
    }
}
