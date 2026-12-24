<?php

namespace Tests\Feature;

use App\Console\Commands\IntelBackfill;
use App\Domain\Ai\AiClient;
use App\Domain\Charges\ChargeTermsWriter;
use App\Domain\Charges\CostUnits;
use App\Domain\Documents\DocumentIntake;
use App\Domain\Intel\Backfills\TravelPricesBackfill;
use App\Domain\Invoices\InvoiceDraftSync;
use App\Domain\Invoices\InvoiceService;
use App\Domain\Travel\TravelPrices;
use App\Domain\Travel\TravelReader;
use App\Domain\Verification\Verifier;
use App\Models\Account;
use App\Models\Allocation;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\ImportBatch;
use App\Models\InvoiceLine;
use App\Models\Setting;
use App\Models\TravelItem;
use App\Models\WorkJob;
use App\Support\UkTaxYear;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Charges\ChargeFixtures;
use Tests\Support\FakeAiClient;
use Tests\TestCase;

/**
 * Journey prices (Dec 2026). Trainline's booking data has no price, so its journeys showed on jobs as £0: the price is
 * now read from the email's own payment details ("Total amount: £3.50", or the order lines and fees added up), free and
 * grounded in the email's text, onto the order's first journey (the others are paid with it); refunds and changes
 * aren't prices. Journeys saved before are priced from their stored emails (ledger:travel-prices, the travel_prices
 * backfill). You can set a booking's price on a job's cost sheet: kept apart from the email's, never changed by a
 * later read, audited, followed by the job's draft invoice, with "Use the email's price" to go back.
 *
 * Made-up emails only (Alex Smith, *.example.test, made-up transaction IDs).
 */
class TravelPricesTest extends TestCase
{
    use ChargeFixtures;
    use RefreshDatabase;

    private FakeAiClient $ai;

