<?php

namespace Tests\Feature;

use App\Domain\Ai\AiClient;
use App\Domain\Documents\DocumentIntake;
use App\Domain\Matching\MerchantKey;
use App\Domain\Todo\Fingerprints;
use App\Domain\Todo\TodoList;
use App\Domain\Travel\TravelMatcher;
use App\Domain\Travel\TravelReader;
use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\BankTransaction;
use App\Models\Document;
use App\Models\ImportBatch;
use App\Models\Invoice;
use App\Models\Setting;
use App\Models\TodoDismissal;
use App\Models\TravelItem;
use App\Models\User;
use App\Models\Verification;
use App\Models\WorkJob;
use App\Support\UkTaxYear;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeAiClient;
use Tests\TestCase;

/**
 * Journeys (Dec 2026): times in the booking data read with their time zone, one record per journey however many emails
 * mention it, ledger:travel-doubles to tidy what was saved before, and "Check" for a journey with no job near a hotel
 * stay or a station you work at.
 */
class TravelDoublesTest extends TestCase
{
    use RefreshDatabase;

    private FakeAiClient $ai;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->ai = new FakeAiClient;
        $this->app->instance(AiClient::class, $this->ai);
        Setting::put('anthropic_api_key', 'sk-ant-test');
        Setting::put('ai_extraction', 'on_demand');
        Http::fake(['api.postcodes.io/*' => Http::response(['error' => 'Invalid postcode'], 404)]);
    }

    private function leg(string $departs, string $from = 'Leeds', string $to = 'York', ?string $ref = 'MP1001'): array
    {
        return array_filter(['@context' => 'http://schema.org', '@type' => 'TrainReservation', 'reservationNumber' => $ref,
            'reservationStatus' => 'http://schema.org/ReservationConfirmed', 'underName' => ['name' => 'Alex Smith'],
            'reservationFor' => ['departureTime' => $departs, 'departureStation' => ['name' => $from], 'arrivalStation' => ['name' => $to]]]);
    }

    /** An email with booking data, as Trainline sends. */
    private function dataEmail(array $legs, string $sent = 'Mon, 1 Jun 2026 10:00:00 +0000'): Document
    {
        $ld = json_encode($legs);
        $raw = "From: Trainline <noreply@trainline.com>\r\nSubject: Your booking\r\nDate: {$sent}\r\nContent-Type: text/html; charset=utf-8\r\n\r\n"
            ."<html><head><script type=\"application/ld+json\">{$ld}</script></head><body>Your tickets</body></html>\r\n";

        return app(DocumentIntake::class)->store($raw, 'b'.(++$this->n).'.eml', 'message/rfc822', 'gmail',
            ['from' => 'Trainline <noreply@trainline.com>', 'received_at' => date('Y-m-d H:i:s', strtotime($sent))]);
    }

    /** An e-ticket email with no booking data: read by AI (scripted), which finds no reference. */
    private function aiEmail(string $date, string $time, string $sent = 'Tue, 2 Jun 2026 10:00:00 +0000', ?int $amount = 1240): Document
    {
        $day = date('j F Y', strtotime($date));
        $raw = "From: Trainline <noreply@trainline.com>\r\nSubject: Your e-ticket\r\nDate: {$sent}\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n"
            ."Your e-ticket for Alex Smith\r\nTravel date {$day}\r\nLeeds to York, departs {$time}\r\nTotal £12.40\r\n";
        $doc = app(DocumentIntake::class)->store($raw, 'e'.(++$this->n).'.eml', 'message/rfc822', 'gmail',
            ['from' => 'Trainline <noreply@trainline.com>', 'received_at' => date('Y-m-d H:i:s', strtotime($sent))]);
        $this->ai->responses[] = FakeAiClient::json(['items' => [[
            'kind' => 'rail', 'provider' => 'Trainline', 'reference' => null, 'status' => 'booked', 'starts_on' => $date, 'ends_on' => null, 'start_time' => $time,
            'place' => 'Leeds', 'destination' => 'York', 'postcode' => null, 'amount_minor' => $amount, 'currency' => 'GBP', 'payment' => 'unknown',
            'booked_for' => 'Alex Smith', 'booker' => null,
            'quotes' => ['starts_on' => "Travel date {$day}", 'ends_on' => null, 'amount' => 'Total £12.40', 'reference' => null, 'place' => 'Leeds to York', 'payment' => null],
        ]]]);

        return $doc;
    }

    /** Any email read by AI (scripted): the row as given, over a booked Leeds to York journey for Alex Smith. */
    private function aiCopy(array $row, string $text, string $sent = 'Wed, 3 Jun 2026 10:00:00 +0000'): Document
    {
        $raw = "From: Trainline <noreply@trainline.com>\r\nSubject: Your journey\r\nDate: {$sent}\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n{$text}\r\n";
        $doc = app(DocumentIntake::class)->store($raw, 'a'.(++$this->n).'.eml', 'message/rfc822', 'gmail',
            ['from' => 'Trainline <noreply@trainline.com>', 'received_at' => date('Y-m-d H:i:s', strtotime($sent))]);
        $this->ai->responses[] = FakeAiClient::json(['items' => [$row + [
            'kind' => 'rail', 'provider' => 'Trainline', 'reference' => null, 'status' => 'booked', 'starts_on' => '2026-06-08', 'ends_on' => null, 'start_time' => '08:32',
            'place' => 'Leeds', 'destination' => 'York', 'postcode' => null, 'amount_minor' => null, 'currency' => 'GBP', 'payment' => 'unknown',
            'booked_for' => 'Alex Smith', 'booker' => null,
            'quotes' => ['starts_on' => null, 'ends_on' => null, 'amount' => null, 'reference' => null, 'place' => null, 'payment' => null],
        ]]]);

        return $doc;
    }

    private function read(Document $doc): array
    {
        return app(TravelReader::class)->read($doc);
    }

    private function tx(string $merchant, int $pence, string $date): BankTransaction
    {
        $account = Account::query()->firstOrCreate(['name' => 'Starling'], ['kind' => 'bank', 'provider' => 'starling']);
        $batch = ImportBatch::query()->firstOrCreate(['account_id' => $account->id, 'original_filename' => 't.csv'], ['file_sha256' => str_repeat('a', 64), 'stored_path' => 'x']);

        return BankTransaction::query()->create(['account_id' => $account->id, 'import_batch_id' => $batch->id, 'posted_on' => $date,
            'tax_year' => UkTaxYear::fromDate(new \DateTimeImmutable($date))->label(), 'description' => $merchant, 'counterparty' => $merchant,
            'merchant_key' => MerchantKey::from($merchant, $merchant), 'amount_pence' => $pence, 'raw' => [], 'fingerprint' => hash('sha256', (string) ++$this->n), 'occurrence' => 1]);
    }

    private function journey(array $extra = []): TravelItem
    {
        return TravelItem::query()->create($extra + ['kind' => 'rail', 'provider' => 'Trainline', 'status' => 'booked', 'starts_on' => '2026-06-08',
            'start_time' => '08:32', 'place' => 'Leeds', 'destination' => 'York', 'currency' => 'GBP', 'payment' => 'unknown', 'source' => 'ai', 'evidence' => []]);
    }

    public function test_times_with_a_zone_are_read_as_london_time_and_others_as_written(): void
    {
        $read = fn (string $t) => array_map(fn ($i) => [$i['starts_on'], $i['start_time']],
            TravelReader::fromStructuredData('<script type="application/ld+json">'.json_encode($this->leg($t)).'</script>', 'Trainline'))[0];

        $this->assertSame(['2026-06-08', '08:32'], $read('2026-06-08T07:32:00Z'), 'UTC in summer is an hour behind London');
        $this->assertSame(['2026-06-08', '08:32'], $read('2026-06-08T07:32:00+00:00'));
        $this->assertSame(['2026-06-08', '08:32'], $read('2026-06-08T08:32:00+01:00'));
        $this->assertSame(['2026-06-08', '08:32'], $read('2026-06-08T08:32:00'), 'No zone: already local');
        $this->assertSame(['2026-01-08', '07:32'], $read('2026-01-08T07:32:00Z'), 'In winter London is on UTC');
        $this->assertSame(['2026-06-09', '00:30'], $read('2026-06-08T23:30:00Z'), 'Just after midnight in London is the next day');
        $this->assertSame(['2026-06-08', null], $read('2026-06-08'));

        $hotel = ['@type' => 'LodgingReservation', 'reservationNumber' => 'H1', 'checkinDate' => '2026-06-08T23:30:00Z', 'checkoutDate' => '2026-06-10T10:00:00Z',
            'reservationFor' => ['name' => 'Hotel X']];
        $stay = TravelReader::fromStructuredData('<script type="application/ld+json">'.json_encode($hotel).'</script>', 'Booking.com')[0];
        $this->assertSame(['2026-06-08', '2026-06-10'], [$stay['starts_on'], $stay['ends_on']], 'A hotel’s dates are as written');

        $old = TravelReader::fromStructuredData('<script type="application/ld+json">'.json_encode($this->leg('2026-06-08T07:32:00Z')).'</script>', 'Trainline', true)[0];
        $this->assertSame('07:32', $old['start_time'], 'The old reading, to find journeys saved before');
    }

    public function test_the_booking_data_and_an_ai_read_of_another_email_are_one_journey_either_way_round(): void
    {
        // Booking data first, then the e-ticket read by AI: the checked details stay, the gaps are filled.
        $this->read($this->dataEmail([$this->leg('2026-06-08T07:32:00Z')]));
        $this->read($this->aiEmail('2026-06-08', '08:32'));
        $one = TravelItem::query()->sole();
        $this->assertSame(['structured_data', 'MP1001', '08:32', 1240], [$one->source, $one->reference, $one->start_time, $one->amount_minor]);
        $this->assertTrue($one->evidence['reference']['verified'], 'The reference keeps its evidence from the booking data');
        $this->assertTrue($one->evidence['amount']['verified'], 'The price keeps its own, from the e-ticket');
        $this->assertSame(0, $one->unverified_count);

        // The other way round: the AI copy gains the reference and the booking data's details.
        $one->delete();
        $this->read($this->aiEmail('2026-07-01', '09:15', 'Tue, 2 Jun 2026 10:00:00 +0000'));
        $this->read($this->dataEmail([$this->leg('2026-07-01T08:15:00Z')], 'Wed, 3 Jun 2026 10:00:00 +0000'));
        $one = TravelItem::query()->sole();
        $this->assertSame(['structured_data', 'MP1001', '09:15', 1240], [$one->source, $one->reference, $one->start_time, $one->amount_minor]);
    }

    public function test_a_day_return_on_one_reference_stays_two_journeys(): void
    {
        $this->read($this->dataEmail([$this->leg('2026-06-08T07:32:00Z'), $this->leg('2026-06-08T17:05:00Z', 'York', 'Leeds')]));

        $this->assertSame([['Leeds', '08:32'], ['York', '18:05']], TravelItem::query()->orderBy('start_time')->get()->map(fn ($t) => [$t->place, $t->start_time])->all());

        // Reading the email again changes nothing.
        $this->read(Document::query()->latest('id')->first());
        $this->assertSame(2, TravelItem::query()->count());
    }

    public function test_two_unreferenced_journeys_on_one_day_are_not_merged(): void
    {
        $this->read($this->aiEmail('2026-06-08', '08:32', amount: null));
        $doc = $this->aiEmail('2026-06-08', '17:05', amount: null);
        $this->read($doc);

        $this->assertSame(['08:32', '17:05'], TravelItem::query()->orderBy('start_time')->pluck('start_time')->all());
    }

    public function test_reading_a_corrected_time_again_updates_the_journey_instead_of_adding_one(): void
    {
        $doc = $this->dataEmail([$this->leg('2026-06-08T07:32:00Z')]);
        // As saved before: the time taken as written.
        $old = $this->journey(['source' => 'structured_data', 'reference' => 'MP1001', 'start_time' => '07:32', 'document_id' => $doc->id, 'source_sent_at' => $doc->received_at]);

        $this->read($doc);

        $this->assertSame([$old->id, '08:32'], [TravelItem::query()->sole()->id, TravelItem::query()->sole()->start_time]);
    }

    /** As production had them before the fix: a time read as written, and copies from two emails. */
    private function oldState(): array
    {
        $doc = $this->dataEmail([$this->leg('2026-06-08T07:32:00Z'), $this->leg('2026-01-10T09:00:00Z', 'Leeds', 'Hull', 'MP2002')]);
        $summer = $this->journey(['source' => 'structured_data', 'reference' => 'MP1001', 'start_time' => '07:32', 'document_id' => $doc->id,
            'evidence' => ['reference' => ['quote' => null, 'verified' => true, 'note' => null]]]);
        $summerAi = $this->journey(['booked_for' => 'Alex Smith', 'amount_minor' => 1240,
            'evidence' => ['amount' => ['quote' => 'Total £12.40', 'verified' => true, 'note' => null]]]);
        $winter = $this->journey(['source' => 'structured_data', 'reference' => 'MP2002', 'starts_on' => '2026-01-10', 'start_time' => '09:00', 'destination' => 'Hull', 'document_id' => $doc->id]);
        $winterAi = $this->journey(['starts_on' => '2026-01-10', 'start_time' => '09:00', 'destination' => ' hull ']);
        Verification::query()->create(['subject_type' => 'travel_item', 'subject_id' => $winterAi->id, 'status' => 'verified', 'method' => 'source_text', 'checks' => [], 'summary' => 'x', 'checked_at' => now()]);
        TodoDismissal::query()->create(['key' => 'stay:'.$winterAi->id, 'note' => 'Later']);

        return [$summer, $summerAi, $winter, $winterAi];
    }

    public function test_the_tidy_command_changes_nothing_without_apply(): void
    {
        [$summer] = $this->oldState();
        $state = fn () => TravelItem::query()->orderBy('id')->get()->map(fn ($t) => [$t->id, $t->starts_on->format('Y-m-d'), $t->start_time, $t->reference, $t->booked_for])->all();
        $before = $state();
        $events = AuditEvent::query()->count();

        $this->assertSame(0, Artisan::call('ledger:travel-doubles'));
        $out = Artisan::output();

        $this->assertStringContainsString('Dry run', $out);
        $this->assertStringContainsString("journey {$summer->id} Leeds → York: 2026-06-08 07:32 → 2026-06-08 08:32", $out);
        $this->assertStringContainsString('times corrected 1; doubles found 2; merged 2; skipped 0', $out);
        $this->assertSame($before, $state());
        $this->assertSame($events, AuditEvent::query()->count());
    }

    public function test_the_tidy_command_corrects_times_merges_doubles_audits_and_can_run_again(): void
    {
        [$summer, $summerAi, $winter, $winterAi] = $this->oldState();

        Artisan::call('ledger:travel-doubles', ['--apply' => true]);
        $this->assertStringContainsString('times corrected 1; doubles found 2; merged 2; skipped 0', Artisan::output());

        $this->assertSame([$summer->id, $winter->id], TravelItem::query()->orderBy('id')->pluck('id')->all(), 'The booking-data copies are kept');
        $kept = $summer->fresh();
        $this->assertSame(['08:32', 'Alex Smith', 1240], [$kept->start_time, $kept->booked_for, $kept->amount_minor], 'The AI copy’s details fill the gaps');
        $this->assertTrue($kept->evidence['amount']['verified']);
        $this->assertSame('personal', $kept->suggestion['decision'], 'Suggested again: no job, no stay, no work station');

        $corrected = AuditEvent::query()->where('action', 'travel.corrected')->sole();
        $this->assertSame(['system', ['starts_on' => '2026-06-08', 'start_time' => '07:32'], ['starts_on' => '2026-06-08', 'start_time' => '08:32']],
            [$corrected->actor, $corrected->before, $corrected->after]);
        $merges = AuditEvent::query()->where('action', 'travel.merged')->orderBy('id')->get();
        $this->assertSame([[$summer->id, $summerAi->id], [$winter->id, $winterAi->id]], $merges->map(fn ($e) => [$e->after['kept_id'], $e->after['merged_id']])->all());
        $this->assertSame(['system', 'system'], $merges->pluck('actor')->all());

        $this->assertSame(0, Verification::query()->where('subject_id', $winterAi->id)->where('subject_type', 'travel_item')->count(), 'Its own checks go with it');
        $this->assertSame(['stay:'.$winter->id], TodoDismissal::query()->pluck('key')->all(), 'A to-do you set aside moves to the kept copy');

        // Again: nothing more to do.
        $events = AuditEvent::query()->whereIn('action', ['travel.corrected', 'travel.merged'])->count();
        Artisan::call('ledger:travel-doubles', ['--apply' => true]);
        $this->assertStringContainsString('times corrected 0; doubles found 0; merged 0', Artisan::output());
        $this->assertSame($events, AuditEvent::query()->whereIn('action', ['travel.corrected', 'travel.merged'])->count());
    }

    public function test_copies_you_decided_or_with_a_payment_are_never_deleted(): void
    {
        // One decided: it's the one kept, whichever source.
        $data = $this->journey(['source' => 'structured_data', 'reference' => 'MP1']);
        $decided = $this->journey(['decision' => 'business', 'decided_at' => now(), 'note' => 'Crew call']);
        // Both decided: left alone.
        $this->journey(['starts_on' => '2026-06-09', 'decision' => 'business', 'decided_at' => now()]);
        $this->journey(['starts_on' => '2026-06-09', 'decision' => 'personal', 'decided_at' => now()]);
        // The extra copy has a payment: kept, and said why.
        $this->journey(['starts_on' => '2026-06-10', 'source' => 'structured_data', 'reference' => 'MP3']);
        $paid = $this->journey(['starts_on' => '2026-06-10', 'bank_transaction_id' => $this->tx('TRAINLINE', -1240, '2026-06-01')->id]);

        Artisan::call('ledger:travel-doubles', ['--apply' => true]);
        $out = Artisan::output();

        $this->assertNull($data->fresh(), 'The undecided copy goes');
        $this->assertSame(['business', 'Crew call', null], [$decided->fresh()->decision, $decided->fresh()->note, $decided->fresh()->reference], 'A decided copy is never changed');
        $this->assertSame(2, TravelItem::query()->whereDate('starts_on', '2026-06-09')->count());
        $this->assertNotNull($paid->fresh());
        $this->assertStringContainsString('skipped 1: more than one copy decided by you', $out);
        $this->assertStringContainsString('skipped 1: linked to a payment', $out);
    }

    public function test_a_journey_with_no_job_near_a_hotel_stay_is_to_check_and_its_payment_stays_personal(): void
    {
        TravelItem::query()->create(['kind' => 'hotel', 'provider' => 'Premier Inn', 'reference' => 'PI-9', 'starts_on' => '2026-06-09', 'ends_on' => '2026-06-11',
            'place' => 'Premier Inn York', 'payment' => 'unknown', 'source' => 'structured_data']);
        $paid = $this->tx('TRAINLINE', -1240, '2026-06-07');
        $before = $this->journey(['amount_minor' => 1240, 'payment' => 'paid']);
        $after = $this->journey(['starts_on' => '2026-06-12']);
        $checkout = $this->journey(['starts_on' => '2026-06-11', 'start_time' => '17:00']);
        $matcher = app(TravelMatcher::class);
        foreach ([$before, $after, $checkout] as $j) {
            $matcher->suggest($j);
        }

        $s = $before->fresh()->suggestion;
        $this->assertSame('review', $s['decision'], 'The day before check-in');
        $this->assertSame('Check, no job in Expend that day, but a hotel stay at Premier Inn York 9 Jun–11 Jun: business if the trip was for work', $s['reasons'][0]);
        $this->assertSame('review', $checkout->fresh()->suggestion['decision'], 'Check-out day');
        $this->assertSame('personal', $after->fresh()->suggestion['decision'], 'The day after check-out');

        // Nothing points to a job, so the payment is proposed as personal, and it's never taken for client-booked.
        $this->assertSame($paid->id, $before->fresh()->bank_transaction_id);
        $this->assertSame([['personal', false]], $paid->fresh()->allocations()->get()->map(fn ($a) => [$a->kind, (bool) $a->confirmed_at])->all());
    }

    public function test_a_cancelled_or_personal_stay_does_not_count(): void
    {
        TravelItem::query()->create(['kind' => 'hotel', 'provider' => 'Premier Inn', 'reference' => 'PI-1', 'starts_on' => '2026-06-08', 'ends_on' => '2026-06-09',
            'payment' => 'unknown', 'source' => 'structured_data', 'status' => 'cancelled']);
        TravelItem::query()->create(['kind' => 'hotel', 'provider' => 'Premier Inn', 'reference' => 'PI-2', 'starts_on' => '2026-06-08', 'ends_on' => '2026-06-09',
            'payment' => 'unknown', 'source' => 'structured_data', 'decision' => 'personal', 'decided_at' => now()]);
        $j = $this->journey();
        app(TravelMatcher::class)->suggest($j);

        $this->assertSame('personal', $j->fresh()->suggestion['decision']);
    }

    public function test_a_journey_to_a_station_you_work_at_is_to_check_and_a_job_that_day_still_makes_it_business(): void
    {
        $to = $this->journey(['destination' => 'birmingham  INTERNATIONAL']);
        $from = $this->journey(['starts_on' => '2026-06-09', 'place' => 'Coventry Arena', 'destination' => 'Leeds']);
        $near = $this->journey(['starts_on' => '2026-06-10', 'destination' => 'Birmingham New Street']);
        $matcher = app(TravelMatcher::class);
        foreach ([$to, $from, $near] as $j) {
            $matcher->suggest($j);
        }

        $this->assertSame('review', $to->fresh()->suggestion['decision']);
        $this->assertSame('Check, no job in Expend that day, but it goes to Birmingham International, where you often work: check it', $to->fresh()->suggestion['reasons'][0]);
        $this->assertStringContainsString('it leaves from Coventry Arena', $from->fresh()->suggestion['reasons'][0]);
        $this->assertSame('personal', $near->fresh()->suggestion['decision'], 'Only the whole name counts');

        $job = WorkJob::query()->create(['title' => 'Acme Events load-in', 'starts_on' => '2026-06-08', 'ends_on' => '2026-06-08']);
        $matcher->suggest($to->fresh());
        $this->assertSame(['business', $job->id], [$to->fresh()->suggestion['decision'], $to->fresh()->suggestion['job_id']]);

        // Your own list of stations, from Settings › Ledger.
        $this->actingAs(User::factory()->create())->put('/settings/ledger', ['home_postcode' => '', 'overnight_near_miles' => 12, 'overnight_far_miles' => 40, 'early_start' => '08:00',
            'late_finish' => '22:00', 'mileage_threshold_scope' => 'all_vehicles', 'travel_work_stations' => "Birmingham New Street\n\n"])->assertSessionHas('success');
        $this->assertSame(['Birmingham New Street'], Setting::get('travel_work_stations'));
        $matcher->suggest($near->fresh());
        $this->assertSame('review', $near->fresh()->suggestion['decision']);
    }

    public function test_the_tidy_command_suggests_every_undecided_journey_again(): void
    {
        $j = $this->journey(['destination' => 'Birmingham International', 'suggestion' => ['decision' => 'personal', 'reasons' => []]]);

        Artisan::call('ledger:travel-doubles');
        $this->assertStringContainsString('of which personal → check 1', Artisan::output());
        $this->assertSame('personal', $j->fresh()->suggestion['decision'], 'Not in a dry run');

        Artisan::call('ledger:travel-doubles', ['--apply' => true]);
        $this->assertStringContainsString('of which personal → check 1', Artisan::output());
        $this->assertSame('review', $j->fresh()->suggestion['decision']);
    }

    public function test_a_cancellation_spelling_the_station_another_way_cancels_the_journey(): void
    {
        $this->read($this->dataEmail([$this->leg('2026-06-08T07:32:00Z')]));
        $this->read($this->aiCopy(['reference' => 'MP1001', 'status' => 'cancelled', 'place' => 'Leeds (LDS)',
            'quotes' => ['starts_on' => null, 'ends_on' => null, 'amount' => null, 'reference' => 'Booking MP1001', 'place' => null, 'payment' => null]],
            "Booking MP1001 has been cancelled.\r\nLeeds (LDS) to York, 8 June 2026"));

        $one = TravelItem::query()->sole();
        $this->assertSame(['cancelled', 'Leeds'], [$one->status, $one->place]);

        // But the return leg of a day return, spelt another way, is a journey of its own.
        $this->read($this->aiCopy(['reference' => 'MP1001', 'place' => 'York (YRK)', 'destination' => 'Leeds', 'start_time' => '18:05',
            'quotes' => ['starts_on' => null, 'ends_on' => null, 'amount' => null, 'reference' => 'Booking MP1001', 'place' => null, 'payment' => null]],
            "Booking MP1001\r\nYork (YRK) to Leeds, 8 June 2026"));
        $this->assertSame(2, TravelItem::query()->count());
    }

    public function test_tickets_for_two_people_on_one_train_stay_two_journeys(): void
    {
        $this->read($this->dataEmail([$this->leg('2026-06-08T07:32:00Z')]));
        $this->read($this->aiCopy(['booked_for' => 'Sam Jones', 'amount_minor' => 1240,
            'quotes' => ['starts_on' => null, 'ends_on' => null, 'amount' => 'Total £12.40', 'reference' => null, 'place' => null, 'payment' => null]],
            "Your e-ticket for Sam Jones\r\nLeeds to York, departs 08:32\r\nTotal £12.40"));

        $this->assertSame([['Alex Smith', null], ['Sam Jones', 1240]], TravelItem::query()->orderBy('id')->get()->map(fn ($t) => [$t->booked_for, $t->amount_minor])->all());

        // The same person with a title is still one journey.
        $this->read($this->aiCopy(['booked_for' => 'Mr ALEX SMITH'], 'Your e-ticket for Mr ALEX SMITH'));
        $this->assertSame(2, TravelItem::query()->count());

        // Copies saved before for two people are left alone by the tidy command.
        TravelItem::query()->delete();
        $this->journey(['source' => 'structured_data', 'reference' => 'MP1', 'booked_for' => 'Alex Smith']);
        $this->journey(['booked_for' => 'Sam Jones']);
        Artisan::call('ledger:travel-doubles', ['--apply' => true]);
        $this->assertStringContainsString('skipped 1: booked for different people', Artisan::output());
        $this->assertSame(2, TravelItem::query()->count());
    }

    public function test_a_copy_whose_price_you_set_is_kept_and_journeys_paid_with_a_merged_copy_follow_the_kept_one(): void
    {
        // You set this copy's price yourself: never deleted, and said why.
        $this->journey(['starts_on' => '2026-06-10', 'source' => 'structured_data', 'reference' => 'MP3']);
        $yours = $this->journey(['starts_on' => '2026-06-10', 'amount_minor' => 500, 'amount_by' => 'you']);

        // The return is paid with the AI copy of the outward: once that copy is merged, it's paid with the kept one.
        $kept = $this->journey(['source' => 'structured_data', 'reference' => 'MP1']);
        $extra = $this->journey(['amount_minor' => 700, 'evidence' => ['amount' => ['quote' => 'Total amount: £7.00', 'verified' => true, 'from' => 'payment_details']]]);
        $back = $this->journey(['start_time' => '17:10', 'place' => 'York', 'destination' => 'Leeds', 'source' => 'structured_data', 'reference' => 'MP1',
            'price_with_id' => $extra->id]);

        // A return paid with its outward takes no price of its own from its double.
        $out = $this->journey(['starts_on' => '2026-06-12', 'start_time' => '07:00', 'place' => 'Leeds', 'destination' => 'Hull', 'source' => 'structured_data',
            'reference' => 'MP4', 'amount_minor' => 900]);
        $home = $this->journey(['starts_on' => '2026-06-12', 'start_time' => '18:00', 'place' => 'Hull', 'destination' => 'Leeds', 'source' => 'structured_data',
            'reference' => 'MP4', 'price_with_id' => $out->id]);
        $homeAi = $this->journey(['starts_on' => '2026-06-12', 'start_time' => '18:00', 'place' => 'Hull', 'destination' => 'Leeds', 'amount_minor' => 900]);

        Artisan::call('ledger:travel-doubles', ['--apply' => true]);

        $this->assertStringContainsString('skipped 1: you set its price', Artisan::output());
        $this->assertSame([500, 'you'], [$yours->fresh()->amount_minor, $yours->fresh()->amount_by], 'Your price stays');

        $this->assertNull($extra->fresh());
        $this->assertSame([700, $kept->id], [$kept->fresh()->amount_minor, $back->fresh()->price_with_id], 'Never paid with a deleted journey');
        $moved = AuditEvent::query()->where('action', 'travel.priced')->where('subject_id', $back->id)->sole();
        $this->assertSame(['system', $extra->id, $kept->id], [$moved->actor, $moved->before['price_with_id'], $moved->after['price_with_id']]);

        $this->assertNull($homeAi->fresh());
        $this->assertSame([null, $out->id], [$home->fresh()->amount_minor, $home->fresh()->price_with_id], 'Its outward’s price isn’t counted again on it');
    }

    public function test_a_copy_on_an_invoice_is_never_deleted(): void
    {
        $this->journey(['source' => 'structured_data', 'reference' => 'MP1']);
        $billed = $this->journey();
        $invoice = Invoice::query()->create(['status' => 'draft', 'bill_to_name' => 'Acme Events', 'total_minor' => 0]);
        $invoice->allLines()->create(['description' => 'Train', 'quantity' => 1, 'unit_price_minor' => 1240, 'amount_minor' => 1240, 'sort' => 0, 'included' => true,
            'source' => 'cost', 'source_ref' => 'travel:'.$billed->id]);

        Artisan::call('ledger:travel-doubles', ['--apply' => true]);

        $this->assertStringContainsString('skipped 1: it’s on an invoice', Artisan::output());
        $this->assertNotNull($billed->fresh());
    }

    public function test_the_merge_audit_keeps_the_whole_deleted_copy(): void
    {
        $kept = $this->journey(['source' => 'structured_data', 'reference' => 'MP1', 'amount_minor' => 1500]);
        $extra = $this->journey(['amount_minor' => 1240, 'booker' => 'Acme Events', 'evidence' => ['amount' => ['quote' => 'Total £12.40', 'verified' => true, 'note' => null]]]);

        Artisan::call('ledger:travel-doubles', ['--apply' => true]);

        $merged = AuditEvent::query()->where('action', 'travel.merged')->sole();
        $this->assertSame([$extra->id, 1240, 'Acme Events', 'Total £12.40', '2026-06-08'],
            [$merged->before['id'], $merged->before['amount_minor'], $merged->before['booker'], $merged->before['evidence']['amount']['quote'], $merged->before['starts_on']]);
        $this->assertSame(1500, $kept->fresh()->amount_minor, 'The kept copy’s own price stays');
    }

    public function test_the_dry_run_and_apply_count_the_same_journeys_moving_to_check(): void
    {
        $this->journey(['source' => 'structured_data', 'reference' => 'MP1', 'destination' => 'Birmingham International', 'suggestion' => ['decision' => 'personal', 'reasons' => []]]);
        $this->journey(['destination' => 'Birmingham International', 'suggestion' => ['decision' => 'personal', 'reasons' => []]]);

        Artisan::call('ledger:travel-doubles');
        $this->assertStringContainsString('merged 1; skipped 0; journeys suggested again 1, of which personal → check 1', Artisan::output());
        Artisan::call('ledger:travel-doubles', ['--apply' => true]);
        $this->assertStringContainsString('merged 1; skipped 0; journeys suggested again 1, of which personal → check 1', Artisan::output());
    }

    public function test_a_journey_to_check_with_no_job_can_be_made_business_from_the_to_do_list(): void
    {
        $this->actingAs(User::factory()->create());
        $j = $this->journey(['destination' => 'Birmingham International']);
        app(TravelMatcher::class)->suggest($j);

        $item = collect(TodoList::build()['items'])->keyBy('key')['stay:'.$j->id];
        $this->assertSame(['stay_business', 'stay_personal'], array_column($item['actions'], 'code'));

        $this->from('/todo')->post("/todo/stay_business/{$j->id}", ['fp' => Fingerprints::of('stay_business', (string) $j->id)])->assertSessionHas('success');
        $this->assertSame(['business', null], [$j->fresh()->decision, $j->fresh()->work_job_id]);
        $this->assertNotNull($j->fresh()->decided_at);
    }

    public function test_deciding_a_stay_personal_suggests_the_journeys_around_it_again(): void
    {
        $stay = TravelItem::query()->create(['kind' => 'hotel', 'provider' => 'Premier Inn', 'reference' => 'PI-9', 'starts_on' => '2026-06-09', 'ends_on' => '2026-06-11',
            'place' => 'Premier Inn York', 'payment' => 'unknown', 'source' => 'structured_data']);
        $j = $this->journey();
        $matcher = app(TravelMatcher::class);
        $matcher->suggest($j);
        $this->assertSame('review', $j->fresh()->suggestion['decision']);

        $matcher->decide($stay, 'personal', null, null, null);

        $this->assertSame('personal', $j->fresh()->suggestion['decision']);
        $this->assertNull($j->fresh()->decided_at, 'Only suggested again, never decided');
    }
}
