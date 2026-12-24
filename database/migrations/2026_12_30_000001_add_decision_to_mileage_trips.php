<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a mileage trip was for business or personal (your rule: a cost on a job is a business expense, Jobs\JobCostRule).
 * decision is business, personal, or null: null is as before, a trip that counts in the mileage claim, so every trip
 * already recorded stays exactly as it was (nothing is reclassified). decided_by is you or system; decided_at when.
 *
 * Additive: the release before runs on it (it never reads these columns, and every trip it adds is null, which counts
 * as it always did); down drops them. Going back to that release counts every trip again: a trip you marked personal
 * since would be claimed in the mileage allowance, the return and the tax pot. Before rolling back the code, check for
 * trips with decision personal (none on the day this ships) and take them out of the year, or keep this release.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mileage_trips', function (Blueprint $table) {
            $table->string('decision', 10)->nullable();
            $table->string('decided_by', 10)->nullable();
            $table->timestamp('decided_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mileage_trips', function (Blueprint $table) {
            $table->dropColumn(['decision', 'decided_by', 'decided_at']);
        });
    }
};
