<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Your own choices on a PDF statement, kept through every re-read: which way the money went on a line Expend couldn't
 * tell (directions, keyed by the line's date, words and amount), and "Everything's already in Expend" (covered_at, with
 * the account it was checked against).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('statement_reads', function (Blueprint $table) {
            $table->json('directions')->nullable()->after('lines');
            $table->timestamp('covered_at')->nullable()->after('hidden_at');
            $table->foreignId('covered_account_id')->nullable()->after('covered_at')->constrained('accounts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('statement_reads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('covered_account_id');
            $table->dropColumn(['covered_at', 'directions']);
        });
    }
};
