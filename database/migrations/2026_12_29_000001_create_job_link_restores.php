<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a cost was before linking it to a job made it a business expense (Jobs\JobCostRule), so taking it off the job
 * puts it back as it was. One row per cost and job: subject_ref is the cost (tx:12, exp:3, travel:7; since Dec 2026 also trip:7, a mileage trip), before is what
 * it said then (its ledger lines, or a stay's decision and its payment's lines) and after is what the rule wrote. It's
 * only metadata: it counts only while the cost still says what the rule wrote (after), so it can never become a
 * second record of the decision. Bank lines can't hold it (their columns don't change) and allocations are written
 * afresh on every decision.
 *
 * Additive: the release before runs on it unchanged; down drops it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_link_restores', function (Blueprint $table) {
            $table->id();
            $table->string('subject_ref', 40);
            $table->foreignId('work_job_id')->constrained('work_jobs')->cascadeOnDelete();
            $table->text('before')->nullable(); // JSON, written by PHP (no json() columns: docs/intelligence-cycle.md 3.1)
            $table->text('after');
            $table->string('by', 10);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(['subject_ref', 'work_job_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_link_restores');
    }
};
