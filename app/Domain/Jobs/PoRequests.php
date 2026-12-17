<?php

namespace App\Domain\Jobs;

use App\Domain\Audit\AuditLog;
use App\Domain\Gmail\GmailClient;
use App\Domain\Gmail\GmailDrafts;
use App\Domain\Google\GoogleAuth;
use App\Domain\Invoices\BookingThread;
use App\Domain\Invoices\InvoiceEmails;
use App\Models\PoRequest;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * The PO request as Expend's own Gmail draft (Stage M, M10): a short request to the one person found to ask, in the
 * enquiry's conversation as a reply when there is one, else a new email. Expend never sends it: you check it and press
 * Send in Gmail. Each check notices whether you sent it (sent) or deleted it (deleted); a reply in its conversation is
 * kept (MailSieve reason po_request) and gathered for the job like any PO email.
 *
 * A draft made while Gmail didn't answer stays "pending": the next check (or press) finds it by its X-Expend-Ref and
 * adopts it, so there's never a second draft.
 */
final class PoRequests
{
    /** The X-Expend-Ref the draft carries (GmailDrafts::REF_HEADER). */
    public const REF = 'job%d/po_request';

    /** A request still in your drafts, or being put there. */
    public const OPEN = ['pending', 'drafted'];

    /** How long a request Gmail didn't answer for is looked for before it's taken as never made. */
    private const PENDING_MINUTES = 15;

    public const NO_GMAIL = 'Press '.GoogleAuth::BUTTON.' in Settings › Integrations and allow Expend to write drafts to put the request there. Or use “Email it yourself”.';

    public const NO_CONTACT = 'No one found to ask: add the client’s email on the client, or link the PO email to the job.';

    public function __construct(private Opportunities $opportunities) {}

    public static function ref(int $jobId): string
    {
        return sprintf(self::REF, $jobId);
    }

    /** The request open for a job (in your drafts, or being put there), if any. */
    public static function open(int $jobId): ?PoRequest
    {
        return PoRequest::query()->where('work_job_id', $jobId)->whereIn('status', self::OPEN)->latest('id')->first();
    }

    /** The newest request for a job, any status. */
    public static function latest(int $jobId): ?PoRequest
    {
        return PoRequest::query()->where('work_job_id', $jobId)->latest('id')->first();
    }

    /** Gmail's page for the request, in the account Expend reads: its conversation, or your drafts. */
    public static function link(?PoRequest $row): string
    {
        return GmailClient::webLink($row?->gmail_thread_id ? (string) $row->gmail_thread_id : null);
    }

    /**
     * A request as the job page and the PO list show it.
     *
     * @return array{status:string, drafted_at:?string, sent_at:?string, link:string}|null
     */
    public static function present(?PoRequest $row): ?array
    {
        return $row === null ? null : [
            'status' => $row->status, 'drafted_at' => $row->drafted_at?->toIso8601String(), 'sent_at' => $row->sent_at?->toIso8601String(), 'link' => self::link($row),
        ];
    }

    /** "3 Dec", in London. */
    public static function day(?\DateTimeInterface $at): string
    {
        return $at === null ? '' : CarbonImmutable::instance($at)->setTimezone('Europe/London')->format('j M');
    }

    /** The contact's first address hashed short: a press bound to it is refused once the contact changes. */
    public static function contactHash(?string $email): ?string
    {
        return $email ? substr(sha1(mb_strtolower(trim($email))), 0, 8) : null;
    }

    /** Who'd be asked for this job's PO: its poChase item (null when no PO is missing). */
    public function item(WorkJob $job): ?array
    {
        return $this->opportunities->poChase(null, 365, [$job->id])[0] ?? null;
    }

    /**
     * A short request for the PO: the subject and words of a new email, and a mailto link for your own mail app.
     *
     * @return array{dates_text: string, request: ?array{to: string, subject: string, body: string, mailto: string}}
     */
    public static function request(array $item, string $signOff = ''): array
    {
        $dates = self::datesText($item['starts_on'], $item['ends_on']);
        $email = $item['contact']['email'] ?? null;
        if (! $email) {
            return ['dates_text' => $dates, 'request' => null];
        }
        $first = trim(explode(' ', trim((string) ($item['contact']['name'] ?? '')))[0] ?? '');
        $subject = 'PO for '.$item['title'].' ('.$dates.')';
        $body = ($first !== '' ? "Hi {$first},\n\n" : "Hi,\n\n")
            .'Could you send the PO for '.$item['title'].' on '.$dates."?\n\nThanks".($signOff !== '' ? ",\n".$signOff : '');

        return ['dates_text' => $dates, 'request' => [
            'to' => $email, 'subject' => $subject, 'body' => $body,
            'mailto' => 'mailto:'.rawurlencode($email).'?subject='.rawurlencode($subject).'&body='.rawurlencode($body),
        ]];
    }

