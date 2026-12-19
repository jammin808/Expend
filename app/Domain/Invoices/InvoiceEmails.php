<?php

namespace App\Domain\Invoices;

use App\Domain\Audit\AuditLog;
use App\Domain\Charges\CostClass;
use App\Domain\Charges\CostWords;
use App\Domain\Clients\ClientDomains;
use App\Domain\Clients\ClientIds;
use App\Domain\Gmail\GmailClient;
use App\Domain\Gmail\GmailDrafts;
use App\Domain\Google\GoogleAuth;
use App\Domain\Google\GoogleError;
use App\Domain\Income\IncomeClient;
use App\Domain\Jobs\JobCreator;
use App\Domain\Jobs\Opportunities;
use App\Domain\Todo\ChangedSince;
use App\Jobs\CheckInvoiceEmails;
use App\Jobs\PrepareInvoiceEmail;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\Setting;
use App\Models\WorkJob;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * An issued invoice's email, through your Gmail: put in your drafts in the booking's conversation, then sent by your
 * press (in Gmail, with Send in Expend, or Issue and send), never by Expend on its own.
 *
 *  - prepare(): writes the draft (BookingThread picks the conversation; GmailDrafts builds it). It's idempotent: a
 *    retry adopts the draft an earlier try made (its X-Expend-Ref header, or in the conversation its PDF when your edit
 *    dropped the header), so there's never a second draft; one you changed in Gmail meanwhile is never taken for
 *    Expend's own as made (no one-tap Send, never deleted), and one you already sent from Gmail is recorded as sent. In
 *    the issuing request it waits at most 10 seconds for Gmail; if Gmail doesn't answer, PrepareInvoiceEmail tries
 *    again (the page says 'Putting it in Gmail…' meanwhile). A try that Gmail answered without Expend hearing never
 *    leaves a draft nobody tracks: failed() looks for it first, and when the invoice goes another way (emailed from
 *    Expend, marked sent) Expend's own draft is taken out (clearStray). A draft made while the invoice was sent,
 *    voided or (a reminder) paid is taken out again.
 *  - preview() and send(): Send now reads the draft as it is in Gmail and sends exactly that version; edited in Gmail
 *    since, it's refused ('You've changed it in Gmail since').
 *  - issueToGmail() and issueAndSend(): Issue and put in Gmail drafts, and Issue and send to <address>, in one press.
 *  - markSentSelf(): 'I sent it myself'.
 *  - check(): sees a draft sent from Gmail (sent_at, sent_to and, when it has none, the invoice's Message-ID from the
 *    sent message), deleted unsent, or edited; Expend's own unedited draft of a voided invoice is taken out.
 *  - oneTapProblem() and sendOneTap(): Telegram's one-tap Send, only for a draft exactly as Expend made it, going to an
 *    address an earlier invoice to this client went to.
 *
 * One route at a time: while a draft of the invoice (or of its reminder) is open, InvoiceMailer refuses to send that
 * kind. Rows in invoice_emails record each draft and send; every change you'd care about is audited (invoice.
 * gmail_drafted and reminder_drafted, sent and reminder_sent, marked_sent, gmail_draft_deleted, gmail_draft_removed,
 * gmail_draft_gone, gmail_failed). Allowed in any year: none of it touches the ledger.
 */
final class InvoiceEmails
{
    /** How long a call to Gmail may take while you wait (the issuing request, Send now), in seconds. */
    public const TIMEOUT = 10;

    /** The code of a refusal that means the draft changed since you looked (InvoiceService::CHANGED). */
    public const CHANGED = InvoiceService::CHANGED;

    /** Where "Expend can't see Gmail" is kept: since when, and why (cleared by the next check that works). */
    public const BLIND_SETTING = 'invoice_emails_blind';

    /** How long a try to put a draft in Gmail holds its lock (seconds), so two tries never both make one. */
    private const LOCK_SECONDS = 120;

    /** The retry's first try, after the issuing request's (seconds). */
    private const RETRY_AFTER = 60;

    /** Said when a sent invoice still has a draft in the Google account connected before. */
    public const AWAY_NOTE = 'Its Gmail draft is still in the Google account you connected before: delete it there so it isn’t sent twice (Expend takes it out if you connect that account again).';

    /** Said when a reminder's draft is gone from Gmail and Gmail didn't answer when Expend looked for its send. */
    public const GONE_UNCHECKED = 'Its reminder isn’t in your Gmail drafts any more. Expend couldn’t check whether it was sent: it looks again within the hour.';

    /** UK time: the day an invoice went ("I sent it myself") is the day it was in the UK. */
    public const TZ = 'Europe/London';

    private ?int $timeout = null;

    public function __construct(private BookingThread $threads) {}

    /** The same, waiting at most TIMEOUT seconds for each call to Gmail: for a request you're waiting on. */
    public function whileYouWait(): self
    {
        $copy = clone $this;
        $copy->timeout = self::TIMEOUT;

        return $copy;
    }

    /** Whether invoices can go through Gmail: connected, with permission to write drafts. */
    public static function canUse(): bool
    {
        return GmailClient::canModify();
    }

    /** The draft of this kind open in Gmail now, if any. */
    public static function open(Invoice $invoice, string $kind = 'invoice'): ?InvoiceEmail
    {
        return InvoiceEmail::query()->open()->where('invoice_id', $invoice->id)->where('kind', $kind)->latest('id')->first();
    }

    /**
     * The row that says where this kind stands: the draft open in Gmail now, else the newest row (any route and
     * status). An open draft is always the newest, except one opened again when you connect its Google account again
     * while a newer one waits in the other account's drafts (Listeners\ResetGmailCursors).
     */
    public static function latest(Invoice $invoice, string $kind = 'invoice'): ?InvoiceEmail
    {
        return self::open($invoice, $kind) ?? InvoiceEmail::query()->where('invoice_id', $invoice->id)->where('kind', $kind)->latest('id')->first();
    }

    /** Orders rows so the one latest() picks comes last: by id, an open draft after the rest. */
    public static function lastSpeaks(Builder $query): Builder
    {
        return $query->orderByRaw("CASE WHEN status = 'drafted' THEN 1 ELSE 0 END")->orderBy('id');
    }

    /**
     * "Expend can't see Gmail": since when and why, while checks can't read it (null when they can).
     *
     * @return array{since:string, why:string, told?:bool}|null
     */
    public static function cantSee(): ?array
    {
        $blind = Setting::get(self::BLIND_SETTING);

        return is_array($blind) ? $blind : null;
    }

    /** How many addresses addresses() offers at most. */
    public const ADDRESS_CHIPS = 5;

    /**
     * Who it could go to, for the issue sheet's To chips and the email sheet's: the invoice's address, the client's,
     * where earlier invoices went, then the To of the client's emails put in Gmail (drafts, deleted ones included).
     * Each once, whatever its capitals; at most ADDRESS_CHIPS.
     *
     * @return list<string>
     */
    public function addresses(Invoice $invoice): array
    {
        return array_slice($this->everyAddress($invoice), 0, self::ADDRESS_CHIPS);
    }

    /** @return list<string> addresses() without the limit */
    private function everyAddress(Invoice $invoice): array
    {
        return collect($this->knownAddresses($invoice))->merge($this->draftedAddresses($invoice))
            ->map(fn ($a) => InvoiceService::emailAddress($a))->filter()->unique(fn (string $a) => strtolower($a))
            ->values()->all();
    }

    /**
     * The To the issue sheet starts with, and a Gmail draft gets when none is given: the first known address, or null.
     * Never a draft's To on its own (a draft deleted unsent may have been deleted for its address): those are chips to
     * press.
     */
    public function defaultTo(Invoice $invoice): ?string
    {
        return $this->knownAddresses($invoice)[0] ?? null;
    }

    /**
     * The invoice's address, the client's, and where earlier invoices went: the first is defaultTo(). Never a draft's
     * To on its own (a draft deleted unsent may have been deleted for its address).
     *
     * @return list<string>
     */
    private function knownAddresses(Invoice $invoice): array
    {
        $client = IncomeClient::ofInvoice($invoice);

        return collect([$invoice->bill_to_email, $client ? Client::query()->find($client)?->billing_email : null])
            ->merge($this->usedAddresses($invoice, false))
            ->map(fn ($a) => InvoiceService::emailAddress($a))->filter()->unique(fn (string $a) => strtolower($a))->values()->all();
    }

    /**
     * The To of emails for this client's invoices that Expend put in Gmail or sent (invoice_emails.to_address), this
     * invoice's own included: a draft deleted unsent still says who it was for. Newest first. Chosen as usedAddresses()
     * chooses the client's invoices.
     *
     * @return list<string>
     */
    private function draftedAddresses(Invoice $invoice): array
    {
        $client = IncomeClient::ofInvoice($invoice);
        $rows = InvoiceEmail::query()->whereNotNull('to_address')->where('to_address', '!=', '')->orderByDesc('id');
        if ($client !== null) {
            $ids = ClientIds::withMerged($client);
            $rows->whereHas('invoice', fn ($q) => $q->where(fn ($q) => $q->whereKey($invoice->id)->orWhereIn('client_id', $ids)
                ->orWhere(fn ($q) => $q->whereNull('client_id')->whereIn('work_job_id', WorkJob::query()->whereIn('client_id', $ids)->select('id')))));
        } else {
            $key = JobCreator::clientKey($invoice->bill_to_name);
            $same = $key === '' ? [] : Invoice::query()->whereNull('client_id')->get(['id', 'bill_to_name'])
                ->filter(fn (Invoice $i) => JobCreator::clientKey($i->bill_to_name) === $key)->pluck('id')->all();
            $rows->whereIn('invoice_id', [$invoice->id, ...$same]);
        }

        return $rows->limit(50)->pluck('to_address')->map(fn ($a) => self::addressIn($a))->filter()->values()->all();
    }

