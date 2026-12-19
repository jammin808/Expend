<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage C (calendar): what Expend has written to its own "Expend" calendar in Google (jobs, holds, bills, invoice due
 * dates, tax dates; never an amount), one row per thing (ref) with the fixed event id it was written under and a hash of
 * what was sent, so only changes are written again.
 *
 * A new table (docs/intelligence-cycle.md 3.1); every timestamp nullable and set in code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('own_calendar_events', function (Blueprint $table) {
            $table->id();
            // job:{id}:{first date} | hold:{opportunity} | bill:{job} | due:{invoice} | tax:{year}:{return|balance|poa2}
            $table->string('ref', 80)->unique();
            $table->char('google_event_id', 40);
            $table->string('calendar_id', 255);
            $table->char('content_sha1', 40);
            $table->string('status', 10); // written | deleted | failed
            $table->string('error', 300)->nullable();
            $table->timestamp('written_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('own_calendar_events');
    }
};
