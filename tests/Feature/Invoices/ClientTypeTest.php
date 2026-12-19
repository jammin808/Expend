<?php

namespace Tests\Feature\Invoices;

use App\Domain\Clients\ClientMerge;
use App\Models\AuditEvent;
use App\Models\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Stage T1 test 21: a client's two new details, who they are (a business or a person) and whether your agreement sets
 * its own interest for late payment: saved from the client's page (or the invoice's late-payment card), audited, refused
 * in words when wrong, and carried by a merge.
 */
class ClientTypeTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create(['name' => 'Alex Smith']));
        $this->client = Client::query()->create(['name' => 'Acme Events']);
    }

    public function test_saved_audited_and_shown(): void
    {
        $this->from("/clients/{$this->client->id}")->patch("/clients/{$this->client->id}", ['client_type' => 'business'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Saved.');
        $this->assertSame('business', $this->client->fresh()->client_type);
        $event = AuditEvent::query()->where('action', 'client.updated')->sole();
        $this->assertEquals([['client_type' => null], ['client_type' => 'business']], [$event->before, $event->after]);

        // "Their terms set their own" (the invoice's card): its own words, and Undo puts it back.
        $this->from('/invoices/1')->patch("/clients/{$this->client->id}", ['own_interest_terms' => true])
            ->assertRedirect('/invoices/1')->assertSessionHas('success', 'Saved. Late-payment charges won’t be shown for Acme Events.');
        $this->assertTrue($this->client->fresh()->own_interest_terms);
        $this->patch("/clients/{$this->client->id}", ['own_interest_terms' => null])->assertSessionHas('success', 'Saved. Late-payment charges are shown for Acme Events again.');
        $this->assertNull($this->client->fresh()->own_interest_terms);
        $this->assertSame(3, AuditEvent::query()->where('action', 'client.updated')->count());

        // Sent again unchanged (the whole form): nothing changed, nothing audited.
        $this->patch("/clients/{$this->client->id}", ['name' => 'Acme Events', 'client_type' => 'business', 'own_interest_terms' => null])->assertSessionHas('success', 'Nothing changed.');
        $this->assertSame(3, AuditEvent::query()->where('action', 'client.updated')->count());

        $page = $this->get("/clients/{$this->client->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('clients/show', false))->viewData('page');
        $details = json_decode(json_encode($page['props']), true)['client'];
        $this->assertSame(['business', null], [$details['client_type'], $details['own_interest_terms']]);
    }

    public function test_a_wrong_value_is_refused_in_words(): void
    {
        $this->from("/clients/{$this->client->id}")->patch("/clients/{$this->client->id}", ['client_type' => 'charity'])
            ->assertSessionHasErrors(['client_type' => 'Pick a business or a person.']);
        $this->from("/clients/{$this->client->id}")->patch("/clients/{$this->client->id}", ['own_interest_terms' => 'perhaps'])
            ->assertSessionHasErrors('own_interest_terms');
        $this->assertNull($this->client->fresh()->client_type);
        $this->assertSame(0, AuditEvent::query()->where('action', 'client.updated')->count());
    }

    public function test_a_merge_carries_both(): void
    {
        $this->assertContains('client_type', ClientMerge::DETAILS);
        $this->assertContains('own_interest_terms', ClientMerge::DETAILS);
        $from = Client::query()->create(['name' => 'Acme Events Ltd', 'client_type' => 'business', 'own_interest_terms' => true]);
        app(ClientMerge::class)->merge($from, $this->client, 'The same client');
        $this->assertSame(['business', true], [$this->client->fresh()->client_type, $this->client->fresh()->own_interest_terms]);
    }
}
