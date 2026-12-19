<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage C (calendar): calendar invitations that came by email (a text/calendar part or an .ics file), one row per entry
 * in the file, read exactly (no AI: the file lists every guest). The entry's key is the calendar's own, so the email,
 * the entry and its job end up together.
 *
 * A new table (docs/intelligence-cycle.md 3.1); every timestamp nullable and set in code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_invites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('documents')->cascadeOnDelete(); // the .ics
            $table->foreignId('email_document_id')->nullable()->constrained('documents')->nullOnDelete();
            $table->string('gmail_thread_id', 100)->nullable();
            $table->string('method', 12)->nullable(); // REQUEST | CANCEL | REPLY | PUBLISH | COUNTER
            $table->string('uid', 255);
            $table->string('recurrence_id', 19)->nullable();
            $table->char('event_key', 40)->index();
            $table->integer('sequence')->nullable();
            $table->string('status', 12)->nullable();
            $table->string('summary', 250);
            $table->string('location', 250)->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->boolean('all_day')->default(false);
            $table->string('organiser_domain', 100)->nullable();
            $table->foreignId('work_job_id')->nullable()->constrained('work_jobs')->nullOnDelete();
            $table->string('linked_by', 8)->nullable(); // rules | you
            $table->timestamp('received_at')->nullable();
            $table->timestamps();
            $table->unique(['document_id', 'event_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_invites');
    }
};
