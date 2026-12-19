<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage C (calendar): files attached to calendar entries (call sheets in Google Drive), one row per entry and file. Only
 * files on entries that look like work are fetched (status fetched, with the document), through the document intake; a
 * file Google Drive won't let your account open is not_shared, which becomes a to-do item.
 *
 * A new table (docs/intelligence-cycle.md 3.1); every timestamp nullable and set in code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_attachments', function (Blueprint $table) {
            $table->id();
            $table->char('event_key', 40)->index();
            $table->string('file_id', 200);
            $table->string('title', 250);
            $table->string('mime', 120)->nullable();
            $table->string('file_url', 500)->nullable();
            // waiting | fetched | not_shared | too_big | skipped | failed | no_access
            $table->string('status', 12)->default('waiting');
            $table->string('skipped_why', 12)->nullable(); // not_work | kind | you
            $table->timestamp('drive_modified_at')->nullable();
            $table->foreignId('document_id')->nullable()->constrained('documents')->nullOnDelete();
            $table->unsignedTinyInteger('tries')->default(0);
            $table->string('error', 300)->nullable();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('fetched_at')->nullable();
            $table->timestamp('gone_at')->nullable();
            $table->timestamps();
            $table->unique(['event_key', 'file_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_attachments');
        // "Keep" or "Not relevant" on a "From your calendar" item is kept under the dropped row's id: coming forward
        // again the ids start over, and an old one would hide a new, unrelated item. Those go with the table.
        if (Schema::hasTable('todo_dismissals')) {
            foreach (['cal_file:%'] as $like) {
                DB::table('todo_dismissals')->where('key', 'like', $like)->delete();
            }
        }
    }
};