    /** "12 March 2026", "12 to 14 March 2026", "28 February to 2 March 2026". */
    public static function datesText(string $from, ?string $to): string
    {
        $a = CarbonImmutable::parse($from);
        $b = CarbonImmutable::parse($to ?? $from);
        if ($a->isSameDay($b)) {
            return $a->format('j F Y');
        }
        if ($a->year !== $b->year) {
            return $a->format('j F Y').' to '.$b->format('j F Y');
        }

        return ($a->month === $b->month ? $a->format('j') : $a->format('j F')).' to '.$b->format('j F Y');
    }

    /**
     * Put the request in your Gmail drafts (your press, on the job page or a to-do button). Never sends it.
     *
     * @return array{message:string, request:PoRequest}
     *
     * @throws InvalidArgumentException with the words to show when it can't
     */
    public function draft(WorkJob $job, ?string $signOff = null): array
    {
        if (! InvoiceEmails::canUse()) {
            throw new InvalidArgumentException(self::NO_GMAIL);
        }
        $item = $this->item($job);
        if ($item === null) {
            throw new InvalidArgumentException('This job has its PO, or doesn’t need one, so there’s nothing to ask for.');
        }
        $to = $item['contact']['email'] ?? null;
        if (! $to) {
            throw new InvalidArgumentException(self::NO_CONTACT);
        }
        $lock = Cache::lock('po-request:'.$job->id, 60);
        if (! $lock->get()) {
            throw new InvalidArgumentException('It’s being put in your Gmail drafts right now: look again in a minute.');
        }
        try {
            return $this->write($job, $item, $to, $signOff ?? self::signOff());
        } finally {
            $lock->release();
        }
    }

    private function write(WorkJob $job, array $item, string $to, string $signOff): array
    {
        $gmail = new GmailDrafts(InvoiceEmails::TIMEOUT);
        // One already open: still in your drafts (or found where a try Gmail didn't answer left it) → nothing new.
        if (($open = self::open($job->id)) !== null) {
            $status = $this->check($open, $gmail, true);
            if (in_array($status, self::OPEN, true)) {
                return ['message' => 'It’s already in your Gmail drafts.', 'request' => $open->fresh()];
            }
        }

        $thread = BookingThread::forJob($job, $to)['thread'] ?? null;
        $messages = $thread !== null ? $gmail->thread($thread, 'metadata') : null;
        if ($thread !== null && $messages === null) {
            $thread = null; // the conversation is gone: a new email
        }
        $real = array_values(array_filter($messages ?? [], fn (array $m) => ! in_array('DRAFT', $m['labels'], true)));
        $target = $real === [] ? null : $real[count($real) - 1];
        if ($target === null) {
            $thread = null;
        }
        $words = self::request($item, $signOff)['request'];
        $subject = $target !== null && trim((string) ($target['headers']['subject'] ?? '')) !== ''
            ? InvoiceEmails::re((string) $target['headers']['subject']) : $words['subject'];
        $references = $target === null ? [] : array_slice(array_values(array_unique([
            ...GmailDrafts::ids($target['headers']['references'] ?? null), ...GmailDrafts::ids($target['headers']['message-id'] ?? null),
        ])), -20);
        $raw = GmailDrafts::mime([
            'from' => (string) (Setting::get('gmail_account') ?: Setting::get('business_email')),
            'from_name' => (string) Setting::get('business_name'),
            'to' => $to,
            'subject' => $subject,
            'in_reply_to' => $target === null ? null : (GmailDrafts::ids($target['headers']['message-id'] ?? null)[0] ?? null),
            'references' => $references,
            'ref' => self::ref($job->id),
            'text' => $words['body'],
        ]);

        $row = PoRequest::query()->create(['work_job_id' => $job->id, 'to_address' => Str::limit($to, 250, ''), 'subject' => Str::limit($subject, 295, ''),
            'gmail_thread_id' => $thread, 'status' => 'pending']);
        try {
            $made = $gmail->create($raw, $thread);
        } catch (Throwable $e) {
            if (InvoiceEmails::transient($e)) {
                // Gmail may have made it without answering: the next check (or press) finds it, never a second one.
                return ['message' => 'Gmail didn’t answer in time. If it made the draft, Expend will find it in a few minutes; look in your Gmail drafts.', 'request' => $row];
            }
            $row->update(['status' => 'failed', 'error' => Str::limit(InvoiceEmails::why($e), 490)]);
            throw new InvalidArgumentException('It isn’t in your Gmail drafts: '.InvoiceEmails::reason(InvoiceEmails::why($e)).'.', 0, $e);
        }
        $this->drafted($row, $made, null);

        return ['message' => 'The request is in your Gmail drafts: check it and press Send there.', 'request' => $row->fresh()];
    }

