<?php

namespace App\Domain\Gmail;

use App\Domain\Calendar\InviteReader;
use App\Domain\Documents\AiConfig;
use App\Domain\Documents\DocumentIntake;
use App\Domain\Google\GoogleAuth;
use App\Domain\Invoices\InvoiceEmails;
use App\Domain\Invoices\MailEvents;
use App\Jobs\ReadTravelEmail;
use App\Models\Document;
use App\Models\GmailMessage;
use App\Models\Setting;
use App\Support\UkTaxYear;
use Illuminate\Database\UniqueConstraintViolationException;
use Throwable;

/**
 * Runs the narrow, editable Gmail searches for one tax year and keeps only what matches: each message is
 * stored as a document (with its attachments) and listed in the "what the app read" log. The whole mailbox
 * is never synced.
 */
final class GmailScanner
{
    public const SEARCHES = [
        'hotels' => [
            'label' => 'Hotel bookings',
            'query' => 'from:(booking.com OR hotels.com OR premierinn.com OR travelodge.co.uk OR ihg.com OR expedia.com OR airbnb.com) subject:(confirmation OR confirmed OR booking OR reservation OR receipt OR invoice OR cancelled OR cancellation OR stay OR "check-in") -subject:(newsletter OR promo OR "special offer" OR "special offers" OR "exclusive offer" OR "flash sale" OR "deals for you" OR "save up to")',
        ],
        // Marketing addresses the companies send offers from are left out, and offer phrases in the subject: their
        // bookings and receipts come from other addresses (checked on the Sunday search, Dec 2026). Only phrases, never
        // single words such as "sale" or "deal", which are also towns (Sale, Deal) a booking can name.
        'travel' => [
            'label' => 'Travel receipts and tickets',
            'query' => 'from:(uber.com OR bolt.eu OR free-now.com OR addisonlee.com OR veezu.co.uk OR trainline.com OR thetrainline.com OR lner.co.uk OR gwr.com OR avantiwestcoast.co.uk OR thameslinkrailway.com OR southernrailway.com OR crosscountrytrains.co.uk OR tpexpress.co.uk OR northernrailway.co.uk OR scotrail.co.uk OR nationalexpress.com OR megabus.com OR easyjet.com OR ba.com OR ryanair.com OR jet2.com OR enterprise.co.uk OR enterprise.com OR hertz.co.uk OR hertz.com OR avis.co.uk OR europcar.co.uk OR sixt.co.uk OR zipcar.com OR justpark.com OR ringgo.co.uk OR paybyphone.co.uk OR ncp.co.uk) -from:(rides-promotions.bolt.eu OR rides-marketing.bolt.eu OR crm.ba.com OR marketing.easyjet.com) -subject:(eats OR "uber one" OR newsletter OR promo OR "special offer" OR "special offers" OR "exclusive offer" OR "flash sale" OR "deals for you" OR "save up to")',
        ],
        'job_documents' => [
            'label' => 'POs, job invites and production packs',
            'query' => '(subject:(PO OR "purchase order" OR "call sheet" OR "production pack" OR "crew pack" OR "job sheet" OR "booking form" OR "tech pack" OR "running order" OR invite OR "day sheet" OR "run sheet" OR "crew call" OR "show info" OR "production schedule" OR "job confirmation" OR "booking confirmation" OR pencil OR "work order") OR filename:(PO OR "purchase order" OR callsheet OR "call sheet" OR "production pack")) -in:sent -in:drafts -in:chats',
        ],
        // Work offered before there's a PO: availability checks, holds and pencils, offers, booking and crew requests,
        // and requests for a quote. Words in the subject, or phrases in the body that only an offer of work uses
        // (single words such as "availability" or "pencil" only in the subject, and "dates" only beside a word such as
        // "crew"); "are you free", "can you do" and "would you be interested" in the body only beside a word about the
        // work (crew, LX, show, a day rate), so a drink or a party stays out. Never your own mail, newsletters and
        // promotions, job boards' alerts, machines, a PO email ("could you quote our PO number") or a shop's "your quote
        // request". Tested against sample emails in OpportunityAcquireTest.
        'opportunities' => [
            'label' => 'Work offers: availability checks, holds and bookings',
            'query' => '(subject:(availability OR avail OR "are you available" OR "are you free" OR "you free" OR "can you do" OR pencil OR pencilled OR penciled OR "1st option" OR "2nd option" OR "first option" OR "second option" OR "1st hold" OR "2nd hold" OR "first refusal" OR "soft hold" OR "hold request" OR "booking request" OR "booking enquiry" OR "booking inquiry" OR "crew request" OR "crew needed" OR "crew call" OR "tech needed" OR "techs needed" OR freelance OR freelancer OR "day rate" OR "quote request" OR "request for quote" OR "job offer" OR "work offer" OR "offer of work") OR (subject:dates subject:(crew OR tech OR technician OR freelance OR job OR work OR show OR event)) OR "are you available" OR "would you be available" OR "would you be free" OR "your availability" OR "confirm availability" OR "1st option" OR "2nd option" OR "first refusal" OR "pencil you" OR "pencilled you" OR "penciled you" OR "hold you for" OR "day rate" OR "booking request" OR "crew request" OR "like to book you" OR "like to offer you" OR "book you for" OR "quote me for" OR "quote us for" OR "quote for the job" OR "quote your rate" OR (("are you free" OR "you\'re free" OR "can you do" OR "would you be interested" OR "you free") (crew OR tech OR techs OR technician OR LX OR lighting OR sound OR audio OR video OR rig OR derig OR show OR event OR gig OR "call time" OR "day rate" OR "per day" OR "a day" OR "for the day" OR venue OR stage OR conference OR festival OR awards OR gala OR arena))) -in:sent -in:drafts -in:chats -from:me -category:promotions -category:social -category:forums -from:(noreply OR no-reply OR donotreply OR newsletter OR indeed.com OR linkedin.com OR reed.co.uk OR totaljobs.com OR cv-library.co.uk OR monster.co.uk OR glassdoor.com OR glassdoor.co.uk OR mandy.com OR productionbase.co.uk OR stagejobspro.com OR thestage.co.uk OR talenttrack.com OR facebookmail.com OR eventbrite.com OR mailchimp.com) -subject:(newsletter OR webinar OR digest OR "job alert" OR "jobs alert" OR "new jobs" OR "jobs this week" OR unsubscribe OR sale OR discount OR "your quote request" OR "your booking request")',
        ],
    ];

