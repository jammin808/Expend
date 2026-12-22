<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PDF bank statements: what Expend read from each one (statement_reads), and which document an import came from
 * (import_batches.document_id and .source), and which import a statement balance came from. Nothing is imported until you press Import on the statement's page.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('import_batches', function (Blueprint $table) {
            $table->foreignId('document_id')->nullable()->after('account_id')->constrained('documents')->nullOnDelete();
            // Where the lines came from ('pdf' for a PDF statement), kept even if the document is deleted later, so a
            // later CSV or sync still knows these lines and doesn't import them twice.
            $table->string('source', 10)->nullable()->after('document_id');
        });

        // A balance copied from a PDF statement's import: removed when the import is undone, and back when it's restored.
        Schema::table('statement_balances', function (Blueprint $table) {
            $table->foreignId('import_batch_id')->nullable()->after('account_id')->constrained('import_batches')->nullOnDelete();
        });

        Schema::create('statement_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->unique()->constrained('documents')->cascadeOnDelete();
            $table->string('method', 10)->default('text'); // text | ai
            $table->string('status', 20); // read | partial | failed | waiting_budget | needs_ai
            $table->string('bank', 100)->nullable();
            $table->char('account_last4', 4)->nullable();
            $table->char('sort_code', 8)->nullable();
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->bigInteger('opening_pence')->nullable();
            $table->bigInteger('closing_pence')->nullable();
            $table->json('lines')->nullable();
            $table->string('check_status', 20)->nullable();
            $table->text('check_notes')->nullable();
            $table->foreignId('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->string('account_chosen_by', 10)->nullable(); // you | rule
            $table->string('model', 60)->nullable();
            $table->decimal('cost_usd', 10, 4)->nullable();
            $table->char('text_sha', 64)->nullable();
            $table->timestamp('dismissed_at')->nullable();
            // Taken off the waiting list (a statement that can't be imported from PDF), still filed as a statement.
            $table->timestamp('hidden_at')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('statement_reads');
        Schema::table('statement_balances', function (Blueprint $table) {
            $table->dropConstrainedForeignId('import_batch_id');
        });
        Schema::table('import_batches', function (Blueprint $table) {
            $table->dropColumn('source');
            $table->dropConstrainedForeignId('document_id');
        });
    }
};
