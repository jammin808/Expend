<?php

namespace Tests\Feature\Invoices;

use App\Domain\Audit\AuditLog;
use App\Domain\Invoices\LateCharges;
use App\Domain\Todo\Fingerprints;
use App\Models\AuditEvent;
use App\Models\Invoice;
use App\Models\InvoiceLateClaim;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Stage T1 test 13: "Add these to my next reminder" on the invoice's late-payment card. A tick sends nothing and never
 * changes the invoice: it's its own row, tied to the card as shown, audited, and taken back by Undo.
 */
class LateClaimTickTest extends TestCase
{
    use InvoiceEmailFixtures;
    use LateChargeFixtures;
    use RefreshDatabase;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->setUpInvoiceEmails();
        // £1,350.00 due 2 November 2026, looked at on 12 December: £87.38 on top.
        $this->invoice = $this->lateInvoice(135000, '2026-10-03');
        $this->travelTo('2026-12-12 10:00:00');
    }

    private function card(): array
    {
        $page = $this->get("/invoices/{$this->invoice->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('invoices/show', false))->viewData('page');

        return json_decode(json_encode($page['props']), true)['issued']['late_charges'];
    }

    /** Pressed on the page (Inertia): back to the page with its message. */
    private function press(bool $on, string $fp): TestResponse
    {
        return $this->from("/invoices/{$this->invoice->id}")->call('POST', "/invoices/{$this->invoice->id}/late-claim", [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'text/html, application/xhtml+xml', 'HTTP_X_INERTIA' => 'true', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ], json_encode(['on' => $on, 'fp' => $fp]));
    }

    public function test_tick_undo_and_the_invoice_never_changes(): void
    {
        $updated = Invoice::query()->whereKey($this->invoice->id)->value('updated_at');
        $card = $this->card();
        $this->assertSame(['ready', false, 8738], [$card['state'], $card['on'], $card['total_minor']]);
        $this->assertSame(Fingerprints::of(LateCharges::CODE, (string) $this->invoice->id), $card['fp']);
        $this->assertNull($card['paragraph']);
        $this->assertSame('of £1,000 to £9,999.99', $card['band']);

        $this->press(true, $card['fp'])->assertRedirect("/invoices/{$this->invoice->id}")
            ->assertSessionHas('success', 'Added. Your next reminder will ask for £87.38 in late-payment charges.');
        $claim = InvoiceLateClaim::query()->where('invoice_id', $this->invoice->id)->sole();
        $this->assertTrue($claim->isOn());
        $this->assertSame('web', $claim->ticked_by);
        $added = AuditEvent::query()->where('action', 'invoice.late_claim_added')->sole();
        $this->assertEquals(['interest_minor' => 1738, 'fixed_minor' => 7000, 'rate' => '11.75', 'from' => '2026-11-03'], $added->after);
        $this->assertSame(['Invoice', $this->invoice->id], [$added->subject_type, (int) $added->subject_id]);

        // Ticked: the card says so, with the reminder's paragraph, and a new fingerprint for the Undo.
        $after = $this->card();
        $this->assertTrue($after['on']);
        $this->assertStringStartsWith('As this invoice is now 40 days overdue, I’m claiming statutory interest', (string) $after['paragraph']);
        $this->assertNotSame($card['fp'], $after['fp']);

        // Pressed twice (another tab): one row, one audit, and plain words.
        $this->press(true, $card['fp'])->assertSessionHas('success', 'Already added.');
        $this->assertSame(1, AuditEvent::query()->where('action', 'invoice.late_claim_added')->count());

        // Undo: taken off, audited.
        $this->press(false, $after['fp'])->assertSessionHas('success', 'Taken off. Reminders won’t mention late-payment charges.');
        $this->assertFalse($claim->fresh()->isOn());
        $this->assertSame(1, AuditEvent::query()->where('action', 'invoice.late_claim_removed')->count());
        $this->assertSame(1, InvoiceLateClaim::query()->count());

        // And its Undo puts it back on the same row.
        $this->press(true, $this->card()['fp'])->assertSessionHas('success');
        $this->assertTrue($claim->fresh()->isOn());
        $this->assertSame(2, AuditEvent::query()->where('action', 'invoice.late_claim_added')->count());

        $this->assertEquals($updated, Invoice::query()->whereKey($this->invoice->id)->value('updated_at'), 'The invoice row is never written by a tick');
        $this->assertTrue(AuditLog::verify()['ok']);
    }

    public function test_a_card_shown_yesterday_is_refused(): void
    {
        $this->travelTo('2026-12-11 10:00:00');
        $yesterday = $this->card()['fp'];
        $this->travelTo('2026-12-12 10:00:00');

        // Another day's interest: the figures changed since it was shown.
        $this->postJson("/invoices/{$this->invoice->id}/late-claim", ['on' => true, 'fp' => $yesterday])->assertStatus(422)
            ->assertJson(['message' => 'This changed since the page was shown, so nothing was done. Look at it again.']);
        $this->press(true, $yesterday)->assertSessionHas('error', 'This changed since the page was shown, so nothing was done. Look at it again.');
        $this->assertSame(0, InvoiceLateClaim::query()->count());
        $this->assertSame(0, AuditEvent::query()->where('action', 'like', 'invoice.late_claim%')->count());

        $this->postJson("/invoices/{$this->invoice->id}/late-claim", ['on' => true, 'fp' => $this->card()['fp']])->assertOk()
            ->assertJson(['message' => 'Added. Your next reminder will ask for £87.38 in late-payment charges.']);
        $this->postJson("/invoices/{$this->invoice->id}/late-claim", ['on' => 'maybe', 'fp' => 'x'])->assertStatus(422);
    }

    public function test_a_provisional_rate_refuses_on(): void
    {
        // Interest from 1 January 2027: 31 December 2026's rate isn't confirmed yet.
        $january = $this->lateInvoice(135000, '2026-12-01');
        $this->travelTo('2027-01-15 10:00:00');
        $this->invoice = $january;
        $card = $this->card();
        $this->assertSame(['provisional', false], [$card['state'], $card['on']]);

        $this->postJson("/invoices/{$january->id}/late-claim", ['on' => true, 'fp' => $card['fp']])->assertStatus(422)
            ->assertJson(['message' => 'The Bank of England rate for 31 December 2026 isn’t confirmed yet, so these can’t go in a reminder until it is.']);
        $this->assertSame(0, InvoiceLateClaim::query()->count());
        $this->assertTrue(AuditLog::verify()['ok']);
    }
}