    /**
     * Issue the draft and put it in your Gmail drafts, in the booking's conversation (Issue and put in Gmail drafts).
     * The invoice is issued whatever Gmail does; if Gmail doesn't answer, Expend tries again and says so.
     *
     * @param  array|null  $shown  what the issue sheet showed you (InvoiceService::issue)
     * @param  string|null  $to  the address chosen on the sheet ('' for none: you add it in Gmail; null: the invoice's)
     * @param  string|null  $thread  a conversation from BookingThread::candidates, 'new' for a new email, or null for the best one
     * @return array{invoice:Invoice, email:?InvoiceEmail, message:string}
     */
    public function issueToGmail(Invoice $draft, ?string $issueDate = null, ?array $shown = null, ?string $to = null, ?string $thread = null): array
    {
        $this->assertCanUse();
        self::assertThread($thread);
        // '' (no address: you add it in Gmail) is kept apart from null (the invoice's own address).
        $to = $to === null ? null : (self::address($to, true) ?? '');
        $invoice = app(InvoiceService::class)->issue($draft, $issueDate, $shown);
        // After the issue's commit (at once, unless a caller holds a transaction open: then when it commits).
        $email = false;
        DB::afterCommit(function () use (&$email, $invoice, $to, $thread) {
            $email = $this->prepareOrRetry($invoice, 'invoice', ['to' => $to, 'thread' => $thread]);
        });
        if ($email === false) {
            return ['invoice' => $invoice, 'email' => null, 'message' => $invoice->number.' issued. Putting it in Gmail…'];
        }

        return ['invoice' => $invoice, 'email' => $email, 'message' => $invoice->number.' issued. '.self::whereItIs($invoice, $email)];
    }

    /**
     * Issue the draft, put it in the booking's conversation and send it, in one press (Issue and send to <address>).
     * The sheet showed the To, the subject and the amount; the address must be one. If Gmail doesn't answer, the
     * invoice stays issued and goes in your drafts when it can, never sent twice: sending is tied to the draft.
     *
     * @param  array|null  $shown  what the issue sheet showed you (InvoiceService::issue), plus total (pence) when shown
     * @return array{invoice:Invoice, email:?InvoiceEmail, message:string, sent:bool}
     */
    public function issueAndSend(Invoice $draft, string $to, ?string $issueDate = null, ?array $shown = null, ?string $thread = null): array
    {
        $this->assertCanUse();
        self::assertThread($thread);
        if (trim($to) === '') {
            throw new InvalidArgumentException('Issue and send needs the address it goes to: pick one, or put it in Gmail drafts instead.');
        }
        $to = (string) self::address($to, false);
        if (isset($shown['total']) && (int) $shown['total'] !== (int) Invoice::query()->whereKey($draft->id)->value('total_minor')) {
            throw new InvalidArgumentException('The total changed since you looked: check it and issue again.', self::CHANGED);
        }
        $shown = $shown === null ? null : (array_diff_key($shown, ['total' => true]) ?: null);
        $invoice = app(InvoiceService::class)->issue($draft, $issueDate, $shown);
        // After the issue's commit (at once, unless a caller holds a transaction open: then when it commits).
        $result = null;
        DB::afterCommit(function () use (&$result, $invoice, $to, $thread) {
            $result = $this->draftAndSend($invoice, $to, $thread);
        });

        return $result ?? ['invoice' => $invoice, 'email' => null, 'sent' => false, 'message' => $invoice->number.' issued. Putting it in Gmail…'];
    }

    /**
     * The rest of Issue and send, once it's issued: put it in Gmail, then send exactly that draft.
     *
     * @return array{invoice:Invoice, email:?InvoiceEmail, message:string, sent:bool}
     */
    private function draftAndSend(Invoice $invoice, string $to, ?string $thread): array
    {
        $email = $this->prepareOrRetry($invoice, 'invoice', ['to' => $to, 'thread' => $thread]);
        if ($email?->status !== 'drafted') {
            return ['invoice' => $invoice, 'email' => $email, 'sent' => false,
                'message' => $invoice->number.' issued, but it isn’t sent: '.lcfirst(self::whereItIs($invoice, $email))];
        }
        try {
            $message = $this->whileYouWait()->send($invoice->fresh(), (string) $email->draft_message_id);
        } catch (Throwable $e) {
            report($e);

            return ['invoice' => $invoice, 'email' => $email->fresh(), 'sent' => false,
                'message' => $invoice->number.' issued and in your Gmail drafts, but Gmail didn’t send it: send it from there.'];
        }

        return ['invoice' => $invoice->fresh(), 'email' => $email->fresh(), 'sent' => true, 'message' => $invoice->number.' issued. '.$message];
    }

    /**
     * Put it in Gmail, waiting at most TIMEOUT seconds; if Gmail doesn't answer, PrepareInvoiceEmail tries again. Never
     * throws for Gmail's sake (the invoice is already issued): the row says what happened.
     *
     * @param  array{to?:?string, thread?:?string, stage?:?int, late?:?array}  $options  late: the charges a reminder carries (LateCharges::forReminder())
     */
    public function prepareOrRetry(Invoice $invoice, string $kind, array $options): ?InvoiceEmail
    {
        try {
            return $this->whileYouWait()->prepare($invoice, $kind, $options);
        } catch (InvalidArgumentException $e) {
            return $this->failed($invoice, $kind, $e->getMessage());
        } catch (Throwable $e) {
            if (! self::transient($e)) {
                report($e);

                return $this->failed($invoice, $kind, self::why($e));
            }
            if (Queue::connection() instanceof SyncQueue) {
                // No queue to try later from: say so now, with [Try again] on the page.
                return $this->failed($invoice, $kind, 'Gmail didn’t answer');
            }
            PrepareInvoiceEmail::dispatch((int) $invoice->id, $kind)->delay(now()->addSeconds(self::RETRY_AFTER));

            return self::latest($invoice, $kind);
        }
    }

    /**
     * Put the invoice (or a reminder) in your Gmail drafts, or find the draft already there.
     *
     * Idempotent: a draft open for it is returned as it is; a draft an earlier try made in Gmail (its X-Expend-Ref) is
     * adopted. Takes the audit head, then the invoice's row, to claim the row (one try at a time per invoice and kind),
     * calls Gmail outside the lock, then records it under the lock again.
     *
     * @param  array{to?:?string, thread?:?string, stage?:?int}|null  $options  what you chose; null for a retry of the
     *                                                                          try that's waiting (nothing to do when none is)
     * @return InvoiceEmail|null the row: drafted, or still pending when another try holds it
     *
     * @throws InvalidArgumentException when it can't go in Gmail (not issued, already sent, the PDF isn't the one issued)
     * @throws Throwable when Gmail fails (see transient())
     */
    public function prepare(Invoice $invoice, string $kind = 'invoice', ?array $options = []): ?InvoiceEmail
    {
        if (! in_array($kind, InvoiceEmail::KINDS, true)) {
            throw new InvalidArgumentException("An invoice email can't be a '{$kind}'.");
        }
        $this->assertCanUse();
        $choice = $options === null ? null : $this->choose($invoice, $kind, $options);

        $claim = DB::transaction(function () use ($invoice, $kind, $options, $choice) {
            AuditLog::lockHead();
            $fresh = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            if ($fresh->status !== 'issued') {
                throw new InvalidArgumentException('Only an issued invoice can go in Gmail.');
            }
            if ($open = self::open($fresh, $kind)) {
                return $open;
            }
            $pending = InvoiceEmail::query()->where('invoice_id', $fresh->id)->where('kind', $kind)->where('status', 'pending')->latest('id')->first();
            if ($kind === 'invoice' && $fresh->sent_at !== null) {
                // Kept (not rolled back with a refusal): a try still waiting is over, another route took over.
                $pending?->forceFill(['status' => 'replaced', 'error' => 'Sent another way'])->save();

                return ['refused' => "Invoice {$fresh->number} was already sent on ".$fresh->sent_at->format('j M Y').', so it wasn’t put in Gmail again.',
                    'retired' => $pending ?? self::stray($fresh)];
            }
            if ($kind === 'reminder' && $pending !== null && ($over = $this->reminderOver($fresh, $pending)) !== null) {
                // Paid, closed or reminded another way since you asked: the waiting try writes nothing.
                $pending->forceFill(['status' => 'replaced', 'error' => Str::limit($over, 240)])->save();

                return ['refused' => $over, 'retired' => $pending];
            }
            if ($options === null) {
                return $pending;
            }
            $values = ['to_address' => $choice['to'], 'gmail_thread_id' => $choice['thread'], 'stage' => $choice['stage'], 'error' => null]
                // A reminder keeps the late-payment charges it carries (none: all null), so a retry writes the same words.
                + ($kind === 'reminder' ? LateCharges::columns($choice['late']) : []);
            if ($pending) {
                $pending->forceFill($values)->save();

                return $pending;
            }

            return InvoiceEmail::query()->create($values + ['invoice_id' => $fresh->id, 'kind' => $kind, 'route' => 'gmail', 'status' => 'pending']);
        });
        if (is_array($claim)) {
            if ($claim['retired'] !== null) {
                // Gmail may have made the retired try's draft without saying so: it isn't left there to be sent too.
                $this->clearStray($invoice, $claim['retired']);
            }
            throw new InvalidArgumentException($claim['refused']);
        }
        if ($claim === null || $claim->status !== 'pending') {
            return $claim;
        }

        $lock = Cache::lock('invoice-email:'.$invoice->id.':'.$kind, self::LOCK_SECONDS);
        if (! $lock->get()) {
            return $claim->fresh(); // another try is putting it in Gmail right now
        }
        try {
            try {
                $made = $this->draft(Invoice::query()->findOrFail($invoice->id), $claim);
            } catch (Throwable $e) {
                $claim->forceFill(['error' => Str::limit(self::why($e), 240)])->save();
                throw $e;
            }
            if (isset($made['sent'])) {
                // An earlier try's draft, sent by you from Gmail before this try: recorded, never drafted again.
                $this->recordSent($claim, $made['sent'], 'system', 'Sent from your Gmail');

                return $claim->fresh();
            }
            $row = $this->record($invoice, $claim, $made, $kind);
        } finally {
            $lock->release();
        }
        if ($kind === 'invoice' && $row->status === 'drafted') {
            CheckInvoiceEmails::later((int) $invoice->id);
        }

        return $row;
    }