    /**
     * The searches that find emails about work, read as job documents (not as stays or journeys): the built-in work
     * searches, a job's own search, the hourly check (Stage M), a job's PO search and a kept email's conversation.
     */
    public const JOB_SEARCHES = ['job_documents', 'job', 'opportunities', 'check', 'po_search', 'thread'];

    /** What fetching one more email needs at least inside GoogleAuth::within(): its quota units (raw), and seconds. */
    private const FETCH_UNITS = 60;

    private const FETCH_SECONDS = 5;

    /** The hourly check's keep reasons that an invitation came before when its parts were read (MailSieve::reason). */
    private const BEFORE_INVITE = ['client', 'remittance', 'po_words', 'you_forwarded'];

    /** Mail older than this is never read with AI on its own: it waits for a press (Stage M, M2). */
    public const AUTO_READ_DAYS = 60;

    /**
     * The longest search you can save, in bytes: well above the longest built-in one, so a built-in search can still be
     * added to. Even if every byte had to be URL-encoded, the request stays well under Google's 16 KB URL limit. A
     * built-in search sent back unchanged is always accepted, whatever its length: it's stored as "use the built-in
     * search".
     */
    public const MAX_QUERY_LENGTH = 3000;

    public function __construct(private DocumentIntake $intake) {}

    public static function query(string $search): string
    {
        return trim((string) (Setting::get('gmail_query_'.$search) ?: self::SEARCHES[$search]['query']));
    }

    /** The search with the tax year's dates added: two months before (bookings are made early) to a month after. */
    public static function queryFor(string $search, string $taxYear): string
    {
        $year = UkTaxYear::fromLabel($taxYear);
        $after = $year->startsOn()->subMonths(2)->format('Y/m/d');
        $before = $year->endsOn()->addMonth()->format('Y/m/d');

        return self::query($search)." after:{$after} before:{$before}";
    }

    /**
     * Fetch one page of results for one search.
     *
     * @return array{found:int, new:int, next:?string}
     */
    public function scanPage(string $search, string $taxYear, ?string $pageToken = null): array
    {
        $page = GmailClient::search(self::queryFor($search, $taxYear), $pageToken);
        $new = 0;

        foreach ($page['ids'] as $id) {
            $new += (int) ($this->store($id, $search) !== null);
        }

        return ['found' => count($page['ids']), 'new' => $new, 'next' => $page['next']];
    }

    /**
     * Search Gmail for one job's emails (its client, venue, PO number or title around its dates) and keep what's
     * found as documents. Only the first page of results is read. Inside GoogleAuth::within() (GatherFromGmail) it
     * stops before an email it has no time or Gmail quota left to fetch, keeping what it has: cut says so, and the job's
     * next search fetches the rest (what's kept isn't fetched again).
     *
     * @return array{found:int, new:int, documents:list<int>, cut:bool}
     */
    public function scanQuery(string $query, int $max = 40): array
    {
        $page = GmailClient::search($query, null, $max);
        $docs = [];
        $cut = false;
        foreach ($page['ids'] as $id) {
            if (! GoogleAuth::room(self::FETCH_UNITS, self::FETCH_SECONDS)) {
                $cut = true;
                break;
            }
            if ($doc = $this->store($id, 'job')) {
                $docs[] = $doc->id;
            }
        }

        return ['found' => count($page['ids']), 'new' => count($docs), 'documents' => $docs, 'cut' => $cut];
    }

