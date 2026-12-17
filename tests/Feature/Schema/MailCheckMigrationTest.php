<?php

namespace Tests\Feature\Schema;

use App\Domain\Documents\DocumentIntake;
use App\Domain\Gmail\GmailScanner;
use App\Models\GmailMessage;
use App\Models\MailCheck;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Invoices\FakeGmail;
use Tests\TestCase;

/**
 * Stage M schema (tests 55 to 57): the two additive migrations, on SQLite here and on MariaDB when the suite runs there.
 *  - five new tables and one appended nullable column, with the indexes listed in the design; every new timestamp is
 *    nullable, so MariaDB never turns one into ON UPDATE CURRENT_TIMESTAMP;
 *  - updating a mail_checks row (running → done) leaves started_at as it was;
 *  - rollback takes them off again and migrating again works with rows already there;
 *  - the code shipped before (a Gmail search keeping an email, the forwarding mailbox taking one in) runs on the new
 *    schema with the new column left empty.
 *
 * On MariaDB a migration commits the test's transaction (DDL), so the next test migrates afresh.
 */
class MailCheckMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATIONS = [
        'database/migrations/2026_12_22_000001_mail_check_tables.php',
        'database/migrations/2026_12_22_000002_gmail_messages_thread_checked_at.php',
    ];

    private const TABLES = [
        'mail_checks' => ['id', 'trigger', 'mode', 'status', 'history_from', 'history_to', 'seen', 'kept', 'skipped', 'skipped_by', 'po_jobs', 'threads', 'labelled',
            'unlabelled', 'error', 'started_at', 'finished_at', 'created_at', 'updated_at'],
        'document_arrivals' => ['id', 'document_id', 'channel', 'external_id', 'sender', 'subject', 'occurred_at', 'observed_at', 'reason', 'mail_check_id', 'auto_read', 'created_at'],
        'gmail_flags' => ['id', 'message_id', 'thread_id', 'todo_keys', 'labelled_at', 'unlabelled_at', 'created_at', 'updated_at'],
        'mail_events' => ['id', 'kind', 'document_id', 'gmail_message_id', 'thread_id', 'invoice_id', 'client_id', 'sender_name', 'amount_minor', 'currency', 'received_at',
            'resolved_at', 'resolved_why', 'created_at', 'updated_at'],
        'po_requests' => ['id', 'work_job_id', 'to_address', 'subject', 'gmail_thread_id', 'gmail_draft_id', 'draft_message_id', 'rfc_message_id', 'status', 'error',
            'drafted_at', 'sent_at', 'checked_at', 'created_at', 'updated_at'],
    ];

    /** @var array<string, list<string>> every timestamp column of the new tables */
    private const TIMESTAMPS = [
        'mail_checks' => ['started_at', 'finished_at', 'created_at', 'updated_at'],
        'document_arrivals' => ['occurred_at', 'observed_at', 'created_at'],
        'gmail_flags' => ['labelled_at', 'unlabelled_at', 'created_at', 'updated_at'],
        'mail_events' => ['received_at', 'resolved_at', 'created_at', 'updated_at'],
        'po_requests' => ['drafted_at', 'sent_at', 'checked_at', 'created_at', 'updated_at'],
    ];

    // 55
    public function test_the_new_tables_column_and_indexes_and_every_new_timestamp_is_nullable(): void
    {
        foreach (self::TABLES as $table => $columns) {
            $this->assertSame($columns, Schema::getColumnListing($table), $table);
        }
        $this->assertSame(['thread_checked_at', 'account'], array_slice(Schema::getColumnListing('gmail_messages'), -2), 'Appended');

        $this->assertTrue($this->hasIndex('mail_checks', ['started_at']));
        $this->assertTrue($this->hasIndex('document_arrivals', ['channel', 'external_id'], unique: true));
        $this->assertTrue($this->hasIndex('document_arrivals', ['observed_at']));
        $this->assertTrue($this->hasIndex('document_arrivals', ['document_id']));
        $this->assertTrue($this->hasIndex('gmail_flags', ['message_id'], unique: true));
        $this->assertTrue($this->hasIndex('mail_events', ['kind', 'document_id'], unique: true));
        $this->assertTrue($this->hasIndex('mail_events', ['resolved_at']));
        $this->assertTrue($this->hasIndex('mail_events', ['invoice_id']));
        $this->assertTrue($this->hasIndex('po_requests', ['work_job_id']));
        $this->assertTrue($this->hasIndex('po_requests', ['status']));
        // No index, unique or foreign key added to a table that was there before.
        $this->assertSame([['message_id']], array_column(array_filter(Schema::getIndexes('gmail_messages'), fn ($i) => $i['unique'] && ! $i['primary']), 'columns'));
        $this->assertSame([['document_id']], array_column(Schema::getForeignKeys('gmail_messages'), 'columns'));

        $nullable = [];
        foreach (Schema::getColumns('gmail_messages') as $column) {
            if (in_array($column['name'], ['thread_checked_at', 'account'], true)) {
                $this->assertTrue($column['nullable'], 'gmail_messages.'.$column['name']);
                $this->assertContains($column['default'], [null, 'NULL'], 'No default (MariaDB reports a nullable column’s as NULL)');
            }
        }
        foreach (self::TIMESTAMPS as $table => $names) {
            foreach (Schema::getColumns($table) as $column) {
                if (in_array($column['name'], $names, true)) {
                    $nullable[] = $table.'.'.$column['name'].':'.($column['nullable'] ? 'null' : 'NOT NULL');
                }
            }
        }
        $this->assertCount(array_sum(array_map('count', self::TIMESTAMPS)), $nullable);
        $this->assertSame([], array_values(array_filter($nullable, fn ($c) => str_ends_with($c, 'NOT NULL'))), 'Every new timestamp is nullable');

        if (DB::getDriverName() === 'mysql' || DB::getDriverName() === 'mariadb') {
            foreach ([...array_keys(self::TABLES), 'gmail_messages'] as $table) {
                $create = (string) (array_values((array) DB::selectOne('SHOW CREATE TABLE `'.$table.'`'))[1] ?? '');
                $this->assertStringNotContainsStringIgnoringCase('ON UPDATE CURRENT_TIMESTAMP', $create, $table);
            }
        }
    }

    // 56
    public function test_finishing_a_check_leaves_its_start_time(): void
    {
        $started = now()->subMinutes(3)->startOfSecond();
        $row = MailCheck::query()->create(['trigger' => 'hourly', 'status' => 'running', 'started_at' => $started]);
        $this->travel(2)->minutes();

        $row->update(['status' => 'done', 'finished_at' => now(), 'seen' => 4, 'kept' => 1, 'skipped' => 3, 'skipped_by' => ['not_work' => 3]]);
        DB::table('mail_checks')->where('id', $row->id)->update(['error' => null]); // a raw update too

        $fresh = $row->fresh();
        $this->assertSame($started->toDateTimeString(), $fresh->started_at->toDateTimeString());
        $this->assertSame(['done', ['not_work' => 3]], [$fresh->status, $fresh->skipped_by]);
    }

    // 55: down and up again
    public function test_rollback_then_migrate_again_with_rows_there(): void
    {
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => self::MIGRATIONS]), Artisan::output());
        foreach (array_keys(self::TABLES) as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} dropped");
        }
        $this->assertFalse(Schema::hasColumn('gmail_messages', 'thread_checked_at'));
        $this->assertFalse(Schema::hasColumn('gmail_messages', 'account'));

        $now = now()->format('Y-m-d H:i:s');
        DB::table('gmail_messages')->insert(['message_id' => 'g1', 'thread_id' => 't1', 'search' => 'job', 'status' => 'stored', 'created_at' => $now, 'updated_at' => $now]);

        $this->assertSame(0, Artisan::call('migrate', ['--path' => self::MIGRATIONS]), Artisan::output());
        $this->assertNull(GmailMessage::query()->where('message_id', 'g1')->value('thread_checked_at'));
        $this->assertNull(GmailMessage::query()->where('message_id', 'g1')->value('account'), 'An email kept before has no account (it’s the one connected)');
        MailCheck::query()->create(['trigger' => 'button', 'status' => 'done', 'started_at' => now()]);

        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => self::MIGRATIONS]), Artisan::output());
        $this->assertSame(1, DB::table('gmail_messages')->count(), 'Rolling back loses no kept email');
        $this->assertSame(0, Artisan::call('migrate', ['--path' => self::MIGRATIONS]), Artisan::output());
        $this->assertTrue(Schema::hasTable('mail_checks'));
    }

    // Fourth round (deploy check): going back forgets the check's cursor and backlog and "PO found"'s notes, and takes a
    // waiting Gmail check out of the queue (the release before would list it as failed); the rest stays.
    public function test_rollback_forgets_what_only_this_release_reads_and_its_waiting_check(): void
    {
        foreach (['gmail_history_id' => '4410', 'gmail_check_backlog' => [['id' => 'g1', 'reason' => 'client', 'check' => 1]], 'po_found_seeded' => true,
            'po_found_told' => ['5:12' => '2026-12-17'], 'gmail_needs_you_label_id' => 'Label_7', 'gmail_account' => 'alex@example.test'] as $key => $value) {
            Setting::put($key, $value);
        }
        $job = fn (string $class) => ['queue' => 'default', 'payload' => json_encode(['displayName' => $class, 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call']),
            'attempts' => 0, 'reserved_at' => null, 'available_at' => now()->timestamp, 'created_at' => now()->timestamp];
        DB::table('jobs')->insert([$job('App\\Jobs\\CheckGmail'), $job('App\\Jobs\\CheckInvoiceEmails'), $job('App\\Jobs\\ReadDocument')]);

        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => self::MIGRATIONS]), Artisan::output());

        $this->assertSame(['gmail_account', 'gmail_needs_you_label_id'], DB::table('settings')->whereIn('key', ['gmail_history_id', 'gmail_check_backlog', 'po_found_seeded',
            'po_found_told', 'gmail_needs_you_label_id', 'gmail_account'])->orderBy('key')->pluck('key')->all());
        $this->assertSame(['App\\Jobs\\CheckInvoiceEmails', 'App\\Jobs\\ReadDocument'],
            DB::table('jobs')->orderBy('id')->pluck('payload')->map(fn ($p) => json_decode($p, true)['displayName'])->all());

        $this->assertSame(0, Artisan::call('migrate', ['--path' => self::MIGRATIONS]), Artisan::output());
        $this->assertFalse((bool) Setting::get('po_found_seeded'), 'The first sweep after coming forward again notes what is linked');
        $this->assertNull(Setting::get('gmail_history_id'));
    }

    // 57
    public function test_the_code_shipped_before_runs_on_the_new_schema(): void
    {
        Http::preventStrayRequests();
        $gmail = FakeGmail::install();
        $found = $gmail->arrive('Acme Producer <producer@acme-events.example.test>', 'Call sheet for the arena', ['files' => ['Call sheet.pdf' => 'sheet']]);

        // A job's Gmail search keeping an email, as it did before Stage M.
        $document = app(GmailScanner::class)->store($found['id'], 'job');

        $this->assertNotNull($document);
        $logged = GmailMessage::query()->where('message_id', $found['id'])->sole();
        $this->assertSame(['stored', 'job', null], [$logged->status, $logged->search, $logged->thread_checked_at]);

        // The forwarding mailbox taking an email in (MailboxFetcher::fetch's call; IMAP itself can't be faked here).
        $raw = "From: Acme Producer <producer@acme-events.example.test>\r\nTo: inbox@alexsmith.example.test\r\nSubject: Crew call\r\nMessage-ID: <crew-1@acme-events.example.test>\r\n"
            .'Date: '.now()->toRfc2822String()."\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nCrew call at 7am.\r\n";
        $mailbox = app(DocumentIntake::class)->store($raw, 'Crew call', 'message/rfc822', 'email', [
            'from' => 'producer@acme-events.example.test', 'subject' => 'Crew call', 'held' => false, 'held_reason' => null,
        ]);
        $this->assertSame('email', $mailbox->kind);
    }

    /** @param list<string> $columns */
    private function hasIndex(string $table, array $columns, bool $unique = false): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
            if ($index['columns'] === $columns && (! $unique || $index['unique'])) {
                return true;
            }
        }

        return false;
    }
}
