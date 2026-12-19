<?php

namespace App\Domain\Invoices;

use App\Domain\Clients\ClientDomains;
use App\Domain\Clients\ClientIds;
use App\Domain\Gmail\GmailClient;
use App\Domain\Gmail\GmailLabeller;
use App\Domain\Jobs\Opportunities;
use App\Models\CalendarInvite;
use App\Models\Client;
use App\Models\Document;
use App\Models\GmailMessage;
use App\Models\Invoice;
use App\Models\Opportunity;
use App\Models\WorkJob;
use Throwable;

/**
 * Which Gmail conversation an invoice's email goes in: the booking's, so the client sees it beside their PO or their
 * offer of work. In order:
 *  1. the job's PO email's conversation (GmailLabeller::poMessages);
 *  2. the conversation the job's enquiry or offer came in (opportunities.thread_key);
 *  3. the conversations of invitations for the job's calendar entries (calendar_invites on the job), newest first;
 *  4. other conversations linked to the job (its emails Gmail found) from the client's own domains, newest first.
 * None of them: a new email. A client whose invoices go as a new email (invoice_route 'new'), or who pays without an
 * invoice from you ('none'), never gets a conversation. 'Use another conversation' on the issue sheet lists them all.
 *
 * Read only. Without $search only what Expend holds is used, so a page can list them without calling Gmail.
 */
final class BookingThread
{
    public function __construct(private GmailLabeller $labeller) {}

    /**
     * Most fitting first; how: po | enquiry | invite (with the entry's summary) | job.
     *
     * @return list<array{thread_id:string, how:string, subject:?string, from:?string, at:?string, summary?:string}>
     */
    public function candidates(Invoice $invoice, bool $search = false): array
    {
        $job = $invoice->work_job_id ? WorkJob::query()->find($invoice->work_job_id) : null;
        if ($job === null || in_array($this->route($invoice, $job), ['new', 'none'], true)) {
            return [];
        }
        $out = [];
        $add = function (?string $thread, string $how, array $extra = []) use (&$out) {
            if ($thread !== null && $thread !== '' && ! isset($out[$thread])) {
                $out[$thread] = ['thread_id' => $thread, 'how' => $how] + self::about($thread) + $extra;
            }
        };

        try {
            $po = $this->labeller->poMessages($job, $search && GmailClient::connected());
        } catch (Throwable $e) {
            report($e); // Gmail couldn't be searched: what Expend holds still counts
            $po = $this->labeller->poMessages($job, false);
        }
        $add($po['thread'], 'po');

        // The enquiry's conversations, found through its emails (its thread key is rarely a Gmail one).
        Opportunity::query()->where('work_job_id', $job->id)->orderByDesc('last_seen_at')->orderByDesc('id')->get()
            ->each(fn (Opportunity $o) => array_map(fn (string $thread) => $add($thread, 'enquiry'), Opportunities::gmailThreads($o)));

        // The invitations for the job's calendar entries (Calendar\InviteReader put them on it): their conversations.
        CalendarInvite::query()->where('work_job_id', $job->id)->whereNotNull('gmail_thread_id')
            ->orderByDesc('received_at')->orderByDesc('id')->get(['gmail_thread_id', 'summary'])
            ->each(fn (CalendarInvite $i) => $add($i->gmail_thread_id, 'invite', ['summary' => (string) $i->summary]));

        $domains = $this->domains($invoice, $job);
        if ($domains !== []) {
            GmailMessage::query()->join('documents', 'documents.id', '=', 'gmail_messages.document_id')
                ->where('documents.work_job_id', $job->id)->whereNotNull('gmail_messages.thread_id')
                ->orderByDesc('documents.received_at')->orderByDesc('gmail_messages.id')
                ->get(['gmail_messages.thread_id', 'documents.email_from'])
                ->filter(fn ($m) => in_array(self::domainOf($m->email_from), $domains, true))
                ->each(fn ($m) => $add($m->thread_id, 'job'));
        }

        return array_values($out);
    }

    /**
     * The conversation a job's PO request goes in (Jobs\PoRequests), from what Expend holds (no Gmail call): a
     * conversation of the job's enquiry or offer (found through its emails) with an email from $to in it; else the
     * newest email from $to that Expend kept and linked to the job; else none (a new email).
     *
     * @return array{thread:string, subject:?string}|null
     */
    public static function forJob(WorkJob $job, string $to): ?array
    {
        $to = mb_strtolower(trim($to));
        if ($to === '') {
            return null;
        }
        $from = fn (?string $header) => preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', (string) $header, $m) === 1 && mb_strtolower($m[0]) === $to;

        $threads = Opportunity::query()->where('work_job_id', $job->id)->orderByDesc('last_seen_at')->orderByDesc('id')->get()
            ->flatMap(fn (Opportunity $o) => Opportunities::gmailThreads($o))->unique()->values()->all();
        if ($threads !== []) {
            $hit = GmailMessage::query()->whereIn('thread_id', $threads)->whereNotNull('email_from')->orderByDesc('sent_at')->orderByDesc('id')
                ->get(['thread_id', 'email_from', 'subject'])->first(fn (GmailMessage $m) => $from($m->email_from));
            if ($hit !== null) {
                return ['thread' => (string) $hit->thread_id, 'subject' => $hit->subject];
            }
        }

        $hit = GmailMessage::query()->join('documents', 'documents.id', '=', 'gmail_messages.document_id')
            ->where('documents.work_job_id', $job->id)->whereNotNull('gmail_messages.thread_id')
            ->orderByDesc('gmail_messages.sent_at')->orderByDesc('gmail_messages.id')
            ->get(['gmail_messages.thread_id', 'gmail_messages.email_from', 'gmail_messages.subject'])
            ->first(fn ($m) => $from($m->email_from));

        return $hit === null ? null : ['thread' => (string) $hit->thread_id, 'subject' => $hit->subject];
    }

    /** How the invoice's client gets invoices: thread (the default), new or none. */
    public function route(Invoice $invoice, ?WorkJob $job = null): string
    {
        $id = $invoice->client_id ?? ($job ?? ($invoice->work_job_id ? WorkJob::query()->find($invoice->work_job_id) : null))?->client_id;
        $client = $id === null ? null : Client::query()->find(ClientIds::resolve((int) $id));

        return $client?->invoiceRoute() ?? 'thread';
    }

    /** The domain of the address in a From or To header ("Acme Buyer <buyer@acme.example>"), lower case. */
    public static function domainOf(?string $address): ?string
    {
        return ClientDomains::domainOf($address);
    }

    /**
     * The client's own email domains: the invoice's and the client's billing addresses, the job's PO emails' senders
     * and its offers' contacts (Clients\ClientDomains::forInvoice, so the two always agree).
     *
     * @return list<string>
     */
    private function domains(Invoice $invoice, WorkJob $job): array
    {
        return ClientDomains::forInvoice($invoice, $job);
    }

    /**
     * What Expend knows of a conversation: its newest email's subject, sender and date.
     *
     * @return array{subject:?string, from:?string, at:?string}
     */
    private static function about(string $thread): array
    {
        $doc = Document::query()->whereIn('id', GmailMessage::query()->where('thread_id', $thread)->whereNotNull('document_id')->pluck('document_id'))
            ->orderByDesc('received_at')->orderByDesc('id')->first();

        return ['subject' => $doc?->email_subject, 'from' => $doc?->email_from, 'at' => $doc?->received_at?->toIso8601String()];
    }
}