    /**
     * Where a request is now (from the hourly check, or before a new press): pending → drafted when Gmail made it
     * (adopted), or failed once it's clearly never coming; drafted → still drafted, sent (you sent it from Gmail) or
     * deleted (you deleted it). Each change is audited as the system's.
     *
     * @return string the status now
     */
    public function check(PoRequest $row, ?GmailDrafts $gmail = null, bool $pressed = false): string
    {
        $gmail ??= new GmailDrafts;
        $ref = self::ref((int) $row->work_job_id);
        if ($row->status === 'pending') {
            $found = $gmail->findDraft($row->gmail_thread_id, $ref, (string) $row->subject);
            if ($found !== null) {
                $this->drafted($row, $found, 'system');

                return 'drafted';
            }
            if ($pressed || $row->created_at === null || $row->created_at->lt(now()->subMinutes(self::PENDING_MINUTES))) {
                $row->update(['status' => 'failed', 'error' => 'Gmail didn’t answer, and no draft was found', 'checked_at' => now()]);

                return 'failed';
            }
            $row->update(['checked_at' => now()]);

            return 'pending';
        }
        if ($row->status !== 'drafted' || ! $row->gmail_draft_id) {
            return (string) $row->status;
        }

        $draft = $gmail->get((string) $row->gmail_draft_id);
        if ($draft !== null) {
            $row->update(['draft_message_id' => $draft['message']['id'], 'checked_at' => now()]);

            return 'drafted';
        }

        // Gone from your drafts: sent from Gmail (in its conversation, carrying its ref or to its address), or deleted.
        $since = ($row->drafted_at?->timestamp ?? $row->created_at?->timestamp ?? 0) - 60;
        $to = mb_strtolower((string) $row->to_address);
        $sent = collect($row->gmail_thread_id ? ($gmail->thread((string) $row->gmail_thread_id, 'metadata') ?? []) : [])
            ->first(fn (array $m) => in_array('SENT', $m['labels'], true) && ! in_array('DRAFT', $m['labels'], true) && $m['at'] >= $since
                && (($m['headers'][strtolower(GmailDrafts::REF_HEADER)] ?? null) === $ref || ($to !== '' && str_contains(mb_strtolower($m['headers']['to'] ?? ''), $to))));
        $job = WorkJob::query()->find($row->work_job_id);
        if ($sent !== null) {
            $rfc = GmailDrafts::ids($sent['headers']['message-id'] ?? null)[0] ?? null;
            $row->update(['status' => 'sent', 'sent_at' => CarbonImmutable::createFromTimestamp($sent['at']), 'checked_at' => now(),
                'rfc_message_id' => $rfc !== null ? Str::limit($rfc, 250, '') : null, 'gmail_thread_id' => $sent['thread_id'] ?? $row->gmail_thread_id]);
            AuditLog::record('job.po_request_sent', $job ?? 'WorkJob', null, ['request' => $row->id, 'thread' => $row->gmail_thread_id], 'Sent from your Gmail', 'system', $job ? null : (int) $row->work_job_id);

            return 'sent';
        }
        $row->update(['status' => 'deleted', 'checked_at' => now()]);
        AuditLog::record('job.po_request_deleted', $job ?? 'WorkJob', null, ['request' => $row->id], 'Deleted from your drafts without being sent', 'system', $job ? null : (int) $row->work_job_id);

        return 'deleted';
    }

    /** Every open request, as the hourly check sees them. */
    public function checkAll(): int
    {
        $n = 0;
        $gmail = new GmailDrafts;
        foreach (PoRequest::query()->whereIn('status', self::OPEN)->orderBy('id')->get() as $row) {
            $this->check($row, $gmail);
            $n++;
        }

        return $n;
    }

    /** @param  array{id:string, message_id:string, thread_id:?string}  $made */
    private function drafted(PoRequest $row, array $made, ?string $actor): void
    {
        $row->update(['status' => 'drafted', 'gmail_draft_id' => $made['id'], 'draft_message_id' => $made['message_id'],
            'gmail_thread_id' => $made['thread_id'] ?? $row->gmail_thread_id, 'drafted_at' => now(), 'checked_at' => now(), 'error' => null]);
        $job = WorkJob::query()->find($row->work_job_id);
        AuditLog::record('job.po_request_drafted', $job ?? 'WorkJob', null, ['to' => $row->to_address, 'thread' => $row->gmail_thread_id, 'draft' => $made['id']],
            $actor === 'system' ? 'Found in your drafts after Gmail didn’t answer' : null, $actor, $job ? null : (int) $row->work_job_id);
    }

    /** The name the request is signed with: yours. */
    private static function signOff(): string
    {
        return trim((string) (auth()->user()?->name ?? User::query()->orderBy('id')->value('name') ?? ''));
    }
}
