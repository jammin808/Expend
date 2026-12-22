<?php

namespace Tests\Feature;

use App\Domain\Ai\AiClient;
use App\Domain\Matching\MerchantKey;
use App\Domain\Matching\Suggester;
use App\Domain\Todo\Fingerprints;
use App\Domain\Todo\TodoList;
use App\Domain\Travel\TravelDays;
use App\Domain\Travel\TravelMatcher;
use App\Models\Account;
use App\Models\BankTransaction;
use App\Models\ImportBatch;
use App\Models\Setting;
use App\Models\TravelItem;
use App\Models\User;
use App\Models\WorkJob;
use App\Support\UkTaxYear;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeAiClient;
use Tests\TestCase;

/**
 * Most of the owner's hotel stays are for work. A stay with no job in Expend around any of its nights is "check",
 * not personal; its payment stays personal (unconfirmed) until the owner says what it was for.
 */
class HotelStaysForWorkTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->app->instance(AiClient::class, new FakeAiClient);
        Setting::put('home_postcode', 'SW1A 1AA');
        Setting::put('own_names', ['Alex Smith']);
        // London (home) and Leeds (far).
        $places = ['SW1A1AA' => [51.501, -0.1416], 'LS115QE' => [53.7787, -1.5578]];
        Http::fake(['api.postcodes.io/postcodes/*' => function ($request) use ($places) {
            $pc = strtoupper(str_replace(['%20', ' '], '', basename($request->url())));

            return isset($places[$pc])
                ? Http::response(['status' => 200, 'result' => ['latitude' => $places[$pc][0], 'longitude' => $places[$pc][1]]])
                : Http::response(['status' => 404, 'error' => 'Postcode not found'], 404);
        }]);
    }

    private function hotel(string $in, string $out, string $payment = 'paid', string $ref = 'PI-1'): TravelItem
    {
        return TravelItem::query()->create([
            'kind' => 'hotel', 'provider' => 'Premier Inn', 'reference' => $ref, 'starts_on' => $in, 'ends_on' => $out,
            'place' => 'Premier Inn Leeds City Centre', 'amount_minor' => 30000, 'currency' => 'GBP', 'payment' => $payment, 'source' => 'structured_data',
        ]);
    }

    private function tx(string $merchant, int $pence, string $date): BankTransaction
    {
        $account = Account::query()->firstOrCreate(['name' => 'Starling'], ['kind' => 'bank', 'provider' => 'starling']);
        $batch = ImportBatch::query()->firstOrCreate(['account_id' => $account->id, 'original_filename' => 't.csv'], ['file_sha256' => str_repeat('a', 64), 'stored_path' => 'x']);

        return BankTransaction::query()->create(['account_id' => $account->id, 'import_batch_id' => $batch->id, 'posted_on' => $date,
            'tax_year' => UkTaxYear::fromDate(new \DateTimeImmutable($date))->label(), 'description' => $merchant, 'counterparty' => $merchant,
            'merchant_key' => MerchantKey::from($merchant, $merchant), 'amount_pence' => $pence, 'raw' => [], 'fingerprint' => hash('sha256', (string) ++$this->n), 'occurrence' => 1]);
    }

    public function test_a_stay_with_no_job_around_it_is_to_check_and_its_payment_stays_personal_until_you_say(): void
    {
        $stay = $this->hotel('2025-05-09', '2025-05-11');
        $paid = $this->tx('PREMIER INN LEEDS', -30000, '2025-05-11');

        app(TravelMatcher::class)->suggest($stay);

        $s = $stay->fresh()->suggestion;
        $this->assertSame('review', $s['decision'], 'Check, not personal: most stays are for work');
        $this->assertNull($s['job_id']);
        $this->assertCount(2, array_filter($s['reasons'], fn ($r) => str_contains($r, 'Many of your stays are for work')), 'Both nights say why');
        $this->assertStringStartsWith('Night of Fri 9 May: Check, no job in Expend', $s['reasons'][0]);

        // Nothing is claimed without a job or your say: the payment is proposed as personal, unconfirmed.
        $lines = $paid->fresh()->allocations()->get();
        $this->assertSame([['personal', -30000, false]], $lines->map(fn ($a) => [$a->kind, $a->amount_pence, (bool) $a->confirmed_at])->all());
    }

    public function test_a_stay_with_no_job_and_no_payment_is_not_taken_for_client_booked_and_shows_as_no_payment_found(): void
    {
        $this->travel(-30);
        $stay = $this->hotel(now()->subDays(20)->format('Y-m-d'), now()->subDays(18)->format('Y-m-d'), 'pay_at_property');
        $this->travelBack();

        app(TravelMatcher::class)->suggest($stay);

        $stay->refresh();
        $this->assertSame('review', $stay->suggestion['decision'], 'Not client-booked: there is no job it could have been booked for');
        $this->assertContains('No matching payment found in your statements yet', $stay->suggestion['reasons']);
        $this->assertTrue($stay->paymentMissing(), 'It is no longer suggested personal, so a missing payment is worth a look');
        $this->assertTrue(TravelItem::query()->paymentMissing()->whereKey($stay->id)->exists());
    }

    public function test_a_stay_you_linked_to_a_job_on_other_dates_is_to_check_with_its_payment_still_personal(): void
    {
        $job = WorkJob::query()->create(['title' => 'Leeds arena', 'starts_on' => '2025-05-20', 'ends_on' => '2025-05-21', 'postcode' => 'LS11 5QE']);
        $stay = $this->hotel('2025-05-09', '2025-05-11');
        $stay->update(['work_job_id' => $job->id, 'job_linked_by' => 'you']);
        $paid = $this->tx('PREMIER INN LEEDS', -30000, '2025-05-11');

        app(TravelMatcher::class)->suggest($stay);

        $this->assertSame('review', $stay->fresh()->suggestion['decision']);
        $this->assertSame([['personal', -30000]], $paid->fresh()->allocations()->get()->map(fn ($a) => [$a->kind, $a->amount_pence])->all(),
            'No night is near the job, so nothing is claimed for it until you say');

        // And with no payment a week after check-out, it isn't taken for client-booked either.
        $this->travel(-30);
        $late = $this->hotel(now()->subDays(20)->format('Y-m-d'), now()->subDays(18)->format('Y-m-d'), 'unknown', 'PI-2');
        $this->travelBack();
        $late->update(['work_job_id' => $job->id, 'job_linked_by' => 'you']);
        app(TravelMatcher::class)->suggest($late);
        $this->assertSame('review', $late->fresh()->suggestion['decision']);
    }

    public function test_a_hotel_stay_to_check_has_a_business_button_on_the_to_do_list(): void
    {
        $this->actingAs(User::factory()->create());
        $stay = $this->hotel('2025-05-09', '2025-05-11');
        $paid = $this->tx('PREMIER INN LEEDS', -30000, '2025-05-11');
        $journey = TravelItem::query()->create(['kind' => 'train', 'provider' => 'LNER', 'reference' => 'T1', 'starts_on' => '2025-05-09',
            'amount_minor' => 5000, 'currency' => 'GBP', 'payment' => 'paid', 'source' => 'structured_data',
            'suggestion' => ['decision' => 'review', 'job_id' => null, 'reasons' => []]]);
        app(TravelMatcher::class)->suggest($stay);

        $items = collect(TodoList::build()['items'])->keyBy('key');
        $this->assertSame(['stay_business', 'stay_personal'], array_column($items['stay:'.$stay->id]['actions'], 'code'));
        $this->assertSame('Business', $items['stay:'.$stay->id]['actions'][0]['label']);
        $this->assertSame(['stay_business', 'stay_personal'], array_column($items['stay:'.$journey->id]['actions'], 'code'), 'A journey to check too');

        $fp = Fingerprints::of('stay_business', (string) $stay->id);
        $this->from('/todo')->post("/todo/stay_business/{$stay->id}", ['fp' => $fp])->assertSessionHas('success');

        $stay->refresh();
        $this->assertSame('business', $stay->decision);
        $this->assertNotNull($stay->decided_at);
        $lines = $paid->fresh()->allocations()->get();
        $this->assertSame([['business_expense', -30000, true]], $lines->map(fn ($a) => [$a->kind, $a->amount_pence, (bool) $a->confirmed_at])->all(),
            'Your press is your decision: the payment is business, confirmed');
        $this->assertNotContains('stay:'.$stay->id, array_column(TodoList::build()['items'], 'key'));

        // A second press (an old message) changes nothing.
        $this->from('/todo')->post("/todo/stay_business/{$stay->id}", ['fp' => $fp])->assertSessionHas('error', 'That’s already been dealt with.');

        // A journey to check can be made business from here too (it may have been for work with no job in Expend).
        $this->from('/todo')->post("/todo/stay_business/{$journey->id}", ['fp' => Fingerprints::of('stay_business', (string) $journey->id)])->assertSessionHas('success');
        $this->assertSame('business', $journey->fresh()->decision);
    }

    public function test_business_on_a_stay_with_a_personal_night_keeps_that_night_personal(): void
    {
        $this->actingAs(User::factory()->create());
        // A one-day job with no postcode: the nights before and after it are to check, the next one has no job.
        $job = WorkJob::query()->create(['title' => 'Gala', 'starts_on' => '2025-05-10', 'ends_on' => '2025-05-10']);
        $stay = $this->hotel('2025-05-09', '2025-05-12');
        $paid = $this->tx('PREMIER INN LEEDS', -30000, '2025-05-12');
        app(TravelMatcher::class)->suggest($stay);
        $this->assertSame(['decision' => 'review', 'business_nights' => 2, 'nights' => 3], array_intersect_key($stay->fresh()->suggestion, array_flip(['decision', 'business_nights', 'nights'])));

        $item = collect(TodoList::build()['items'])->firstWhere('key', 'stay:'.$stay->id);
        $this->assertSame('Business (2 of 3 nights)', $item['actions'][0]['label']);

        $this->from('/todo')->post("/todo/stay_business/{$stay->id}", ['fp' => Fingerprints::of('stay_business', (string) $stay->id)])->assertSessionHas('success');

        $stay->refresh();
        $this->assertSame(['mixed', 2, $job->id], [$stay->decision, $stay->business_nights, $stay->work_job_id]);
        $this->assertSame([['business_expense', -20000], ['personal', -10000]],
            $paid->fresh()->allocations()->orderBy('id')->get()->map(fn ($a) => [$a->kind, $a->amount_pence])->all(), 'The night with no job is not claimed');
    }

    public function test_a_stay_with_a_job_on_some_nights_keeps_its_extra_night_personal(): void
    {
        $job = WorkJob::query()->create(['title' => 'Leeds arena', 'starts_on' => '2025-05-10', 'ends_on' => '2025-05-12', 'postcode' => 'LS11 5QE']);
        $verdicts = app(TravelDays::class)->stayNights(['2025-05-08', '2025-05-09', '2025-05-10', '2025-05-11']);

        $this->assertSame(['personal', 'business', 'business', 'business'], array_column($verdicts, 'verdict'));
        $this->assertSame($job->id, $verdicts[1]['job']->id);
        $this->assertSame('no job that day or the next', $verdicts[0]['reason']);
        $this->assertSame([], app(TravelDays::class)->stayNights([]));
    }

    public function test_a_hotel_payment_with_no_job_around_it_is_personal_but_flagged_to_check(): void
    {
        $hotel = $this->tx('PREMIER INN MANCHESTER', -9500, '2025-07-01');
        $lunch = $this->tx('PRET A MANGER', -650, '2025-07-01');

        app(Suggester::class)->suggestFor(collect([$hotel, $lunch]));

        $a = $hotel->fresh()->allocations()->first();
        $this->assertSame('personal', $a->kind);
        $this->assertNull($a->confirmed_at);
        $this->assertStringStartsWith('Check: ', $a->reason);
        $this->assertStringContainsString('no job in Expend that night or the next: personal unless the stay was for work (many are)', $a->reason);

        // Only hotels: a meal with no job that day is still plainly personal.
        $this->assertStringNotContainsString('Check:', (string) $lunch->fresh()->allocations()->first()?->reason);
    }
}
