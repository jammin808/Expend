<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage T (late-payment charges): who a client is (a business or a person) and whether their terms set their own
 * interest for late payment; your tick to add the charges to an invoice's next reminder (one row per invoice: an issued
 * invoice never changes, so the tick can't live on it); and the charges as written into each reminder, frozen on its
 * row so its words can be made again exactly on a later day.
 *
 * clients and invoice_emails are existing tables, so docs/intelligence-cycle.md 3.1 applies: only nullable columns with
 * no default, no ->after(), no json(), no foreign key, no unique index, and nothing filled in. The release before never
 * names these columns, so its rows leave them null, and null reads as before: the client not said yet, and a reminder
 * with no claim. Going back needs the rollback (down()), not only the code switched back: see down(). invoice_late_claims is new: one row per invoice (a unique invoice_id), no foreign key, as
 * invoice_emails has none, and every timestamp nullable (a NOT NULL first TIMESTAMP gets ON UPDATE CURRENT_TIMESTAMP
 * on some MariaDB settings).
 */
return new class extends Migration
{
    /** A reminder draft's draft_message_id after going back: a mark no Gmail message id has (see down()). */
    private const ROLLED_BACK = 'expend-late-charges-rollback';

    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->string('client_type', 12)->nullable(); // business | individual; null: not said yet
            $table->boolean('own_interest_terms')->nullable(); // true: their agreement sets its own interest for late payment
        });
        Schema::create('invoice_late_claims', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('invoice_id')->unique();
            $table->timestamp('ticked_at')->nullable();
            $table->string('ticked_by', 16)->nullable(); // where the tick came from (AuditContext channel): web
            $table->timestamp('withdrawn_at')->nullable(); // set by unticking; null with ticked_at set: the claim is on
            $table->timestamps();
        });
        Schema::table('invoice_emails', function (Blueprint $table) {
            // The claim as written into this reminder, so its words can be made again exactly (InvoiceEmails::asMade).
            $table->unsignedBigInteger('late_owed_minor')->nullable(); // still to come when it was written
            $table->unsignedInteger('late_interest_minor')->nullable();
            $table->unsignedInteger('late_daily_minor')->nullable();
            $table->unsignedInteger('late_fixed_minor')->nullable();
            $table->string('late_rate', 8)->nullable(); // "11.75"
            $table->date('late_from')->nullable(); // the first day of interest
            $table->date('late_to')->nullable(); // counted up to and including this day
        });
    }

    /**
     * Going back. The release before decides whether a reminder draft is still "as Expend made it" only by its Gmail
     * message ids (InvoiceEmails::check, oneTapProblem, sendOneTap; TodoList and InvoiceNudges offer one-tap Send by
     * them), never by its words, and it never reads the late_* columns. So, before they go, every reminder draft still
     * open (drafted, or elsewhere: in the drafts of the Google account connected before, opened again when that account
     * is) that asks for late-payment charges gets draft_message_id set to a mark no Gmail message has. To the release
     * before it then reads as edited by you for good: its hourly check rewrites only current_message_id (from Gmail),
     * and draft_message_id is written only when a waiting try is first recorded, so the mark stays. It's never sent in
     * one tap or deleted by Expend: you read it and send or delete it in Gmail. current_message_id is filled in where it
     * was empty, so even the to-do list's first look (before any check) sees it as edited. A reminder still waiting to go
     * in Gmail (pending) is written by the release before in its own words, without the charges, and one Gmail made
     * without answering is adopted as edited (its words don't match). Coming forward again, these drafts stay edited.
     *
     * Also: a Bank Rate check waiting in the queue is taken out (the release before has no ConfirmBankRate, so it would
     * only fail). The two bank_rate_* settings stay: the release before never reads them, and coming forward again they
     * save a check. Switching only the code back, without this rollback, leaves those drafts sendable in one tap.
     */
    public function down(): void
    {
        DB::table('invoice_emails')->where('kind', 'reminder')->whereIn('status', ['drafted', 'elsewhere'])->whereNotNull('late_rate')
            ->orderBy('id')->get(['id', 'draft_message_id', 'current_message_id'])
            ->each(fn ($row) => DB::table('invoice_emails')->where('id', $row->id)->update([
                'current_message_id' => $row->current_message_id ?? $row->draft_message_id ?? 'unknown',
                'draft_message_id' => self::ROLLED_BACK,
                'error' => 'It asks for late-payment charges: read it in Gmail, then send or delete it there.',
            ]));
        if (Schema::hasTable('jobs')) {
            $waiting = DB::table('jobs')->where('payload', 'like', '%ConfirmBankRate%')->get(['id', 'payload'])
                ->filter(fn ($job) => (json_decode((string) $job->payload, true)['displayName'] ?? null) === 'App\\Jobs\\ConfirmBankRate');
            DB::table('jobs')->whereIn('id', $waiting->pluck('id')->all())->delete();
        }
        Schema::table('invoice_emails', function (Blueprint $table) {
            $table->dropColumn(['late_owed_minor', 'late_interest_minor', 'late_daily_minor', 'late_fixed_minor', 'late_rate', 'late_from', 'late_to']);
        });
        Schema::dropIfExists('invoice_late_claims');
        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn(['client_type', 'own_interest_terms']);
        });
    }
};
