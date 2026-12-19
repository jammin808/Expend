<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage C (calendar), M8's calendar_event_versions: each calendar entry's history. One row per content an entry has had
 * (unique event_key + content_sha1), so an entry moved and moved back finds its old row again. The current one has no
 * superseded_at; current_since says since when it is the current one, which is what "a change must hold across two
 * checks" compares with its calendar's last_ok_at (Calendar\CalendarVersions). missing_since and missing_why say when and
 * why an entry stopped being in the calendar: gone, cancelled, source (its calendar unticked or removed), switch (from the
 * feed to Google's own reading) or window (out of the four years back to one year ahead read).
 *
 * A new table (docs/intelligence-cycle.md 3.1). Every timestamp is nullable and set in code: on MariaDB a NOT NULL first
 * TIMESTAMP would become ON UPDATE CURRENT_TIMESTAMP and rewrite first_seen_at on every update.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_event_versions', function (Blueprint $table) {
            $table->id();
            $table->char('event_key', 40)->index();
            $table->foreignId('source_id')->nullable()->constrained('calendar_sources')->nullOnDelete();
            $table->string('uid', 255);
            $table->string('google_id', 255)->nullable();
            $table->integer('sequence')->nullable();
            $table->string('status', 12)->nullable(); // confirmed | tentative | cancelled
            $table->string('my_response', 12)->nullable(); // needsAction | accepted | tentative | declined
            $table->string('organiser_domain', 100)->nullable();
            $table->string('summary', 250);
            $table->string('location', 250)->nullable();
            $table->text('description')->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->boolean('all_day')->default(false);
            $table->char('content_sha1', 40);
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('current_since')->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->timestamp('missing_since')->nullable();
            $table->string('missing_why', 10)->nullable(); // gone | cancelled | source | switch | window
            $table->text('ai_verdict')->nullable();
            $table->timestamps();
            $table->unique(['event_key', 'content_sha1']);
            $table->index(['event_key', 'superseded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_event_versions');
        // "Keep" or "Not relevant" on a "From your calendar" item is kept under the dropped row's id: coming forward
        // again the ids start over, and an old one would hide a new, unrelated item. Those go with the table.
        if (Schema::hasTable('todo_dismissals')) {
            foreach (['cal_moved:%', 'cal_gone:%', 'cal_accepted:%'] as $like) {
                DB::table('todo_dismissals')->where('key', 'like', $like)->delete();
            }
        }
    }
};
