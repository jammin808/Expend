<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage M (mail): five new tables, nothing existing changed (docs/intelligence-cycle.md 3.1).
 *  - mail_checks: one row per run of the hourly Gmail check (GmailChangeCheck): what it saw, kept and skipped (counts
 *    only: skipped mail is never stored, not even its id), and how it ended.
 *  - document_arrivals: each time a document arrived, by which route and why it was kept (intelligence-cycle 3.2, with
 *    the reason and the check that kept it). Unique (channel, external_id): the same Gmail message seen twice is one
 *    arrival (NULLs repeat on SQLite and MariaDB alike).
 *  - gmail_flags: where Expend put its own "Expend/Needs you" label, and for which to-do items.
 *  - mail_events: replies to unpaid invoices and remittance emails (to-do items only; nothing is marked paid).
 *  - po_requests: Expend's own PO request drafts in Gmail.
 *
 * Every timestamp is nullable and set in code: a NOT NULL first TIMESTAMP becomes ON UPDATE CURRENT_TIMESTAMP on
 * MariaDB with explicit_defaults_for_timestamp off, and mail_checks rows are updated when a run finishes. JSON is kept
 * in text columns. New tables may use foreignId, as calendar_picks and quick_entries do.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_checks', function (Blueprint $table) {
            $table->id();
            $table->string('trigger', 10); // hourly | button | more
            $table->string('mode', 10)->nullable(); // history | search
            $table->string('status', 12); // running | done | partial | blind | failed
            // Gmail's historyId is an unsigned 64-bit number: kept as text.
            $table->string('history_from', 24)->nullable();
            $table->string('history_to', 24)->nullable();
            $table->unsignedInteger('seen')->default(0);
            $table->unsignedInteger('kept')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->text('skipped_by')->nullable(); // {"sent":3,"promotions":12,"not_work":40,"from_you":2}
            $table->unsignedInteger('po_jobs')->default(0);
            $table->unsignedInteger('threads')->default(0);
            $table->unsignedInteger('labelled')->default(0);
            $table->unsignedInteger('unlabelled')->default(0);
            $table->string('error', 500)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index('started_at');
        });

        Schema::create('document_arrivals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('documents')->cascadeOnDelete();
            $table->string('channel', 10); // upload | email | gmail | telegram
            $table->string('external_id', 191)->nullable(); // the Gmail message id; the Message-ID header for the mailbox
            $table->string('sender', 300)->nullable();
            $table->string('subject', 500)->nullable();
            $table->timestamp('occurred_at')->nullable(); // when it was sent
            $table->timestamp('observed_at')->nullable(); // when Expend got it
            $table->string('reason', 40)->nullable();
            $table->foreignId('mail_check_id')->nullable()->constrained('mail_checks')->nullOnDelete();
            $table->boolean('auto_read')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->unique(['channel', 'external_id']);
            $table->index('observed_at');
            $table->index('document_id');
        });

        Schema::create('gmail_flags', function (Blueprint $table) {
            $table->id();
            $table->string('message_id', 64)->unique();
            $table->string('thread_id', 64)->nullable();
            $table->text('todo_keys')->nullable(); // the to-do items that want it
            $table->timestamp('labelled_at')->nullable();
            $table->timestamp('unlabelled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('mail_events', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 12); // reply | remittance
            $table->foreignId('document_id')->nullable()->constrained('documents')->nullOnDelete();
            $table->string('gmail_message_id', 64)->nullable();
            $table->string('thread_id', 64)->nullable();
            $table->foreignId('invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete();
            $table->string('sender_name', 200)->nullable(); // a display name, never an address
            $table->bigInteger('amount_minor')->nullable(); // pence
            $table->string('currency', 3)->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->string('resolved_why', 40)->nullable(); // paid | void | newer_reply | closed | answered | deleted (the email, from Expend)
            $table->timestamps();
            $table->unique(['kind', 'document_id']);
            $table->index('resolved_at');
            $table->index('invoice_id');
        });

        Schema::create('po_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_job_id')->constrained('work_jobs')->cascadeOnDelete();
            $table->string('to_address', 255);
            $table->string('subject', 300);
            $table->string('gmail_thread_id', 64)->nullable();
            $table->string('gmail_draft_id', 64)->nullable();
            $table->string('draft_message_id', 64)->nullable();
            $table->string('rfc_message_id', 255)->nullable();
            $table->string('status', 12); // pending | drafted | sent | deleted | failed | old_account
            $table->string('error', 500)->nullable();
            $table->timestamp('drafted_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
            $table->index('work_job_id');
            $table->index('status');
        });
    }

    /**
     * Going back also forgets what only this release reads, so coming forward again starts afresh: the check's place in
     * Gmail's change log and its backlog (the first check after looks back 14 days again, and catches up replies and
     * remittances), and "PO found"'s notes (its
     * first sweep then notes whatever is linked by then, so a PO linked meanwhile isn't told as new). A Gmail check
     * waiting in the database queue is taken out: the release before has no such job and would list it as failed. The
     * label's id stays, so labels still in Gmail can be found and taken off (NeedsYouLabel::sync).
     */
    public function down(): void
    {
        DB::table('settings')->whereIn('key', ['gmail_history_id', 'gmail_check_backlog', 'po_found_seeded', 'po_found_told', 'mail_events_catch_up'])->delete();
        if (Schema::hasTable('jobs')) {
            $waiting = DB::table('jobs')->where('payload', 'like', '%CheckGmail%')->get(['id', 'payload'])
                ->filter(fn ($job) => (json_decode((string) $job->payload, true)['displayName'] ?? null) === 'App\\Jobs\\CheckGmail');
            DB::table('jobs')->whereIn('id', $waiting->pluck('id')->all())->delete();
        }
        Schema::dropIfExists('po_requests');
        Schema::dropIfExists('mail_events');
        Schema::dropIfExists('gmail_flags');
        Schema::dropIfExists('document_arrivals');
        Schema::dropIfExists('mail_checks');
    }
};