    /**
     * A try that won't be retried: the waiting row is marked failed with why, for the to-do ('INV-0042 isn't in your
     * Gmail drafts yet: Gmail didn't answer [Try again] [Email it from Expend]').
     */
    public function failed(Invoice $invoice, string $kind, string $why): ?InvoiceEmail
    {
        // Gmail may have made the draft without answering: once it answers, that draft is kept (adopted), never hidden
        // behind 'failed'. While it still doesn't answer, the row is failed, and the mailer looks again before it sends.
        $pending = InvoiceEmail::query()->where('invoice_id', $invoice->id)->where('kind', $kind)->where('status', 'pending')->latest('id')->first();
        $issued = Invoice::query()->find($invoice->id);
        if ($pending !== null && $issued?->status === 'issued' && self::canUse()) {
            try {
                $found = $this->whileYouWait()->locate($issued, $pending);
                if ($found !== null && isset($found['sent'])) {
                    $this->recordSent($pending, $found['sent'], 'system', 'Sent from your Gmail');

                    return $pending->fresh();
                }
                if ($found !== null) {
                    $row = $this->record($issued, $pending, $found, $kind);
                    if ($kind === 'invoice' && $row->status === 'drafted') {
                        CheckInvoiceEmails::later((int) $issued->id);
                    }

                    return $row;
                }
            } catch (Throwable $e) {
                if (! self::transient($e) && ! self::isBlind($e)) {
                    report($e);
                }
            }
        }

        return DB::transaction(function () use ($invoice, $kind, $why) {
            AuditLog::lockHead();
            $fresh = Invoice::query()->lockForUpdate()->find($invoice->id);
            $row = InvoiceEmail::query()->where('invoice_id', $invoice->id)->where('kind', $kind)->where('status', 'pending')->latest('id')->first();
            if ($fresh === null || $row === null) {
                return $row ?? ($fresh ? self::latest($fresh, $kind) : null);
            }
            $row->forceFill(['status' => 'failed', 'error' => Str::limit($why, 240)])->save();
            AuditLog::record('invoice.gmail_failed', $fresh, null, ['number' => $fresh->number, 'kind' => $kind, 'error' => $row->error], 'It isn’t in your Gmail drafts', 'system');

            return $row;
        });
    }

