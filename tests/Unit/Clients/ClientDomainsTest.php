<?php

namespace Tests\Unit\Clients;

use App\Domain\Clients\ClientDomains;
use App\Domain\Invoices\BookingThread;
use App\Domain\Jobs\Opportunities;
use App\Models\Client;
use App\Models\Document;
use App\Models\Invoice;
use App\Models\Opportunity;
use App\Models\Setting;
use App\Models\WorkJob;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Stage M tests 3b and 3c: a client's email domains, worked out in one place (ClientDomains) for the Gmail check, the
 * PO searches and the booking conversation.
 *  - forInvoice() returns exactly what BookingThread::domains() returned before it called it (pinned on these fixtures
 *    first, with the old private method);
 *  - a free-mail contact (anyone can have an address there) lands in addresses, never in domains; your own address and
 *    your own domain never count; a duplicate client merged into another counts as that one;
 *  - clientFor() names a client only when exactly one client has that domain;
 *  - Opportunities::poChase() keeps its own inline domain code in this stage: who it asks for three fixture jobs is
 *    pinned here, so a later switch to ClientDomains::forJob() must leave this test unchanged.
 */
class ClientDomainsTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private Client $acme;

    private Client $big;

    private WorkJob $arena;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::put('business_email', 'alex@alexsmith-sound.example.test');
        $this->acme = Client::query()->create(['name' => 'Acme Events', 'billing_email' => 'Acme Accounts <accounts@acme-events.example.test>']);
        Client::query()->create(['name' => 'ACME EVENTS LTD', 'billing_email' => 'ledger@acme-ltd.example.test', 'merged_into_id' => $this->acme->id]);
        $this->big = Client::query()->create(['name' => 'Big Prod Co', 'billing_email' => 'finance@bigprod.example.test']);
        Client::query()->create(['name' => 'Two Co', 'billing_email' => 'office@shared.example.test']);
        $three = Client::query()->create(['name' => 'Three Co']);

        $this->arena = WorkJob::query()->create(['title' => 'Arena load-in', 'client_id' => $this->acme->id, 'starts_on' => '2026-06-03', 'ends_on' => '2026-06-04']);
        $this->doc(['kind' => 'po', 'work_job_id' => $this->arena->id, 'email_from' => 'Acme Buyer <buyer@acme-events.example.test>']);
        $email = $this->doc(['kind' => 'email', 'work_job_id' => $this->arena->id, 'email_from' => 'Acme Purchasing <purchasing@acme-group.example.test>']);
        $this->doc(['kind' => 'unknown', 'parent_id' => $email->id, 'work_job_id' => $this->arena->id, 'email_from' => null, 'extraction' => ['po' => ['po_number' => '4471']]]);
        $this->doc(['kind' => 'po', 'work_job_id' => $this->arena->id, 'email_from' => 'Alex Smith <alex@alexsmith-sound.example.test>']); // you forwarded it
        $this->doc(['kind' => 'email', 'work_job_id' => $this->arena->id, 'email_from' => 'Hotel <stay@hotel.example.test>']); // not a PO
        Opportunity::query()->create(['status' => 'confirmed', 'title' => 'Arena load-in', 'work_job_id' => $this->arena->id, 'client_id' => $this->acme->id,
            'contact_email' => 'alex.smith.example.test@gmail.com', 'source' => 'gmail', 'found_by' => 'rules', 'evidence' => [], 'fingerprint' => 'o1']);
        Opportunity::query()->create(['status' => 'enquiry', 'title' => 'Big launch', 'client_id' => $this->big->id, 'contact_email' => 'producer@bigprod-live.example.test',
            'source' => 'gmail', 'found_by' => 'rules', 'evidence' => [], 'fingerprint' => 'o2']);
        Opportunity::query()->create(['status' => 'enquiry', 'title' => 'Three show', 'client_id' => $three->id, 'contact_email' => 'desk@shared.example.test',
            'source' => 'gmail', 'found_by' => 'rules', 'evidence' => [], 'fingerprint' => 'o3']);
        Opportunity::query()->create(['status' => 'enquiry', 'title' => 'Who knows', 'contact_email' => 'someone@nobody.example.test',
            'source' => 'gmail', 'found_by' => 'rules', 'evidence' => [], 'fingerprint' => 'o4']);
        $this->invoice = Invoice::query()->create(['status' => 'issued', 'number' => 'INV-0042', 'client_id' => $this->acme->id, 'work_job_id' => $this->arena->id,
            'currency' => 'GBP', 'total_minor' => 65000, 'bill_to_name' => 'Acme Events', 'bill_to_email' => 'invoices@acme-events.example.test']);
        Invoice::query()->create(['status' => 'issued', 'number' => 'INV-0043', 'client_id' => $this->big->id, 'currency' => 'GBP', 'total_minor' => 1000,
            'bill_to_name' => 'Big Prod Co', 'bill_to_email' => 'ap@bigprod-accounts.example.test']);
    }

    private function doc(array $fields): Document
    {
        $n = ++$this->n;

        return Document::query()->create($fields + ['source' => 'gmail', 'original_name' => "doc{$n}.eml", 'mime' => 'message/rfc822', 'sha256' => hash('sha256', 'doc'.$n),
            'stored_path' => 'x', 'received_at' => '2026-05-20 09:00:00']);
    }

    public function test_for_invoice_is_what_the_booking_conversation_used_before(): void
    {
        // Pinned: what BookingThread::domains() returned on these fixtures before it called ClientDomains (the
        // invoice's address, the client's, the job's PO senders and their emails' senders, the job's offers' contacts).
        $pinned = ['acme-events.example.test', 'alexsmith-sound.example.test', 'acme-group.example.test', 'gmail.com'];
        $old = (new ReflectionMethod(BookingThread::class, 'domains'))->invoke(app(BookingThread::class), $this->invoice, $this->arena);

        $this->assertSame($pinned, $old);
        $this->assertSame($pinned, ClientDomains::forInvoice($this->invoice));
        $this->assertSame($pinned, ClientDomains::forInvoice($this->invoice, $this->arena));
    }

    public function test_every_clients_domains_and_free_mail_addresses(): void
    {
        $all = ClientDomains::all();

        $this->assertEqualsCanonicalizing([
            'acme-events.example.test' => $this->acme->id, 'acme-ltd.example.test' => $this->acme->id, 'acme-group.example.test' => $this->acme->id,
            'bigprod.example.test' => $this->big->id, 'bigprod-live.example.test' => $this->big->id, 'bigprod-accounts.example.test' => $this->big->id,
            'shared.example.test' => null,
        ], $all['domains']);
        $this->assertSame(['alex.smith.example.test@gmail.com' => $this->acme->id], $all['addresses'], 'Free mail: the whole address, never the domain');
        $this->assertArrayNotHasKey('gmail.com', $all['domains']);
        $this->assertArrayNotHasKey('alexsmith-sound.example.test', $all['domains'], 'Your own domain never counts');
        $this->assertArrayNotHasKey('hotel.example.test', $all['domains'], 'Only PO senders among the job’s documents');
        $this->assertArrayNotHasKey('nobody.example.test', $all['domains'], 'An offer with no client');
    }

    public function test_a_jobs_domains_and_addresses(): void
    {
        $job = ClientDomains::forJob($this->arena);
        $this->assertSame(['acme-events.example.test', 'acme-group.example.test', 'acme-ltd.example.test'], $job['domains']);
        $this->assertSame(['alex.smith.example.test@gmail.com'], $job['addresses']);

        $loose = WorkJob::query()->create(['title' => 'No client yet', 'starts_on' => '2026-07-01', 'ends_on' => '2026-07-01']);
        $this->assertSame(['domains' => [], 'addresses' => []], ClientDomains::forJob($loose));
    }

    public function test_client_for_a_domain_only_when_one_client_has_it(): void
    {
        $this->assertSame($this->acme->id, ClientDomains::clientFor('acme-events.example.test'));
        $this->assertSame($this->acme->id, ClientDomains::clientFor('ACME-LTD.example.test'), 'A merged duplicate counts as the client it went into');
        $this->assertNull(ClientDomains::clientFor('shared.example.test'), 'Two clients have it');
        $this->assertNull(ClientDomains::clientFor('gmail.com'), 'Free mail is never one client’s');
        $this->assertNull(ClientDomains::clientFor('unknown.example.test'));
    }

    public function test_who_the_po_chase_asks_is_pinned(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-01 09:00:00'));
        $smith = Client::query()->create(['name' => 'Smith Productions']);
        $job = fn (string $title, string $from, string $to, array $f = []) => WorkJob::query()->create($f + ['title' => $title, 'starts_on' => $from, 'ends_on' => $to, 'client_id' => $this->acme->id]);

        $awards = $job('Acme Awards', '2026-03-20', '2026-03-21');
        Opportunity::query()->create(['status' => 'confirmed', 'title' => 'Acme Awards', 'work_job_id' => $awards->id, 'client_id' => $this->acme->id, 'contact_name' => 'Sam Jones',
            'contact_email' => 'sam@acme-events.example.test', 'source' => 'gmail', 'found_by' => 'rules', 'fingerprint' => 'a1',
            'evidence' => [['type' => 'document', 'id' => 1, 'field' => 'contact', 'value' => 'Sam Jones', 'quote' => 'From: Sam Jones <sam@acme-events.example.test>', 'verified' => true]]]);
        $gala = $job('Acme Gala', '2026-02-10', '2026-02-11');
        $this->doc(['kind' => 'job_invite', 'work_job_id' => $gala->id, 'email_from' => 'Crew Desk <crew@acme-events.example.test>', 'text' => "From: Crew Desk <crew@acme-events.example.test>\n\nCall sheet", 'received_at' => '2026-02-05']);
        $this->doc(['kind' => 'email', 'work_job_id' => $gala->id, 'email_from' => 'Jo Bloggs <jo@leeds-arena.example.test>', 'received_at' => '2026-02-01']);
        $launch = $job('Smith launch', '2026-02-28', '2026-03-02', ['client_id' => $smith->id]);
        Opportunity::query()->create(['status' => 'enquiry', 'title' => 'Smith other', 'client_id' => $smith->id, 'contact_email' => 'jo@smith.example.test', 'source' => 'email',
            'found_by' => 'rules', 'fingerprint' => 'b1', 'evidence' => [], 'last_seen_at' => '2026-01-10']);

        $asks = collect(app(Opportunities::class)->poChase(null, 60, [$awards->id, $gala->id, $launch->id]))
            ->mapWithKeys(fn ($c) => [$c['title'] => [$c['contact']['email'] ?? null, $c['contact']['from'] ?? null]])->all();

        $this->assertSame([
            'Acme Gala' => ['crew@acme-events.example.test', 'job_document'],
            'Smith launch' => ['jo@smith.example.test', 'client'],
            'Acme Awards' => ['sam@acme-events.example.test', 'opportunity'],
        ], $asks);
    }
}
