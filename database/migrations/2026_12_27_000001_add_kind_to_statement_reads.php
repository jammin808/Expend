<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a PDF statement is a bank's or a credit card's: a card statement's balances are what you owe (positive owed,
 * as a statement balance for a card is kept), and its lines go only into a credit card account. kind_chosen is what
 * you said it is (This is a card statement / This is a bank statement), which wins over its words on every read.
 *
 * Card statements read before were refused ("Card statements can't be imported from PDF yet"). Those reads are marked
 * to be read again from their text (free), so the next look at them, or the nightly run, reads them as cards; and one
 * you took off the list only because of that refusal is back on it.
 */
return new class extends Migration
{
    /** The refusal card statements were given before they could be read. */
    public const OLD_CARD = 'Card statements can’t be imported from PDF yet. Import the CSV from your card provider.';

    public function up(): void
    {
        Schema::table('statement_reads', function (Blueprint $table) {
            $table->string('kind', 20)->default('bank')->after('method');
            $table->string('kind_chosen', 20)->nullable()->after('kind');
        });
        self::readOldCardsAgain();
    }

    /**
     * Old card refusals: read again from the text (an older reader's read: method text, a text key no reader gives),
     * and back on the list if you took them off it.
     */
    public static function readOldCardsAgain(): int
    {
        return DB::table('statement_reads')->where('error', self::OLD_CARD)->whereNull('covered_at')
            ->update(['method' => 'text', 'text_sha' => 'refused-card', 'hidden_at' => null]);
    }

    public function down(): void
    {
        Schema::table('statement_reads', function (Blueprint $table) {
            $table->dropColumn(['kind', 'kind_chosen']);
        });
    }
};
