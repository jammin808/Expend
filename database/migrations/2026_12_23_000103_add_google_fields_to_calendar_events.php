<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage C (calendar): what Google's own calendar reading knows about an entry that the secret-address feed doesn't. Its
 * calendar (source_id), Google's ids, whether it's tentative, whether Google copied it from Gmail (event_type fromGmail),
 * the organiser's and guests' domains (never addresses), your own reply, the description (addresses masked), how many
 * files are attached, the version it's at now, and when a full read last saw it.
 *
 * calendar_events is an existing table, so docs/intelligence-cycle.md 3.1 applies: only nullable columns with no default,
 * no json(), no foreign key, no unique index, and nothing filled in or removed here. The release before (CalendarSync::
 * load: delete every row, insert the feed's) never names these columns, so its rows leave them null, and null reads as
 * before (status confirmed, event type default, organised by you, no files). event_key stays a plain index: a unique one
 * would make that load fail on a feed that repeats an entry. One row per key is kept in code instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('calendar_events', function (Blueprint $table) {
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('google_id', 255)->nullable();
            $table->string('google_recurring_id', 255)->nullable();
            $table->string('status', 12)->nullable(); // confirmed | tentative (null: confirmed)
            $table->string('event_type', 20)->nullable(); // fromGmail (null: default)
            $table->string('organiser_domain', 100)->nullable();
            $table->boolean('organiser_self')->nullable(); // null: you
            $table->text('guest_domains')->nullable(); // a JSON list of domains, never addresses
            $table->string('my_response', 12)->nullable();
            $table->text('description')->nullable();
            $table->unsignedTinyInteger('attachments_count')->nullable(); // null: none
            $table->integer('sequence')->nullable();
            $table->timestamp('google_updated_at')->nullable();
            $table->timestamp('seen_at')->nullable();
            $table->unsignedBigInteger('version_id')->nullable();
            $table->index('source_id', 'calendar_events_source_id_index');
            $table->index(['source_id', 'google_id'], 'calendar_events_source_id_google_id_index');
            $table->index('google_recurring_id', 'calendar_events_google_recurring_id_index');
            $table->index('version_id', 'calendar_events_version_id_index');
        });
    }

    public function down(): void
    {
        Schema::table('calendar_events', function (Blueprint $table) {
            $table->dropIndex('calendar_events_source_id_index');
            $table->dropIndex('calendar_events_source_id_google_id_index');
            $table->dropIndex('calendar_events_google_recurring_id_index');
            $table->dropIndex('calendar_events_version_id_index');
        });
        Schema::table('calendar_events', function (Blueprint $table) {
            $table->dropColumn(['source_id', 'google_id', 'google_recurring_id', 'status', 'event_type', 'organiser_domain', 'organiser_self', 'guest_domains',
                'my_response', 'description', 'attachments_count', 'sequence', 'google_updated_at', 'seen_at', 'version_id']);
        });
    }
};
