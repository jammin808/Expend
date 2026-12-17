<?php

namespace App\Domain\Clients;

use App\Domain\Jobs\Opportunities;
use App\Domain\Jobs\OpportunityRules;
use App\Domain\Jobs\PoStatus;
use App\Models\Client;
use App\Models\Document;
use App\Models\Invoice;
use App\Models\Opportunity;
use App\Models\WorkJob;

/**
 * Your clients' email domains, worked out in one place: for the hourly Gmail check (is this sender a client?), the PO
 * searches (from:(acme-events.example)), the booking conversation an invoice goes in, and a calendar organiser's client.
 *
 * Where they come from: each client's billing address, the addresses invoices were billed to, who sent the POs linked to
 * jobs (and the emails those came in), and the contacts of offers with a client. A free-mail domain (gmail.com and the
 * like: anyone can have an address there) never counts as a domain: the whole address counts instead. Your own addresses
 * and your own domain never count. A duplicate client merged into another counts as the one it went into.
 */
final class ClientDomains
{
    /**
     * Every domain and free-mail address, with the client it's from: a client id when exactly one client has it, null
     * when more than one does.
     *
     * @return array{domains: array<string, int|null>, addresses: array<string, int|null>}
     */
    public static function all(): array
    {
        $raw = self::raw();
        $one = fn (array $ids) => count($ids) === 1 ? (int) array_key_first($ids) : null;

        return ['domains' => array_map($one, $raw['domains']), 'addresses' => array_map($one, $raw['addresses'])];
    }

    /**
     * The job's client's domains and free-mail addresses (whoever else shares them), in order; none for a job with no
     * client.
     *
     * @return array{domains: list<string>, addresses: list<string>}
     */
    public static function forJob(WorkJob $job): array
    {
        return self::forClient(ClientIds::resolve($job->client_id !== null ? (int) $job->client_id : null));
    }

    /**
     * A client's domains and free-mail addresses (whoever else shares them), in order; none for no client.
     *
     * @return array{domains: list<string>, addresses: list<string>}
     */
    public static function forClient(?int $client): array
    {
        if ($client === null) {
            return ['domains' => [], 'addresses' => []];
        }
        $raw = self::raw();
        $theirs = function (array $map) use ($client): array {
            $keys = array_keys(array_filter($map, fn (array $ids) => isset($ids[$client])));
            sort($keys);

            return array_map('strval', $keys);
        };

        return ['domains' => $theirs($raw['domains']), 'addresses' => $theirs($raw['addresses'])];
    }

    /**
     * The domains an invoice's booking conversation is looked for by (BookingThread): the invoice's address, the
     * client's billing address, the job's PO emails' senders and the emails they came in, and the job's offers'
     * contacts, in that order. As it always was: free-mail and your own domains included.
     *
     * @return list<string>
     */
    public static function forInvoice(Invoice $invoice, ?WorkJob $job = null): array
    {
        $job ??= $invoice->work_job_id ? WorkJob::query()->find($invoice->work_job_id) : null;
        $client = $invoice->client_id ?? $job?->client_id;
        $addresses = collect([$invoice->bill_to_email, $client ? Client::query()->find(ClientIds::resolve((int) $client))?->billing_email : null]);
        if ($job !== null) {
            $pos = Document::query()->where('work_job_id', $job->id)->get()->filter(fn (Document $d) => PoStatus::isPo($d));
            $addresses = $addresses->merge($pos->pluck('email_from'))
                ->merge(Document::query()->whereIn('id', $pos->pluck('parent_id')->filter())->pluck('email_from'))
                ->merge(Opportunity::query()->where('work_job_id', $job->id)->pluck('contact_email'));
        }

        return $addresses->map(fn ($a) => self::domainOf($a))->filter()->unique()->values()->all();
    }

    /** The client a domain is from, only when exactly one client has it (never for free mail). */
    public static function clientFor(string $domain): ?int
    {
        return self::all()['domains'][mb_strtolower(trim($domain))] ?? null;
    }

    /** The domain of the address in a From or To header ("Acme Buyer <buyer@acme.example>"), lower case. */
    public static function domainOf(?string $address): ?string
    {
        return preg_match('/@([A-Z0-9.\-]+\.[A-Z]{2,})/i', (string) $address, $m) === 1 ? strtolower($m[1]) : null;
    }

    /** The address in a From or To header, lower case. */
    public static function addressOf(?string $from): ?string
    {
        return preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', (string) $from, $m) === 1 ? strtolower($m[0]) : null;
    }

    /** Whether a domain is free mail (anyone can have an address there). */
    public static function freeMail(?string $domain): bool
    {
        return $domain !== null && in_array(mb_strtolower($domain), OpportunityRules::FREE_MAIL, true);
    }

    /**
     * Every domain and free-mail address with the set of clients (as they are now, after merges) it came from.
     *
     * @return array{domains: array<string, array<int, true>>, addresses: array<string, array<int, true>>}
     */
    private static function raw(): array
    {
        /** @var list<array{0: ?string, 1: ?int}> $pairs an address as written, and the client it's from */
        $pairs = [];
        foreach (Client::query()->whereNotNull('billing_email')->get(['id', 'billing_email']) as $c) {
            $pairs[] = [$c->billing_email, (int) $c->id];
        }
        $jobClients = WorkJob::query()->whereNotNull('client_id')->pluck('client_id', 'id');
        foreach (Invoice::query()->whereNotNull('bill_to_email')->get(['bill_to_email', 'client_id', 'work_job_id']) as $i) {
            $pairs[] = [$i->bill_to_email, $i->client_id ?? ($i->work_job_id ? ($jobClients[$i->work_job_id] ?? null) : null)];
        }
        $pos = Document::query()->whereIn('work_job_id', $jobClients->keys()->all() ?: [0])
            ->where(fn ($q) => $q->where('kind', 'po')->orWhere('extraction', 'like', '%po_number%'))
            ->get(['id', 'kind', 'extraction', 'parent_id', 'work_job_id', 'email_from'])
            ->filter(fn (Document $d) => PoStatus::isPo($d));
        $parents = Document::query()->whereIn('id', $pos->pluck('parent_id')->filter()->unique()->values()->all() ?: [0])->pluck('email_from', 'id');
        foreach ($pos as $d) {
            $client = $jobClients[$d->work_job_id] ?? null;
            $pairs[] = [$d->email_from, $client];
            if ($d->parent_id !== null) {
                $pairs[] = [$parents[$d->parent_id] ?? null, $client];
            }
        }
        foreach (Opportunity::query()->whereNotNull('client_id')->whereNotNull('contact_email')->get(['client_id', 'contact_email']) as $o) {
            $pairs[] = [$o->contact_email, (int) $o->client_id];
        }

        $resolved = ClientIds::resolveMany(array_column($pairs, 1));
        $own = Opportunities::ownAddresses();
        $ownDomains = [];
        foreach (array_keys($own) as $address) {
            $domain = self::domainOf($address);
            if ($domain !== null && ! self::freeMail($domain)) {
                $ownDomains[$domain] = true;
            }
        }
        $out = ['domains' => [], 'addresses' => []];
        foreach ($pairs as [$from, $client]) {
            $email = self::addressOf($from);
            if ($email === null || $client === null || isset($own[$email])) {
                continue;
            }
            $client = $resolved[(int) $client] ?? (int) $client;
            $domain = (string) self::domainOf($email);
            if (self::freeMail($domain)) {
                $out['addresses'][$email][$client] = true;
            } elseif (! isset($ownDomains[$domain])) {
                $out['domains'][$domain][$client] = true;
            }
        }

        return $out;
    }
}
