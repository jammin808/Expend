<?php

namespace Tests\Feature\Invoices;

use App\Models\Client;
use App\Models\InvoiceEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Stage T1 schema (2026_12_24_000001): two nullable columns on clients and seven on invoice_emails, appended with no
 * default; a new invoice_late_claims table with nullable timestamps; going back and forward again with rows there; and
 * the code shipped before (which never names the new columns) runs on the new schema.
 *
 * On MariaDB a migration commits the test's transaction (DDL), so the next test migrates afresh.
 */
class LatePaymentMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_24_000001_late_payment_claims.php';

    private const LATE = ['late_owed_minor', 'late_interest_minor', 'late_daily_minor', 'late_fixed_minor', 'late_rate', 'late_from', 'late_to'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_the_columns_and_table(): void
    {
        $this->assertSame(['client_type', 'own_interest_terms'], array_slice(Schema::getColumnListing('clients'), -2), 'Appended');
        $this->assertSame(self::LATE, array_values(array_intersect(Schema::getColumnListing('invoice_emails'), self::LATE)));
        foreach (['clients' => ['client_type', 'own_interest_terms'], 'invoice_emails' => self::LATE] as $table => $names) {
            foreach (Schema::getColumns($table) as $column) {
                if (in_array($column['name'], $names, true)) {
                    $this->assertTrue($column['nullable'], $table.'.'.$column['name']);
                    $this->assertContains($column['default'], [null, 'NULL'], 'No default: '.$table.'.'.$column['name']);
                }
            }
        }
        $this->assertSame(['id', 'invoice_id', 'ticked_at', 'ticked_by', 'withdrawn_at', 'created_at', 'updated_at'], Schema::getColumnListing('invoice_late_claims'));
        foreach (Schema::getColumns('invoice_late_claims') as $column) {
            if (in_array($column['name'], ['ticked_at', 'withdrawn_at', 'created_at', 'updated_at'], true)) {
                $this->assertTrue($column['nullable'], $column['name']);
            }
        }
        $this->assertSame([['invoice_id']], array_column(array_filter(Schema::getIndexes('invoice_late_claims'), fn ($i) => $i['unique'] && ! $i['primary']), 'columns'));
        $this->assertSame([], Schema::getForeignKeys('invoice_late_claims'));
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $create = (string) (array_values((array) DB::selectOne('SHOW CREATE TABLE `invoice_late_claims`'))[1] ?? '');
            $this->assertStringNotContainsStringIgnoringCase('ON UPDATE CURRENT_TIMESTAMP', $create);
        }
    }

    public function test_back_and_forward_again_with_rows_there(): void
    {
        $now = now()->format('Y-m-d H:i:s');
        $job = fn (string $class) => ['queue' => 'reads', 'payload' => json_encode(['displayName' => $class, 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call']),
            'attempts' => 0, 'reserved_at' => null, 'available_at' => now()->timestamp, 'created_at' => now()->timestamp];
        DB::table('jobs')->insert([$job('App\\Jobs\\ConfirmBankRate'), $job('App\\Jobs\\CheckInvoiceEmails')]);

        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => self::MIGRATION]), Artisan::output());
        $this->assertFalse(Schema::hasTable('invoice_late_claims'));
        $this->assertFalse(Schema::hasColumn('clients', 'client_type'));
        $this->assertFalse(Schema::hasColumn('invoice_emails', 'late_rate'));
        $this->assertSame(['App\\Jobs\\CheckInvoiceEmails'], DB::table('jobs')->pluck('payload')->map(fn ($p) => json_decode($p, true)['displayName'])->all(),
            'A waiting Bank Rate check is taken out (the release before has no such job)');

        // The release before's rows, then forward again: the new columns are empty.
        $client = DB::table('clients')->insertGetId(['name' => 'Acme Events', 'created_at' => $now, 'updated_at' => $now]);
        $this->assertSame(0, Artisan::call('migrate', ['--path' => self::MIGRATION]), Artisan::output());
        $this->assertSame([null, null], [Client::query()->find($client)->client_type, Client::query()->find($client)->own_interest_terms]);
    }

    public function test_the_code_shipped_before_runs_on_the_new_schema(): void
    {
        // As the release before writes them: no new column named.
        $client = Client::query()->create(['name' => 'Acme Events', 'billing_email' => 'accounts@acme.example.test']);
        $client->forceFill(['payment_terms_days' => 30])->save();
        $this->assertSame([null, null], [$client->fresh()->client_type, $client->fresh()->own_interest_terms]);
        $invoice = DB::table('invoices')->insertGetId(['status' => 'issued', 'number' => 'INV-0001', 'currency' => 'GBP', 'total_minor' => 65000,
            'created_at' => now(), 'updated_at' => now()]);
        $row = InvoiceEmail::query()->create(['invoice_id' => $invoice, 'kind' => 'reminder', 'route' => 'gmail', 'status' => 'pending', 'stage' => 1]);
        $this->assertNull($row->fresh()->late_rate);
    }
}
