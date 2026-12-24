<?php

namespace Tests\Feature\Mileage;

use App\Domain\Charges\CostUnits;
use App\Domain\Intel\Cycle\CycleContext;
use App\Domain\Intel\Detectors\TravelDoubleClaim;
use App\Domain\Jobs\JobCostRule;
use App\Domain\Tax\MileageCalculator;
use App\Domain\Tax\ReturnSummary;
use App\Domain\Tax\TaxParameters;
use App\Domain\Todo\TodoList;
use App\Models\AuditEvent;
use App\Models\JobLinkRestore;
use App\Models\MileageTrip;
use App\Models\Setting;
use App\Models\TaxYear;
use App\Models\TravelItem;
use App\Models\Vehicle;
use App\Models\WorkJob;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Charges\ChargeFixtures;
use Tests\TestCase;

/**
 * Your rule "a cost linked to a job is a business expense", for mileage: a trip you put on a job (or accept from Expend's
 * list for a job) is a business trip; taking it off puts it back as it was, unless you changed it since; moving it
 * keeps it business. A trip you mark personal claims nothing and doesn't use up the 10,000 business miles; on a job,
 * your choice stands and is listed for you. Locked years never change. Trips as they were (no decision) count, as before.
 */
class TripBusinessRuleTest extends TestCase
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

    /** A trip with no job, as before this release (no decision), or with one. */
    private function loose(string $miles = '84.0', string $on = '2026-06-03', ?string $decision = null): MileageTrip
    {
        return MileageTrip::query()->create(['vehicle_id' => $this->van()->id, 'trip_on' => $on, 'tax_year' => '2026-27', 'from_place' => 'Home',
            'to_place' => 'Leeds Arena, LS2 8BY', 'miles' => $miles, 'purpose' => 'Arena load-in', 'decision' => $decision,
            'decided_by' => $decision ? 'you' : null, 'decided_at' => $decision ? now() : null]);
    }

    /** The trip's fields, as the Mileage page's "Change this trip" sends them, with the job you chose. */
    private function fields(MileageTrip $trip, ?WorkJob $job): array
    {
        return ['vehicle_id' => $trip->vehicle_id, 'work_job_id' => $job?->id, 'trip_on' => $trip->trip_on->format('Y-m-d'), 'from_place' => $trip->from_place,
            'to_place' => $trip->to_place, 'miles' => (string) $trip->miles, 'purpose' => $trip->purpose, 'return_trip' => false];
    }

    private function later(int $minutes = 5): void
    {
        $now = CarbonImmutable::now()->addMinutes($minutes);
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);
    }

    private function claim(MileageTrip $trip): int
    {
        return (int) MileageCalculator::forYear('2026-27')['trips']->firstWhere('id', $trip->id)['claim_pence'];
    }

    private function listed(): array
    {
        TodoList::forget();

        return collect(TodoList::everything())->filter(fn ($i) => str_starts_with($i['key'], 'job_cost:trip:'))->values()->all();
    }

    private function lock(): void
    {
        TaxYear::query()->updateOrCreate(['label' => '2026-27'], ['starts_on' => '2026-04-06', 'ends_on' => '2027-04-05', 'locked_at' => now(), 'status' => 'filed']);
    }

    public function test_a_personal_trip_claims_nothing_and_does_not_use_up_the_business_miles(): void
    {
        $rates = TaxParameters::for('2026-27')['mileage'];
        $this->loose('9000.0', '2026-05-01', 'personal');
        $business = $this->loose('2000.0', '2026-06-03');

        $year = MileageCalculator::forYear('2026-27');
        $this->assertSame(2000 * $rates['car_van_first'], $this->claim($business), 'All 2,000 business miles at the first rate: personal miles don’t count toward 10,000');
        $this->assertSame(2000 * $rates['car_van_first'], $year['total_pence']);
        $this->assertSame('2000.0', $year['total_miles'], 'Business miles only');
        $personal = $year['trips']->firstWhere('decision', 'personal');
        $this->assertSame(0, $personal['claim_pence']);
        $this->assertSame('Personal: not counted', $personal['note']);
        $this->assertSame(2000 * $rates['car_van_first'], ReturnSummary::for('2026-27')['mileage_pence'], 'The return follows');
    }

    public function test_trips_as_they_were_count_as_before(): void
    {
        $trip = $this->trip($this->job($this->client()), '84.0');
        $this->assertNull($trip->fresh()->decision, 'No migration or backfill reclassifies a trip');
        $this->assertSame((int) round(84 * TaxParameters::for('2026-27')['mileage']['car_van_first']), $this->claim($trip));
        $this->assertSame([$trip->id], array_map(fn ($r) => (int) substr($r, 5), array_column(CostUnits::forJob($trip->job), 'ref')), 'Still a cost of its job');
    }

    public function test_adding_a_trip_on_a_job_makes_it_business_and_one_without_stays_as_before(): void
    {
        $job = $this->job($this->client());
        $this->post('/mileage', ['vehicle_id' => $this->van()->id, 'work_job_id' => $job->id, 'trip_on' => '2026-06-03', 'from_place' => 'Home', 'to_place' => 'Leeds Arena',
            'miles' => '42', 'return_trip' => true])->assertSessionHas('success');
        $this->post('/mileage', ['vehicle_id' => $this->van()->id, 'trip_on' => '2026-06-04', 'from_place' => 'Home', 'to_place' => 'Supplier',
            'miles' => '10', 'return_trip' => false])->assertSessionHas('success');

        $on = MileageTrip::query()->where('work_job_id', $job->id)->firstOrFail();
        $this->assertSame(['business', 'you'], [$on->decision, $on->decided_by]);
        $this->assertNull(MileageTrip::query()->whereNull('work_job_id')->firstOrFail()->decision);
        $this->assertSame(0, JobLinkRestore::query()->count(), 'Nothing to put back: it was on the job from the start');
    }

    public function test_putting_a_trip_on_a_job_makes_it_business_audited_and_taking_it_off_puts_it_back(): void
    {
        $job = $this->job($this->client());
        $trip = $this->loose('84.0', '2026-06-03', 'personal');
        $this->assertSame(0, $this->claim($trip));

        $this->later();
        $this->patch("/mileage/{$trip->id}", $this->fields($trip, $job))->assertSessionHas('success', 'Saved. It’s a business trip now.');
        $trip->refresh();
        $this->assertSame(['business', 'you', $job->id], [$trip->decision, $trip->decided_by, (int) $trip->work_job_id]);
        $this->assertGreaterThan(0, $this->claim($trip));
        $event = AuditEvent::query()->where('action', 'mileage.decided')->latest('id')->firstOrFail();
        $this->assertSame('you', $event->actor);
        $this->assertEquals(['decision' => 'personal', 'decided_by' => 'you'], $event->before);
        $this->assertEquals(['decision' => 'business', 'decided_by' => 'you'], $event->after);
        $this->assertTrue(JobLinkRestore::query()->where('subject_ref', 'trip:'.$trip->id)->where('work_job_id', $job->id)->exists());

        $this->later();
        $this->patch("/mileage/{$trip->id}", $this->fields($trip, null))
            ->assertSessionHas('success', 'Saved. It’s back to personal, as it was before you put it on the job.');
        $this->assertSame('personal', $trip->fresh()->decision);
        $this->assertSame(0, $this->claim($trip));
        $this->assertStringStartsWith('Taken off '.$job->title, AuditEvent::query()->where('action', 'mileage.decided')->latest('id')->value('reason'));
        $this->assertSame(0, JobLinkRestore::query()->count());
    }

    public function test_a_trip_with_no_decision_put_on_a_job_and_taken_off_goes_back_to_no_decision(): void
    {
        $job = $this->job($this->client());
        $trip = $this->loose();
        $this->patch("/mileage/{$trip->id}", $this->fields($trip, $job))->assertSessionHas('success', 'Saved.');
        $this->assertSame('business', $trip->fresh()->decision);
        $this->later();
        $this->patch("/mileage/{$trip->id}", $this->fields($trip, null))->assertSessionHas('success');
        $this->assertNull($trip->fresh()->decision);
        $this->assertNull($trip->fresh()->decided_at);
    }

    public function test_a_change_you_made_since_the_link_stands_when_it_comes_off_the_job(): void
    {
        $job = $this->job($this->client());
        $trip = $this->loose('84.0', '2026-06-03', 'personal');
        $this->later();
        $this->patch("/mileage/{$trip->id}", $this->fields($trip, $job));
        // You decide it again since (personal, then business: your own answer, later than the link's).
        $this->later();
        $this->post("/mileage/{$trip->id}/decide", ['decision' => 'personal']);
        $this->later();
        $this->post("/mileage/{$trip->id}/decide", ['decision' => 'business']);

        $this->later();
        $this->patch("/mileage/{$trip->id}", $this->fields($trip->fresh(), null))->assertSessionHas('success', 'Saved.');
        $this->assertSame('business', $trip->fresh()->decision, 'Yours stands');
        $this->assertSame(0, JobLinkRestore::query()->count());
    }

    public function test_moving_a_trip_to_another_job_keeps_it_business_and_taking_it_off_still_puts_it_back(): void
    {
        $client = $this->client();
        $first = $this->job($client);
        $second = $this->job($client, '2026-06-04');
        $trip = $this->loose('84.0', '2026-06-03', 'personal');
        $this->later();
        $this->patch("/mileage/{$trip->id}", $this->fields($trip, $first));
        $this->later();
        $this->patch("/mileage/{$trip->id}", $this->fields($trip->fresh(), $second))->assertSessionHas('success');

        $this->assertSame(['business', $second->id], [$trip->fresh()->decision, (int) $trip->fresh()->work_job_id]);
        $this->assertSame([$second->id], JobLinkRestore::query()->where('subject_ref', 'trip:'.$trip->id)->pluck('work_job_id')->all(), 'What it was moves with it');

        $this->later();
        $this->patch("/mileage/{$trip->id}", $this->fields($trip->fresh(), null));
        $this->assertSame('personal', $trip->fresh()->decision, 'Back to how it was before either job');
    }

    public function test_marking_a_trip_on_a_job_personal_keeps_your_choice_and_lists_it_until_it_is_business_or_off_the_job(): void
    {
        $job = $this->job($this->client());
        $trip = $this->trip($job, '84.0');
        $this->assertSame([], $this->listed());

        $this->post("/mileage/{$trip->id}/decide", ['decision' => 'personal'])
            ->assertSessionHas('success', "Marked personal: it isn’t counted in your mileage claim. It’s still on {$job->title}, so it’s on your to-do list to check.");
        $trip->refresh();
        $this->assertSame(['personal', 'you', $job->id], [$trip->decision, $trip->decided_by, (int) $trip->work_job_id], 'Kept as you said, still on the job');
        $this->assertSame(0, $this->claim($trip));
        $this->assertSame([], array_column(CostUnits::forJob($job), 'ref'), 'Not a cost of the job: not charged, off drafts');
        $this->get('/jobs/'.$job->id)->assertInertia(fn ($p) => $p->where('totals.mileage_pence', 0)->where('mileage.0.decision', 'personal'));

        $items = $this->listed();
        $this->assertCount(1, $items);
        $this->assertSame('job_cost:trip:'.$trip->id.':j'.$job->id, $items[0]['key']);
        $this->assertSame('/mileage?year=2026-27', $items[0]['href']);
        $this->assertStringContainsString('mark it Business on the Mileage page', $items[0]['detail']);
        $this->assertSame('personal', AuditEvent::query()->where('action', 'mileage.decided')->latest('id')->value('after')['decision']);

        $this->post("/mileage/{$trip->id}/decide", ['decision' => 'business'])->assertSessionHas('success', 'Marked business: it counts in your mileage claim.');
        $this->assertSame([], $this->listed(), 'Business on its job: off the list');
        $this->assertSame([$trip->id], array_map(fn ($r) => (int) substr($r, 5), array_column(CostUnits::forJob($job), 'ref')));

        // Personal again, then taken off the job: off the list too.
        $this->post("/mileage/{$trip->id}/decide", ['decision' => 'personal']);
        $this->assertCount(1, $this->listed());
        $this->patch("/mileage/{$trip->id}", $this->fields($trip->fresh(), null));
        $this->assertSame('personal', $trip->fresh()->decision, 'Your choice stays');
        $this->assertSame([], $this->listed());
        $this->assertSame([], JobCostRule::listed());
    }

    public function test_a_locked_year_refuses_in_words_and_changes_nothing(): void
    {
        $job = $this->job($this->client());
        $trip = $this->loose();
        $this->lock();

        $this->from('/mileage?year=2026-27')->post("/mileage/{$trip->id}/decide", ['decision' => 'personal'])->assertRedirect('/mileage?year=2026-27')
            ->assertSessionHas('error', 'Tax year 2026-27 is locked, so its trips can’t be changed. Unlock it first.');
        $this->patch("/mileage/{$trip->id}", $this->fields($trip, $job))->assertStatus(422);
        $this->assertNull($trip->fresh()->decision);
        $this->assertNull($trip->fresh()->work_job_id);
        $this->assertFalse(AuditEvent::query()->where('action', 'mileage.decided')->exists());

        // The rule itself never changes a locked year: it lists it for you instead.
        $said = DB::transaction(fn () => app(JobCostRule::class)->linkedTrip($trip, $job));
        $this->assertStringContainsString('locked', (string) $said);
        $this->assertNull($trip->fresh()->decision);
        $this->assertSame('locked', JobCostRule::listed()['trip:'.$trip->id.'|'.$job->id]['why']);
    }

    public function test_trips_you_accept_from_the_jobs_list_are_business(): void
    {
        Setting::put('home_postcode', 'LS6 2AB');
        foreach (['LS6 2AB' => [53.8222, -1.5719], 'LS2 8BY' => [53.8035, -1.5487]] as $pc => [$lat, $lng]) {
            DB::table('places')->insert(['postcode' => $pc, 'latitude' => $lat, 'longitude' => $lng, 'created_at' => now(), 'updated_at' => now()]);
        }
        $job = $this->job($this->client(), '2026-06-03', null, ['postcode' => 'LS2 8BY']);
        $this->post('/mileage/from-jobs', ['year' => '2026-27', 'vehicle_id' => $this->van()->id, 'job_ids' => [$job->id]])->assertSessionHas('success');

        $trips = MileageTrip::query()->where('work_job_id', $job->id)->get();
        $this->assertNotEmpty($trips);
        $this->assertSame(['business'], $trips->pluck('decision')->unique()->values()->all());
        $this->assertSame(['you'], $trips->pluck('decided_by')->unique()->values()->all());
    }

    public function test_a_personal_trip_is_not_claimed_twice(): void
    {
        $job = $this->job($this->client());
        $trip = $this->trip($job, '84.0');
        TravelItem::query()->create(['kind' => 'rail', 'provider' => 'Trainline', 'status' => 'booked', 'starts_on' => '2026-06-03', 'amount_minor' => 6000, 'currency' => 'GBP',
            'source' => 'manual', 'evidence' => [], 'work_job_id' => $job->id, 'decision' => 'business', 'decided_at' => now(), 'destination' => 'Leeds']);
        $keys = fn () => array_map(fn ($d) => $d->key, (new TravelDoubleClaim)->detect(new CycleContext));
        $this->assertContains('double:trip:'.$trip->id, $keys());

        $trip->forceFill(['decision' => 'personal', 'decided_by' => 'you', 'decided_at' => now()])->save();
        $this->assertNotContains('double:trip:'.$trip->id, $keys(), 'A personal trip claims nothing');
    }

    public function test_removing_a_trip_clears_what_was_remembered_and_listed(): void
    {
        $job = $this->job($this->client());
        $trip = $this->loose('84.0', '2026-06-03', 'personal');
        $this->later();
        $this->patch("/mileage/{$trip->id}", $this->fields($trip, $job));
        $this->post("/mileage/{$trip->id}/decide", ['decision' => 'personal']);
        $this->assertNotSame([], JobCostRule::listed());

        $this->delete("/mileage/{$trip->id}")->assertSessionHas('success', 'Trip removed.');
        $this->assertSame(0, JobLinkRestore::query()->count());
        $this->assertSame([], JobCostRule::listed());
        $this->post("/mileage/{$trip->id}/decide", ['decision' => 'business'])->assertSessionHas('error');
    }

    public function test_the_mileage_page_shows_business_or_personal(): void
    {
        $job = $this->job($this->client());
        $this->trip($job, '84.0');
        $this->loose('10.0', '2026-06-04', 'personal');
        $this->get('/mileage?year=2026-27')->assertOk()->assertInertia(fn ($p) => $p
            ->where('trips.0.decision', null)->where('trips.1.decision', 'personal')->where('trips.0.vehicle_id', $this->van()->id)
            ->where('total_miles', '84.0'));
    }

    public function test_a_listed_trip_adds_at_most_one_query_to_the_list(): void
    {
        $job = $this->job($this->client());
        $other = $this->trip($job, '10.0', '2026-06-05');
        $count = function (): int {
            TodoList::forget();
            DB::flushQueryLog();
            DB::enableQueryLog();
            TodoList::build();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        JobCostRule::flag('tx:999999', $job->id, 'personal', 'Something · £1.00'); // something listed already
        $before = $count();
        $other->forceFill(['decision' => 'personal'])->save();
        JobCostRule::flag('trip:'.$other->id, $job->id, 'personal', JobCostRule::tripWords($other), '2026-27');
        $this->assertLessThanOrEqual($before + 1, $count());
    }
}
