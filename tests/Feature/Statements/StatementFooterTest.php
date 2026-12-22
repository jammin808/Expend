<?php

namespace Tests\Feature\Statements;

use App\Domain\Statements\StatementReads;
use App\Domain\Statements\StatementTextParser;
use App\Models\ImportBatch;
use App\Models\Setting;
use App\Models\StatementRead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesStatements;
use Tests\TestCase;

/**
 * A statement whose table is followed by the bank's footer (an interest-rate box, a web address, letters printed one
 * per line down the margin). The footer's words must never run on to the last line: that made the last line's words
 * no longer the statement's own, so it was left out and every statement came up short by exactly that line.
 */
class StatementFooterTest extends TestCase
{
    use MakesStatements;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Setting::put('ai_extraction', 'off');
    }

    private function footerText(): string
    {
        $letters = implode("\n", str_split('1C2337981097VERIFIABLE'));

        return "[page 1]\nExample Bank Limited is registered in England and Wales (No. 01234567).\n"
            ."Our terms can be found at www.bank.example.test/legal\n24hr Customer Service: 0200 000 0000\n"
            ."Alex Smith\nGB00EXMP00000012345678\n00-00-00\n12345678\nAccount Name:\nIBAN:\nSort code:\nAccount Number:\n"
            ."Summary 01/09/2024 - 30/09/2024\nOpening Balance £500.44\nPayments In £386.21\nPayments Out £376.43\nClosing Balance £510.22\n"
            ."September 2024 Statement\n\nDATE\n\nTYPE\n\nTRANSACTION\n\nIN\n\nOUT\nEND OF DAY\nACCOUNT\nBALANCE\n"
            ." OPENING BALANCE £500.44\n"
            ."01/09/2024 DEPOSIT INTEREST Example Bank (August Interest Earned) £1.21 £501.65\n"
            ."02/09/2024 DIRECT DEBIT Road Tax (000000000012345678) £33.68 \n"
            ."02/09/2024 DIRECT DEBIT Car Finance (12-345678) £99.37 \n"
            ."02/09/2024 DIRECT DEBIT Acme Loans (00000000000001) £243.38 £125.22\n"
            ."14/09/2024 TRANSFER Alex Smith (Savings) £360.00 £485.22\n"
            ."27/09/2024 FASTER PAYMENT Sam Taylor (BEN) £25.00 £510.22\n"
            ."Interest will be payable to you each day your\nAccount is in credit. We charge interest each\n"
            ."day you are overdrawn. We calculate interest\non your end of day account balance. For\n"
            ."further information about our interest rates,\nrefer to www.bank.example.test/legal\n"
            ."Date range applicable: 01/09/2024 - 30/09/2024\nInterest rate paid on\nAccount Balance\n%AER\nVariable\n%Gross\nVariable\n"
            ."Interest rate charged\non Account Balance\n%APR\nVariable\n£0.00 - £5000 3.25% 3.19% Less than £0 0.00%\n".$letters;
    }

    public function test_the_footer_never_runs_on_to_the_last_line_and_the_statement_adds_up(): void
    {
        $p = StatementTextParser::parse($this->footerText());
        $this->assertCount(6, $p->lines);
        $last = end($p->lines);
        $this->assertSame('27/09/2024 FASTER PAYMENT Sam Taylor (BEN) £25.00 £510.22', $last->text);

        $read = app(StatementReads::class)->prepare($this->statementDoc($this->footerText(), 'monthly-statement-2024-09.pdf'), false);
        $this->assertSame('passed', $read->check_status, (string) $read->check_notes);
        $this->assertSame('read', $read->status);
        $this->assertCount(6, array_filter($read->lines, fn ($l) => $l['grounded']));
        $this->assertSame([121, -3368, -9937, -24338, 36000, 2500], array_column($read->lines, 'amount_pence'));
    }

    public function test_a_short_description_line_still_runs_on_but_a_web_address_or_a_lone_letter_does_not(): void
    {
        $text = "Statement 01/04/2024 - 30/04/2024\nOpening balance £100.00\n"
            ."03/04/2024 CARD PAYMENT CORNER SHOP £5.00 £95.00\nWOLVERHAMPTON\n"
            ."05/04/2024 CARD PAYMENT CAFE £3.00 £92.00\nwww.bank.example.test\nC\nClosing balance £92.00";
        $p = StatementTextParser::parse($text);
        $this->assertSame('03/04/2024 CARD PAYMENT CORNER SHOP £5.00 £95.00 WOLVERHAMPTON', $p->lines[0]->text);
        $this->assertSame('05/04/2024 CARD PAYMENT CAFE £3.00 £92.00', $p->lines[1]->text);
    }

    public function test_reads_made_by_the_older_reader_are_read_again_but_never_an_imported_one(): void
    {
        $docA = $this->statementDoc($this->footerText(), 'monthly-statement-2024-09.pdf');
        $docB = $this->statementDoc($this->footerText()."\n", 'monthly-statement-2024-10.pdf');
        foreach ([$docA, $docB] as $d) {
            // As the first reader left them: keyed on the text alone, and short by the last line.
            StatementRead::query()->create(['document_id' => $d->id, 'method' => 'text', 'status' => 'needs_ai', 'check_status' => 'failed',
                'lines' => [], 'text_sha' => hash('sha256', (string) $d->text)]);
        }
        $account = $this->bank();
        ImportBatch::query()->create(['account_id' => $account->id, 'document_id' => $docB->id, 'source' => 'pdf',
            'original_filename' => 'monthly-statement-2024-10.pdf', 'file_sha256' => str_repeat('b', 64), 'stored_path' => 'imports/x.pdf',
            'status' => 'committed', 'row_count' => 0]);

        $this->assertTrue(StatementReads::stale($docA->statementRead));
        $this->artisan('ledger:find-statements', ['--dry' => true])->expectsOutputToContain('Would read 1 statements again')->assertSuccessful();
        $this->assertSame('needs_ai', $docA->statementRead()->first()->status);

        $this->artisan('ledger:find-statements')->expectsOutputToContain('Read 1 statements again')->assertSuccessful();
        $this->assertSame('read', $docA->statementRead()->first()->status);
        $this->assertFalse(StatementReads::stale($docA->statementRead()->first()));
        $this->assertSame('needs_ai', $docB->statementRead()->first()->status, 'an imported statement keeps its lines');

        $this->artisan('ledger:find-statements')->doesntExpectOutputToContain('again')->assertSuccessful();
    }

    public function test_an_ai_read_is_not_thrown_away_when_the_text_reader_changes(): void
    {
        $doc = $this->statementDoc($this->footerText(), 'monthly-statement-2024-09.pdf');
        $ai = StatementRead::query()->create(['document_id' => $doc->id, 'method' => 'ai', 'status' => 'read', 'check_status' => 'passed',
            'lines' => [['amount_pence' => 1]], 'text_sha' => hash('sha256', (string) $doc->text)]);
        $same = app(StatementReads::class)->prepare($doc->fresh(), false);
        $this->assertSame('ai', $same->method);
        $this->assertSame([['amount_pence' => 1]], $same->lines);
        $this->assertFalse(StatementReads::stale($ai));
    }

    public function test_an_undone_import_lets_the_statement_be_read_again(): void
    {
        $doc = $this->statementDoc($this->footerText(), 'monthly-statement-2024-09.pdf');
        StatementRead::query()->create(['document_id' => $doc->id, 'method' => 'text', 'status' => 'needs_ai', 'check_status' => 'failed',
            'lines' => [], 'text_sha' => hash('sha256', (string) $doc->text)]);
        ImportBatch::query()->create(['account_id' => $this->bank()->id, 'document_id' => $doc->id, 'source' => 'pdf',
            'original_filename' => 'monthly-statement-2024-09.pdf', 'file_sha256' => str_repeat('c', 64), 'stored_path' => 'imports/y.pdf',
            'status' => 'reverted', 'row_count' => 0]);

        $this->artisan('ledger:find-statements')->expectsOutputToContain('Read 1 statements again')->assertSuccessful();
        $this->assertSame('read', $doc->statementRead()->first()->status);
    }

    public function test_a_read_whose_ai_read_failed_is_not_read_again_so_the_ai_read_isnt_queued_again(): void
    {
        $doc = $this->statementDoc($this->footerText(), 'monthly-statement-2024-09.pdf');
        $r = StatementRead::query()->create(['document_id' => $doc->id, 'method' => 'text', 'status' => 'failed', 'check_status' => 'failed',
            'lines' => [], 'error' => 'The AI read didn’t work: timed out', 'text_sha' => hash('sha256', (string) $doc->text)]);

        $this->assertFalse(StatementReads::stale($r));
        $this->artisan('ledger:find-statements')->doesntExpectOutputToContain('again')->assertSuccessful();
        $kept = app(StatementReads::class)->prepare($doc->fresh(), false);
        $this->assertSame('failed', $kept->status);
        $this->assertTrue(StatementReads::aiFailed($kept));
    }

    public function test_a_number_only_reference_still_runs_on_to_its_line(): void
    {
        $text = "Statement 01/04/2024 - 30/04/2024\nOpening balance £100.00\n"
            ."03/04/2024 CARD PAYMENT TO TESCO £5.00 £95.00\n12345678\nLONDON\nClosing balance £95.00";
        $p = StatementTextParser::parse($text);
        $this->assertSame('03/04/2024 CARD PAYMENT TO TESCO £5.00 £95.00 12345678 LONDON', $p->lines[0]->text);
    }
}
