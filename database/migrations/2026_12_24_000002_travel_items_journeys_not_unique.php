<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The outward and return of a day return share a booking reference and a date, so provider, reference, kind and date
 * no longer have to be unique: TravelReader::sameJourney keeps one record per journey instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('travel_items', function (Blueprint $table) {
            $table->index(['provider', 'kind', 'starts_on']);
            $table->dropUnique(['provider', 'reference', 'kind', 'starts_on']);
        });
    }

    /** Fails while two legs of one booking are on the same day: merge or delete one first. */
    public function down(): void
    {
        Schema::table('travel_items', function (Blueprint $table) {
            $table->unique(['provider', 'reference', 'kind', 'starts_on']);
            $table->dropIndex(['provider', 'kind', 'starts_on']);
        });
    }
};
