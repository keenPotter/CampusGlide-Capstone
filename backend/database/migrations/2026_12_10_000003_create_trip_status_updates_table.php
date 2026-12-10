<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Status updates sent by the driver (or by an Admin or staff on the driver's behalf) during a trip:
 * departed, arrived, staying with passengers, returning to campus, back on campus,
 * leaving to pick up passengers, trip finished.
 * The latest row is the trip's current driver status; earlier rows are its history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trip_status_updates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trip_id')->constrained('trips')->cascadeOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 30);
            // When the driver goes back to campus mid-trip: when they will leave to fetch the passengers.
            $table->dateTime('planned_pickup_at')->nullable();
            $table->string('note', 255)->nullable();
            $table->dateTime('recorded_at');
            $table->timestamps();

            $table->index(['trip_id', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trip_status_updates');
    }
};
