<?php

namespace Tests\Feature\Invoices;

use App\Domain\Invoices\InvoiceEmails;
use App\Domain\Invoices\LateCharges;
use App\Models\AuditEvent;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceLateClaim;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * A late-payment tick never stays on out of sight. Saying the client is a person (or not said any more), or that their
 * terms set their own interest, takes the tick off their invoices with that press, audited, and the toast says so;
 * setting them back to a business brings the card back unticked. A tick still on in a state that carries no charges
 * (the invoice's client is now a person by a merge, say) is on the card with its date and "Clear the tick", rather than
 * holding back one-tap Send unseen; and a ticked card always says the day it was ticked (London). Generic names only
 * (Acme Events, *.example.test).
 */
class LateClaimKeptTickTest extends TestCase
{
    use InvoiceEmailFixtures;
    use LateChargeFixtures;
    use RefreshDatabase;

    private Invoice $invoice;

    private Client $acme;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->setUpInvoiceEmails();
        // £1,350.00 due 2 November 2026: on 12 December, £87.38 of charges to tick.
        $this->invoice = $this->lateInvoice(135000, '2026-10-03');
        $this->acme = Client::query()->sole();
        $this->travelTo('2026-12-12 10:00:00');
    }

    private function card(): ?array
    {
        $page = $this->get("/invoices/{$this->invoice->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('invoices/show', false))->viewData('page');

        return json_decode(json_encode($page['props']), true)['issued']['late_charges'];
    }

    /** Pressed on a page (Inertia): back to that page with its message. */
    private function inertia(string $method, string $url, array $data, string $from): TestResponse
    {
        return $this->from($from)->call($method, $url, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'text/html, application/xhtml+xml', 'HTTP_X_INERTIA' => 'true', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ], json_encode($data));
    }

    private function tickOn(): void
    {
        $this->inertia('POST', "/invoices/{$this->invoice->id}/late-claim", ['on' => true, 'fp' => $this->card()['fp']], "/invoices/{$this->invoice->id}")
            ->assertSessionHas('success', 'Added. Your next reminder will ask for £87.38 in late-payment charges.');
        $this->assertTrue(LateCharges::ticked($this->invoice));
    }

    public function test_saying_the_client_is_a_person_takes_the_tick_off_with_that_press_and_says_so(): void
    {
        $this->tickOn();
        $number = (string) $this->invoice->number;

        $this->inertia('PATCH', "/clients/{$this->acme->id}", ['client_type' => 'individual'], "/clients/{$this->acme->id}")
            ->assertSessionHas('success', "Saved. The late-payment tick on {$number} came off.");
        $this->assertFalse(LateCharges::ticked($this->invoice));
        $removed = AuditEvent::query()->where('action', 'invoice.late_claim_removed')->sole();
        $this->assertSame(['Invoice', $this->invoice->id, 'Not a business'], [$removed->subject_type, (int) $removed->subject_id, $removed->reason]);
        $this->assertSame(['person', false], [$this->card()['state'], $this->card()['on']]);
        // One-tap Send is no longer held back by a tick no one can see.
        $this->assertNotSame('You ticked late-payment charges for this invoice: look at the reminder on the invoice’s page before it goes.',
            app(InvoiceEmails::class)->oneTapProblem($this->invoice->fresh(), 'reminder'));

        // A business again: the charges are back, unticked, until you tick them.
        $this->inertia('PATCH', "/clients/{$this->acme->id}", ['client_type' => 'business'], "/clients/{$this->acme->id}")->assertSessionHas('success', 'Saved.');
        $card = $this->card();
        $this->assertSame(['ready', false, null], [$card['state'], $card['on'], $card['ticked_on']]);
    }

    public function test_their_own_terms_takes_the_tick_off_too_and_the_card_s_undo_does_not_bring_it_back(): void
    {
        $this->tickOn();
        $number = (string) $this->invoice->number;

        $this->inertia('PATCH', "/clients/{$this->acme->id}", ['own_interest_terms' => true], "/invoices/{$this->invoice->id}")
            ->assertSessionHas('success', "Saved. Late-payment charges won’t be shown for {$this->acme->name}. The late-payment tick on {$number} came off.");
        $this->assertFalse(LateCharges::ticked($this->invoice));
        $this->assertSame('Their terms set their own interest', AuditEvent::query()->where('action', 'invoice.late_claim_removed')->sole()->reason);

        // The card's Undo: the charges are shown again, unticked.
        $this->inertia('PATCH', "/clients/{$this->acme->id}", ['own_interest_terms' => null], "/invoices/{$this->invoice->id}")
            ->assertSessionHas('success', "Saved. Late-payment charges are shown for {$this->acme->name} again.");
        $this->assertSame(['ready', false], [$this->card()['state'], $this->card()['on']]);
    }

    public function test_a_change_that_keeps_the_charges_leaves_the_tick_alone(): void
    {
        $this->tickOn();
        $this->inertia('PATCH', "/clients/{$this->acme->id}", ['notes' => 'Pays on the 1st'], "/clients/{$this->acme->id}")->assertSessionHas('success', 'Saved.');
        $this->assertTrue(LateCharges::ticked($this->invoice));
        $this->assertSame(0, AuditEvent::query()->where('action', 'invoice.late_claim_removed')->count());
    }

    public function test_only_that_client_s_ticks_come_off_and_several_are_named(): void
    {
        $this->tickOn();
        $second = $this->lateInvoice(90000, '2026-10-05');
        $this->travelTo('2026-12-12 10:00:00');
        $fp = (string) $this->get("/invoices/{$second->id}")->viewData('page')['props']['issued']['late_charges']['fp'];
        $this->inertia('POST', "/invoices/{$second->id}/late-claim", ['on' => true, 'fp' => $fp], "/invoices/{$second->id}")->assertSessionHas('success');
        // Another business's ticked invoice stays ticked.
        $other = $this->lateInvoice(50000, '2026-10-04');
        $northern = Client::query()->create(['name' => 'Northern Stage Hire', 'client_type' => 'business', 'payment_terms_days' => 30]);
        // Set straight in the table: an issued invoice never changes through the app.
        Invoice::query()->whereKey($other->id)->update(['client_id' => $northern->id]);
        $this->jobOf($other)->forceFill(['client_id' => $northern->id])->save();
        $this->travelTo('2026-12-12 10:00:00');
        $fp = (string) $this->get("/invoices/{$other->id}")->viewData('page')['props']['issued']['late_charges']['fp'];
        $this->inertia('POST', "/invoices/{$other->id}/late-claim", ['on' => true, 'fp' => $fp], "/invoices/{$other->id}")->assertSessionHas('success');
        $this->assertSame(3, InvoiceLateClaim::query()->on()->count());

        $mine = Client::query()->whereKey($this->acme->id)->sole();
        $this->inertia('PATCH', "/clients/{$mine->id}", ['client_type' => 'individual'], "/clients/{$mine->id}")
            ->assertSessionHas('success', "Saved. The late-payment ticks on {$this->invoice->number} and {$second->fresh()->number} came off.");
        $this->assertSame([$other->id], InvoiceLateClaim::query()->on()->pluck('invoice_id')->all());
    }

    public function test_a_tick_still_on_without_charges_is_on_the_card_with_its_date_and_can_be_cleared(): void
    {
        // Ticked at 23:30 on 12 December (London is on GMT then, so still the 12th there).
        $this->travelTo('2026-12-12 23:30:00');
        $this->tickOn();
        $this->assertSame(['ready', true, '2026-12-12'], [$this->card()['state'], $this->card()['on'], $this->card()['ticked_on']]);

        // Their invoice's client becomes a person some other way (merged into one, say): the tick is still on, so the
        // card has it, with its date, and it can be cleared there.
        Client::query()->whereKey($this->acme->id)->update(['client_type' => 'individual']);
        $card = $this->card();
        $this->assertSame(['person', true, '2026-12-12'], [$card['state'], $card['on'], $card['ticked_on']]);
        $this->inertia('POST', "/invoices/{$this->invoice->id}/late-claim", ['on' => false, 'fp' => $card['fp']], "/invoices/{$this->invoice->id}")
            ->assertSessionHas('success', 'Taken off. Reminders won’t mention late-payment charges.');
        $this->assertFalse(LateCharges::ticked($this->invoice));
        $this->assertSame(['person', false, null], [$this->card()['state'], $this->card()['on'], $this->card()['ticked_on']]);
    }

    public function test_the_day_it_was_ticked_is_the_london_day(): void
    {
        $this->travelTo('2026-12-12 10:00:00');
        $this->tickOn();
        // Ticked at 23:30 by the clock on 30 June: 00:30 on 1 July in London (BST).
        InvoiceLateClaim::query()->where('invoice_id', $this->invoice->id)->update(['ticked_at' => '2026-06-30 23:30:00']);
        $this->assertSame('2026-07-01', $this->card()['ticked_on']);
    }

    /** The card's words for a kept tick, its date and "Clear the tick" in every state that carries no charges. */
    public function test_the_card_shows_a_kept_tick_in_every_state_without_charges(): void
    {
        $src = (string) file_get_contents(resource_path('js/components/invoice/late-charges.tsx'));
        $this->assertStringContainsString('const kept = lc.on ? clearTick(`You ticked these${tickedOn}. They won’t go in a reminder.`) : null;', $src);
        $this->assertStringContainsString('draft || kept ? (', $src);
        $this->assertSame(2, substr_count($src, '{kept}'), 'In the one-line states and the "Is it a business?" card');
        $this->assertStringContainsString('`You ticked these${tickedOn}. Your next reminder will ask for them. Untick to leave them out.`', $src);
        foreach (["'not_gbp'", "'no_client'", "'own_terms'", "'person'"] as $state) {
            $this->assertMatchesRegularExpression('/lc\.state === '.preg_quote($state, '/').'\)\s*return line\(/', $src);
        }
    }
}
