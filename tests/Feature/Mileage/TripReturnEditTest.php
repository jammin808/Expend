<?php

namespace Tests\Feature\Mileage;

use App\Models\MileageTrip;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Charges\ChargeFixtures;
use Tests\TestCase;

/**
 * "Return trip" doubles the one-way miles when you add a trip. Editing a trip saves the miles as typed (the whole
 * trip), so saving an edit never doubles it again, even if the request says it's a return trip.
 */
class TripReturnEditTest extends TestCase
{
    use ChargeFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startCharges();
    }

    protected function tearDown(): void
    {
        $this->stopCharges();
        parent::tearDown();
    }

    private function van(): Vehicle
    {
        return Vehicle::query()->firstOrCreate(['name' => 'Van'], ['type' => 'car_van', 'method' => 'simplified']);
    }

    private function fields(array $over = []): array
    {
        return $over + ['vehicle_id' => $this->van()->id, 'trip_on' => '2026-06-03', 'from_place' => 'Home',
            'to_place' => 'Leeds Arena', 'miles' => '42.3', 'purpose' => 'Arena load-in'];
    }

    public function test_adding_a_return_trip_doubles_the_one_way_miles_once(): void
    {
        $this->post('/mileage', $this->fields(['return_trip' => true]))->assertSessionHas('success');

        $trip = MileageTrip::query()->sole();
        $this->assertSame('84.6', (string) $trip->miles);
        $this->assertSame('Arena load-in (return trip)', $trip->purpose);
    }

    public function test_editing_a_trip_never_doubles_its_miles_even_if_asked_to(): void
    {
        $this->post('/mileage', $this->fields(['return_trip' => true]));
        $trip = MileageTrip::query()->sole();

        // As the Mileage page's "Change this trip" sends it: the whole trip's miles, not a return trip.
        $this->patch("/mileage/{$trip->id}", $this->fields(['miles' => '84.6', 'purpose' => $trip->purpose, 'return_trip' => false]))
            ->assertSessionHas('success');
        $this->assertSame('84.6', (string) $trip->fresh()->miles);

        // An old page or another client still saying "return trip": the miles are kept as typed.
        $this->patch("/mileage/{$trip->id}", $this->fields(['miles' => '84.6', 'purpose' => $trip->purpose, 'return_trip' => true]))
            ->assertSessionHas('success');
        $this->assertSame('84.6', (string) $trip->fresh()->miles);
        $this->assertSame('Arena load-in (return trip)', $trip->fresh()->purpose, 'Not marked "(return trip)" twice');

        // Changing the miles on an edit saves them as typed.
        $this->patch("/mileage/{$trip->id}", $this->fields(['miles' => '90', 'purpose' => $trip->purpose, 'return_trip' => true]));
        $this->assertSame('90.0', (string) $trip->fresh()->miles);
    }

    public function test_a_purpose_already_marked_return_trip_is_not_marked_twice_when_added(): void
    {
        $this->post('/mileage', $this->fields(['purpose' => 'Load-in (return trip)', 'return_trip' => true]));

        $this->assertSame('Load-in (return trip)', MileageTrip::query()->sole()->purpose);
    }
}