    /**
     * The draft as it is in Gmail now, for the Send sheet: From, To, subject, attachments and its first lines, with its
     * version (send() sends only that version).
     *
     * @return array{email_id:int, version:string, edited:bool, from:?string, to:?string, subject:?string, files:list<string>, text:string}
     */
    public function preview(Invoice $invoice, string $kind = 'invoice'): array
    {
        $row = self::open($invoice, $kind) ?? throw new InvalidArgumentException(self::name($invoice, $kind).' isn’t in your Gmail drafts.');
        $draft = $this->gmail()->get((string) $row->gmail_draft_id, 'full');
        if ($draft === null) {
            throw new InvalidArgumentException($this->gone($row));
        }
        $m = $draft['message'];
        $row->forceFill(['current_message_id' => $m['id'], 'checked_at' => now()])->save();
        $lines = array_slice(array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $m['text']) ?: []), fn ($l) => $l !== '')), 0, 8);

        return ['email_id' => (int) $row->id, 'version' => $m['id'], 'edited' => $m['id'] !== $row->draft_message_id, 'from' => $m['headers']['from'] ?? null,
            'to' => $m['headers']['to'] ?? null, 'subject' => $m['headers']['subject'] ?? null, 'files' => $m['files'], 'text' => implode("\n", $lines)];
    }

    /**
     * Send now: the draft in Gmail, exactly as the version you were shown (preview()'s version, or for a one-tap Send the
     * draft as Expend made it). Edited since: refused, with code CHANGED. $only: the row that was checked (a one-tap
     * Send); when another has taken its place since, nothing is sent (ChangedSince).
     *
     * @return string what happened, for a message
     */
    public function send(Invoice $invoice, string $version, string $kind = 'invoice', ?InvoiceEmail $only = null): string
    {
        $row = self::open($invoice, $kind) ?? throw new InvalidArgumentException(self::name($invoice, $kind).' isn’t in your Gmail drafts.');
        if ($only !== null && (int) $row->id !== (int) $only->id) {
            throw new ChangedSince;
        }
        if ($invoice->fresh()?->status !== 'issued') {
            throw new InvalidArgumentException('Only an issued invoice can be sent.');
        }
        if ($kind === 'reminder') {
            $r = InvoicePayments::received([$invoice])[$invoice->id] ?? InvoicePayments::EMPTY;
            if ($r['outstanding'] <= 0) {
                throw new InvalidArgumentException("Invoice {$invoice->number} is ".($r['state'] === 'closed' ? 'closed' : 'paid in full').', so the reminder wasn’t sent.');
            }
        }
        $lock = Cache::lock('invoice-email:'.$invoice->id.':'.$kind, self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw new InvalidArgumentException('It’s being sent or put in Gmail right now: look again in a minute.');
        }
        try {
            if ($only !== null && (int) self::open($invoice, $kind)?->id !== (int) $only->id) {
                throw new ChangedSince; // replaced while waiting for the lock
            }
            $gmail = $this->gmail();
            $draft = $gmail->get((string) $row->gmail_draft_id);
            if ($draft === null) {
                throw new InvalidArgumentException($this->gone($row));
            }
            if ($draft['message']['id'] !== $version) {
                $row->forceFill(['current_message_id' => $draft['message']['id'], 'checked_at' => now()])->save();
                throw new InvalidArgumentException('You’ve changed it in Gmail since: send it there, or look again.', self::CHANGED);
            }
            $sent = $gmail->send((string) $row->gmail_draft_id);
            $message = $gmail->message($sent['message_id']) ?? ['id' => $sent['message_id'], 'thread_id' => $sent['thread_id'], 'headers' => $draft['message']['headers'], 'at' => now()->timestamp];
            $to = $this->recordSent($row, $message, 'you');
        } finally {
            $lock->release();
        }

        return ($kind === 'reminder' ? 'The reminder for '.$invoice->number : 'Invoice '.$invoice->number).' is on its way'.($to ? ' to '.$to : '').'.';
    }

    /**
     * Why Telegram's one-tap Send can't be offered (or pressed) for this draft, or null when it can: the draft is exactly
     * as Expend made it (live: read from Gmail), and goes to an address an earlier invoice to this client was sent to
     * (for a reminder, the invoice itself counts). A reminder isn't one-tap while it's paid or a payment that may be for
     * it is waiting, nor ever when it asks for late-payment charges or they're ticked for the invoice, whether or not
     * the draft carries them (you read it before it goes: in Gmail, or on the invoice's page). The reason never shows
     * the address. $claimOn: whether the charges are ticked, when the caller knows (the to-do list reads it with the
     * invoice); null looks.
     */
    public function oneTapProblem(Invoice $invoice, string $kind = 'invoice', bool $live = true, ?bool $claimOn = null, ?InvoiceEmail $row = null): ?string
    {
        $row ??= self::open($invoice, $kind);
        if ($row === null) {
            return 'It isn’t in your Gmail drafts.';
        }
        if ($kind === 'reminder' && $row->late_rate !== null) {
            return 'It asks for late-payment charges: read it in Gmail before it goes.';
        }
        if ($kind === 'reminder' && ($claimOn ?? LateCharges::ticked($invoice))) {
            return 'You ticked late-payment charges for this invoice: look at the reminder on the invoice’s page before it goes.';
        }
        if ($invoice->fresh()?->status !== 'issued') {
            return 'Only an issued invoice can be sent.';
        }
        if ($kind === 'reminder') {
            $r = InvoicePayments::received([$invoice])[$invoice->id] ?? InvoicePayments::EMPTY;
            if ($r['outstanding'] <= 0) {
                return 'It’s paid or closed.';
            }
            if ($r['waiting'] > 0) {
                return 'A payment that may be for it is waiting in the Inbox.';
            }
        }
        $to = strtolower(trim((string) $row->to_address));
        if ($to === '') {
            return 'It has no address yet: add one in Gmail and send it there.';
        }
        if (! in_array($to, array_map('strtolower', $this->usedAddresses($invoice, $kind === 'reminder')), true)) {
            return 'No earlier invoice to this client went to that address: send it from Gmail or Expend, where you can see it.';
        }
        if (! $live) {
            return $row->current_message_id !== null && $row->current_message_id !== $row->draft_message_id ? 'It was changed in Gmail: send it there.' : null;
        }
        $draft = $this->gmail()->get((string) $row->gmail_draft_id);
        if ($draft === null) {
            return 'It isn’t in your Gmail drafts any more.';
        }
        $row->forceFill(['current_message_id' => $draft['message']['id'], 'checked_at' => now()])->save();
        $sentTo = strtolower((string) (self::addressIn($draft['message']['headers']['to'] ?? null) ?? ''));
        if ($draft['message']['id'] !== $row->draft_message_id || $sentTo !== $to || isset($draft['message']['headers']['cc'])) {
            return 'It was changed in Gmail: send it there.';
        }

        return null;
    }

    /**
     * Telegram's one-tap Send: only when oneTapProblem() finds none, then exactly the draft Expend made, of the row that
     * was checked. One that took its place meanwhile (a reminder written again, which may ask for late-payment charges)
     * is never sent this way: ChangedSince.
     */
    public function sendOneTap(Invoice $invoice, string $kind = 'invoice'): string
    {
        $row = self::open($invoice, $kind);
        if ($problem = $this->oneTapProblem($invoice, $kind, row: $row)) {
            // A refusal, not a success: Telegram shows it as "⚠ Not sent: …", and the web as an error.
            throw new InvalidArgumentException('Not sent: '.lcfirst($problem));
        }

        return $this->send($invoice, (string) $row->draft_message_id, $kind, $row);
    }

    /**
     * "I sent it myself" (or "I sent it another way"): marked as sent, by hand, on the day you say it went (its terms,
     * and so when it's overdue, count from then). A draft of it still in Gmail is checked first (it may just have been
     * sent from there); one still unsent is taken out when it's Expend's own and unedited, so it can't be sent a second
     * time.
     *
     * @param  string|null  $on  the day it went (Y-m-d, UK time): from the day it was issued to today; null is now
     */
    public function markSentSelf(Invoice $invoice, ?string $to = null, ?string $on = null): string
    {
        $to = $to === null || trim($to) === '' ? null : (self::address($to, false) ?? throw new InvalidArgumentException('That email address doesn’t look right.'));
        if ($problem = self::sentOnProblem($invoice, $on)) {
            throw new InvalidArgumentException($problem);
        }
        $open = self::open($invoice, 'invoice');
        if ($open !== null && self::canUse()) {
            try {
                if ($this->check($open) === 'sent') {
                    return "Invoice {$invoice->number} was sent from your Gmail: it’s marked as sent.";
                }
            } catch (Throwable $e) {
                report($e); // marked by hand all the same
            }
        }

        $done = DB::transaction(function () use ($invoice, $to, $on) {
            AuditLog::lockHead();
            $fresh = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            if (! in_array($fresh->status, InvoicePayments::PAYABLE, true)) {
                throw new InvalidArgumentException('Only an issued invoice can be marked as sent.');
            }
            if ($fresh->sent_at !== null) {
                return [$fresh, null, false];
            }
            $fresh->forceFill(['sent_at' => self::sentAt($fresh, $on), 'sent_to' => $to])->save();
            $draft = self::open($fresh, 'invoice');
            $draft?->forceFill(['status' => 'replaced', 'error' => 'Sent another way'])->save();
            $pending = self::retirePending($fresh);
            // A draft of it in the Google account you connected before: Expend can't take it out from this one.
            $away = InvoiceEmail::query()->where('invoice_id', $fresh->id)->where('kind', 'invoice')->where('status', 'elsewhere')->exists();
            InvoiceEmail::query()->create(['invoice_id' => $fresh->id, 'kind' => 'invoice', 'route' => 'by_hand', 'status' => 'sent', 'to_address' => $to, 'sent_at' => $fresh->sent_at]);
            AuditLog::record('invoice.marked_sent', $fresh, null, array_filter(['number' => $fresh->number, 'to' => $to,
                'sent_on' => CarbonImmutable::instance($fresh->sent_at)->setTimezone(self::TZ)->format('Y-m-d')], fn ($v) => $v !== null), 'You sent it yourself');

            return [$fresh, $draft, true, $pending, $away];
        });
        [$fresh, $draft, $marked, $pending, $away] = $done + [3 => null, 4 => false];
        // A try Gmail may have answered without Expend hearing (waiting, or failed): its draft isn't left to be sent too.
        $stray = $marked ? ($pending ?? self::stray($fresh)) : null;
        if ($stray !== null) {
            $this->clearStray($fresh, $stray);
        }
        if (! $marked) {
            return "Invoice {$fresh->number} was already marked as sent on ".$fresh->sent_at->format('j M Y').'.';
        }

        $note = '';
        if ($draft !== null) {
            try {
                $note = $this->takeOut($draft, 'you sent it another way', 'you');
                $note = $note === '' ? ' You edited its Gmail draft, so it was left there: delete it so it isn’t sent twice.' : ' '.$note;
            } catch (Throwable $e) {
                report($e);
                $note = ' Its Gmail draft may still be there: delete it so it isn’t sent twice.';
            }
        }

        if ($away) {
            $note .= ' '.self::AWAY_NOTE;
        }
        $day = CarbonImmutable::instance($fresh->sent_at)->setTimezone(self::TZ);

        return "Invoice {$fresh->number} is marked as sent".($day->format('Y-m-d') === self::today() ? '' : ' on '.$day->format('j M Y')).'.'.$note;
    }

    /**
     * Why "I sent it myself" can't say it went on $on, or null when it can: a day (Y-m-d) from the day it was issued (it
     * can't have gone before) to today (not one still to come). No day (null) is today.
     */
    public static function sentOnProblem(Invoice $invoice, ?string $on): ?string
    {
        if ($on === null || trim($on) === '') {
            return null;
        }
        $parts = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $on, $m) === 1 ? [(int) $m[2], (int) $m[3], (int) $m[1]] : null;
        if ($parts === null || ! checkdate(...$parts)) {
            return 'Pick the day it went.';
        }
        if ($on > self::today()) {
            return 'That day hasn’t come yet: pick today or a day before.';
        }
        $issued = self::issuedOn($invoice);
        if ($issued !== null && $on < $issued) {
            $made = CarbonImmutable::parse($issued);
            $dated = $invoice->issue_date?->format('Y-m-d');

            // Dated earlier than the day Expend made it (an invoice back-dated in the issue sheet): both days, so the
            // date printed on it doesn't read as the first day it could have gone.
            return $dated !== null && $dated < $issued
                ? 'It’s dated '.CarbonImmutable::parse($dated)->format('j M Y').', but Expend only made it on '.$made->format('j M Y').': pick '.$made->format('j M').' or later.'
                : 'It can’t have gone before it was issued on '.$made->format('j M Y').': pick that day or later.';
        }

        return null;
    }

    /** The day an invoice was issued (UK time), the first day it can have gone: when Expend issued it, else its date. */
    public static function issuedOn(Invoice $invoice): ?string
    {
        return $invoice->issued_at !== null ? CarbonImmutable::instance($invoice->issued_at)->setTimezone(self::TZ)->format('Y-m-d') : $invoice->issue_date?->format('Y-m-d');
    }

    /** Today in the UK. */
    private static function today(): string
    {
        return CarbonImmutable::now(self::TZ)->format('Y-m-d');
    }

    /** When it went: now for today, else midday that day (UK time), never before it was issued. */
    private static function sentAt(Invoice $invoice, ?string $on): CarbonImmutable
    {
        $now = CarbonImmutable::now()->startOfSecond();
        if ($on === null || trim($on) === '' || $on === self::today()) {
            return $now;
        }
        $at = CarbonImmutable::parse($on.' 12:00:00', self::TZ)->setTimezone(config('app.timezone'));
        $issued = $invoice->issued_at !== null ? CarbonImmutable::instance($invoice->issued_at) : null;

        return $issued !== null && $at->lt($issued) ? $issued->startOfSecond() : $at;
    }

    /**
     * Check every open draft (or one invoice's), as CheckInvoiceEmails does: sent, deleted, edited or still there.
     * When Gmail can't be read, nothing else is done and "Expend can't see Gmail" is kept until a check works.
     *
     * @return array{checked:int, sent:int, deleted:int, removed:int, later:int, blind:bool}
     */
    public function checkAll(?int $invoiceId = null): array
    {
        $out = ['checked' => 0, 'sent' => 0, 'deleted' => 0, 'removed' => 0, 'later' => 0, 'blind' => false];
        if ($invoiceId === null && ! $this->tidyBack($out)) {
            return ['blind' => true] + $out;
        }
        $rows = InvoiceEmail::query()->open()->when($invoiceId, fn ($q) => $q->where('invoice_id', $invoiceId))->orderBy('id')->get();
        if ($rows->isEmpty()) {
            // Nothing open to check: on the hourly check, one small read says whether Gmail answers again, so "can't
            // see Gmail" (which holds back every "not sent" message) doesn't outlast the draft that set it.
            if ($invoiceId === null && self::cantSee() !== null && self::canUse()) {
                try {
                    GmailClient::get('drafts', ['maxResults' => 1], self::TIMEOUT);
                    Setting::put(self::BLIND_SETTING, null);
                } catch (Throwable $e) {
                    if (self::isBlind($e)) {
                        self::markBlind(self::why($e));

                        return ['blind' => true] + $out;
                    }
                    if (! self::transient($e)) {
                        report($e);
                    }
                }
            }

            return $out;
        }
        if (! self::canUse()) {
            self::markBlind(self::CANT_WRITE_DRAFTS);

            return ['blind' => true] + $out;
        }
        foreach ($rows as $row) {
            try {
                $outcome = $this->check($row);
            } catch (Throwable $e) {
                if (self::transient($e)) {
                    $out['later']++;

                    continue;
                }
                if (self::isBlind($e)) {
                    self::markBlind(self::why($e));

                    return ['blind' => true] + $out;
                }
                report($e);
                $out['later']++;

                continue;
            }
            $out['checked']++;
            if (isset($out[$outcome])) {
                $out[$outcome]++;
            }
        }
        if ($out['later'] === 0 || $out['checked'] > 0) {
            Setting::put(self::BLIND_SETTING, null);
        }

        return $out;
    }

    /**
     * Where the drafts to take out of an account connected again wait, by that account (lower case) => [ids], until a
     * check of that account can do it.
     */
    public const BACK_SETTING = 'gmail_drafts_back';

    /** Whether a reminder for the invoice went (from Gmail or by email) after this reminder row was made. */
    public static function remindedSince(Invoice $invoice, InvoiceEmail $row): bool
    {
        return $invoice->reminded_at !== null && $row->created_at !== null && $invoice->reminded_at->gt($row->created_at);
    }

    /**
     * Expend's own drafts left in a Google account while another was connected, which that account, connected again,
     * no longer wants (Listeners\ResetGmailCursors lists them under it): the invoice was sent another way or voided, the
     * invoice paid, a newer reminder went, or a newer draft took its place. Only while that account is connected (a check
     * of another account can't see them), each is taken out while it's still as Expend made it (audited); one you edited
     * is left, with a note. Returns false when Gmail turned Expend away (they wait for the next check).
     */
    private function tidyBack(array &$out): bool
    {
        $account = GmailClient::account();
        $backs = (array) Setting::get(self::BACK_SETTING);
        $ids = $account === null ? [] : array_values(array_unique(array_map('intval', (array) ($backs[$account] ?? []))));
        if ($ids === [] || ! self::canUse()) {
            return true;
        }
        $keep = function (array $left) use ($backs, $account) {
            $backs[$account] = array_values($left);
            Setting::put(self::BACK_SETTING, array_filter($backs));
        };
        $left = [];
        $rows = InvoiceEmail::query()->whereIn('id', $ids)->where('status', 'elsewhere')->with('invoice')->orderBy('id')->get();
        foreach ($rows as $i => $row) {
            $invoice = $row->invoice;
            [$why, $status] = match (true) {
                $invoice === null || $invoice->status === 'void' => ['it was voided', 'removed'],
                $row->kind === 'invoice' && $invoice->sent_at !== null => ['it was sent another way', 'replaced'],
                $invoice->status !== 'issued' => ['the invoice is paid', 'removed'],
                $row->kind === 'reminder' && self::remindedSince($invoice, $row) => ['a newer reminder was sent since', 'replaced'],
                default => ['a newer draft took its place', 'replaced'],
            };
            try {
                $gone = false;
                if ($this->takeOut($row, $why, 'system', $status, $gone) === '') {
                    // You edited it: left in your drafts with a note, and no longer Expend's to take out.
                    $row->forceFill(['status' => 'replaced'])->save();
                } elseif (! $gone) {
                    $out['removed']++;
                }
            } catch (Throwable $e) {
                if (self::isBlind($e)) {
                    $keep([...$left, ...$rows->slice($i)->pluck('id')->map(fn ($id) => (int) $id)->all()]);
                    self::markBlind(self::why($e));

                    return false;
                }
                if (! self::transient($e)) {
                    report($e);
                }
                $left[] = (int) $row->id;
            }
        }
        $keep($left);

        return true;
    }

    /**
     * Check one open draft against Gmail.
     *
     * @return string drafted (still there, as made), edited (still there, changed in Gmail), sent (sent from Gmail:
     *                recorded), deleted (gone, nothing sent), removed (Expend took its own draft of a void invoice out),
     *                or the row's status when it isn't open
     */
    public function check(InvoiceEmail $row): string
    {
        if ($row->status !== 'drafted') {
            return $row->status;
        }
        $gmail = $this->gmail();
        $draft = $gmail->get((string) $row->gmail_draft_id);
        if ($draft !== null) {
            $row->forceFill(['current_message_id' => $draft['message']['id'], 'checked_at' => now()])->save();
            if (Invoice::query()->whereKey($row->invoice_id)->value('status') === 'void') {
                return $this->takeOut($row, 'it was voided', 'system') === '' ? 'edited' : 'removed';
            }

            return $draft['message']['id'] === $row->draft_message_id ? 'drafted' : 'edited';
        }

        $invoice = Invoice::query()->find($row->invoice_id);
        $sent = $invoice ? $this->sentMessage($row, $invoice) : null;
        if ($sent !== null) {
            $this->recordSent($row, $sent, 'system', 'Sent from your Gmail');

            return 'sent';
        }
        DB::transaction(function () use ($row, $invoice) {
            AuditLog::lockHead();
            $fresh = InvoiceEmail::query()->lockForUpdate()->find($row->id);
            if ($fresh?->status !== 'drafted') {
                return;
            }
            $fresh->forceFill(['status' => 'deleted', 'checked_at' => now()])->save();
            if ($invoice) {
                AuditLog::record('invoice.gmail_draft_deleted', $invoice, null, ['number' => $invoice->number, 'kind' => $fresh->kind, 'draft' => $fresh->gmail_draft_id],
                    'The Gmail draft was deleted without being sent', 'system');
            }
        });
        $row->refresh();

        return 'deleted';
    }

    /**
     * Take Expend's own draft out of Gmail, when you haven't edited it: the row is marked removed (or replaced, when
     * you sent it another way or a later reminder takes its place). An edited draft is left, with a note on the row. A
     * draft no longer in Gmail (sent or deleted there) closes the row the same way, but nothing is taken out: it's
     * audited as invoice.gmail_draft_gone, not removed, and $gone says so.
     *
     * @return string what happened, for a message ('' when an edited draft was left)
     */
    public function takeOut(InvoiceEmail $row, string $why, string $actor = 'system', string $status = 'removed', ?bool &$gone = null): string
    {
        $what = $row->kind === 'reminder' ? 'The reminder for ' : 'The Gmail draft of ';
        $number = (string) Invoice::query()->whereKey($row->invoice_id)->value('number');
        $gmail = $this->gmail();
        $draft = $row->gmail_draft_id ? $gmail->get((string) $row->gmail_draft_id) : null;
        if ($draft !== null && $draft['message']['id'] !== $row->draft_message_id) {
            $note = 'You edited it, so it was left in your drafts: '.$why.'.';
            if ($row->error !== $note) {
                $row->forceFill(['current_message_id' => $draft['message']['id'], 'error' => Str::limit($note, 240), 'checked_at' => now()])->save();
            }

            return '';
        }
        $gone = $draft === null;
        $invoice = $gone && $row->status !== 'replaced' ? Invoice::query()->find($row->invoice_id) : null;
        if ($invoice !== null && ($row->kind === 'reminder' || $invoice->sent_at === null) && ($sent = $this->sentMessage($row, $invoice)) !== null) {
            // Sent from Gmail before Expend looked: recorded as the check would, never closed as gone (an invoice already
            // marked as sent keeps the day you gave).
            $this->recordSent($row, $sent, 'system', 'Sent from your Gmail');

            return $what.$number.' was already sent from your Gmail.';
        }
        if (! $gone) {
            $gmail->delete((string) $row->gmail_draft_id);
        }
        $said = $gone ? 'Not in your drafts any more ('.$why.')' : ucfirst($why);
        DB::transaction(function () use ($row, $said, $actor, $status, $gone) {
            AuditLog::lockHead();
            $invoice = Invoice::query()->lockForUpdate()->find($row->invoice_id);
            $fresh = InvoiceEmail::query()->lockForUpdate()->find($row->id);
            if ($fresh === null || ! in_array($fresh->status, ['drafted', 'replaced', 'elsewhere'], true)) {
                return;
            }
            $fresh->forceFill(['status' => $fresh->status === 'replaced' ? 'replaced' : $status, 'error' => Str::limit($said, 240), 'checked_at' => now()])->save();
            if ($invoice) {
                AuditLog::record($gone ? 'invoice.gmail_draft_gone' : 'invoice.gmail_draft_removed', $invoice, null,
                    ['number' => $invoice->number, 'kind' => $fresh->kind, 'draft' => $fresh->gmail_draft_id], Str::limit($said, 200), $actor);
            }
        });
        $row->refresh();

        return $gone ? $what.$number.' wasn’t in your drafts any more.' : $what.$number.' was taken out of your drafts: '.$why.'.';
    }

    /** Whether a Gmail failure may pass if tried again: no answer, too many requests, or Google's own error. */
    public static function transient(Throwable $e): bool
    {
        return $e instanceof ConnectionException
            || ($e instanceof GoogleError && $e->rateLimited)
            || ($e instanceof RuntimeException && in_array($e->getCode(), [408, 429], true))
            || ($e instanceof RuntimeException && $e->getCode() >= 500 && $e->getCode() < 600);
    }

    /** Whether a failure means Expend can't read Gmail at all (not connected, access ended or refused). */
    public static function isBlind(Throwable $e): bool
    {
        return $e instanceof RuntimeException && ! $e instanceof InvalidArgumentException && ! ($e instanceof GoogleError && $e->rateLimited)
            && in_array($e->getCode(), [0, 401, 403], true);
    }

    /** What the to-do and Telegram say a draft is called: "Invoice INV-0042", "The reminder for INV-0042". */
    private static function name(Invoice $invoice, string $kind): string
    {
        return $kind === 'reminder' ? 'The reminder for '.$invoice->number : 'Invoice '.$invoice->number;
    }

    /** Where the invoice's email is now, after issuing it, in a sentence. */
    private static function whereItIs(Invoice $invoice, ?InvoiceEmail $email): string
    {
        return match ($email?->status) {
            'drafted' => 'The email is in your Gmail drafts, ready to send.',
            'pending' => 'Putting it in Gmail… Gmail didn’t answer, so Expend will try again in a minute.',
            'failed' => 'It isn’t in your Gmail drafts: '.self::reason((string) $email->error).'. Try again, or email it from Expend.',
            default => 'It isn’t in your Gmail drafts.',
        };
    }

    /** A reason to follow a colon: lower case unless it starts with a name (Gmail, Google, Expend, INV-0042). */
    public static function reason(string $why): string
    {
        $why = rtrim(trim($why), '.');

        return preg_match('/^(Gmail|Google|Expend|[A-Z]{2,}|[A-Z]+-\d)/', $why) === 1 ? $why : lcfirst($why);
    }

    private function assertCanUse(): void
    {
        if (! self::canUse()) {
            throw new InvalidArgumentException('Press '.GoogleAuth::BUTTON.' and allow Expend to write drafts to put invoices in the booking conversation: issue it only, or email it from Expend.');
        }
    }

    /**
     * The To and the conversation chosen, worked out before any lock (finding the booking's conversation may search Gmail).
     *
     * @return array{to:?string, thread:?string, stage:?int, late:?array}
     */
    private function choose(Invoice $invoice, string $kind, array $options): array
    {
        $route = $this->threads->route($invoice);
        if ($kind === 'invoice') {
            $to = array_key_exists('to', $options) && $options['to'] !== null
                ? self::address((string) $options['to'], true)
                : $this->defaultTo($invoice);
            $thread = $options['thread'] ?? null;
            $thread = match (true) {
                in_array($route, ['new', 'none'], true), $thread === 'new' => null,
                is_string($thread) && $thread !== '' => self::threadId($thread),
                default => $this->threads->candidates($invoice, true)[0]['thread_id'] ?? null,
            };

            return ['to' => $to, 'thread' => $thread, 'stage' => null, 'late' => null];
        }

        $stage = (int) ($options['stage'] ?? 0);
        if (! in_array($stage, [1, 2, 3], true)) {
            throw new InvalidArgumentException('A reminder needs its stage (1, 2 or 3).');
        }
        $thread = $options['thread'] ?? null;

        return [
            'to' => array_key_exists('to', $options) && $options['to'] !== null ? self::address((string) $options['to'], true) : null,
            'thread' => $thread === null || $thread === 'new' ? null : self::threadId($thread), 'stage' => $stage,
            'late' => is_array($options['late'] ?? null) ? $options['late'] : null,
        ];
    }

    /**
     * Make the draft in Gmail, or find what an earlier try left: its draft (adopted), or that draft already sent by you
     * from Gmail (['sent' => the message], recorded by the caller).
     *
     * @return array{id:string, message_id:string, thread_id:?string, to:?string, subject:string, adopted:bool, edited:bool, new_email:bool}|array{sent:array}
     */
    private function draft(Invoice $invoice, InvoiceEmail $row): array
    {
        $pdf = $invoice->pdf_path ? Storage::disk('local')->get($invoice->pdf_path) : null;
        if ($pdf === null || ! $invoice->pdf_sha256 || ! hash_equals((string) $invoice->pdf_sha256, hash('sha256', $pdf))) {
            throw new InvalidArgumentException("The PDF of invoice {$invoice->number} isn’t the one issued, so it wasn’t put in Gmail.");
        }
        $plan = $this->plan($invoice, $row);
        if ($found = $this->locate($invoice, $row, $plan)) {
            return $found; // an earlier try's: its frozen words (asMade) stay as they were written
        }
        if ($row->kind === 'reminder') {
            $row = $this->restamp($invoice, $row);
        }
        ['thread' => $thread, 'target' => $target, 'subject' => $subject, 'ref' => $ref, 'to' => $to] = $plan;
        $references = $target === null ? [] : array_slice(array_values(array_unique([
            ...GmailDrafts::ids($target['headers']['references'] ?? null), ...GmailDrafts::ids($target['headers']['message-id'] ?? null),
        ])), -20);
        // A reminder for an invoice emailed from Expend (no Gmail conversation) points back to the invoice's own
        // Message-ID, as the mailer's reminders do, so the client's mail program can still show them together.
        $inReplyTo = $target === null ? null : (GmailDrafts::ids($target['headers']['message-id'] ?? null)[0] ?? null);
        if ($target === null && $row->kind === 'reminder' && $invoice->message_id) {
            $inReplyTo = $invoice->message_id;
            $references = [$invoice->message_id];
        }
        $raw = GmailDrafts::mime([
            'from' => (string) (Setting::get('gmail_account') ?: Setting::get('business_email')),
            'from_name' => (string) Setting::get('business_name'),
            'to' => $to,
            'subject' => $subject,
            'in_reply_to' => $inReplyTo,
            'references' => $references,
            'ref' => $ref,
            'text' => self::words($invoice, $row),
            'attachment' => ['name' => $invoice->number.'.pdf', 'data' => $pdf, 'mime' => 'application/pdf'],
        ]);

        return $this->gmail()->create($raw, $thread) + ['to' => $to, 'subject' => $subject, 'adopted' => false, 'edited' => false, 'new_email' => $thread === null];
    }

    /**
     * A reminder about to go in Gmail for the first time (nothing of it written there yet): its late-payment charges
     * worked out again, since a try that waited (Gmail busy) may write it a minute or a day after you asked. Unticked,
     * or not ready now (a rate not confirmed, money paid back or waiting): written without them. Ready but different from
     * what was frozen (another rate, start, fixed sum or amount still due): today's figures. Otherwise what was frozen
     * stays. Saved on the row before the words are written, so a retry after Gmail made it without answering still finds
     * it as made.
     */
    private function restamp(Invoice $invoice, InvoiceEmail $row): InvoiceEmail
    {
        $frozen = LateCharges::fromRow($row);
        $now = LateCharges::forReminder($invoice);
        $late = $now === null ? null : (LateCharges::differs($frozen, $now) ? $now : $frozen);
        if ($late === $frozen) {
            return $row;
        }

        return DB::transaction(function () use ($row, $late) {
            $fresh = InvoiceEmail::query()->lockForUpdate()->find($row->id);
            if ($fresh === null || $fresh->status !== 'pending') {
                return $row; // recorded meanwhile: record() sees to it
            }
            $fresh->forceFill(LateCharges::columns($late))->save();

            return $fresh;
        });
    }

    /**
     * Where the draft goes and what it's called: the conversation (gone: a new email) and its messages (format full),
     * the message it replies to, the subject, its X-Expend-Ref and To.
     *
     * @return array{thread:?string, messages:?list<array>, target:?array, subject:string, ref:string, to:?string}
     */
    private function plan(Invoice $invoice, InvoiceEmail $row): array
    {
        $thread = $row->gmail_thread_id;
        $messages = $thread ? $this->gmail()->thread($thread, 'full') : null;
        if ($thread && $messages === null) {
            $thread = null; // the conversation is gone: a new email
        }
        $target = $messages ? $this->replyTo($invoice, $row, $messages) : null;
        $subject = $target !== null && trim((string) ($target['headers']['subject'] ?? '')) !== ''
            ? self::re((string) $target['headers']['subject'])
            : self::subjectFor($invoice, $row->kind);

        return ['thread' => $target === null ? null : $thread, 'messages' => $messages, 'target' => $target, 'subject' => $subject,
            'ref' => self::ref($invoice, $row->kind, $row->stage), 'to' => $row->to_address ?: null];
    }

    /**
     * What an earlier try of this row left in Gmail: its draft (as made, or edited by you since: never taken for
     * Expend's own), or that draft already sent by you. Null when it left nothing.
     *
     * @return array{id:string, message_id:string, thread_id:?string, to:?string, subject:string, adopted:bool, edited:bool, new_email:bool}|array{sent:array}|null
     */
    private function locate(Invoice $invoice, InvoiceEmail $row, ?array $plan = null): ?array
    {
        $plan ??= $this->plan($invoice, $row);
        $gmail = $this->gmail();
        $pdf = $invoice->number.'.pdf';
        // From this try, or the first draft of it still open, or closed only because another Google account was
        // connected (elsewhere): one sent from that account while Expend couldn't see it is found and recorded, never
        // drafted again. A draft Expend saw deleted, took out or replaced never widens it. A send already recorded on
        // another email of the invoice is never this one's: a second reminder in the same stage carries the same
        // X-Expend-Ref as the first.
        $own = ($row->created_at?->timestamp ?? now()->timestamp) - 60;
        $first = InvoiceEmail::query()->where('invoice_id', $invoice->id)->where('kind', $row->kind)->where('route', 'gmail')
            ->whereIn('status', ['elsewhere', 'drafted'])->whereNotNull('drafted_at')->min('drafted_at');
        $since = min($own, $first !== null ? CarbonImmutable::parse($first)->timestamp - 60 : $own);
        // A reminder carries the invoice's PDF too: only its own X-Expend-Ref says it's this reminder. An invoice's send
        // found only by looking back, with nothing but the PDF to say it's the invoice, counts only when it went to the
        // client (toClient): the PDF emailed to your accountant is passed over, and the next send looked at.
        $toClient = $this->toClient($invoice);
        $accept = $row->kind === 'invoice' ? fn (array $m) => $m['at'] >= $own || $toClient($m) : null;
        $sent = $gmail->findSent($plan['thread'], $pdf, $row->kind === 'reminder' ? $plan['ref'] : null, $since, $plan['messages'], $plan['thread'] === null, self::recorded($row), $accept);
        if ($sent !== null) {
            return ['sent' => $sent];
        }
        $found = $gmail->findDraft($plan['thread'], $plan['ref'], $plan['subject'], $plan['messages'], $pdf);
        if ($found === null) {
            return null;
        }
        $now = $gmail->get($found['id'], 'full');
        $edited = $now === null || ! $this->asMade($now['message'], $invoice, $row, $plan['subject']);

        return ['id' => $found['id'], 'message_id' => $now['message']['id'] ?? $found['message_id'], 'thread_id' => $found['thread_id'],
            'to' => $edited ? (self::addressIn($now['message']['headers']['to'] ?? null) ?? $plan['to']) : $plan['to'],
            'subject' => $edited ? (string) ($now['message']['headers']['subject'] ?? $plan['subject']) : $plan['subject'],
            'adopted' => true, 'edited' => $edited, 'new_email' => $plan['thread'] === null];
    }

    /**
     * Whether a sent message (format full) went To, Cc or Bcc (your own copy keeps it) the client: one of the invoice's
     * addresses (every one, not only
     * the chips), an address at one of their domains or one known for the client (ClientDomains; never free mail or
     * yours), or, when Expend knows no address or domain for them at all, anyone who isn't you. Worked out once, on the
     * first message asked about.
     *
     * @return callable(array): bool
     */
    private function toClient(Invoice $invoice): callable
    {
        $known = null;

        return function (array $message) use ($invoice, &$known): bool {
            if ($known === null) {
                $own = Opportunities::ownAddresses();
                $addresses = array_map('strtolower', $this->everyAddress($invoice));
                $client = ClientDomains::forClient(IncomeClient::ofInvoice($invoice));
                $domains = collect($addresses)->map(fn (string $a) => ClientDomains::domainOf($a))->filter()
                    ->reject(fn (string $d) => ClientDomains::freeMail($d) || collect(array_keys($own))->contains(fn ($a) => ClientDomains::domainOf($a) === $d))
                    ->merge($client['domains'])->unique()->values()->all();
                $known = ['addresses' => array_values(array_unique([...$addresses, ...$client['addresses']])), 'domains' => $domains, 'own' => $own];
            }
            preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', ($message['headers']['to'] ?? '').' '.($message['headers']['cc'] ?? '').' '.($message['headers']['bcc'] ?? ''), $m);
            $to = array_values(array_unique(array_map('strtolower', $m[0])));
            if ($known['addresses'] === [] && $known['domains'] === []) {
                return collect($to)->contains(fn (string $a) => ! isset($known['own'][$a]));
            }

            return collect($to)->contains(fn (string $a) => in_array($a, $known['addresses'], true) || in_array(ClientDomains::domainOf($a), $known['domains'], true));
        };
    }

    /**
     * Whether a draft (format full) is exactly as Expend writes it for this row: its words, To (or none), subject and
     * PDF, and no Cc. Anything else is yours: Expend never deletes it, sends it in one tap, or calls it its own.
     */
    private function asMade(array $message, Invoice $invoice, InvoiceEmail $row, string $subject): bool
    {
        $norm = fn (?string $text) => trim((string) preg_replace("/[ \t]*\r?\n/", "\n", (string) $text));
        $to = strtolower((string) (self::addressIn($message['headers']['to'] ?? null) ?? ''));

        return $norm($message['text'] ?? null) === $norm(self::words($invoice, $row))
            && $to === strtolower((string) $row->to_address)
            && trim((string) ($message['headers']['subject'] ?? '')) === trim($subject)
            && ! isset($message['headers']['cc'])
            && GmailDrafts::carries($message, $invoice->number.'.pdf');
    }

    /**
     * The words Expend writes in this row's draft: the invoice's email, or the reminder for its stage with the
     * late-payment charges frozen on the row (so a draft made yesterday reads as made today too).
     */
    private static function words(Invoice $invoice, InvoiceEmail $row): string
    {
        return $row->kind === 'reminder' ? ChaseLadder::text($invoice, (int) $row->stage, null, LateCharges::fromRow($row)) : self::text($invoice);
    }

    /**
     * Record a try's draft on its row (drafted), under the invoice's lock. A row that moved on meanwhile, or an invoice
     * sent, voided or (for a reminder) paid or reminded another way meanwhile, leaves the row as it is: the draft just
     * made is taken out of Gmail, so it can't be sent too (one you edited is left, with a note).
     */
    private function record(Invoice $invoice, InvoiceEmail $claim, array $made, string $kind): InvoiceEmail
    {
        [$row, $stale] = DB::transaction(function () use ($invoice, $claim, $made, $kind) {
            AuditLog::lockHead();
            $fresh = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $row = InvoiceEmail::query()->lockForUpdate()->findOrFail($claim->id);
            if ($row->status !== 'pending') {
                return [$row, $row->gmail_draft_id !== $made['id']];
            }
            $over = $kind === 'invoice'
                ? ($fresh->status !== 'issued' ? 'It was voided' : ($fresh->sent_at !== null ? 'Sent another way' : null))
                : $this->reminderOver($fresh, $row);
            if ($over !== null) {
                $row->forceFill(['status' => 'replaced', 'error' => Str::limit($over, 240)])->save();

                return [$row, true];
            }
            $row->forceFill([
                'status' => 'drafted', 'gmail_draft_id' => $made['id'],
                // One you changed in Gmail before it was recorded is never taken for Expend's own as made.
                'draft_message_id' => $made['edited'] ? null : $made['message_id'], 'current_message_id' => $made['message_id'],
                'gmail_thread_id' => $made['thread_id'], 'to_address' => $made['to'], 'subject' => Str::limit($made['subject'], 245), 'drafted_at' => now(),
                'checked_at' => now(), 'error' => $made['edited'] ? 'You changed it in Gmail: send it from there.' : null,
            ])->save();
            AuditLog::record($kind === 'invoice' ? 'invoice.gmail_drafted' : 'invoice.reminder_drafted', $fresh, null, array_filter([
                'number' => $fresh->number, 'to' => $made['to'], 'subject' => $row->subject, 'thread' => $made['thread_id'], 'new_email' => $made['new_email'] ? true : null,
                'draft' => $made['id'], 'adopted' => $made['adopted'] ? true : null, 'edited' => $made['edited'] ? true : null, 'stage' => $row->stage,
            ], fn ($v) => $v !== null));

            return [$row, false];
        });
        if ($stale && ! $made['edited']) {
            // Sent, voided or paid another way while Gmail was making it: Expend's own draft mustn't be left to be sent.
            $this->gmail()->delete($made['id']);
        } elseif ($stale) {
            $row->forceFill(['error' => Str::limit('You changed its Gmail draft: delete it there so it isn’t sent twice.', 240)])->save();
        }

        return $row;
    }

    /**
     * Why a reminder waiting to go in Gmail shouldn't any more: the invoice paid, closed, voided or not overdue (as
     * ChaseLadder holds it), or a reminder sent another way since it was asked for. Null when it still should.
     */
    private function reminderOver(Invoice $fresh, InvoiceEmail $row): ?string
    {
        if ($fresh->reminded_at !== null && $row->created_at !== null && $fresh->reminded_at->gt($row->created_at)) {
            return 'A reminder for invoice '.$fresh->number.' was sent another way since.';
        }

        return app(ChaseLadder::class)->hold($fresh, false);
    }

    /**
     * After a try was retired (sent another way, or no longer wanted) with Gmail not having said whether it made the
     * draft: that draft, when it's there, is taken out if it's Expend's own as made, else left with a note on the row
     * (delete it so it isn't sent twice). Never throws: Gmail not answering leaves a note.
     *
     * @return string a note for a message ('' when there was nothing to do)
     */
    public function clearStray(Invoice $invoice, InvoiceEmail $row): string
    {
        if (! self::canUse() || $row->route !== 'gmail' || $row->gmail_draft_id !== null) {
            return '';
        }
        try {
            $found = $this->whileYouWait()->locate($invoice, $row);
            if ($found === null || isset($found['sent'])) {
                return '';
            }
            if (! $found['edited']) {
                $this->gmail()->delete($found['id']);
                DB::transaction(function () use ($invoice, $row, $found) {
                    AuditLog::lockHead();
                    $fresh = Invoice::query()->lockForUpdate()->find($invoice->id);
                    if ($fresh) {
                        AuditLog::record('invoice.gmail_draft_removed', $fresh, null, ['number' => $fresh->number, 'kind' => $row->kind, 'draft' => $found['id']],
                            'An earlier try’s draft, no longer wanted', 'system');
                    }
                });

                return '';
            }
            $note = 'An earlier try’s draft of it is in your Gmail drafts, changed by you: delete it there so it isn’t sent twice.';
        } catch (Throwable $e) {
            if (! self::transient($e) && ! self::isBlind($e)) {
                report($e);
            }

            // Looked for again by the next try, or the next press (stray()).
            return 'If an earlier try put it in your Gmail drafts, delete it there so it isn’t sent twice.';
        }
        $row->forceFill(['error' => Str::limit($note, 240)])->save();

        return $note;
    }

    /**
     * What a try with no draft recorded (stray()) left in Gmail, looked at before the invoice goes another way: 'sent'
     * when you sent its draft from Gmail (recorded now, so it isn't sent again), 'draft' when its draft is there, null
     * when there's nothing. Throws when Gmail can't be read.
     */
    public function settleStray(Invoice $invoice, InvoiceEmail $row): ?string
    {
        $found = $this->locate($invoice, $row);
        if ($found !== null && isset($found['sent'])) {
            $this->recordSent($row, $found['sent'], 'system', 'Sent from your Gmail');

            return 'sent';
        }

        return $found === null ? null : 'draft';
    }

    /**
     * A try still waiting to put the invoice in Gmail, retired because it went another way (under the invoice's lock).
     * The caller then clears what it may have left in Gmail (clearStray), after the commit.
     */
    public static function retirePending(Invoice $fresh): ?InvoiceEmail
    {
        $pending = InvoiceEmail::query()->where('invoice_id', $fresh->id)->where('kind', 'invoice')->where('status', 'pending')->latest('id')->first();
        $pending?->forceFill(['status' => 'replaced', 'error' => 'Sent another way'])->save();

        return $pending;
    }

    /**
     * The latest try that may have left a draft in Gmail without Expend knowing (Gmail made it without answering): a
     * Gmail row with no draft recorded that was waiting, failed or was replaced. Null when the latest row isn't one.
     */
    public static function stray(Invoice $invoice, string $kind = 'invoice'): ?InvoiceEmail
    {
        $latest = InvoiceEmail::query()->where('invoice_id', $invoice->id)->where('kind', $kind)->where('route', 'gmail')->latest('id')->first();

        return $latest !== null && $latest->gmail_draft_id === null && in_array($latest->status, ['pending', 'failed', 'replaced'], true) ? $latest : null;
    }

    /**
     * The message a draft replies to: for a reminder, the invoice as it was sent from Gmail (in the same conversation),
     * else the conversation's newest message that isn't a draft.
     */
    private function replyTo(Invoice $invoice, InvoiceEmail $row, array $messages): ?array
    {
        $real = array_values(array_filter($messages, fn (array $m) => ! in_array('DRAFT', $m['labels'], true)));
        if ($row->kind === 'reminder') {
            $sent = InvoiceEmail::query()->where('invoice_id', $invoice->id)->where('kind', 'invoice')->where('status', 'sent')->whereNotNull('gmail_message_id')->latest('id')->value('gmail_message_id');
            foreach ($real as $m) {
                if ($sent !== null && $m['id'] === $sent) {
                    return $m;
                }
            }
        }

        return $real === [] ? null : $real[count($real) - 1];
    }

    /** "Re: <their subject>", never "Re: Re:". */
    public static function re(string $subject): string
    {
        $subject = trim($subject);

        return preg_match('/^re\s*:/i', $subject) === 1 ? $subject : 'Re: '.$subject;
    }

    /** A new email's subject: "Invoice INV-0042 · Arena load-in · PO 4471" (a reminder's starts "Reminder: invoice"). */
    public static function subjectFor(Invoice $invoice, string $kind = 'invoice'): string
    {
        $job = $invoice->work_job_id ? WorkJob::query()->find($invoice->work_job_id) : null;

        return implode(' · ', array_filter([
            ($kind === 'reminder' ? 'Reminder: invoice ' : 'Invoice ').$invoice->number,
            $job ? self::clean((string) $job->title) : null,
            $invoice->po_number ? self::po((string) $invoice->po_number) : null,
        ], fn ($p) => $p !== null && $p !== ''));
    }

    /** The draft's X-Expend-Ref: "42/invoice/7531ebc0" (a reminder's kind carries its stage: "reminder2"). */
    public static function ref(Invoice $invoice, string $kind, ?int $stage = null): string
    {
        return $invoice->id.'/'.($kind === 'reminder' ? 'reminder'.(int) $stage : 'invoice').'/'.substr((string) $invoice->pdf_sha256, 0, 8);
    }

    /**
     * The invoice email's words. It stands on its own (the client's mail program may not show the conversation): the
     * invoice and PO numbers, the job and its dates, the amount and due date, the travel and expenses at cost by kind,
     * and that the bank details are on the invoice. No card digits, references or postcodes: only kinds and totals.
     */
    public static function text(Invoice $invoice): string
    {
        $currency = InvoicePayments::currencyOf($invoice);
        $paras = ['Hello,', 'Please find attached invoice '.$invoice->number.self::about($invoice).'.',
            'The amount is '.Money::format((int) $invoice->total_minor, $currency, false).($invoice->due_date ? ', due by '.$invoice->due_date->format('j F Y') : '').'.'];
        $costs = self::costsByKind($invoice);
        if ($costs !== []) {
            $paras[] = 'It includes travel and expenses at cost: '.implode(', ', array_map(fn ($label, $minor) => $label.' '.Money::format($minor, $currency, false), array_keys($costs), $costs))
                .'. Receipts are available if you need them.';
        }
        if (trim((string) Setting::get('business_bank_details')) !== '') {
            $paras[] = 'My bank details are on the invoice.';
        }
        $paras[] = 'Many thanks,'."\n".trim((string) Setting::get('business_name'));

        return implode("\n\n", $paras)."\n";
    }

    /** " for Arena load-in, 3–4 Jun 2026 (PO 4471)": the job and its dates, and the PO, when there are. */
    public static function about(Invoice $invoice): string
    {
        $job = $invoice->work_job_id ? WorkJob::query()->with('days')->find($invoice->work_job_id) : null;
        $title = $job ? self::clean((string) $job->title) : '';

        return ($title !== '' ? ' for '.$title.', '.CostWords::dates($job) : '')
            .($invoice->po_number ? ' ('.self::po((string) $invoice->po_number).')' : '');
    }

    /**
     * The ticked travel and expense lines' totals by kind ("train" => 4500, "mileage" => 6413), from how each line was
     * made (its source and the kind its words start with), never from a payment's own text.
     *
     * @return array<string, int>
     */
    private static function costsByKind(Invoice $invoice): array
    {
        $labels = collect(CostClass::LABELS)->except(['travel_fee', 'travel_days'])->sortByDesc(fn ($l) => mb_strlen($l));
        $out = [];
        foreach ($invoice->lines()->whereIn('source', ['cost', 'mileage'])->get() as $line) {
            if ($line->source === 'mileage') {
                $label = 'mileage';
            } else {
                $words = (string) preg_replace('/^Refund:\s*/', '', (string) $line->description);
                $class = $line->own_text ? null : $labels->search(fn (string $l) => preg_match('/^'.preg_quote($l, '/').'(?=[:\s(]|$)/u', $words) === 1);
                $label = $class === null || $class === false || $class === 'other' ? 'other expenses' : mb_strtolower(CostClass::label($class));
            }
            $out[$label] = ($out[$label] ?? 0) + (int) $line->amount_minor;
        }

        return array_filter($out, fn (int $minor) => $minor > 0);
    }

    /** "PO 4471", whether the number was stored with its "PO" or without. */
    private static function po(string $number): string
    {
        $number = self::clean($number);

        return preg_match('/^P\.?O\b/i', $number) === 1 ? $number : 'PO '.$number;
    }

    /** Free text for an email: no postcodes and no long runs of digits (a card number, a booking or bank reference). */
    private static function clean(string $text): string
    {
        $text = (string) preg_replace('/\b[A-Z]{1,2}\d[A-Z\d]?\s*\d[A-Z]{2}\b/i', '', $text);
        $text = (string) preg_replace('/\d[\d\s-]{5,}\d/', '', $text);

        return trim((string) preg_replace('/\s{2,}/', ' ', $text), " \t\n\r\0\x0B,-·");
    }

    /**
     * The message that sent a draft that's gone: in its conversation, sent after the draft was made, carrying the
     * invoice's PDF. Null when there's none (deleted unsent, or the PDF was taken off: then you're asked).
     */
    private function sentMessage(InvoiceEmail $row, Invoice $invoice): ?array
    {
        $pdf = $invoice->number.'.pdf';
        $after = ($row->drafted_at?->timestamp ?? 0) - 60;
        $gmail = $this->gmail();

        // In its conversation, carrying the PDF; else anywhere in your sent mail (Gmail files a reply whose subject you
        // changed in a new conversation): there, a reminder only with its own X-Expend-Ref (the invoice carries the PDF too).
        // In the conversation a reminder is one with its own X-Expend-Ref, one with the reminder's own subject (Gmail drops
        // the X-Expend-Ref when you edit the draft, so the reminder you sent on to someone new still counts) or one sent
        // to the client (toClient): the invoice you forwarded there to your accountant ("Fwd: …") isn't the reminder.
        $skip = self::recorded($row);
        $ref = $row->kind === 'reminder' ? self::ref($invoice, 'reminder', $row->stage) : null;
        $toClient = $this->toClient($invoice);
        $subject = Str::lower(trim((string) $row->subject));
        $accept = $ref !== null ? fn (array $m) => ($m['headers'][strtolower(GmailDrafts::REF_HEADER)] ?? null) === $ref
            || ($subject !== '' && Str::lower(Str::limit(trim((string) ($m['headers']['subject'] ?? '')), 245)) === $subject)
            || $toClient($m) : null;

        return $gmail->findSent($row->gmail_thread_id, $pdf, null, $after, null, false, $skip, $accept)
            ?? $gmail->findSent(null, $pdf, $ref, $after, null, true, $skip);
    }

    /**
     * The sends already recorded on the invoice's other emails (Gmail ids and Message-IDs): never taken for this row's.
     *
     * @return list<string>
     */
    private static function recorded(InvoiceEmail $row): array
    {
        return InvoiceEmail::query()->where('invoice_id', $row->invoice_id)->whereKeyNot($row->id)->where('status', 'sent')
            ->get(['gmail_message_id', 'rfc_message_id'])
            ->flatMap(fn (InvoiceEmail $r) => [(string) $r->gmail_message_id, (string) $r->rfc_message_id])->filter()->unique()->values()->all();
    }

    /**
     * Record a send: the row as sent, and on the invoice when and to whom (its Message-ID too, when it has none yet),
     * or for a reminder when it was chased. Audited as invoice.sent (or reminder_sent) by the actor.
     *
     * @return string|null the address it went to
     */
    private function recordSent(InvoiceEmail $row, array $message, string $actor, ?string $reason = null): ?string
    {
        return DB::transaction(function () use ($row, $message, $actor, $reason) {
            AuditLog::lockHead();
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($row->invoice_id);
            $fresh = InvoiceEmail::query()->lockForUpdate()->findOrFail($row->id);
            if ($fresh->status === 'sent') {
                return $fresh->to_address;
            }
            $to = self::addressIn($message['headers']['to'] ?? null) ?? $fresh->to_address;
            $rfc = GmailDrafts::ids($message['headers']['message-id'] ?? null)[0] ?? null;
            $at = CarbonImmutable::createFromTimestamp(($message['at'] ?? 0) ?: now()->timestamp)->setTimezone(config('app.timezone'));
            $fresh->forceFill([
                'status' => 'sent', 'gmail_message_id' => $message['id'], 'rfc_message_id' => $rfc !== null ? Str::limit($rfc, 185, '') : null,
                'gmail_thread_id' => $message['thread_id'] ?? $fresh->gmail_thread_id, 'to_address' => $to, 'sent_at' => $at, 'checked_at' => now(), 'error' => null,
            ])->save();
            if ($fresh->kind === 'invoice') {
                $invoice->forceFill(['sent_at' => $at, 'sent_to' => $to] + ($invoice->message_id === null && $rfc !== null ? ['message_id' => $rfc] : []))->save();
            } else {
                // A reminder found late (sent from Gmail before a later one) never moves the last reminder back.
                $last = $invoice->reminded_at !== null && $invoice->reminded_at->gt($at) ? $invoice->reminded_at : $at;
                $invoice->forceFill(['reminded_at' => $last, 'reminder_count' => (int) $invoice->reminder_count + 1])->save();
            }
            AuditLog::record($fresh->kind === 'invoice' ? 'invoice.sent' : 'invoice.reminder_sent', $invoice, null,
                array_filter(['to' => $to, 'number' => $invoice->number, 'message_id' => $rfc, 'route' => 'gmail'], fn ($v) => $v !== null), $reason, $actor);
            $row->setRawAttributes($fresh->getAttributes(), true);

            return $to;
        });
    }

    /** What happened to a draft that's gone, after checking it: for a refusal. */
    private function gone(InvoiceEmail $row): string
    {
        $outcome = $this->check($row);
        $number = (string) Invoice::query()->whereKey($row->invoice_id)->value('number');

        return $outcome === 'sent'
            ? ($row->kind === 'reminder' ? 'The reminder for ' : 'Invoice ').$number.' was already sent from your Gmail.'
            : 'The Gmail draft for '.$number.' was deleted without being sent.';
    }

    /**
     * Addresses earlier invoices to this client were sent to (its merged duplicates included; with no client, invoices
     * billed to the same name), and for a reminder this invoice's own.
     *
     * @return list<string>
     */
    private function usedAddresses(Invoice $invoice, bool $withItself): array
    {
        $client = IncomeClient::ofInvoice($invoice);
        $query = Invoice::query()->whereNotNull('sent_to')->whereIn('status', ['issued', 'paid', 'void'])
            ->when(! $withItself, fn ($q) => $q->whereKeyNot($invoice->id));
        if ($client !== null) {
            $ids = ClientIds::withMerged($client);
            $query->where(fn ($q) => $q->whereIn('client_id', $ids)
                ->orWhere(fn ($q) => $q->whereNull('client_id')->whereIn('work_job_id', WorkJob::query()->whereIn('client_id', $ids)->select('id'))));
            $sent = $query->pluck('sent_to');
        } else {
            $key = JobCreator::clientKey($invoice->bill_to_name);
            if ($key === '') {
                return [];
            }
            $sent = $query->whereNull('client_id')->get(['id', 'bill_to_name', 'sent_to'])
                ->filter(fn (Invoice $i) => JobCreator::clientKey($i->bill_to_name) === $key)->pluck('sent_to');
        }

        return $sent->map(fn ($a) => self::addressIn($a))->filter()->unique()->values()->all();
    }

    /** The email address in a header or field ("Acme <a@b.example>" gives a@b.example). */
    private static function addressIn(?string $value): ?string
    {
        return preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', (string) $value, $m) === 1 ? $m[0] : null;
    }

    /** A typed address: one, valid; '' is "no address" when allowed (you add it in Gmail). */
    private static function address(string $value, bool $allowNone): ?string
    {
        $value = trim($value);
        if ($value === '' && $allowNone) {
            return null;
        }
        if (! filter_var($value, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('That email address doesn’t look right. Send to one address at a time, like accounts@client.co.uk.');
        }

        return $value;
    }

    /** A conversation chosen on the sheet, checked before anything is issued: null, 'new', or a Gmail conversation id. */
    private static function assertThread(?string $thread): void
    {
        if (is_string($thread) && $thread !== '' && $thread !== 'new') {
            self::threadId($thread);
        }
    }

    private static function threadId(string $thread): string
    {
        if (preg_match('/^[A-Za-z0-9]{1,64}$/', $thread) !== 1) {
            throw new InvalidArgumentException('That isn’t a Gmail conversation.');
        }

        return $thread;
    }

    /**
     * "Expend can't see your Gmail" from now (or since it began): why, and whether you were told (kept). The invoice
     * checks, Google ending the connection (Google\GoogleAuth) and the hourly Gmail check set it.
     */
    public static function markBlind(string $why): void
    {
        $was = self::cantSee();
        Setting::put(self::BLIND_SETTING, ['since' => $was['since'] ?? now()->toIso8601String(), 'why' => Str::limit($why, 200), 'told' => (bool) ($was['told'] ?? false)]);
    }

    /**
     * Why "can't see Gmail" is set when an invoice waits in drafts Expend can't check (checkAll): Gmail Health words a
     * connection that reads Gmail fine but can't see its drafts apart from one that can't see Gmail at all.
     */
    public const CANT_WRITE_DRAFTS = 'Gmail isn’t connected, or Expend can’t write drafts there';

    /**
     * Whether an invoice (or reminder) is waiting in Gmail drafts that Expend can't check: Gmail isn't connected, or the
     * connection may only read (checkAll() then keeps "can't see Gmail" for it). Reading Gmail working says nothing about
     * those drafts, so the hourly check doesn't clear "can't see Gmail" while this is so.
     */
    public static function draftsUnchecked(): bool
    {
        return ! self::canUse() && InvoiceEmail::query()->open()->exists();
    }

    /** Gmail answered again: "can't see" ends, and a new episode tells you again. */
    public static function clearBlind(): void
    {
        if (Setting::get(self::BLIND_SETTING) !== null) {
            Setting::put(self::BLIND_SETTING, null);
        }
    }

    /** A failure in words for "can't see Gmail" ("Gmail didn't answer", "Gmail said: …"). */
    public static function why(Throwable $e): string
    {
        return $e instanceof ConnectionException ? 'Gmail didn’t answer' : (Str::limit(trim((string) preg_replace('/\s+/', ' ', $e->getMessage())), 200) ?: class_basename($e));
    }

    private function gmail(): GmailDrafts
    {
        return new GmailDrafts($this->timeout);
    }
}
