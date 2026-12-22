<?php

namespace Tests\Feature;

use App\Domain\Ai\AiClient;
use App\Domain\Ai\AnswerForm;
use App\Domain\Ai\DocumentReader;
use App\Domain\Documents\DocumentIntake;
use App\Domain\Travel\TravelReader;
use App\Models\Document;
use App\Models\Setting;
use App\Models\User;
use Dompdf\Dompdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\Support\FakeAiClient;
use Tests\TestCase;

/**
 * The API refuses an enforced answer schema with more than 16 fields that can hold more than one type ("Schemas
 * contains too many parameters with union types"), so every document read failed with a 400 while the document schema
 * had 47; with those cut to 10 it was still refused ("The compiled grammar is too large"). So the document reader no
 * longer has the API enforce its form: the form is in its instructions and the reply is read here. The travel form is
 * still enforced, with text that may be empty sent as plain strings ("" for "not stated"); either way, "" in such a
 * field is turned back into null before anything reads the answer.
 */
class AiAnswerFormTest extends TestCase
{
    use RefreshDatabase;

    private FakeAiClient $ai;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Setting::put('anthropic_api_key', 'test-key');
        Setting::put('ai_extraction', 'on_demand');
        $this->ai = new FakeAiClient;
        $this->app->instance(AiClient::class, $this->ai);
        $this->actingAs(User::factory()->create());
    }

    /** Every object needs all its properties and no others, so the API counts no optional fields. */
    private function assertStrict(array $schema, string $path = '$'): void
    {
        $this->assertFalse(is_array($schema['type'] ?? null) && in_array('string', $schema['type'], true), "$path: text that may be empty goes as a plain string");
        if (isset($schema['properties'])) {
            $this->assertSame(array_keys($schema['properties']), $schema['required'] ?? null, "$path: every property is required");
            $this->assertFalse($schema['additionalProperties'] ?? true, "$path: no other properties");
            foreach ($schema['properties'] as $key => $property) {
                $this->assertStrict($property, "$path.$key");
            }
        }
        foreach ($schema['anyOf'] ?? [] as $i => $branch) {
            $this->assertStrict($branch, "$path anyOf[$i]");
        }
        if (isset($schema['items'])) {
            $this->assertStrict($schema['items'], $path.'[]');
        }
    }

    public function test_the_travel_form_sent_fits_the_apis_limits(): void
    {
        $this->assertGreaterThan(AnswerForm::MAX_UNIONS, AnswerForm::unions(TravelReader::schema()), 'The full form is over the limit, so it can’t be sent as it is');
        $wire = AnswerForm::wire(TravelReader::schema());
        $this->assertLessThanOrEqual(AnswerForm::MAX_UNIONS, AnswerForm::unions($wire), 'The form sent fits');
        $this->assertStrict($wire);
    }

    public function test_every_other_answer_form_in_the_app_is_small_enough_and_a_new_one_has_to_be_checked_here(): void
    {
        // The document reader gives its form in the instructions (too big for the API to enforce), so it's not here.
        $checked = ['app/Domain/Travel/TravelReader.php', 'app/Domain/Statements/StatementAiReader.php'];
        // Forms written out where they're sent; each has a handful of fields that may be empty.
        $inline = ['app/Domain/Ai/TransactionAdvisor.php', 'app/Domain/Jobs/JobFinder.php', 'app/Domain/Verification/Verifier.php'];

        $found = [];
        foreach (File::allFiles(base_path('app')) as $file) {
            if (str_contains($file->getContents(), 'json_schema')) {
                $found[] = 'app/'.str_replace('\\', '/', $file->getRelativePathname());
            }
        }
        sort($found);
        $known = [...$checked, ...$inline];
        sort($known);
        $this->assertSame($known, $found, 'A new structured answer: send it through AnswerForm::wire() or add it here with its count checked');

        foreach ($inline as $path) {
            $source = File::get(base_path($path));
            $unions = substr_count($source, "'null'") + substr_count($source, 'anyOf');
            $this->assertLessThanOrEqual(AnswerForm::MAX_UNIONS, $unions, "$path: at most ".AnswerForm::MAX_UNIONS.' fields that may be empty');
        }
    }

    public function test_a_form_that_would_still_be_over_the_limit_is_refused_before_anything_is_sent(): void
    {
        $props = [];
        foreach (range(1, AnswerForm::MAX_UNIONS + 1) as $i) {
            $props["n$i"] = ['type' => ['integer', 'null']];
        }

        $this->expectException(LogicException::class);
        AnswerForm::wire(['type' => 'object', 'properties' => $props, 'required' => array_keys($props), 'additionalProperties' => false]);
    }

    public function test_empty_text_in_the_answer_reads_as_not_stated_and_everything_else_is_kept(): void
    {
        $schema = DocumentReader::schema();
        $fact = fn (?string $value, ?string $quote) => ['value' => $value, 'quote' => $quote];
        $withNulls = [
            'kind' => 'opportunity', 'summary' => '',
            'job_link' => ['job_id' => null, 'reason' => null],
            'new_job' => null,
            'facts' => [['field' => 'venue', 'label' => '', 'value' => 'The O2', 'date' => null, 'time' => null, 'quote' => 'at The O2', 'page' => null]],
            'po' => ['po_number' => null, 'bill_to_name' => 'Acme Events Ltd', 'bill_to_address' => null, 'bill_to_email' => null, 'currency' => 'GBP',
                'payment_terms_days' => 0, 'total' => ['amount_minor' => 0, 'quote' => null], 'lines' => []],
            'receipt' => null,
            'opportunity' => [
                'status_hint' => ['value' => 'enquiry', 'quote' => null], 'hold_rank' => ['value' => null, 'quote' => null],
                'title' => $fact('Acme Awards', 'Acme Awards'), 'client' => $fact(null, null),
                'contact' => ['name' => null, 'email' => 'alex@acme-events.example.test', 'quote' => null],
                'role' => $fact(null, null), 'venue' => $fact(null, null), 'postcode' => $fact(null, null),
                'dates' => [['date' => '2027-05-19', 'kind' => 'work', 'quote' => '']], 'rate' => null,
                'reply_by' => $fact(null, null), 'po_number' => $fact(null, null),
            ],
        ];
        // The same answer as the API now gives it: "" (sometimes with spaces) wherever text isn't stated.
        $blank = json_decode(str_replace('null', '"  "', json_encode($withNulls)), true);
        foreach (['new_job', 'receipt'] as $block) {
            $blank[$block] = null; // whole blocks keep their null
        }
        $blank['opportunity']['rate'] = null;
        $blank['job_link']['job_id'] = null;
        $blank['opportunity']['hold_rank']['value'] = null;
        $blank['facts'][0]['page'] = null;

        $restored = AnswerForm::restore($schema, $blank);

        $this->assertSame($withNulls, $restored);
        $this->assertSame('', $restored['summary'], 'Text that has to be given stays as given');
        $this->assertSame('', $restored['opportunity']['dates'][0]['quote']);
        $this->assertSame(0, $restored['po']['payment_terms_days'], 'A real 0 is kept');
    }

    public function test_a_po_read_with_empty_text_for_what_it_doesnt_say_makes_a_draft_without_a_bad_address_warning(): void
    {
        $html = '<h1>Purchase Order</h1><p>Acme Events Ltd. Show day technician 1 x 450.00 450.00. Total 450.00 GBP.</p>';
        $pdf = new Dompdf;
        $pdf->loadHtml($html);
        $pdf->render();
        $doc = app(DocumentIntake::class)->store($pdf->output(), 'po.pdf', 'application/pdf', 'upload');
        $this->ai->responses = [FakeAiClient::json([
            'kind' => 'po', 'summary' => 'A PO from Acme Events.', 'job_link' => ['job_id' => null, 'reason' => ''], 'new_job' => null,
            'facts' => [['field' => 'po_number', 'label' => 'PO', 'value' => 'none', 'date' => '', 'time' => '', 'quote' => 'Purchase Order', 'page' => null]],
            'po' => [
                'po_number' => '', 'bill_to_name' => 'Acme Events Ltd', 'bill_to_address' => '', 'bill_to_email' => '',
                'currency' => 'GBP', 'payment_terms_days' => null, 'total' => ['amount_minor' => 45000, 'quote' => 'Total 450.00 GBP'],
                'lines' => [['description' => 'Show day technician', 'quantity' => 1, 'unit_price_minor' => 45000, 'amount_minor' => 45000, 'quote' => 'Show day technician 1 x 450.00 450.00']],
            ],
            'receipt' => null, 'opportunity' => null,
        ])];

        $doc = app(DocumentReader::class)->read($doc);

        $request = $this->ai->requests[0];
        $this->assertArrayNotHasKey('format', $request['outputConfig'], 'No enforced format: the API refuses one this big');
        $this->assertStringContainsString(json_encode(DocumentReader::schema(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $request['system'], 'The form is in the instructions');

        $this->assertSame('extracted', $doc->status);
        $po = $doc->extraction['po'];
        $this->assertSame([null, null, null, 'Acme Events Ltd'], [$po['po_number'], $po['bill_to_address'], $po['bill_to_email'], $po['bill_to_name']]);
        $fact = $doc->facts->sole();
        $this->assertSame([null, null], [$fact->on_date, $fact->at_time]);

        $this->post("/documents/{$doc->id}/invoice")->assertRedirect();
        $this->assertStringNotContainsString('left out', (string) session('success'), 'No address was read, so none was left out');
    }

    public function test_a_travel_email_read_with_empty_text_for_what_it_doesnt_say_lists_the_journey(): void
    {
        Http::fake(['api.postcodes.io/*' => Http::response(['status' => 404, 'error' => 'Not found'], 404)]);
        $raw = "From: Uber Receipts <noreply@uber.example.test>\r\nSubject: Your Thursday evening trip\r\nDate: Thu, 13 Mar 2025 23:40:00 +0000\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n"
            ."Thanks for riding\r\nTotal £23.40\r\nThursday, 13 March 2025\r\nPickup 23:05 Leeds Arena, Claypit Lane\r\nDrop-off 23:21 Premier Inn Leeds City Centre\r\n";
        $doc = app(DocumentIntake::class)->store($raw, 'uber.eml', 'message/rfc822', 'gmail', ['from' => 'Uber Receipts <noreply@uber.example.test>', 'received_at' => '2025-03-13 23:40:00']);
        $this->ai->responses = [FakeAiClient::json(['items' => [[
            'kind' => 'taxi', 'provider' => 'Uber', 'reference' => '', 'status' => 'receipt', 'starts_on' => '2025-03-13', 'ends_on' => '', 'start_time' => '23:05',
            'place' => 'Leeds Arena, Claypit Lane', 'destination' => 'Premier Inn Leeds City Centre', 'postcode' => '', 'amount_minor' => 2340, 'currency' => 'GBP',
            'payment' => 'unknown', 'booked_for' => '', 'booker' => '',
            'quotes' => ['starts_on' => 'Thursday, 13 March 2025', 'ends_on' => '', 'amount' => 'Total £23.40', 'reference' => '', 'place' => 'Pickup 23:05 Leeds Arena, Claypit Lane', 'payment' => ''],
        ]]])];

        $items = app(TravelReader::class)->read($doc);

        $sent = $this->ai->requests[0]['outputConfig']['format']['schema'];
        $this->assertLessThanOrEqual(AnswerForm::MAX_UNIONS, AnswerForm::unions($sent));
        $this->assertCount(1, $items);
        $ride = $items[0];
        $this->assertSame(['taxi', 'Uber', null, '2025-03-13', null, 2340], [$ride->kind, $ride->provider, $ride->reference, $ride->starts_on->format('Y-m-d'), $ride->ends_on, $ride->amount_minor]);
        $this->assertNull($ride->booked_for);
        $this->assertSame(0, $ride->unverified_count, 'Details it doesn’t give aren’t counted as unchecked');
    }

    public function test_a_receipt_read_without_the_shop_or_words_keeps_them_as_not_stated(): void
    {
        $doc = app(DocumentIntake::class)->store("From: Shop <receipts@shop.example.test>\r\nSubject: Your receipt\r\nContent-Type: text/plain\r\n\r\nTotal paid 12.50 GBP\r\n", 'receipt.eml', 'message/rfc822', 'gmail');
        $this->ai->responses = [FakeAiClient::json([
            'kind' => 'receipt', 'summary' => 'A receipt.', 'job_link' => ['job_id' => null, 'reason' => ''], 'new_job' => null, 'facts' => [], 'po' => null,
            'receipt' => ['merchant' => '', 'date' => '', 'amount_minor' => 1250, 'currency' => 'GBP', 'quote' => ' '],
            'opportunity' => null,
        ])];

        $receipt = app(DocumentReader::class)->read($doc)->extraction['receipt'];

        $this->assertSame([null, null, null, 1250], [$receipt['merchant'], $receipt['date'], $receipt['quote'], $receipt['amount_minor']]);
        $this->assertFalse($receipt['verified']);
    }

    public function test_a_reply_with_its_json_in_a_code_fence_or_after_a_sentence_is_read(): void
    {
        $answer = ['kind' => 'other', 'summary' => 'A note.', 'job_link' => ['job_id' => null, 'reason' => null], 'new_job' => null,
            'facts' => [], 'po' => null, 'receipt' => null, 'opportunity' => null];
        $json = json_encode($answer);

        $this->assertSame($answer, DocumentReader::answer($json));
        $this->assertSame($answer, DocumentReader::answer("```json\n$json\n```"));
        $this->assertSame($answer, DocumentReader::answer("Here is what the document says:\n\n$json\n\nThat's all."));
        $this->assertNull(DocumentReader::answer('I can’t read this document.'));
        $this->assertNull(DocumentReader::answer('[1, 2]'), 'A list isn’t the answer');
        $this->assertNull(DocumentReader::answer('[]'));
        $this->assertSame([], DocumentReader::answer('{}'), 'An empty object is still an object');
        $this->assertNull(DocumentReader::answer(substr($json, 0, 40)), 'Nor is half an answer');
    }

    public function test_a_reply_that_isnt_json_fails_with_words_that_say_what_to_press(): void
    {
        $doc = app(DocumentIntake::class)->store("From: Alex Smith <alex@acme-events.example.test>\r\nSubject: Hello\r\nContent-Type: text/plain\r\n\r\nHello.\r\n", 'hello.eml', 'message/rfc822', 'gmail');
        $this->ai->responses = [FakeAiClient::text('Sorry, I can’t help with that.')];

        try {
            app(DocumentReader::class)->read($doc);
            $this->fail('A reply with no answer in it isn’t saved');
        } catch (\RuntimeException $e) {
            $this->assertSame('The AI reply could not be read. Press Read with AI to try again.', $e->getMessage());
        }
        $this->assertNull($doc->fresh()->extracted_at);
    }

    public function test_a_document_that_failed_with_the_old_form_reads_when_asked_again(): void
    {
        $doc = app(DocumentIntake::class)->store("From: Alex Smith <alex@acme-events.example.test>\r\nSubject: Thanks\r\nContent-Type: text/plain\r\n\r\nThanks for last week.\r\n", 'thanks.eml', 'message/rfc822', 'gmail');
        $doc->update(['status' => 'failed', 'error' => 'Anthropic Bad Request Exception {"status": 400, "message": "Schemas contains too many parameters with union types"}']);
        $this->ai->responses = [FakeAiClient::json([
            'kind' => 'other', 'summary' => 'A thank-you note.', 'job_link' => ['job_id' => null, 'reason' => ''], 'new_job' => null,
            'facts' => [], 'po' => null, 'receipt' => null, 'opportunity' => null,
        ])];

        $doc = app(DocumentReader::class)->read(Document::query()->findOrFail($doc->id));

        $this->assertSame(['extracted', null], [$doc->status, $doc->error]);
        $this->assertNull($doc->extraction['job_link_reason']);
    }
}
