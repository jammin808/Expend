<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A booking's price as you set it, kept apart from what the email said (TravelPrices):
 *  - amount_by: 'you' once you typed the price; null while it's the one read from the email. amount_minor is always the
 *    price in use, so everything that reads it (the job's costs, invoice drafts, the payment it's matched to) follows yours.
 *  - read_amount_minor: what the email said, kept while yours is in use (for "Read: £x" and "Use the email's price"). A
 *    later read of the email only ever changes this one, never yours.
 *  - price_with_id: the other journey on the same order whose price covers this one (the email's total is for the
 *    whole order: the outward and return of one booking are paid once).
 *  - card: the card the email says paid ("American Express"), to tell two payments of one amount apart.
 *
 * Additive: the release before runs on it unchanged. Prices for journeys read before are filled in from their stored
 * emails by the travel_prices backfill (ledger:intel-backfill), never here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('travel_items', function (Blueprint $table) {
            $table->string('amount_by', 10)->nullable()->after('currency');
            $table->bigInteger('read_amount_minor')->nullable()->after('amount_by');
            $table->foreignId('price_with_id')->nullable()->after('read_amount_minor')->constrained('travel_items')->nullOnDelete();
            $table->string('card', 60)->nullable()->after('payment');
        });
    }

    public function down(): void
    {
        Schema::table('travel_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('price_with_id');
            $table->dropColumn(['amount_by', 'read_amount_minor', 'card']);
        });
    }
};