    private int $mail = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->startCharges();
        $this->ai = new FakeAiClient;
        $this->app->instance(AiClient::class, $this->ai);
        Setting::put('anthropic_api_key', 'sk-ant-test');
        Setting::put('ai_extraction', 'on_demand');
        Http::fake(['api.postcodes.io/*' => Http::response(['error' => 'Invalid postcode'], 404)]);
    }

    protected function tearDown(): void
    {
        $this->stopCharges();
        parent::tearDown();
    }

    private function leg(string $departs, string $from = 'Leeds', string $to = 'York', string $ref = 'MP1001', string $status = 'Confirmed'): array
    {
        return ['@context' => 'http://schema.org', '@type' => 'TrainReservation', 'reservationNumber' => $ref,
            'reservationStatus' => 'http://schema.org/Reservation'.$status, 'underName' => ['name' => 'Alex Smith'],
            'reservationFor' => ['departureTime' => $departs, 'departureStation' => ['name' => $from], 'arrivalStation' => ['name' => $to]]];
    }

    /** The payment details as a Trainline-like email lays them out (a table: label and value in cells side by side). */
    private static function paymentHtml(string $tickets = '<tr><td>Adult - Evening Day Single</td><td>&pound;3.50</td></tr>', ?string $total = '£3.50',
        string $fee = '<tr><td>Booking Fee</td><td>No booking fee</td></tr>'): string
    {
        return '<table><tr><td>Need to change or refund your booking?</td></tr><tr><td>Manage booking</td></tr>'
            .'<tr><td>Some tickets are not changeable or refundable</td></tr></table>'
            .'<h2>Payment information</h2><table><tr><td>Transaction ID:</td><td>000000000001</td></tr>'
            .'<tr><td>Transaction Date:</td><td>1 June 2026</td></tr><tr><td>Invoice number:</td><td>000000000001</td></tr>'
            .'<tr><td>Card Type:</td><td>American Express</td></tr><tr><td>Payment Type:</td><td>Apple Pay</td></tr></table>'
            .'<h3>Order details</h3><table>'.$tickets.'</table><h3>Other costs</h3><table>'.$fee.'</table>'
            .($total !== null ? '<table><tr><td><strong>Total amount:</strong></td><td><strong>'.$total.'</strong></td></tr></table>' : '');
    }

    /** An HTML email with booking data (no price, as Trainline sends) and the payment details in its body. */
    private function htmlEmail(array $legs, string $payment, string $subject = 'Your booking confirmation', string $sent = 'Mon, 1 Jun 2026 10:00:00 +0000'): Document
    {
        $raw = "From: Trainline <auto-confirm@trainline.example.test>\r\nTo: Alex Smith <alex@example.test>\r\nSubject: {$subject}\r\nDate: {$sent}\r\n"
            ."Content-Type: text/html; charset=utf-8\r\n\r\n"
            .'<html><head><script type="application/ld+json">'.json_encode($legs).'</script></head><body><p>Your tickets, Alex</p>'.$payment."</body></html>\r\n";

        return $this->store($raw, $sent);
    }

    /** A plain-text and HTML email: the payment details only in the text part, each value on a line of its own. */
    private function textEmail(array $legs, string $text, string $sent = 'Mon, 1 Jun 2026 10:00:00 +0000'): Document
    {
        $raw = "From: Trainline <auto-confirm@trainline.example.test>\r\nTo: Alex Smith <alex@example.test>\r\nSubject: Your booking confirmation\r\nDate: {$sent}\r\n"
            ."MIME-Version: 1.0\r\nContent-Type: multipart/alternative; boundary=\"b1\"\r\n\r\n"
            ."--b1\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n".str_replace("\n", "\r\n", $text)."\r\n"
            ."--b1\r\nContent-Type: text/html; charset=utf-8\r\n\r\n"
            .'<html><head><script type="application/ld+json">'.json_encode($legs).'</script></head><body><p>Your tickets</p></body></html>'."\r\n--b1--\r\n";

        return $this->store($raw, $sent);
    }

    private function store(string $raw, string $sent): Document
    {
        return app(DocumentIntake::class)->store($raw, 't'.(++$this->mail).'.eml', 'message/rfc822', 'gmail',
            ['from' => 'Trainline <auto-confirm@trainline.example.test>', 'received_at' => date('Y-m-d H:i:s', strtotime($sent))]);
    }

    /** @return list<TravelItem> */
    private function read(Document $doc): array
    {
        return app(TravelReader::class)->read($doc);
    }

    /** Fares and stays at cost for this client. */
    private function acmeJob(): WorkJob
    {
        $client = $this->client('Acme Events');
        app(ChargeTermsWriter::class)->applyPreset($client, 'mileage', 45);

        return $this->job($client, '2026-06-03', null, ['fee_pence' => 50000]);
    }

    private function onJob(TravelItem $item, WorkJob $job): TravelItem
    {
        $item->update(['work_job_id' => $job->id, 'job_linked_by' => 'you']);

        return $item->fresh();
    }

    public function test_the_total_is_read_from_an_html_emails_payment_details(): void
    {
        [$item] = $this->read($this->htmlEmail([$this->leg('2026-06-03T07:32:00Z')], self::paymentHtml()));

        $this->assertSame([350, 'GBP', 'American Express', null], [$item->amount_minor, $item->currency, $item->card, $item->amount_by]);
        $this->assertSame(['payment_details', true], [$item->evidence['amount']['from'], $item->evidence['amount']['verified']]);
        $this->assertStringContainsString('3.50', $item->evidence['amount']['quote']);
        $this->assertSame(0, $item->unverified_count);
        $this->assertSame('email', TravelPrices::origin($item));
        $this->assertSame([], $this->ai->requests, 'No AI: the booking data and the email’s own text');
        $found = AuditEvent::query()->where('action', 'travel.found')->where('subject_id', $item->id)->first();
        $this->assertSame(['system', 350], [$found->actor, $found->after['amount_minor']]);

        // Checked again against the email: the price is in its payment details.
        $check = app(Verifier::class)->travelItem($item->fresh(), false);
        $this->assertNotSame('failed', $check->status);
        $this->assertTrue(collect($check->checks)->firstWhere('what', 'Amount')['ok']);

        // On a job it's the booking's cost at £3.50, with nothing to check about its price.
        $job = $this->acmeJob();
        $this->onJob($item, $job);
        $unit = collect(CostUnits::forJob($job))->firstWhere('ref', 'travel:'.$item->id);
        $this->assertSame([350, false], [$unit['amount_minor'], isset($unit['flags']['no_amount'])]);
    }

    public function test_a_plain_text_email_and_the_return_paid_with_the_outward(): void
    {
        $text = "Your tickets, Alex\n\nPayment information\nTransaction ID: 000000000002\nCard Type:\nVisa\n\nOrder details\nAdult - Off-Peak Day Return\n£7.00\n\n"
            ."Other costs\nBooking Fee\nNo booking fee\n\nTotal amount:\n£7.00\n";
        $items = $this->read($this->textEmail([$this->leg('2026-06-03T16:10:00Z', 'York', 'Leeds'), $this->leg('2026-06-03T07:32:00Z')], $text));
        $items = collect($items)->sortBy('start_time')->values();
        [$out, $back] = [$items[0], $items[1]];

        $this->assertSame(['08:32', 700, null], [$out->start_time, $out->amount_minor, $out->price_with_id], 'The total goes on the first to leave');
        $this->assertSame(['17:10', null, $out->id], [$back->start_time, $back->amount_minor, $back->price_with_id], 'The return is paid with it');
        $this->assertSame('with', TravelPrices::origin($back));
        $this->assertSame(['Visa', 'Visa'], [$out->card, $back->card]);

        // On a job: one cost of £7.00 standing for both journeys, never £7.00 twice.
        $job = $this->acmeJob();
        $this->onJob($out, $job);
        $this->onJob($back, $job);
        $bookings = collect(CostUnits::forJob($job))->where('kind', 'booking')->values();
        $this->assertCount(1, $bookings);
        $this->assertSame([700, ['travel:'.$back->id]], [$bookings[0]['amount_minor'], $bookings[0]['aliases']]);

        // Reading the email again changes nothing.
        $before = AuditEvent::query()->where('action', 'travel.priced')->count();
        $this->read(Document::query()->find($out->document_id));
        $this->assertSame([700, null], [$out->fresh()->amount_minor, $back->fresh()->amount_minor]);
        $this->assertSame($before, AuditEvent::query()->where('action', 'travel.priced')->count());
    }

    public function test_with_no_total_the_order_lines_and_fees_are_added_up_and_no_booking_fee_is_nothing(): void
    {
        $lines = TravelPrices::fromText("Subject: Your booking\n\nPayment information\nOrder details\nAdult - Anytime Single £12.30\nRailcard discount -£4.10\n"
            ."Other costs\nBooking Fee £0.75\n", 'Trainline');
        $this->assertSame(['paid', 895, 'lines', true], [$lines['kind'], $lines['amount_minor'], $lines['how'], $lines['verified']]);

        $free = TravelPrices::fromText("Payment information\nOrder details\nAdult - Evening Day Single\n£3.50\nOther costs\nBooking Fee\nNo booking fee\n", 'Trainline');
        $this->assertSame([350, 'lines'], [$free['amount_minor'], $free['how']]);
        $this->assertStringContainsString('No booking fee', $free['quote']);

        $total = TravelPrices::fromText("Payment information\nOrder details\nAdult £3.50\nOther costs\nBooking Fee No booking fee\nTotal amount: £3.50\n", 'Trainline');
        $this->assertSame([350, 'total'], [$total['amount_minor'], $total['how']]);

        [$item] = $this->read($this->htmlEmail([$this->leg('2026-06-03T07:32:00Z')], self::paymentHtml(
            '<tr><td>Adult - Anytime Single</td><td>£12.30</td></tr><tr><td>Railcard discount</td><td>-£4.10</td></tr>', null,
            '<tr><td>Booking Fee</td><td>£0.75</td></tr>')));
        $this->assertSame(895, $item->amount_minor);
        $this->assertSame('Added up from the email’s order lines', $item->evidence['amount']['note']);

        // Only providers whose payment details are known are read, and an email that says nothing gives nothing.
        $this->assertNull(TravelPrices::fromText("Payment information\nTotal amount: £3.50", 'Premier Inn'));
        $this->assertNull(TravelPrices::fromText("Your tickets are attached.\nNeed to change or refund your booking?", 'Trainline'));
    }

    public function test_a_refund_or_change_email_is_never_a_price(): void
    {
        $this->assertSame('paid', TravelPrices::fromText("Subject: Your booking confirmation\n\nNeed to change or refund your booking?\nSome tickets are not changeable or refundable\nTotal amount: £3.50", 'Trainline')['kind']);
        $this->assertSame('refund', TravelPrices::fromText("Subject: Your refund confirmation\n\nTotal amount: £3.50", 'Trainline')['kind']);
        $this->assertSame('refund', TravelPrices::fromText("Subject: Your booking\n\nRefund amount: £3.50", 'Trainline')['kind']);
        $this->assertSame('change', TravelPrices::fromText("Subject: Your booking has been changed\n\nTotal amount: £1.20", 'Trainline')['kind']);

        $first = $this->read($this->htmlEmail([$this->leg('2026-06-03T07:32:00Z')], self::paymentHtml()))[0];
        $this->assertSame(350, $first->amount_minor);

        // The refund: the booking data says cancelled, and its "Total amount: £2.80" (the money back) isn't the price.
        $refund = $this->htmlEmail([$this->leg('2026-06-03T07:32:00Z', status: 'Cancelled')], self::paymentHtml(total: '£2.80'), 'Your refund confirmation',
            'Tue, 2 Jun 2026 10:00:00 +0000');
        $this->read($refund);
        $this->assertSame(['cancelled', 350], [$first->fresh()->status, $first->fresh()->amount_minor]);

        // A change email for a journey with no price doesn't give it the change's cost.
        $changed = $this->htmlEmail([$this->leg('2026-06-04T07:32:00Z', ref: 'MP1002')], self::paymentHtml(total: '£1.20'), 'Your booking has been changed');
        $this->assertNull($this->read($changed)[0]->amount_minor);
    }

    public function test_the_ai_read_is_not_the_only_source_when_the_email_states_the_total(): void
    {
        $text = "Your tickets, Alex Smith\nTravel date 3 June 2026\nLeeds to York, departs 08:32\nYork to Leeds, departs 17:10\n\nPayment information\n"
            ."Order details\nAdult - Off-Peak Day Return £7.00\nOther costs\nBooking Fee No booking fee\nTotal amount: £7.00\n";
        $raw = "From: Trainline <auto-confirm@trainline.example.test>\r\nSubject: Your e-ticket\r\nDate: Mon, 1 Jun 2026 10:00:00 +0000\r\n"
            ."Content-Type: text/plain; charset=utf-8\r\n\r\n".str_replace("\n", "\r\n", $text);
        $doc = $this->store($raw, 'Mon, 1 Jun 2026 10:00:00 +0000');
        // The AI put the order's total on both journeys, quoting the ticket line.
        $row = fn (string $time, string $from, string $to) => ['kind' => 'rail', 'provider' => 'Trainline', 'reference' => null, 'status' => 'booked',
            'starts_on' => '2026-06-03', 'ends_on' => null, 'start_time' => $time, 'place' => $from, 'destination' => $to, 'postcode' => null,
            'amount_minor' => 700, 'currency' => 'GBP', 'payment' => 'paid', 'booked_for' => 'Alex Smith', 'booker' => null,
            'quotes' => ['starts_on' => 'Travel date 3 June 2026', 'ends_on' => null, 'amount' => 'Adult - Off-Peak Day Return £7.00', 'reference' => null,
                'place' => "{$from} to {$to}", 'payment' => 'Payment information']];
        $this->ai->responses[] = FakeAiClient::json(['items' => [$row('17:10', 'York', 'Leeds'), $row('08:32', 'Leeds', 'York')]]);

        $items = collect($this->read($doc))->sortBy('start_time')->values();
        $this->assertSame([700, null], [$items[0]->amount_minor, $items[1]->amount_minor]);
        $this->assertSame(['payment_details', $items[0]->id], [$items[0]->evidence['amount']['from'], $items[1]->price_with_id]);
    }

    public function test_the_price_finds_the_payment_by_amount_and_the_card(): void
    {
        // Two Trainline payments that week: only the one at £3.50 is this journey's.
        $other = $this->tx(-1200, '2026-06-01', 'TRAINLINE');
        $this->tx(-350, '2026-06-01', 'TRAINLINE');
        // And the same £3.50 on the Amex: the email says it was paid by American Express.
        $amex = Account::query()->create(['name' => 'Amex', 'kind' => 'credit_card', 'provider' => 'amex']);
        $batch = ImportBatch::query()->create(['account_id' => $amex->id, 'original_filename' => 'amex.csv', 'file_sha256' => str_repeat('d', 64), 'stored_path' => 'x', 'status' => 'committed']);
        $onAmex = $this->tx(-350, '2026-06-02', 'TRAINLINE', ['account_id' => $amex->id, 'import_batch_id' => $batch->id, 'tax_year' => UkTaxYear::fromDate('2026-06-02')->label()]);

        [$item] = $this->read($this->htmlEmail([$this->leg('2026-06-03T07:32:00Z')], self::paymentHtml()));
        $this->assertSame($onAmex->id, $item->bank_transaction_id);
        $this->assertNotSame($other->id, $item->bank_transaction_id);
    }

    public function test_journeys_saved_before_are_priced_from_their_stored_emails_for_free(): void
    {
        $doc = $this->htmlEmail([$this->leg('2026-06-03T07:32:00Z'), $this->leg('2026-06-03T16:10:00Z', 'York', 'Leeds')], self::paymentHtml(
            '<tr><td>Adult - Off-Peak Day Return</td><td>£7.00</td></tr>', '£7.00'));
        // As the reader saved them before: no price, "from the booking data". The return was decided; the outward shows £0.
        $base = ['kind' => 'rail', 'provider' => 'Trainline', 'reference' => 'MP1001', 'status' => 'booked', 'starts_on' => '2026-06-03', 'place' => 'Leeds',
            'destination' => 'York', 'currency' => 'GBP', 'payment' => 'unknown', 'source' => 'structured_data', 'document_id' => $doc->id,
            'evidence' => ['amount' => ['quote' => null, 'verified' => true, 'note' => 'From the booking data in the email']]];
        $out = TravelItem::query()->create(['start_time' => '08:32', 'amount_minor' => 0] + $base);
        $back = TravelItem::query()->create(['start_time' => '17:10', 'place' => 'York', 'destination' => 'Leeds', 'decision' => 'business', 'decided_at' => now()] + $base);
        // One you priced yourself is never touched.
        $mine = TravelItem::query()->create(['starts_on' => '2026-06-05', 'start_time' => '09:00', 'reference' => 'MP1003', 'amount_minor' => 990, 'amount_by' => 'you'] + $base);

        $this->artisan('ledger:travel-prices')->expectsOutputToContain('Dry run')->expectsOutputToContain('Would have: emails read 1; journeys changed 2.')->assertSuccessful();
        $this->assertSame([0, null, null], [$out->fresh()->amount_minor, $back->fresh()->amount_minor, $back->fresh()->price_with_id], 'A dry run changes nothing');
        $this->assertSame(0, AuditEvent::query()->where('action', 'travel.priced')->count());

        $this->artisan('ledger:travel-prices --apply')->expectsOutputToContain('emails read 1; journeys changed 2.')->assertSuccessful();
        $this->assertSame([700, 'payment_details'], [$out->fresh()->amount_minor, $out->fresh()->evidence['amount']['from']]);
        $this->assertSame([null, $out->id, 'business'], [$back->fresh()->amount_minor, $back->fresh()->price_with_id, $back->fresh()->decision], 'Your decision stays');
        $this->assertSame([990, 'you', null], [$mine->fresh()->amount_minor, $mine->fresh()->amount_by, $mine->fresh()->read_amount_minor]);
        $audits = AuditEvent::query()->where('action', 'travel.priced')->orderBy('id')->get();
        $this->assertSame([[$out->id, 'system', 0, 700], [$back->id, 'system', null, null]],
            $audits->map(fn ($e) => [(int) $e->subject_id, $e->actor, $e->before['amount_minor'], $e->after['amount_minor']])->all());

        // Again: nothing more to do. And as the backfill the schedule runs, it finds nothing either.
        $this->artisan('ledger:travel-prices --apply')->expectsOutputToContain('journeys changed 0.')->assertSuccessful();
        $this->assertArrayHasKey(TravelPricesBackfill::NAME, IntelBackfill::backfills());
        $this->artisan('ledger:intel-backfill travel_prices')->expectsOutputToContain('travel_prices: 0 changed; done.')->assertSuccessful();
        $this->assertSame(2, AuditEvent::query()->where('action', 'travel.priced')->count());
    }

    public function test_the_backfill_prices_as_it_goes_and_keeps_its_place(): void
    {
        $doc = $this->htmlEmail([$this->leg('2026-06-03T07:32:00Z')], self::paymentHtml());
        $item = TravelItem::query()->create(['kind' => 'rail', 'provider' => 'Trainline', 'reference' => 'MP1001', 'status' => 'booked', 'starts_on' => '2026-06-03',
            'start_time' => '08:32', 'place' => 'Leeds', 'destination' => 'York', 'currency' => 'GBP', 'payment' => 'unknown', 'source' => 'structured_data',
            'document_id' => $doc->id, 'evidence' => []]);

        $this->assertSame(['changed' => 1, 'done' => true], app(TravelPricesBackfill::class)->run());
        $this->assertSame(350, $item->fresh()->amount_minor);
        $this->assertSame($doc->id, (int) Setting::get('travel_prices_backfill_after'));
    }

    public function test_your_price_on_the_job_is_kept_apart_audited_followed_by_the_draft_and_never_overwritten(): void
    {
        $job = $this->acmeJob();
        $doc = $this->htmlEmail([$this->leg('2026-06-03T07:32:00Z')], self::paymentHtml());
        $item = $this->onJob($this->read($doc)[0], $job);
        $draft = app(InvoiceService::class)->draftForJob($job);
        $line = InvoiceLine::query()->where('invoice_id', $draft->id)->where('source_ref', 'travel:'.$item->id)->first();
        $this->assertSame([350, true], [(int) $line->amount_minor, (bool) $line->included]);

        // The job page: the cost's sheet shows where the price came from.
        $this->get('/jobs/'.$job->id)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('charges', fn ($rows) => collect($rows)
            ->contains(fn ($r) => $r['ref'] === 'travel:'.$item->id && $r['amount_minor'] === 350 && $r['price']['by'] === 'email' && $r['price']['read_minor'] === 350)));

        // You set £4.20 (the ticket was £3.50 plus a seat you paid on board, say).
        $this->post('/travel/'.$item->id.'/price', ['amount' => '£4.20'])->assertSessionHasNoErrors()->assertSessionHas('success', 'Price saved.');
        $item->refresh();
        $this->assertSame([420, 'you', 350], [$item->amount_minor, $item->amount_by, $item->read_amount_minor]);
        $set = AuditEvent::query()->where('action', 'travel.price_set')->sole();
        $this->assertSame(['you', 350, 420], [$set->actor, $set->before['amount_minor'], $set->after['amount_minor']]);
        $this->assertSame(420, (int) $line->fresh()->amount_minor, 'The draft follows your price');

        // The email read again, and the backfill: yours stays.
        $this->read($doc);
        $this->artisan('ledger:travel-prices --apply')->assertSuccessful();
        $this->assertSame([420, 'you', 350], [$item->fresh()->amount_minor, $item->fresh()->amount_by, $item->fresh()->read_amount_minor]);
        $this->assertSame(420, (int) $line->fresh()->amount_minor);
        $this->get('/jobs/'.$job->id)->assertInertia(fn (AssertableInertia $p) => $p->where('charges', fn ($rows) => collect($rows)
            ->contains(fn ($r) => $r['ref'] === 'travel:'.$item->id && $r['amount_minor'] === 420 && $r['price']['by'] === 'you' && $r['price']['read_minor'] === 350)));

        // A price you typed on the invoice line itself wins there.
        $line->update(['own_amount' => true, 'unit_price_minor' => 500, 'amount_minor' => 500]);
        $this->post('/travel/'.$item->id.'/price', ['amount' => '4.40'])->assertSessionHasNoErrors();
        $this->assertSame(500, (int) $line->fresh()->amount_minor);
        $line->update(['own_amount' => false]);

        // Back to the email's price.
        $this->post('/travel/'.$item->id.'/price/reset')->assertSessionHas('success', 'Back to the email’s price.');
        $item->refresh();
        $this->assertSame([350, null, null], [$item->amount_minor, $item->amount_by, $item->read_amount_minor]);
        $this->assertSame('you', AuditEvent::query()->where('action', 'travel.price_reset')->sole()->actor);
        $this->assertSame(350, (int) $line->fresh()->amount_minor);
    }

    public function test_a_booking_with_no_price_shows_no_price_and_takes_yours(): void
    {
        $job = $this->acmeJob();
        $item = $this->booking($job, 'rail', 'Trainline', null);
        $this->get('/jobs/'.$job->id)->assertInertia(fn (AssertableInertia $p) => $p->where('charges', fn ($rows) => collect($rows)
            ->contains(fn ($r) => $r['ref'] === 'travel:'.$item->id && $r['amount_minor'] === null && $r['price']['by'] === null)));
        $draft = app(InvoiceService::class)->draftForJob($job);
        $line = InvoiceLine::query()->where('invoice_id', $draft->id)->where('source_ref', 'travel:'.$item->id)->first();
        $this->assertSame([0, false, 'no_amount'], [(int) $line->amount_minor, (bool) $line->included, $line->flag]);

        // Refused: nothing, nought, or words.
        foreach (['', '0', '-3.50', '3,50', 'three'] as $bad) {
            $this->post('/travel/'.$item->id.'/price', ['amount' => $bad])->assertSessionHasErrors('amount');
        }
        $this->assertNull($item->fresh()->amount_minor);

        $this->post('/travel/'.$item->id.'/price', ['amount' => '3.50'])->assertSessionHasNoErrors();
        $line->refresh();
        $this->assertSame([350, true, 'no_payment'], [(int) $line->amount_minor, (bool) $line->included, $line->flag], 'Priced, and ticked by the arrangement');
        $this->assertSame(350, collect(CostUnits::forJob($job))->firstWhere('ref', 'travel:'.$item->id)['amount_minor']);

        // Back to the email's: it gave none.
        $this->post('/travel/'.$item->id.'/price/reset')->assertSessionHas('success', 'Back to no price: the email didn’t give one.');
        $this->assertSame([null, null], [$item->fresh()->amount_minor, $item->fresh()->amount_by]);
        $this->assertSame('no_amount', $line->fresh()->flag);
        app(InvoiceDraftSync::class)->sync($draft->fresh());
    }

    /** A day return on one order: "Off-Peak Day Return £7.00", total £7.00. */
    private function dayReturn(string $ref = 'MP1001', string $total = '£7.00', string $subject = 'Your booking confirmation', string $sent = 'Mon, 1 Jun 2026 10:00:00 +0000'): Document
    {
        return $this->htmlEmail([$this->leg('2026-06-03T07:32:00Z', ref: $ref), $this->leg('2026-06-03T16:10:00Z', 'York', 'Leeds', $ref)],
            self::paymentHtml('<tr><td>Adult - Off-Peak Day Return</td><td>'.$total.'</td></tr>', $total), $subject, $sent);
    }

    /** @return array{0:TravelItem,1:TravelItem} outward, return */
    private function legs(array $items): array
    {
        $items = collect($items)->map(fn (TravelItem $t) => $t->fresh())->sortBy('start_time')->values();

        return [$items[0], $items[1]];
    }

    public function test_an_ai_price_on_each_journey_gives_way_to_the_emails_total(): void
    {
        $text = "Your tickets, Alex Smith\nTravel date 3 June 2026\nLeeds to York, departs 08:32\nYork to Leeds, departs 17:10\n\nPayment information\n"
            ."Order details\nAdult - Off-Peak Single £3.50\nAdult - Off-Peak Single £3.50\nOther costs\nBooking Fee No booking fee\nTotal amount: £7.00\n";
        $raw = "From: Trainline <auto-confirm@trainline.example.test>\r\nSubject: Your e-ticket\r\nDate: Mon, 1 Jun 2026 10:00:00 +0000\r\n"
            ."Content-Type: text/plain; charset=utf-8\r\n\r\n".str_replace("\n", "\r\n", $text);
        $doc = $this->store($raw, 'Mon, 1 Jun 2026 10:00:00 +0000');
        // The AI read each single's own line: £3.50 on each journey.
        $row = fn (string $time, string $from, string $to) => ['kind' => 'rail', 'provider' => 'Trainline', 'reference' => null, 'status' => 'booked',
            'starts_on' => '2026-06-03', 'ends_on' => null, 'start_time' => $time, 'place' => $from, 'destination' => $to, 'postcode' => null,
            'amount_minor' => 350, 'currency' => 'GBP', 'payment' => 'paid', 'booked_for' => 'Alex Smith', 'booker' => null,
            'quotes' => ['starts_on' => 'Travel date 3 June 2026', 'ends_on' => null, 'amount' => 'Adult - Off-Peak Single £3.50', 'reference' => null,
                'place' => "{$from} to {$to}", 'payment' => 'Payment information']];
        $this->ai->responses[] = FakeAiClient::json(['items' => [$row('08:32', 'Leeds', 'York'), $row('17:10', 'York', 'Leeds')]]);

        [$out, $back] = $this->legs($this->read($doc));
        $this->assertSame([700, null, $out->id], [$out->amount_minor, $back->amount_minor, $back->price_with_id], '£7.00 for the order, never £10.50');

        $job = $this->acmeJob();
        $this->onJob($out, $job);
        $this->onJob($back, $job);
        $this->assertSame(700, collect(CostUnits::forJob($job))->where('kind', 'booking')->sum('amount_minor'));
        $this->get('/jobs/'.$job->id)->assertInertia(fn (AssertableInertia $p) => $p->where('charges', fn ($rows) => collect($rows)
            ->contains(fn ($r) => $r['ref'] === 'travel:'.$out->id && $r['amount_minor'] === 700 && $r['price']['covers'] === 1 && $r['price']['why'] === null)));
    }

    public function test_the_card_never_makes_a_payment_that_doesnt_name_the_provider_this_ones(): void
    {
        // Two £3.50 payments that don't say Trainline: a coffee on the bank card, and one on the Amex.
        $this->tx(-350, '2026-06-01', 'PRET A MANGER');
        $amex = Account::query()->create(['name' => 'Amex', 'kind' => 'credit_card', 'provider' => 'amex']);
        $batch = ImportBatch::query()->create(['account_id' => $amex->id, 'original_filename' => 'amex.csv', 'file_sha256' => str_repeat('e', 64), 'stored_path' => 'x', 'status' => 'committed']);
        $coffee = $this->tx(-350, '2026-06-02', 'COSTA COFFEE', ['account_id' => $amex->id, 'import_batch_id' => $batch->id]);

        [$item] = $this->read($this->htmlEmail([$this->leg('2026-06-03T07:32:00Z')], self::paymentHtml()));
        $this->assertSame(['American Express', null], [$item->card, $item->bank_transaction_id], 'Two at that amount: none is taken');
        $this->assertSame(0, Allocation::query()->where('bank_transaction_id', $coffee->id)->count());
    }

    public function test_the_return_never_takes_another_orders_payment_and_lets_go_of_the_orders(): void
    {
        $job = $this->acmeJob();
        $seven = $this->tx(-700, '2026-06-01', 'TRAINLINE');
        $other = $this->tx(-1230, '2026-06-05', 'TRAINLINE');

        [$out, $back] = $this->legs($this->read($this->dayReturn()));
        $this->assertSame([$seven->id, null, $out->id], [$out->bank_transaction_id, $back->bank_transaction_id, $back->price_with_id]);
        $this->assertSame(0, Allocation::query()->where('bank_transaction_id', $other->id)->count(), 'The other trip’s payment is left alone');

        // On the job: one £7.00 cost for both journeys, "Leeds to York and back", never £19.30.
        $this->onJob($out, $job);
        $this->onJob($back, $job);
        $units = collect(CostUnits::forJob($job))->whereIn('kind', ['cost', 'booking'])->values();
        $this->assertSame([700], $units->pluck('amount_minor')->all());
        $this->assertContains('travel:'.$back->id, $units[0]['aliases']);
        $this->assertStringContainsString('Leeds to York and back', $units[0]['description']);
        // The Costs box counts confirmed costs only, and says what's linked but not confirmed yet.
        $this->get('/jobs/'.$job->id)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('totals.costs_pence', 0)->where('totals.costs_to_confirm_pence', 700));
    }

    public function test_a_return_linked_before_lets_go_of_the_payment_for_the_journey_that_carries_the_price(): void
    {
        $seven = $this->tx(-700, '2026-06-01', 'TRAINLINE');
        $doc = $this->dayReturn();
        $base = ['kind' => 'rail', 'provider' => 'Trainline', 'reference' => 'MP1001', 'status' => 'booked', 'starts_on' => '2026-06-03', 'currency' => 'GBP',
            'payment' => 'unknown', 'source' => 'structured_data', 'document_id' => $doc->id, 'evidence' => []];
        // As saved before: no prices, and the only Trainline payment was found for the return.
        $out = TravelItem::query()->create(['start_time' => '08:32', 'place' => 'Leeds', 'destination' => 'York'] + $base);
        $back = TravelItem::query()->create(['start_time' => '17:10', 'place' => 'York', 'destination' => 'Leeds', 'bank_transaction_id' => $seven->id] + $base);

        $this->artisan('ledger:travel-prices --apply')->assertSuccessful();

        $this->assertSame([700, $seven->id], [$out->fresh()->amount_minor, $out->fresh()->bank_transaction_id]);
        $this->assertSame([null, $out->id, null], [$back->fresh()->amount_minor, $back->fresh()->price_with_id, $back->fresh()->bank_transaction_id]);
        $this->assertSame('system', AuditEvent::query()->where('action', 'travel.payment_unlinked')->where('subject_id', $back->id)->sole()->actor);
    }

    public function test_another_emails_total_never_replaces_the_price_and_is_noted_to_check(): void
    {
        [$out] = $this->legs($this->read($this->dayReturn()));
        $this->assertSame(700, $out->amount_minor);

        // Later, another email on the same booking with a total of its own.
        $later = $this->dayReturn(total: '£4.00', subject: 'Your seat reservations', sent: 'Tue, 2 Jun 2026 10:00:00 +0000');
        [$out, $back] = $this->legs($this->read($later));
        $this->assertSame([700, null, $out->id], [$out->amount_minor, $back->amount_minor, $back->price_with_id], 'The order’s £7.00 stays');
        $this->assertStringContainsString('4.00', $out->evidence['amount_other']['quote']);
        $this->assertSame(1, $out->unverified_count, 'To check');
        $differs = AuditEvent::query()->where('action', 'travel.price_differs')->sole();
        $this->assertSame(['system', 700, 400], [$differs->actor, $differs->before['amount_minor'], $differs->after['other_amount_minor']]);

        // Read again: noted once.
        $this->read($later);
        $this->assertSame(1, AuditEvent::query()->where('action', 'travel.price_differs')->count());
    }

    public function test_a_read_that_loaded_the_journey_before_you_set_its_price_never_overwrites_yours(): void
    {
        [$item] = $this->read($this->htmlEmail([$this->leg('2026-06-03T07:32:00Z')], self::paymentHtml()));
        $stale = TravelItem::query()->find($item->id);

        $this->post('/travel/'.$item->id.'/price', ['amount' => '5.00'])->assertSessionHasNoErrors();
        // The read (or the backfill) goes on with its copy from before.
        TravelPrices::apply([$stale], TravelPrices::fromText("Payment information\nTotal amount: £3.80", 'Trainline'), (int) $item->document_id);

        $item->refresh();
        $this->assertSame([500, 'you', 380], [$item->amount_minor, $item->amount_by, $item->read_amount_minor]);
    }

    public function test_an_order_split_over_two_jobs_is_to_check_and_never_invites_a_second_price(): void
    {
        $doc = $this->htmlEmail([$this->leg('2026-06-03T07:32:00Z'), $this->leg('2026-06-10T16:10:00Z', 'York', 'Leeds')],
            self::paymentHtml('<tr><td>Adult - Anytime Return</td><td>£20.00</td></tr>', '£20.00'));
        [$out, $back] = $this->legs($this->read($doc));
        $a = $this->acmeJob();
        $b = $this->job($this->client('Beta Live'), '2026-06-10');
        $this->onJob($out, $a);
        $this->onJob($back, $b);

        $onA = collect(CostUnits::forJob($a))->firstWhere('ref', 'travel:'.$out->id);
        $this->assertSame(2000, $onA['amount_minor']);
        $this->assertStringContainsString('on '.$b->title, $onA['flags']['check'], 'The whole order on job A: to check');
        $onB = collect(CostUnits::forJob($b))->firstWhere('ref', 'travel:'.$back->id);
        $this->assertStringContainsString('the 08:32 Leeds to York on 3 Jun, on '.$a->title, $onB['flags']['no_amount']);
        $this->assertStringContainsString('lower that price first', $onB['flags']['no_amount']);

        // Its sheet says which journey it's paid with, and why it has no price.
        $this->get('/jobs/'.$b->id)->assertInertia(fn (AssertableInertia $p) => $p->where('charges', fn ($rows) => collect($rows)
            ->contains(fn ($r) => $r['ref'] === 'travel:'.$back->id && $r['price']['by'] === 'with' && $r['price']['with'] === 'the 08:32 Leeds to York on 3 Jun'
                && str_contains((string) $r['price']['why'], $a->title))));
        // The draft for job A leaves it unticked until you look.
        $line = InvoiceLine::query()->where('invoice_id', app(InvoiceService::class)->draftForJob($a)->id)->where('source_ref', 'travel:'.$out->id)->first();
        $this->assertSame([false, 'check'], [(bool) $line->included, $line->flag]);
    }

    public function test_money_off_in_brackets_or_named_a_discount_is_taken_off_and_a_footer_doesnt_lose_the_card(): void
    {
        $brackets = TravelPrices::fromText("Payment information\nOrder details\nAdult - Anytime Single £12.30\nGroup travel (£4.10)\nOther costs\nBooking Fee No booking fee\n", 'Trainline');
        $this->assertSame([820, 'lines'], [$brackets['amount_minor'], $brackets['how']]);
        $named = TravelPrices::fromText("Payment information\nOrder details\nAdult - Anytime Single £12.30\nRailcard discount £4.10\n", 'Trainline');
        $this->assertSame(820, $named['amount_minor']);

        $footer = TravelPrices::fromText("Payment information\nCard Type: American Express\nPayment Type: Apple Pay\nOrder details\nAdult £3.50\nTotal amount: £3.50\n\n"
            ."We will never ask for your payment details by email.\n", 'Trainline');
        $this->assertSame([350, 'American Express'], [$footer['amount_minor'], $footer['card']]);
        $before = TravelPrices::fromText("Card Type: Visa\nPayment information\nOrder details\nAdult £3.50\nTotal amount: £3.50\n", 'Trainline');
        $this->assertSame('Visa', $before['card'], 'The card, wherever the email puts it');

        // The payment details' own total, the last one; thousands; a change said in the body.
        $this->assertSame(350, TravelPrices::fromText("Total amount: £9.99 on your last trip\nPayment information\nTotal amount: £3.50", 'Trainline')['amount_minor']);
        $this->assertSame(350, TravelPrices::fromText("Your last trip: Total amount: £9.99\nThis one: Total amount: £3.50", 'Trainline')['amount_minor']);
        $this->assertSame(123400, TravelPrices::fromText("Payment information\nTotal amount: £1,234.00", 'Trainline')['amount_minor']);
        $this->assertSame('change', TravelPrices::fromText("Subject: Your journey\n\nYour journey has been changed.\nTotal amount: £1.20", 'Trainline')['kind']);
    }

    public function test_a_later_ai_read_never_gives_the_return_a_price_of_its_own(): void
    {
        [$out, $back] = $this->legs($this->read($this->dayReturn()));
        $this->assertSame($out->id, $back->price_with_id);

        // A "Your e-tickets" email with no booking data and no payment details: the AI puts the ticket's £7.00 on both.
        $raw = "From: Trainline <auto-confirm@trainline.example.test>\r\nSubject: Your e-tickets\r\nDate: Tue, 2 Jun 2026 10:00:00 +0000\r\n"
            ."Content-Type: text/plain; charset=utf-8\r\n\r\nYour e-tickets, Alex Smith\r\nTravel date 3 June 2026\r\nLeeds to York, departs 08:32\r\nYork to Leeds, departs 17:10\r\n"
            ."Adult - Off-Peak Day Return £7.00\r\n";
        $doc = $this->store($raw, 'Tue, 2 Jun 2026 10:00:00 +0000');
        $row = fn (string $time, string $from, string $to) => ['kind' => 'rail', 'provider' => 'Trainline', 'reference' => null, 'status' => 'booked',
            'starts_on' => '2026-06-03', 'ends_on' => null, 'start_time' => $time, 'place' => $from, 'destination' => $to, 'postcode' => null,
            'amount_minor' => 700, 'currency' => 'GBP', 'payment' => 'paid', 'booked_for' => 'Alex Smith', 'booker' => null,
            'quotes' => ['starts_on' => 'Travel date 3 June 2026', 'ends_on' => null, 'amount' => 'Adult - Off-Peak Day Return £7.00', 'reference' => null,
                'place' => "{$from} to {$to}", 'payment' => null]];
        $this->ai->responses[] = FakeAiClient::json(['items' => [$row('08:32', 'Leeds', 'York'), $row('17:10', 'York', 'Leeds')]]);
        $this->read($doc);

        $this->assertSame([700, null, $out->id], [$out->fresh()->amount_minor, $back->fresh()->amount_minor, $back->fresh()->price_with_id], 'Never £14.00');
    }

    public function test_another_email_giving_the_price_is_audited(): void
    {
        [$item] = $this->read($this->htmlEmail([$this->leg('2026-06-03T07:32:00Z')], '<p>Your tickets are attached.</p>'));
        $this->assertNull($item->amount_minor);

        $raw = "From: Trainline <auto-confirm@trainline.example.test>\r\nSubject: Your e-ticket\r\nDate: Tue, 2 Jun 2026 10:00:00 +0000\r\n"
            ."Content-Type: text/plain; charset=utf-8\r\n\r\nYour e-ticket, Alex Smith\r\nTravel date 3 June 2026\r\nLeeds to York, departs 08:32\r\nFare paid £3.50\r\n";
        $doc = $this->store($raw, 'Tue, 2 Jun 2026 10:00:00 +0000');
        $this->ai->responses[] = FakeAiClient::json(['items' => [['kind' => 'rail', 'provider' => 'Trainline', 'reference' => null, 'status' => 'booked',
            'starts_on' => '2026-06-03', 'ends_on' => null, 'start_time' => '08:32', 'place' => 'Leeds', 'destination' => 'York', 'postcode' => null,
            'amount_minor' => 350, 'currency' => 'GBP', 'payment' => 'paid', 'booked_for' => 'Alex Smith', 'booker' => null,
            'quotes' => ['starts_on' => 'Travel date 3 June 2026', 'ends_on' => null, 'amount' => 'Fare paid £3.50', 'reference' => null, 'place' => 'Leeds to York', 'payment' => null]]]]);
        $this->read($doc);

        $this->assertSame(350, $item->fresh()->amount_minor);
        $priced = AuditEvent::query()->where('action', 'travel.priced')->where('subject_id', $item->id)->sole();
        $this->assertSame(['system', null, 350, 'Read from another email about it'], [$priced->actor, $priced->before['amount_minor'], $priced->after['amount_minor'], $priced->reason]);
    }

    public function test_the_check_against_the_email_uses_its_price_not_yours_and_fails_when_the_payment_details_dont_say_it(): void
    {
        // The email gave no price; you set £4.20. Checked again, that's not a problem with the email.
        [$item] = $this->read($this->htmlEmail([$this->leg('2026-06-03T07:32:00Z')], '<p>Your tickets are attached.</p>'));
        $this->post('/travel/'.$item->id.'/price', ['amount' => '4.20'])->assertSessionHasNoErrors();
        $check = app(Verifier::class)->travelItem($item->fresh(), false);
        $this->assertNotSame('failed', $check->status);
        $this->assertNull(collect($check->checks)->first(fn ($c) => $c['what'] === 'Amount' && ! $c['ok']));

        // A price that the email's payment details don't say fails the check.
        [$priced] = $this->read($this->htmlEmail([$this->leg('2026-06-04T07:32:00Z', ref: 'MP1002')], self::paymentHtml()));
        $priced->update(['amount_minor' => 420]);
        $amount = collect(app(Verifier::class)->travelItem($priced->fresh(), false)->checks)->firstWhere('what', 'Amount');
        $this->assertFalse($amount['ok']);
    }

    public function test_a_price_is_refused_for_a_cancelled_booking_or_a_huge_number_without_an_error_page(): void
    {
        $job = $this->acmeJob();
        $item = $this->booking($job, 'rail', 'Trainline', null);
        foreach (['99999999999999999999', '999999999999999999', '1000000000.00', '100000.01'] as $huge) {
            $this->post('/travel/'.$item->id.'/price', ['amount' => $huge])->assertRedirect()->assertSessionHasErrors('amount');
        }
        $item->update(['status' => 'cancelled']);
        $this->post('/travel/'.$item->id.'/price', ['amount' => '3.50'])->assertSessionHasErrors('amount');
        $this->assertSame([null, null], [$item->fresh()->amount_minor, $item->fresh()->amount_by]);
        $this->assertSame(0, AuditEvent::query()->where('action', 'travel.price_set')->count());
    }

    public function test_the_client_page_shows_no_price_and_where_a_price_came_from(): void
    {
        $job = $this->acmeJob();
        $none = $this->booking($job, 'rail', 'Trainline', null);
        $priced = $this->onJob($this->read($this->htmlEmail([$this->leg('2026-06-03T07:32:00Z', ref: 'MP1005')], self::paymentHtml()))[0], $job);
        $this->post('/travel/'.$priced->id.'/price', ['amount' => '4.20'])->assertSessionHasNoErrors();

        $this->get('/clients/'.$job->client_id)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('costs', fn ($rows) => collect($rows)
            ->contains(fn ($r) => $r['ref'] === 'travel:'.$none->id && $r['amount_minor'] === null && $r['price']['by'] === null)
            && collect($rows)->contains(fn ($r) => $r['ref'] === 'travel:'.$priced->id && $r['amount_minor'] === 420 && $r['price']['by'] === 'you' && $r['price']['read_minor'] === 350)));
        // And Stays and travel says it's your price.
        $this->get('/travel?year='.UkTaxYear::fromDate('2026-06-03')->label())->assertInertia(fn (AssertableInertia $p) => $p->where('items', fn ($rows) => collect($rows)
            ->contains(fn ($r) => $r['id'] === $priced->id && $r['price_by'] === 'you' && $r['read_amount_minor'] === 350)));
    }
}
