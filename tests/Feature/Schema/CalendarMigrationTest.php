<?php

namespace Tests\Feature\Schema;

use App\Domain\Calendar\CalendarSync;
use App\Models\CalendarEvent;
use App\Models\CalendarEventVersion;
use App\Models\CalendarSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Stage C schema (tests 63 to 65): the six additive migrations, on SQLite here and on MariaDB when the suite runs there.
 *  - five new tables, and fifteen appended nullable columns on calendar_events with no default (no unique index, no
 *    foreign key and no dedupe there: a table that was already there); every new timestamp is nullable, so MariaDB
 *    never turns one into ON UPDATE CURRENT_TIMESTAMP;
 *  - rollback takes them off again, and migrating again works with entries already there, duplicate keys included;
 *  - the code shipped before (the feed's delete-all-then-insert load) runs on the new schema, the new columns left
 *    empty and read as the old defaults;
 *  - updating a version row (last seen) leaves its first-seen and current-since times as they were.
 *
 * On MariaDB a migration commits the test's transaction (DDL), so the next test migrates afresh.
 */
class CalendarMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATIONS = [
        'database/migrations/2026_12_23_000101_create_calendar_sources.php',
        'database/migrations/2026_12_23_000102_create_calendar_event_versions.php',
        'database/migrations/2026_12_23_000103_add_google_fields_to_calendar_events.php',
        'database/migrations/2026_12_23_000104_create_calendar_attachments.php',
        'database/migrations/2026_12_23_000105_create_calendar_invites.php',
        'database/migrations/2026_12_23_000106_create_own_calendar_events.php',
    ];

    private const NEW_COLUMNS = ['source_id', 'google_id', 'google_recurring_id', 'status', 'event_type', 'organiser_domain', 'organiser_self', 'guest_domains',
        'my_response', 'description', 'attachments_count', 'sequence', 'google_updated_at', 'seen_at', 'version_id'];

    /** @var array<string, list<string>> every timestamp column of the new tables (and the two new ones on calendar_events) */
    private const TIMESTAMPS = [
        'calendar_sources' => ['full_started_at', 'last_full_at', 'last_started_at', 'last_ok_at', 'last_error_at', 'created_at', 'updated_at'],
        'calendar_event_versions' => ['first_seen_at', 'last_seen_at', 'current_since', 'superseded_at', 'missing_since', 'created_at', 'updated_at'],
        'calendar_attachments' => ['drive_modified_at', 'first_seen_at', 'fetched_at', 'gone_at', 'created_at', 'updated_at'],
        'calendar_invites' => ['received_at', 'created_at', 'updated_at'],
        'own_calendar_events' => ['written_at', 'created_at', 'updated_at'],
        'calendar_events' => ['google_updated_at', 'seen_at'],
    ];

    // 63
    public function test_the_new_tables_and_columns_every_new_column_on_calendar_events_nullable_with_no_default(): void
    {
        foreach (array_keys(self::TIMESTAMPS) as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
        $this->assertSame(self::NEW_COLUMNS, array_slice(Schema::getColumnListing('calendar_events'), -count(self::NEW_COLUMNS)), 'Appended');
        foreach (Schema::getColumns('calendar_events') as $column) {
            if (in_array($column['name'], self::NEW_COLUMNS, true)) {
                $this->assertTrue($column['nullable'], 'calendar_events.'.$column['name']);
                $this->assertContains($column['default'], [null, 'NULL'], 'calendar_events.'.$column['name'].': no default (MariaDB reports a nullable column’s as NULL)');
            }
        }
        // No unique index and no foreign key added to calendar_events (it was there before).
        $this->assertSame([], array_values(array_filter(Schema::getIndexes('calendar_events'), fn ($i) => $i['unique'] && ! $i['primary'])));
        $this->assertSame([], Schema::getForeignKeys('calendar_events'));
        foreach ([['source_id'], ['source_id', 'google_id'], ['google_recurring_id'], ['version_id']] as $columns) {
            $this->assertTrue($this->hasIndex('calendar_events', $columns), implode(',', $columns));
        }
        $this->assertTrue($this->hasIndex('calendar_sources', ['google_calendar_id'], unique: true));
        $this->assertTrue($this->hasIndex('calendar_event_versions', ['event_key', 'content_sha1'], unique: true));
        $this->assertTrue($this->hasIndex('calendar_attachments', ['event_key', 'file_id'], unique: true));
        $this->assertTrue($this->hasIndex('calendar_invites', ['document_id', 'event_key'], unique: true));
        $this->assertTrue($this->hasIndex('own_calendar_events', ['ref'], unique: true));

        $nullable = [];
        foreach (self::TIMESTAMPS as $table => $names) {
            foreach (Schema::getColumns($table) as $column) {
                if (in_array($column['name'], $names, true)) {
                    $nullable[] = $table.'.'.$column['name'].':'.($column['nullable'] ? 'null' : 'NOT NULL');
                }
            }
        }
        $this->assertCount(array_sum(array_map('count', self::TIMESTAMPS)), $nullable);
        $this->assertSame([], array_values(array_filter($nullable, fn ($c) => str_ends_with($c, 'NOT NULL'))), 'Every new timestamp is nullable');

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            foreach (array_keys(self::TIMESTAMPS) as $table) {
                $create = (string) (array_values((array) DB::selectOne('SHOW CREATE TABLE `'.$table.'`'))[1] ?? '');
                $this->assertStringNotContainsStringIgnoringCase('ON UPDATE CURRENT_TIMESTAMP', $create, $table);
            }
        }
    }

    // 63: down and up again, on a calendar holding the same key twice (no dedupe in a migration)
    public function test_rollback_then_migrate_again_with_duplicate_keys_there_leaves_them(): void
    {
        $job = fn (string $class) => ['queue' => 'default', 'payload' => json_encode(['displayName' => $class, 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call']),
            'attempts' => 0, 'reserved_at' => null, 'available_at' => now()->timestamp, 'created_at' => now()->timestamp];
        DB::table('jobs')->insert([$job('App\\Jobs\\SyncCalendar'), $job('App\\Jobs\\WriteOwnCalendar'), $job('App\\Jobs\\FindJobs')]);
        foreach (['cal_moved:5', 'cal_gone:6', 'cal_accepted:7', 'cal_file:2', 'po_job:3:4', 'gap:1'] as $key) {
            DB::table('todo_dismissals')->insert(['key' => $key, 'until' => null, 'note' => 'Kept', 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => self::MIGRATIONS]), Artisan::output());

        foreach (['calendar_sources', 'calendar_event_versions', 'calendar_attachments', 'calendar_invites', 'own_calendar_events'] as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} dropped");
        }
        foreach (self::NEW_COLUMNS as $column) {
            $this->assertFalse(Schema::hasColumn('calendar_events', $column), $column);
        }
        $this->assertSame(['App\\Jobs\\FindJobs'], DB::table('jobs')->pluck('payload')->map(fn ($p) => json_decode($p, true)['displayName'])->all(),
            'Calendar work waiting in the queue goes (the release before has no such jobs); the rest stays');
        $this->assertSame(['gap:1', 'po_job:3:4'], DB::table('todo_dismissals')->orderBy('key')->pluck('key')->all(),
            'A Keep held under a dropped version or file id goes with it (the ids start over coming forward); the rest stay');

        $now = now()->format('Y-m-d H:i:s');
        $row = ['uid' => 'dup-1@example.test', 'recurrence_id' => null, 'event_key' => CalendarEvent::keyFor('dup-1@example.test', null), 'starts_at' => '2026-12-03 09:00:00',
            'ends_at' => '2026-12-03 18:00:00', 'all_day' => false, 'summary' => 'Acme Awards rig', 'location' => 'Hall 2', 'created_at' => $now, 'updated_at' => $now];
        DB::table('calendar_events')->insert([$row, $row]);

        $this->assertSame(0, Artisan::call('migrate', ['--path' => self::MIGRATIONS]), Artisan::output());
        $this->assertSame(2, DB::table('calendar_events')->where('event_key', $row['event_key'])->count(), 'Left as they were');
        $this->assertSame([null, null], DB::table('calendar_events')->pluck('source_id')->all());
        CalendarSource::query()->create(['kind' => 'api', 'google_calendar_id' => 'alex@example.test', 'name' => 'Your calendar', 'is_primary' => true, 'selected' => true]);

        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => self::MIGRATIONS]), Artisan::output());
        $this->assertSame(2, DB::table('calendar_events')->count(), 'Rolling back loses no entry');
        $this->assertSame(0, Artisan::call('migrate', ['--path' => self::MIGRATIONS]), Artisan::output());
        $this->assertTrue(Schema::hasTable('calendar_sources'));
    }

    // 64
    public function test_the_feed_load_shipped_before_runs_on_the_new_schema_and_the_new_columns_read_as_before(): void
    {
        // CalendarSync::load() as shipped (37e9301): delete every entry, then insert the feed's rows with the columns it
        // knew, a repeated entry twice.
        $now = now();
        $one = fn (string $uid, ?string $rid, string $start, string $summary) => ['uid' => $uid, 'recurrence_id' => $rid, 'event_key' => CalendarEvent::keyFor($uid, $rid),
            'starts_at' => $start, 'ends_at' => null, 'all_day' => true, 'summary' => $summary, 'location' => null, 'created_at' => $now, 'updated_at' => $now];
        CalendarEvent::query()->create(['uid' => 'old@example.test', 'starts_at' => '2026-11-01 00:00:00', 'all_day' => true, 'summary' => 'Old', 'source_id' => 9, 'status' => 'tentative']);
        $rows = [$one('gala@example.test', null, '2026-12-05 00:00:00', 'Acme Gala'), $one('gala@example.test', null, '2026-12-05 00:00:00', 'Acme Gala'),
            $one('rota@example.test', '2026-12-07 09:00:00', '2026-12-07 00:00:00', 'Crew rota')];

        DB::transaction(function () use ($rows) {
            CalendarEvent::query()->delete();
            foreach (array_chunk($rows, 500) as $chunk) {
                CalendarEvent::query()->insert($chunk);
            }
        });
        CalendarSync::repairKeys();

        $this->assertSame(3, CalendarEvent::query()->count());
        foreach (CalendarEvent::query()->get() as $event) {
            foreach (self::NEW_COLUMNS as $column) {
                $this->assertNull($event->getRawOriginal($column), $column);
            }
            $this->assertSame(['confirmed', 'default', true, 0, false, []], [$event->status, $event->event_type, $event->organiser_self, $event->attachments_count,
                $event->isFromGmail(), (array) $event->guest_domains]);
            $this->assertNull($event->my_response);
        }
    }

    // 65
    public function test_seeing_a_version_again_leaves_its_first_seen_and_current_since_times(): void
    {
        $first = now()->subDays(3)->startOfSecond();
        $version = CalendarEventVersion::query()->create(['event_key' => sha1('v'), 'uid' => 'v@example.test', 'summary' => 'Acme Awards rig',
            'starts_at' => '2026-12-03 09:00:00', 'all_day' => false, 'content_sha1' => sha1('content'),
            'first_seen_at' => $first, 'last_seen_at' => $first, 'current_since' => $first]);
        $this->travel(2)->days();

        $version->update(['last_seen_at' => now()]);
        DB::table('calendar_event_versions')->where('id', $version->id)->update(['last_seen_at' => now()->addMinute()]); // a raw update too

        $fresh = $version->fresh();
        $this->assertSame($first->toDateTimeString(), $fresh->first_seen_at->toDateTimeString());
        $this->assertSame($first->toDateTimeString(), $fresh->current_since->toDateTimeString());
        $this->assertSame(now()->addMinute()->startOfSecond()->toDateTimeString(), $fresh->last_seen_at->toDateTimeString());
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
