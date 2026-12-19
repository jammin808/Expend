<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage C (calendar): the calendars Expend reads. One row per Google calendar the account has (kind api: only the ticked
 * ones are read, the main one ticked at first) and one for the secret-address feed (kind ics). Each keeps its place in
 * Google's change list (sync_token), a full read cut short (full_page_token), and how its last run went: last_ok_at is
 * the start of the last run that read every page, and "a change must hold across two checks" is measured with it.
 *
 * A new table, so nothing the release before reads changes (docs/intelligence-cycle.md 3.1). Every timestamp is nullable
 * and set in code (a NOT NULL first TIMESTAMP becomes ON UPDATE CURRENT_TIMESTAMP on MariaDB).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_sources', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 8); // api | ics
            $table->string('google_calendar_id', 255)->nullable()->unique(); // "primary" when the calendar list isn't allowed
            $table->string('name', 150);
            $table->char('colour', 7)->nullable();
            $table->string('access_role', 20)->nullable(); // owner | writer | reader
            $table->boolean('is_primary')->default(false);
            $table->boolean('selected')->default(false);
            $table->text('sync_token')->nullable();
            $table->text('full_page_token')->nullable();
            $table->timestamp('full_started_at')->nullable();
            $table->timestamp('last_full_at')->nullable();
            $table->timestamp('last_started_at')->nullable();
            $table->timestamp('last_ok_at')->nullable();
            $table->string('last_error', 300)->nullable();
            $table->timestamp('last_error_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_sources');
        // Calendar work waiting in the queue is this release's: the release before has no such jobs and would list each as
        // failed. The rest of the queue stays.
        if (Schema::hasTable('jobs')) {
            foreach (DB::table('jobs')->select(['id', 'payload'])->get() as $job) {
                $name = (string) (json_decode((string) $job->payload, true)['displayName'] ?? '');
                if (in_array($name, ['App\\Jobs\\SyncCalendar', 'App\\Jobs\\WriteOwnCalendar', 'App\\Jobs\\FetchCalendarAttachments'], true)) {
                    DB::table('jobs')->where('id', $job->id)->delete();
                }
            }
        }
    }
};
