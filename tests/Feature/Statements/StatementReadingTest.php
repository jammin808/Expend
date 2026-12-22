<?php

namespace Tests\Feature\Statements;

use App\Domain\Documents\TextExtractor;
use App\Domain\Statements\StatementCheck;
use App\Domain\Statements\StatementLine;
use App\Domain\Statements\StatementReads;
use App\Domain\Statements\StatementSpotter;
use App\Domain\Statements\StatementTextParser;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\Setting;
use App\Models\StatementRead;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesStatements;
use Tests\TestCase;

/** Recognising a PDF bank statement and reading its lines from its text, without AI. */
class StatementReadingTest extends TestCase
{
    use MakesStatements;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Setting::put('ai_extraction', 'off');
    }

    public function test_a_statement_is_spotted_by_its_words_and_filed_as_one_by_the_rule(): void
    {
        $this->assertGreaterThanOrEqual(5, StatementSpotter::score($this->aprilText()));
        $doc = $this->statementDoc($this->aprilText());
        $this->assertTrue(StatementSpotter::looks($doc));
        $this->assertTrue(StatementSpotter::mark($doc));

        $this->assertSame('bank_statement', $doc->fresh()->kind);
        $event = AuditEvent::query()->where('action', 'document.kind_changed')->latest('id')->first();
        $this->assertSame('rule', $event->actor);
        $this->assertSame(['kind' => 'other'], $event->before);
    }

    public function test_an_invoice_or_receipt_that_mentions_a_balance_is_not_a_statement(): void
    {
        $invoice = "Acme Events Ltd\nInvoice INV-1042\nDate 12 Apr 2024\nCrew day rate 450.00\nBalance due £450.00\nPay to sort code 01-02-03 account 87654321";
        $receipt = "COFFEE CO\n04/04/2024 Flat white 3.20\nTotal 3.20\nBalance 0.00";
        $this->assertFalse(StatementSpotter::looks($this->statementDoc($invoice, 'inv-1042.pdf')));
        $this->assertFalse(StatementSpotter::looks($this->statementDoc($receipt, 'receipt.pdf')));
    }

    public function test_a_document_you_said_isnt_a_statement_is_never_spotted_again(): void
    {
        $doc = $this->statementDoc($this->aprilText());
        StatementRead::query()->create(['document_id' => $doc->id, 'method' => 'text', 'status' => 'failed', 'dismissed_at' => now()]);
        $this->assertFalse(StatementSpotter::looks($doc));

        $this->artisan('ledger:find-statements')->assertSuccessful();
        $this->assertSame('other', $doc->fresh()->kind);
    }

    public function test_the_backfill_finds_existing_statements_reads_them_free_and_is_safe_to_run_again(): void
    {
        $april = $this->statementDoc($this->aprilText());
        $may = $this->statementDoc($this->monthText(2024, 5, 126580, [[2, 'TESCO STORES 3021', -1250], [9, 'ACME EVENTS LTD', 40000], [20, 'HOSTING EXAMPLE', -999],
            [21, 'COFFEE CO', -320], [28, 'TRAINLINE.COM', -4510]]), 'monthly-statement-2024-05.pdf');
        $other = $this->statementDoc("Production pack\nCall time 08:00\nVenue: Example Hall", 'pack.pdf');

        $this->artisan('ledger:find-statements --dry')->assertSuccessful();
        $this->assertSame(0, StatementRead::query()->count(), 'a dry run stores nothing');

        $this->artisan('ledger:find-statements')->assertSuccessful();
        $this->assertSame(['bank_statement', 'bank_statement', 'other'], [$april->fresh()->kind, $may->fresh()->kind, $other->fresh()->kind]);
        $this->assertSame(['read', 'read'], StatementRead::query()->orderBy('id')->pluck('status')->all());
        $this->assertSame(2, AuditEvent::query()->where('action', 'statement.read')->where('actor', 'rule')->count());

        $this->artisan('ledger:find-statements')->assertSuccessful();
        $this->assertSame(2, StatementRead::query()->count());
        $this->assertSame(2, AuditEvent::query()->where('action', 'statement.read')->count());
    }

    public function test_a_scanned_statement_is_refused_in_words(): void
    {
        $doc = $this->statementDoc('', 'scan.pdf', 'bank_statement');
        $doc->update(['text' => null, 'text_status' => 'image_only']);
        $read = app(StatementReads::class)->prepare($doc->fresh(), true);

        $this->assertSame('failed', $read->status);
        $this->assertSame(StatementReads::SCAN, $read->error);
        $this->assertSame('cannot', StatementReads::needs($read));
    }

    public function test_a_balance_on_every_line_reads_every_line_signed_and_grounded(): void
    {
        $doc = $this->statementDoc($this->aprilText());
        $read = app(StatementReads::class)->prepare($doc, false);

        $this->assertSame(['read', 'text', 'passed'], [$read->status, $read->method, $read->check_status]);
        $this->assertSame(['Acme Bank', '4321', '01-02-03', '2024-04-01', '2024-04-30', 100000, 126580],
            [$read->bank, $read->account_last4, $read->sort_code, $read->period_start->format('Y-m-d'), $read->period_end->format('Y-m-d'), $read->opening_pence, $read->closing_pence]);
        $this->assertSame([-1250, 50000, -320, -22150, 300], array_column($read->lines, 'amount_pence'));
        $this->assertSame('FASTER PAYMENT FROM ACME EVENTS LTD INV 1042', $read->lines[1]['description'], 'a description over two lines is joined');
        $this->assertSame([true], array_values(array_unique(array_column($read->lines, 'grounded'))));
        $this->assertSame([1, 1, 1, 1, 2], array_column($read->lines, 'page'), 'brought and carried forward lines are never lines');
    }

    public function test_a_balance_only_at_the_end_of_the_day_works_out_which_way_the_money_went(): void
    {
        $text = "Acme Bank statement\nSort code 01-02-03 Account number 87654321\nStatement period 1 April 2024 to 30 April 2024\nOpening balance 1,000.00\nClosing balance 1,276.30\n"
            ."02 Apr 2024 TESCO STORES 12.50\n02 Apr 2024 ACME EVENTS LTD 300.00\n02 Apr 2024 COFFEE CO 3.20 1,284.30\n03 Apr 2024 PARKING EXAMPLE 8.00 1,276.30";
        $p = StatementTextParser::parse($text);
        $this->assertSame([], $p->problems);
        $this->assertSame([-1250, 30000, -320, -800], array_map(fn (StatementLine $l) => $l->amountPence, $p->lines));

        // Two lines of the same amount between the same balances could go either way: partial, in words.
        $twoWays = "Acme Bank statement\nStatement period 1 April 2024 to 30 April 2024\nOpening balance 1,000.00\nClosing balance 1,000.00\n"
            ."02 Apr 2024 TRANSFER TO SAVINGS 10.00\n02 Apr 2024 TRANSFER FROM SAVINGS 10.00 1,000.00";
        $p = StatementTextParser::parse($twoWays);
        $this->assertNotEmpty($p->problems);
        $this->assertStringContainsString('either way', $p->problems[0]);
        $doc = $this->statementDoc($twoWays, 'two-ways.pdf');
        $this->assertSame('needs_ai', app(StatementReads::class)->prepare($doc, false)->status);
    }

    public function test_a_date_printed_once_for_the_day_and_year_less_dates_across_new_year(): void
    {
        $text = "Acme Bank statement\nStatement period 15 December 2024 to 14 January 2025\nOpening balance 500.00\nClosing balance 431.00\n"
            ."28 Dec CARD PAYMENT TO\nEXAMPLE CAFE 4.00 496.00\nEXAMPLE TAXIS 15.00 481.00\n02 Jan FUEL STATION 50.00 431.00";
        $p = StatementTextParser::parse($text);
        $this->assertSame([], $p->problems);
        $this->assertSame(['2024-12-28', '2024-12-28', '2025-01-02'], array_map(fn ($l) => $l->date->format('Y-m-d'), $p->lines));
        $this->assertSame('28 Dec', $p->lines[1]->dateText, 'a line without a date takes the one printed above it');
        $this->assertSame('CARD PAYMENT TO EXAMPLE CAFE', $p->lines[0]->description());

        // No period: the file name's month gives the year.
        $p = StatementTextParser::parse("Opening balance 100.00\n03 Feb SHOP EXAMPLE 1.00 99.00\nClosing balance 99.00", StatementTextParser::hintFromName('monthly-statement-2025-02.pdf'));
        $this->assertSame('2025-02-03', $p->lines[0]->date->format('Y-m-d'));
    }

    public function test_the_text_of_a_real_pdf_reads_end_to_end(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'stmt').'.pdf';
        file_put_contents($path, $this->pdfOf($this->aprilText()));
        $extracted = TextExtractor::extract($path, 'application/pdf', 'monthly-statement-2024-04.pdf');
        @unlink($path);
        $this->assertSame('extracted', $extracted['status']);

        $p = StatementTextParser::parse((string) $extracted['text']);
        $this->assertSame([-1250, 50000, -320, -22150, 300], array_map(fn ($l) => $l->amountPence, $p->lines));
        $this->assertSame('passed', StatementCheck::run($p->openingPence, $p->closingPence, $p->lines)['status']);
    }

    public function test_the_check_adds_up_or_says_where_it_doesnt(): void
    {
        $l = fn (string $d, string $words, int $a, ?int $b = null) => new StatementLine(CarbonImmutable::parse($d), $d, $words, $a, $b);
        $lines = [$l('2024-04-02', 'TESCO', -1250), $l('2024-04-03', 'ACME EVENTS', 50000)];
        $this->assertSame('passed', StatementCheck::run(100000, 148750, $lines)['status']);

        $off = StatementCheck::run(100000, 148751, $lines);
        $this->assertSame('failed', $off['status']);
        $this->assertStringContainsString('£0.01 apart', $off['notes']);
        $this->assertStringContainsString('closing balance is £1,487.51', $off['notes']);

        $running = StatementCheck::run(100000, 148750, [$l('2024-04-02', 'TESCO', -1250, 98000), $l('2024-04-03', 'ACME EVENTS', 50000)]);
        $this->assertSame([2 => 'failed', 'line' => 1], [2 => $running['status'], 'line' => $running['mismatch_line']]);
        $this->assertStringContainsString('After TESCO on 2 Apr the statement shows £980.00, but the lines come to £987.50.', $running['notes']);

        $newestFirst = [$l('2024-04-03', 'ACME EVENTS', 50000, 148750), $l('2024-04-02', 'TESCO', -1250, 98750)];
        $this->assertSame('passed', StatementCheck::run(100000, 148750, $newestFirst)['status']);

        $this->assertSame('not_available', StatementCheck::run(null, 148750, $lines)['status']);
        $doc = $this->statementDoc("Acme Bank statement\nSort code 01-02-03\n02 Apr 2024 TESCO STORES 12.50 987.50\n03 Apr 2024 ACME EVENTS 500.00 1,487.50", 'no-balances.pdf');
        $read = app(StatementReads::class)->prepare($doc, false);
        $this->assertSame(['needs_ai', 'failed'], [$read->status, $read->check_status]);
        $this->assertStringContainsString('couldn’t find the opening and closing balance', $read->check_notes);
    }

    public function test_a_statement_document_keeps_its_read_until_its_text_changes(): void
    {
        $doc = $this->statementDoc($this->aprilText());
        $first = app(StatementReads::class)->prepare($doc, false);
        $again = app(StatementReads::class)->prepare($doc->fresh(), false);
        $this->assertSame($first->updated_at->toJSON(), $again->updated_at->toJSON());
        $this->assertSame(1, Document::query()->count());
    }
}
