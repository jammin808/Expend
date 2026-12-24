<?php

namespace Tests\Feature\Mileage;

use App\Domain\Export\YearExporter;
use App\Domain\Intel\Cycle\CycleContext;
use App\Domain\Intel\Detectors\TravelDoubleClaim;
use App\Domain\Intel\FindingDraft;
use App\Domain\Jobs\JobCostRule;
use App\Domain\Jobs\JobTimeline;
use App\Domain\Ledger\AllocationWriter;
use App\Domain\Tax\MileageCalculator;
use App\Domain\Tax\TaxSavings;
use App\Domain\Todo\TodoList;
use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\BankTransaction;
use App\Models\Category;
use App\Models\ImportBatch;
use App\Models\JobLinkRestore;
use App\Models\MileageTrip;
use App\Models\Setting;
use App\Models\TaxYear;
use App\Models\Vehicle;
use App\Models\WorkJob;
use App\Support\UkTaxYear;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Feature\Charges\ChargeFixtures;
use Tests\TestCase;

/**
 * The edges of your rule for mileage trips: a move keeps a trip you marked personal personal (listed on the new job),
 * an edit keeps what's listed up to date, "Mark business" makes business your word, a locked year's listing shows and
 * says so, trips you accept are audited one by one, fuel beside simplified mileage is listed with a mixed fleet too
 * (a suggestion only), and every reader of trips leaves a personal trip out. Made-up data throughout.
 */