    /**
     * Fetch and keep one message (with its attachments) unless it's already kept. Null when skipped or failed. Sent mail
     * and drafts are never kept as new work. $reason is why it was kept (the hourly check's rule, or a PO search's
     * pass); $checkId the hourly check that kept it. For the check, a failure that may pass (Gmail busy or not
     * answering) or means Gmail can't be read at all is thrown, not logged, so the email waits for the next run.
     */
    public function store(string $id, string $search, ?string $reason = null, ?int $checkId = null): ?Document
    {
        $seen = GmailMessage::query()->where('message_id', $id)->first();
        if ($seen && ($seen->document_id || $seen->status !== 'failed')) {
            // Already kept. One first found by a job's own search (a hotel booking that names the venue's town) and
            // now found by the hotel or travel search is read as a stay or journey now: the job search never does.
            if ($seen->document_id && $seen->status === 'stored' && in_array($seen->search, self::JOB_SEARCHES, true) && ! in_array($search, self::JOB_SEARCHES, true)) {
                $seen->update(['search' => $search]);
                ReadTravelEmail::dispatch($seen->id);
            }

            return null; // already read; a message that failed to download is tried again
        }
        $from = $subject = $sentAt = null;
        $autoRead = false;
        // One bad message (deleted since the search, too big, unreadable) is logged and skipped, not the whole search.
        try {
            $message = GmailClient::message($id);
            if (array_intersect($message['label_ids'] ?? [], ['SENT', 'DRAFT']) !== []) {
                return null; // never Sent mail or a draft as new work
            }
            [$from, $subject] = self::headers($message['raw']);
            $sentAt = $message['sent_at'] ? date('Y-m-d H:i:s', $message['sent_at']) : null;
            // The hourly check judges most mail on its headers alone (GmailClient::meta), so one kept as a client's (or
            // for its words) may turn out to carry an invitation: it's kept as one, as its parts would have said.
            if ($search === 'check' && in_array($reason, self::BEFORE_INVITE, true) && self::hasInvite($message['raw'])) {
                $reason = 'invite';
            }
            $autoRead = self::autoRead($search, $reason, $message['sent_at'], $subject, $message['raw']);
            $document = $this->intake->store($message['raw'], mb_substr($subject ?: 'email', 0, 200).'.eml', 'message/rfc822', 'gmail', [
                'from' => $from, 'subject' => $subject, 'received_at' => $sentAt,
                'external_id' => $id, 'reason' => $reason ?? 'search:'.$search, 'mail_check_id' => $checkId, 'auto_read' => $autoRead,
            ]);
        } catch (Throwable $e) {
            if ($checkId !== null && (InvoiceEmails::transient($e) || InvoiceEmails::isBlind($e))) {
                throw $e;
            }
            GmailMessage::query()->updateOrCreate(['message_id' => $id], [
                'search' => $search, 'subject' => mb_substr((string) $subject, 0, 500) ?: null,
                'email_from' => $from !== null ? mb_substr((string) $from, 0, 300) : null, 'sent_at' => $sentAt,
                'status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000), 'account' => GmailClient::account(),
            ]);

            return null;
        }
        try {
            $logged = GmailMessage::query()->updateOrCreate(['message_id' => $id], [
                'thread_id' => $message['thread_id'], 'search' => $search, 'status' => 'stored', 'error' => null,
                'email_from' => mb_substr((string) $from, 0, 300), 'subject' => mb_substr((string) $subject, 0, 500),
                'sent_at' => $sentAt, 'document_id' => $document->id, 'account' => GmailClient::account(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return null; // another run kept the same email at the same moment: it's kept once
        }
        // Its invitations (Calendar\InviteReader) learn their conversation now, for an invoice's booking thread.
        try {
            InviteReader::inThread($document, $message['thread_id'] ?? null);
        } catch (Throwable $e) {
            report($e);
        }

        // A booking from a hotel or travel company found by a job's search is read as a stay or journey too.
        $travel = in_array($search, self::JOB_SEARCHES, true) ? self::travelSearchFor($from) : $search;
        if ($travel !== null) {
            if ($travel !== $search) {
                $logged->update(['search' => $travel]);
            }
            ReadTravelEmail::dispatch($logged->id);
        } else {
            // The email itself is read too (attachments already are): POs, job details and offers of work are often in
            // the body. A short "are you free on the 12th?" is read as well. With AI reading off, an obvious offer of
            // work is spotted by its words instead. Work mail the hourly check, a PO search or a conversation kept is read
            // with AI on its own (autoRead), within the hourly allowance (AutoReads).
            $this->intake->readOrSpot($document, true, $autoRead);
        }

        // A reply to an unpaid invoice, or a remittance: a to-do item (Invoices\MailEvents, Stage M, M9), whichever search
        // kept the email first (a job's PO search often finds a client's remittance before the hourly check does; the
        // check then skips it as kept). Mail written before the invoice went out, or a remittance too old to look for,
        // is never one. Never stops the email being kept.
        try {
            MailEvents::consider($document, $logged, $reason, $message['raw']);
        } catch (Throwable $e) {
            report($e);
        }

        return $document;
    }

    /**
     * Whether a kept email is read with AI without a press (Stage M, M2): only mail sent in the last 60 days; the hourly
     * check's and a conversation's keeps (not an invitation: Stage C reads the file exactly); a PO search's first two
     * passes, and its broad pass only when the subject or an attachment looks like a PO. Every other search is as before
     * (the "Reading documents" setting).
     */
    public static function autoRead(string $search, ?string $reason, ?int $sentAt, ?string $subject, string $raw): bool
    {
        if ($sentAt === null || $sentAt < now()->subDays(self::AUTO_READ_DAYS)->getTimestamp()) {
            return false;
        }

        return match ($search) {
            'check', 'thread' => $reason !== 'invite',
            'po_search' => in_array($reason, ['po_number', 'client_po'], true)
                || ($reason === 'broad' && MailSieve::looksLikePo($subject, self::fileNames($raw))),
            default => false,
        };
    }

    /** Whether a raw email carries a calendar invitation: a text/calendar or application/ics part, or an .ics file. */
    public static function hasInvite(string $raw): bool
    {
        if (preg_match('#^Content-Type:\s*(?:text/calendar|application/ics)\b#mi', $raw) === 1) {
            return true;
        }

        return collect(self::fileNames($raw))->contains(fn (string $name) => str_ends_with(mb_strtolower($name), '.ics'));
    }

    /** @return list<string> the attachment names in a raw email (Content-Disposition filename, or Content-Type name) */
    public static function fileNames(string $raw): array
    {
        $raw = (string) preg_replace('/\r?\n[ \t]+/', ' ', $raw);
        preg_match_all('/^Content-(?:Disposition|Type):[^\r\n]*?;\s*(?:file)?name\*?=\s*(?:"([^"\r\n]*)"|([^;\s\r\n]+))/mi', $raw, $m, PREG_SET_ORDER);
        $names = [];
        foreach ($m as $match) {
            $name = trim(($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? ''));
            if (str_contains($name, "''")) {
                $name = rawurldecode(substr($name, strpos($name, "''") + 2)); // RFC 2231: utf-8''PO%204471.pdf
            }
            $name = trim(iconv_mime_decode($name, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') ?: $name);
            if ($name !== '') {
                $names[$name] = true;
            }
        }

        return array_keys($names);
    }

    /** Whether hotel and travel emails without booking markup can be read (needs AI). */
    public static function canUseAi(): bool
    {
        return AiConfig::ready() && Setting::get('ai_extraction') !== 'off';
    }

    /** The hotel or travel search whose senders include this one ("hotels" for premierinn.com), if any. */
    public static function travelSearchFor(?string $from): ?string
    {
        if (! $from || ! preg_match('/@([a-z0-9.-]+)/i', $from, $m)) {
            return null;
        }
        $domain = strtolower(rtrim($m[1], '.'));
        foreach (['hotels', 'travel'] as $search) {
            preg_match('/from:\(([^)]*)\)/i', self::SEARCHES[$search]['query'], $q);
            foreach (preg_split('/\s+OR\s+/i', $q[1] ?? '') ?: [] as $d) {
                $d = strtolower(trim($d));
                if ($d !== '' && ($domain === $d || str_ends_with($domain, '.'.$d))) {
                    return $search;
                }
            }
        }

        return null;
    }

    /** @return array{0:?string, 1:?string} */
    private static function headers(string $raw): array
    {
        $head = preg_replace('/\r?\n[ \t]+/', ' ', strstr($raw, "\r\n\r\n", true) ?: (strstr($raw, "\n\n", true) ?: $raw));
        $get = function (string $name) use ($head): ?string {
            if (! preg_match('/^'.$name.':\s*(.*)$/mi', $head, $m)) {
                return null;
            }

            return trim(iconv_mime_decode($m[1], ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') ?: $m[1]);
        };

        return [$get('From'), $get('Subject')];
    }
}
