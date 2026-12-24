<?php

namespace Tests\Feature;

use App\Domain\Import\Importer;
use App\Domain\Import\NormalizedRow;
use App\Domain\Statements\SourceOverlap;
use App\Domain\Statements\StatementAccount;
use App\Domain\Statements\StatementImport;
use App\Domain\Statements\StatementLine;
use App\Domain\Statements\StatementReads;
use App\Models\Account;
use App\Models\Allocation;
use App\Models\AuditEvent;
use App\Models\BankTransaction;
use App\Models\Document;
use App\Models\ImportBatch;
use App\Models\Setting;
use App\Models\StatementBalance;
use App\Models\StatementRead;
use App\Models\TaxYear;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Support\MakesStatements;
use Tests\TestCase;

/** PDF statements: the account, what's already in Expend from other sources, and the one press that imports. */
class PdfStatementImportTest extends TestCase
{
    use MakesStatements;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Setting::put('ai_extraction', 'off');
    }

    private function read(?Document $doc = null): StatementRead
    {
        return app(StatementReads::class)->prepare($doc ?? $this->statementDoc($this->aprilText()), false);
    }

    /** Lines already in Expend from a CSV (or the Starling feed): [date, words, pence, balance]. */
    private function fromCsv(Account $a, array $rows, string $file = 'starling.csv', ?array $profile = ['preset' => 'starling']): ImportBatch
    {
        $path = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($path, $file.json_encode($rows));
        $normal = array_map(fn ($r, $i) => new NormalizedRow(CarbonImmutable::parse($r[0]), null, $r[1], null, null, $r[2], $r[3] ?? null, null, null, null, ['csv' => true], $i + 1),
            $rows, array_keys($rows));

        return app(Importer::class)->store($a, $normal, $path, $file, $profile, ['status' => 'passed', 'notes' => null], $rows[0][0], end($rows)[0]);
    }

    private function commit(StatementRead $r, Account $a, array $include = []): ImportBatch
    {
        $preview = app(StatementImport::class)->preview($r->fresh(), $a);

        return app(StatementImport::class)->commit($r->fresh(), $a, $include, $preview['plan_hash']);
    }

    public function test_an_account_ending_the_same_is_picked_with_a_reason_and_two_are_not(): void
    {
        $this->bank(['name' => 'Savings', 'last4' => '9999']);
        $mine = $this->bank(['name' => 'Acme Business', 'last4' => '4321']);
        $c = StatementAccount::candidates($this->read());
        $this->assertSame([$mine->id, 'rule'], [$c['chosen'], $c['by']]);
        $this->assertSame('Picked because its account number ends 4321, like Acme Business. Change it if that’s wrong.', $c['reason']);
        $this->assertSame($mine->id, $c['list'][0]['id'], 'the match comes first');

        $this->bank(['name' => 'Old Acme', 'last4' => '4321']);
        $this->assertNull(StatementAccount::candidates(StatementRead::query()->first())['chosen']);
        $this->assertSame('account', StatementReads::needs(StatementRead::query()->first()));
    }

    public function test_remembering_the_account_number_matches_the_next_statement_on_its_own(): void
    {
        $a = $this->bank();
        $april = $this->read();
        $this->assertNull(StatementAccount::candidates($april)['chosen']);
        StatementAccount::choose($april, $a, true);

        $this->assertSame('4321', $a->fresh()->last4);
        $this->assertSame('account.updated', AuditEvent::query()->where('subject_type', 'Account')->latest('id')->value('action'));
        $this->assertSame(1, AuditEvent::query()->where('action', 'statement.account_chosen')->count());
        $may = $this->read($this->statementDoc($this->monthText(2024, 5, 126580, [[2, 'TESCO STORES', -1250]]), 'monthly-statement-2024-05.pdf'));
        $this->assertSame($a->id, StatementAccount::candidates($may)['chosen']);
    }

    public function test_only_a_sterling_bank_account_takes_a_pdf_statement(): void
    {
        $r = $this->read();
        $euro = $this->bank(['name' => 'Euro', 'currency' => 'EUR']);
        $pocket = $this->bank(['name' => 'Pocket', 'parent_account_id' => $euro->id]);
        $card = $this->bank(['name' => 'Card', 'kind' => 'credit_card']);
        foreach ([[$euro, StatementAccount::STERLING], [$pocket, StatementAccount::STERLING], [$card, StatementAccount::NOT_BANK]] as [$account, $words]) {
            try {
                StatementAccount::choose($r, $account, false);
                $this->fail('refused');
            } catch (RuntimeException $e) {
                $this->assertSame($words, $e->getMessage());
            }
        }
        $this->assertSame([], StatementAccount::candidates($r)['list']);
    }

    public function test_lines_already_in_expend_from_a_csv_are_the_same_payment_whatever_their_words(): void
    {
        $a = $this->bank(['last4' => '4321']);
        $this->fromCsv($a, [['2024-04-02', 'Tesco Stores 3021 London', -1250], ['2024-04-03', 'ACME EVENTS', 50000], ['2024-04-12', 'Not on the PDF', -500]]);
        $m = SourceOverlap::match($a, StatementImport::lines($r = $this->read()), $r->period_start->toImmutable(), $r->period_end->toImmutable());

        $this->assertSame([0, 1], array_column($m['same'], 'row'));
        $this->assertSame([2, 3, 4], $m['new']);
        $this->assertCount(1, $m['missing'], 'in Expend but not on this statement');
    }

    public function test_three_coffees_against_two_leave_one_new_and_near_dates_or_other_balances_are_maybes(): void
    {
        $a = $this->bank();
        $l = fn (string $d, int $p, ?int $b = null) => new StatementLine(CarbonImmutable::parse($d), $d, 'COFFEE', $p, $b, grounded: true);
        $this->fromCsv($a, [['2024-04-04', 'Coffee', -320], ['2024-04-04', 'Coffee', -320], ['2024-04-08', 'Shop', -999], ['2024-04-10', 'Bus', -250, 5000]]);
        $m = SourceOverlap::match($a, [$l('2024-04-04', -320), $l('2024-04-04', -320), $l('2024-04-04', -320), $l('2024-04-06', -999), $l('2024-04-10', -250, 6000)]);

        $this->assertSame([0, 1], array_column($m['same'], 'row'));
        $this->assertSame([2], $m['new']);
        $maybe = array_map(fn ($x) => [$x['row'], $x['days']], $m['maybe']);
        sort($maybe);
        // Two days apart, and the same day with a different balance on each side.
        $this->assertSame([[3, 2], [4, 0]], $maybe);
    }

    public function test_a_maybe_is_skipped_unless_you_tick_it(): void
    {
        $a = $this->bank(['last4' => '4321']);
        $this->fromCsv($a, [['2024-04-07', 'Trainline', -22150]]);
        $r = $this->read();
        $preview = app(StatementImport::class)->preview($r, $a);
        $this->assertSame(['new' => 4, 'maybe' => 1], ['new' => $preview['counts']['new'], 'maybe' => $preview['counts']['maybe']]);
        $this->assertSame(['maybe', 2], [$preview['lines'][3]['state'], $preview['lines'][3]['match']['days']]);

        $batch = $this->commit($r, $a);
        $this->assertSame([4, 1], [$batch->imported_count, $batch->duplicate_count]);
        app(Importer::class)->revert($batch, 'trying again with the tick');
        $batch = $this->commit($r, $a, [3]);
        $this->assertSame(5, $batch->imported_count);
    }

    public function test_the_press_imports_only_new_grounded_lines_from_the_pdf_leaving_the_csv_layout_alone(): void
    {
        $a = $this->bank(['last4' => '4321']);
        $this->fromCsv($a, [['2024-04-02', 'Tesco Stores 3021', -1250]]);
        $profile = $a->fresh()->import_profile;
        $r = $this->read();
        $batch = $this->commit($r, $a);

        $this->assertSame(['committed', 4, 1, 5], [$batch->status, $batch->imported_count, $batch->duplicate_count, $batch->row_count]);
        $this->assertSame($r->document_id, $batch->document_id);
        $this->assertStringEndsWith('.pdf', $batch->stored_path);
        $this->assertSame($profile, $a->fresh()->import_profile, 'the CSV layout saved on the account is kept');
        $tx = BankTransaction::query()->where('import_batch_id', $batch->id)->where('amount_pence', 50000)->first();
        $this->assertSame(['FASTER PAYMENT FROM ACME EVENTS LTD INV 1042', '2024-04-03', 148750, 'pdf', 'text'],
            [$tx->description, $tx->posted_on->format('Y-m-d'), $tx->balance_after_pence, $tx->raw['source'], $tx->raw['read_by']]);
        $event = AuditEvent::query()->where('action', 'import.committed')->latest('id')->first();
        $this->assertSame(['pdf', $r->document_id, 1], [$event->after['source'], $event->after['document_id'], $event->after['matched_elsewhere']]);
        $this->assertSame('rule', AuditEvent::query()->where('action', 'statement.read')->value('actor'));
        $this->assertSame(1, AuditEvent::query()->where('action', 'statement.account_chosen')->count());
        // The suggestions and pairing that follow every import ran on the new lines.
        $this->assertGreaterThan(0, BankTransaction::query()->where('import_batch_id', $batch->id)->count());
    }

    public function test_the_statement_balances_are_kept_for_checking_the_account_only_when_it_adds_up(): void
    {
        $a = $this->bank(['last4' => '4321']);
        $this->commit($this->read(), $a);
        $this->assertSame([['2024-03-31', 100000], ['2024-04-30', 126580]],
            StatementBalance::query()->orderBy('as_of')->get()->map(fn ($b) => [$b->as_of->format('Y-m-d'), $b->balance_pence])->all());
        $this->assertSame('system', AuditEvent::query()->where('action', 'account.balance_added')->value('actor'));

        $broken = str_replace('Closing balance £1,265.80', 'Closing balance £1,278.30', $this->aprilText());
        $broken = str_replace('Balance carried forward 1,265.80', '', $broken);
        $doc = $this->statementDoc($broken, 'monthly-statement-2024-04-copy.pdf');
        $other = $this->bank(['name' => 'Second', 'last4' => null]);
        $held = $this->read($doc);
        $held->update(['status' => 'partial']);
        $this->assertSame('quarantined', $this->commit($held, $other)->status);
        $this->assertSame(0, StatementBalance::query()->where('account_id', $other->id)->count());
    }

    public function test_a_statement_that_doesnt_add_up_is_held_and_accepting_it_never_doubles_a_line_synced_since(): void
    {
        $a = $this->bank(['last4' => '4321']);
        $broken = str_replace(['Closing balance £1,265.80', 'Balance carried forward 1,265.80'], ['Closing balance £1,278.30', ''], $this->aprilText());
        $r = $this->read($this->statementDoc($broken));
        $this->assertSame(['needs_ai', 'failed'], [$r->status, $r->check_status]);
        $r->update(['status' => 'partial']); // as an AI read that didn't add up would be
        $batch = $this->commit($r, $a);
        $this->assertSame('quarantined', $batch->status);
        $this->assertSame(0, BankTransaction::query()->count(), 'held lines count nowhere');

        // A Starling sync brings in the Tesco line meanwhile, under its own words.
        $this->fromCsv($a, [['2024-04-02', 'TESCO STORES LONDON', -1250]], 'Starling sync', null);
        $count = app(Importer::class)->accept($batch->fresh(), 'Checked it against the paper copy');

        $this->assertSame(4, $count);
        $this->assertSame(1, BankTransaction::query()->where('amount_pence', -1250)->count());
        $this->assertSame(5, BankTransaction::query()->count());
    }

    public function test_undo_and_restore_work_as_for_a_csv(): void
    {
        $a = $this->bank(['last4' => '4321']);
        $batch = $this->commit($this->read(), $a);
        app(Importer::class)->revert($batch, 'Wrong account');
        $this->assertSame(0, BankTransaction::query()->count());
        $this->assertSame(5, app(Importer::class)->restore($batch->fresh(), 'It was right after all'));
        $this->assertSame(5, BankTransaction::query()->count());
    }

    public function test_the_same_statement_twice_or_a_stale_page_is_refused_in_words(): void
    {
        $a = $this->bank(['last4' => '4321']);
        $r = $this->read();
        $hash = app(StatementImport::class)->preview($r, $a)['plan_hash'];

        try {
            app(StatementImport::class)->commit($r, $a, [], 'not-the-page');
            $this->fail('stale');
        } catch (RuntimeException $e) {
            $this->assertSame(StatementImport::CHANGED, $e->getMessage());
        }
        $this->assertSame(0, ImportBatch::query()->count());

        app(StatementImport::class)->commit($r, $a, [], $hash);
        try {
            app(StatementImport::class)->commit($r->fresh(), $a, [], $hash); // the second press
            $this->fail('twice');
        } catch (RuntimeException $e) {
            $this->assertSame(StatementImport::ALREADY, $e->getMessage());
        }
        $this->assertSame(1, ImportBatch::query()->count());
    }

    public function test_lines_in_a_locked_tax_year_are_refused(): void
    {
        TaxYear::track('2023-24')->forceFill(['locked_at' => now()])->save();
        $a = $this->bank(['last4' => '4321']);
        $this->assertSame(4, app(StatementImport::class)->preview($this->read(), $a)['counts']['locked']);
        $this->expectExceptionMessage('4 lines fall in a locked tax year');
        $this->commit($this->read(), $a);
    }

    public function test_a_csv_after_a_pdf_import_counts_the_pdf_lines_as_duplicates_and_csv_against_csv_is_unchanged(): void
    {
        $a = $this->bank(['last4' => '4321']);
        $this->commit($this->read(), $a);
        $csv = $this->fromCsv($a, [['2024-04-02', 'Tesco Stores 3021 London', -1250, 98750], ['2024-04-04', 'Coffee Co', -320], ['2024-04-20', 'New one', -700]]);
        $this->assertSame([1, 2], [$csv->imported_count, $csv->duplicate_count]);

        // A CSV against an earlier CSV: as before, by its words.
        $again = $this->fromCsv($a, [['2024-04-20', 'New one', -700]], 'starling-2.csv');
        $this->assertSame([0, 1], [$again->imported_count, $again->duplicate_count]);
        $other = $this->fromCsv($a, [['2024-04-20', 'Different words', -700]], 'starling-3.csv');
        $this->assertSame(1, $other->imported_count, 'only a PDF line is matched by amount and day');
    }

    public function test_after_the_press_the_usual_suggestions_and_pairing_run_but_not_for_a_held_statement(): void
    {
        $a = $this->bank(['last4' => '4321']);
        $this->commit($this->read(), $a);
        $this->assertSame(5, BankTransaction::query()->where('account_id', $a->id)->count());
        // The matcher's suggestions for the new lines (a train ticket, a supermarket), as after any import.
        $this->assertGreaterThan(0, Allocation::query()->where('decided_by', 'matcher')->count());
        $suggested = Allocation::query()->count();

        $held = $this->read($this->statementDoc(str_replace('Closing balance £1,265.80', 'Closing balance £1,000.00', $this->aprilText()), 'other.pdf'));
        $held->update(['status' => 'partial']);
        $this->assertSame('quarantined', $this->commit($held, $this->bank(['name' => 'Second']))->status);
        $this->assertSame($suggested, Allocation::query()->count(), 'nothing is suggested for held lines');
    }
}