class TripBusinessRuleEdgesTest extends TestCase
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

    private function loose(string $miles = '84.0', string $on = '2026-06-03', ?string $decision = null): MileageTrip
    {
        return MileageTrip::query()->create(['vehicle_id' => $this->van()->id, 'trip_on' => $on, 'tax_year' => UkTaxYear::fromDate($on)->label(), 'from_place' => 'Home',
            'to_place' => 'Leeds Arena, LS2 8BY', 'miles' => $miles, 'purpose' => 'Arena load-in', 'decision' => $decision,
            'decided_by' => $decision ? 'you' : null, 'decided_at' => $decision ? now() : null]);
    }

    private function fields(MileageTrip $trip, ?WorkJob $job, array $over = []): array
    {
        return $over + ['vehicle_id' => $trip->vehicle_id, 'work_job_id' => $job?->id, 'trip_on' => $trip->trip_on->format('Y-m-d'), 'from_place' => $trip->from_place,
            'to_place' => $trip->to_place, 'miles' => (string) $trip->miles, 'purpose' => $trip->purpose, 'return_trip' => false];
    }

    private function later(int $minutes = 5): void
    {
        $now = CarbonImmutable::now()->addMinutes($minutes);
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);
    }

    private function listed(): array
    {
        TodoList::forget();

        return collect(TodoList::everything())->filter(fn ($i) => str_starts_with($i['key'], 'job_cost:trip:'))->values()->all();
    }

    private function lock(string $label = '2026-27'): void
    {
        $y = UkTaxYear::fromLabel($label);
        TaxYear::query()->updateOrCreate(['label' => $label], ['starts_on' => $y->startsOn()->format('Y-m-d'), 'ends_on' => $y->endsOn()->format('Y-m-d'),
            'locked_at' => now(), 'status' => 'filed']);
    }

    public function test_moving_a_trip_you_marked_personal_keeps_it_personal_and_lists_it_on_the_new_job(): void
    {
        $client = $this->client();
        $first = $this->job($client);
        $second = $this->job($client, '2026-06-04');
        $trip = $this->trip($first, '84.0');
        $this->post("/mileage/{$trip->id}/decide", ['decision' => 'personal']);
        $this->later();

        $this->patch("/mileage/{$trip->id}", $this->fields($trip->fresh(), $second))
            ->assertSessionHas('success', "Saved. It’s still personal, as you marked it. It’s on {$second->title} now, so it’s on your to-do list to check.");

        $trip->refresh();
        $this->assertSame(['personal', $second->id], [$trip->decision, (int) $trip->work_job_id], 'Your choice stands: a move says which job, not whether it was for work');
        $this->assertSame(0, (int) MileageCalculator::forYear('2026-27')['total_pence']);
        $this->assertSame(['trip:'.$trip->id.'|'.$second->id], array_keys(JobCostRule::listed()), 'Listed against the new job, not the old');
        $items = $this->listed();
        $this->assertSame(['job_cost:trip:'.$trip->id.':j'.$second->id], array_column($items, 'key'));
        $this->assertStringContainsString($second->title, $items[0]['title']);
    }

    public function test_moving_a_trip_with_no_decision_makes_it_business(): void
    {
        $client = $this->client();
        $first = $this->job($client);
        $second = $this->job($client, '2026-06-04');
        $trip = $this->trip($first, '84.0'); // on a job from before the rule: no decision
        $this->patch("/mileage/{$trip->id}", $this->fields($trip, $second))->assertSessionHas('success', 'Saved.');
        $this->assertSame('business', $trip->fresh()->decision, 'You put it on the new job: your rule makes it business');
    }

    public function test_editing_a_listed_trip_on_the_same_job_keeps_its_item_up_to_date(): void
    {
        $job = $this->job($this->client());
        $trip = $this->trip($job, '84.0');
        $this->post("/mileage/{$trip->id}/decide", ['decision' => 'personal']);
        $this->assertSame('/mileage?year=2026-27', $this->listed()[0]['href']);

        $this->patch("/mileage/{$trip->id}", $this->fields($trip->fresh(), $job, ['trip_on' => '2027-05-01', 'miles' => '90.0']))->assertSessionHas('success');

        $items = $this->listed();
        $this->assertCount(1, $items);
        $this->assertSame('/mileage?year=2027-28', $items[0]['href'], 'Opens the year the trip is in now');
        $this->assertStringContainsString('on 1 May 2027, 90 miles', $items[0]['title']);
        $this->assertSame('personal', $trip->fresh()->decision);
    }

    public function test_mark_business_on_a_trip_that_is_business_already_makes_it_your_word(): void
    {
        $job = $this->job($this->client());
        $trip = $this->loose('84.0', '2026-06-03', 'personal');
        $this->later();
        $this->patch("/mileage/{$trip->id}", $this->fields($trip, $job)); // linked: business, personal remembered
        $this->assertSame(1, JobLinkRestore::query()->where('subject_ref', 'trip:'.$trip->id)->count());

        $this->post("/mileage/{$trip->id}/decide", ['decision' => 'business'])->assertSessionHas('success', 'It’s a business trip already.');
        $this->assertSame(0, JobLinkRestore::query()->count(), 'Nothing to put back now: business is what you said');

        $this->later();
        $this->patch("/mileage/{$trip->id}", $this->fields($trip->fresh(), null));
        $this->assertSame('business', $trip->fresh()->decision, 'Taken off the job, it stays as you last said');
    }

    public function test_marking_business_takes_the_trip_off_what_is_listed_not_only_off_the_to_do_list(): void
    {
        $job = $this->job($this->client());
        $trip = $this->trip($job, '84.0');
        $this->post("/mileage/{$trip->id}/decide", ['decision' => 'personal']);
        $this->assertCount(1, JobCostRule::listed());
        $this->post("/mileage/{$trip->id}/decide", ['decision' => 'business']);
        $this->assertSame([], JobCostRule::listed(), 'Settled, not just hidden');
    }

    public function test_taking_a_trip_off_puts_back_who_decided_it_before(): void
    {
        $job = $this->job($this->client());
        $trip = $this->loose('84.0', '2026-06-03', 'personal');
        $trip->forceFill(['decided_by' => 'system'])->save();
        $this->later();
        $this->patch("/mileage/{$trip->id}", $this->fields($trip, $job));
        $this->assertSame(['business', 'you'], [$trip->fresh()->decision, $trip->fresh()->decided_by]);
        $this->later();
        $this->patch("/mileage/{$trip->id}", $this->fields($trip->fresh(), null));
        $this->assertSame(['personal', 'system'], [$trip->fresh()->decision, $trip->fresh()->decided_by]);
    }

    public function test_a_locked_year_leaves_a_trip_as_it_was_and_the_to_do_list_shows_it(): void
    {
        $job = $this->job($this->client());
        $trip = $this->loose(); // no decision
        $this->lock();
        DB::transaction(fn () => app(JobCostRule::class)->linkedTrip($trip, $job));
        $trip->forceFill(['work_job_id' => $job->id])->save(); // a future caller that puts it on the job

        $items = $this->listed();
        $this->assertSame(['job_cost:trip:'.$trip->id.':j'.$job->id], array_column($items, 'key'), 'A locked listing shows while the trip isn’t business');
        $this->assertStringContainsString('2026-27 is locked, so it was left as it was', $items[0]['detail']);
        $this->assertNull($trip->fresh()->decision);
    }

    public function test_taking_a_linked_trip_off_in_a_locked_year_changes_nothing_and_remembers(): void
    {
        $job = $this->job($this->client());
        $trip = $this->loose('84.0', '2026-06-03', 'personal');
        $this->later();
        $this->patch("/mileage/{$trip->id}", $this->fields($trip, $job));
        $this->lock();
        $said = DB::transaction(fn () => app(JobCostRule::class)->unlinkedTrip($trip->fresh(), $job->id));
        $this->assertSame('2026-27 is locked, so the trip stays business.', $said);
        $this->assertSame('business', $trip->fresh()->decision);
        $this->assertSame(1, JobLinkRestore::query()->count(), 'What it was stays remembered');
    }

    public function test_a_listed_personal_trip_says_when_its_year_is_locked(): void
    {
        $job = $this->job($this->client());
        $trip = $this->trip($job, '84.0');
        $this->post("/mileage/{$trip->id}/decide", ['decision' => 'personal']);
        $this->assertStringContainsString('mark it Business on the Mileage page', $this->listed()[0]['detail']);

        $this->lock();
        $detail = $this->listed()[0]['detail'];
        $this->assertStringContainsString('2026-27 is locked now, so it stays as it is', $detail);
        $this->assertStringContainsString('unlock the year to mark it Business', $detail);
    }

    public function test_trips_you_accept_from_your_jobs_are_audited_one_by_one(): void
    {
        Setting::put('home_postcode', 'LS6 2AB');
        foreach (['LS6 2AB' => [53.8222, -1.5719], 'LS2 8BY' => [53.8035, -1.5487]] as $pc => [$lat, $lng]) {
            DB::table('places')->insert(['postcode' => $pc, 'latitude' => $lat, 'longitude' => $lng, 'created_at' => now(), 'updated_at' => now()]);
        }
        $job = $this->job($this->client(), '2026-06-03', '2026-06-04', ['postcode' => 'LS2 8BY']);
        $this->post('/mileage/from-jobs', ['year' => '2026-27', 'vehicle_id' => $this->van()->id, 'job_ids' => [$job->id]])->assertSessionHas('success');

        $trips = MileageTrip::query()->where('work_job_id', $job->id)->orderBy('id')->get();
        $this->assertNotEmpty($trips);
        $events = AuditEvent::query()->where('action', 'mileage.created')->orderBy('id')->get();
        $this->assertSame($trips->pluck('id')->map(fn ($id) => (string) $id)->all(), $events->pluck('subject_id')->map(fn ($id) => (string) $id)->all());
        $this->assertSame('business', $events->first()->after['decision']);
        $this->assertStringContainsString('you ticked '.$job->title, (string) $events->first()->reason);
        $this->assertTrue(AuditEvent::query()->where('action', 'mileage.from_jobs')->exists());
    }

    /** A fuel payment, confirmed as a business cost, on a job or not. */
    private function fuel(int $pence, ?WorkJob $job, string $on = '2026-06-03'): BankTransaction
    {
        $acc = Account::query()->firstOrCreate(['name' => 'Starling'], ['kind' => 'bank']);
        $batch = ImportBatch::query()->firstOrCreate(['account_id' => $acc->id, 'original_filename' => 'fuel.csv'], ['file_sha256' => str_repeat('f', 64), 'stored_path' => 'x']);
        $t = BankTransaction::query()->create(['account_id' => $acc->id, 'import_batch_id' => $batch->id, 'posted_on' => $on, 'tax_year' => UkTaxYear::fromDate($on)->label(),
            'description' => 'SHELL LEEDS', 'merchant_key' => 'SHELL', 'amount_pence' => $pence, 'raw' => [], 'fingerprint' => md5('fuel'.(++$this->n)), 'occurrence' => 1]);
        app(AllocationWriter::class)->decide($t, AllocationWriter::lines($pence, 'business_expense', Category::query()->where('code', 'travel_fuel')->value('id'), $job?->id));

        return $t;
    }

    /** @return array<string, FindingDraft> */
    private function fuelFound(): array
    {
        return collect((new TravelDoubleClaim)->detect(new CycleContext))->filter(fn ($d) => str_starts_with($d->key, 'double:fuel:'))->keyBy('key')->all();
    }

    public function test_with_a_mixed_fleet_fuel_on_a_job_driven_on_simplified_mileage_is_listed_as_possible(): void
    {
        $van = $this->van();
        $car = Vehicle::query()->create(['name' => 'Car', 'type' => 'car_van', 'method' => 'actual']);
        $client = $this->client();
        $vanJob = $this->job($client);
        $carJob = $this->job($client, '2026-06-10');
        $bothJob = $this->job($client, '2026-06-12');
        $noTrips = $this->job($client, '2026-06-14');
        MileageTrip::query()->create(['vehicle_id' => $van->id, 'work_job_id' => $vanJob->id, 'trip_on' => '2026-06-03', 'tax_year' => '2026-27', 'from_place' => 'Home', 'to_place' => 'Leeds Arena', 'miles' => '84.0']);
        MileageTrip::query()->create(['vehicle_id' => $car->id, 'work_job_id' => $carJob->id, 'trip_on' => '2026-06-10', 'tax_year' => '2026-27', 'from_place' => 'Home', 'to_place' => 'Leeds Arena', 'miles' => '84.0']);
        MileageTrip::query()->create(['vehicle_id' => $van->id, 'work_job_id' => $bothJob->id, 'trip_on' => '2026-06-12', 'tax_year' => '2026-27', 'from_place' => 'Home', 'to_place' => 'Leeds Arena', 'miles' => '84.0']);
        MileageTrip::query()->create(['vehicle_id' => $car->id, 'work_job_id' => $bothJob->id, 'trip_on' => '2026-06-12', 'tax_year' => '2026-27', 'from_place' => 'Home', 'to_place' => 'Leeds Arena', 'miles' => '20.0']);
        $onVan = $this->fuel(-5000, $vanJob);
        $this->fuel(-4000, $carJob, '2026-06-10');
        $this->fuel(-3000, $bothJob, '2026-06-12');
        $this->fuel(-2000, $noTrips, '2026-06-14');
        $this->fuel(-1000, null, '2026-06-20');
        $before = [BankTransaction::query()->count(), DB::table('allocations')->count(), AuditEvent::query()->count()];

        $d = $this->fuelFound()['double:fuel:2026-27'] ?? null;
        $this->assertNotNull($d);
        $this->assertSame([-5000, 'possible', ['year:2026-27', 'tx:'.$onVan->id]], [$d->amountPence, $d->grade, $d->evidence], 'Only the fuel on the job driven on simplified mileage');
        $this->assertStringContainsString('if it was for a vehicle on actual costs, or a hire car, leave it', $d->detail);
        $this->assertSame($before, [BankTransaction::query()->count(), DB::table('allocations')->count(), AuditEvent::query()->count()], 'A suggestion: nothing changes');

        // That trip marked personal: no counted trip on the job, nothing to say.
        MileageTrip::query()->where('work_job_id', $vanJob->id)->update(['decision' => 'personal']);
        $this->assertSame([], $this->fuelFound());
    }

    public function test_every_reader_of_trips_leaves_a_personal_trip_out(): void
    {
        $job = $this->job($this->client());
        $this->trip($job, '84.0');
        $personal = $this->loose('5.0', '2026-06-05', 'personal');
        $onJob = $this->trip($job, '12.0', '2026-06-06');
        $onJob->forceFill(['decision' => 'personal', 'decided_by' => 'you', 'decided_at' => now()])->save();

        // TaxSavings: journeys counted.
        $r = TaxSavings::review('2026-27');
        $item = collect($r['items'] ?? $r)->firstWhere('id', 'vehicle-method-choice');
        $this->assertStringStartsWith('1 journeys', $item['finding']);

        // The job's timeline says a personal trip on it isn't counted.
        $this->assertStringContainsString('Personal: not counted', json_encode(JobTimeline::for($job), JSON_UNESCAPED_UNICODE));

        // The year's spreadsheet: "Personal" in the Job column for one with no job.
        $path = tempnam(sys_get_temp_dir(), 'yx').'.xlsx';
        YearExporter::write('2026-27', $path);
        $reader = new Reader;
        $reader->open($path);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            if ($sheet->getName() === 'Mileage') {
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = $row->toArray();
                }
            }
        }
        $reader->close();
        @unlink($path);
        $loose = collect($rows)->first(fn ($row) => in_array('Personal', $row, true));
        $this->assertNotNull($loose, 'The personal trip with no job says Personal');
        $this->assertContains('Personal: not counted', $loose);

        // The connections map marks it.
        $this->get('/connections?year=2026-27')->assertOk()->assertInertia(fn ($p) => $p->where('nodes', fn ($nodes) => collect($nodes)
            ->contains(fn ($n) => ($n['id'] ?? null) === 'mileage:'.$onJob->id && str_ends_with((string) $n['sub'], '· Personal'))));
        $this->assertNotNull($personal->fresh());
    }
}
