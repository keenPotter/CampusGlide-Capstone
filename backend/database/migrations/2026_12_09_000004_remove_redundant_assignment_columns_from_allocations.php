<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $mismatchedAssignments = DB::table('allocations')
            ->leftJoin('trips', 'trips.id', '=', 'allocations.trip_id')
            ->where(function ($query) {
                $query->whereNull('trips.id')
                    ->orWhereColumn('allocations.vehicle_id', '!=', 'trips.vehicle_id')
                    ->orWhereColumn('allocations.driver_id', '!=', 'trips.driver_id');
            })
            ->exists();

        if ($mismatchedAssignments) {
            throw new RuntimeException(
                'Allocation assignments do not match their trips. Resolve those rows before removing duplicate columns.'
            );
        }

        Schema::table('allocations', function (Blueprint $table) {
            $table->dropForeign(['vehicle_id']);
            $table->dropForeign(['driver_id']);
            $table->dropColumn(['vehicle_id', 'driver_id']);
        });
    }

    public function down(): void
    {
        Schema::table('allocations', function (Blueprint $table) {
            $table->foreignId('vehicle_id')->nullable()->constrained('vehicles')->restrictOnDelete();
            $table->foreignId('driver_id')->nullable()->constrained('drivers')->restrictOnDelete();
        });

        foreach (DB::table('allocations')
            ->join('trips', 'trips.id', '=', 'allocations.trip_id')
            ->get(['allocations.id', 'trips.vehicle_id', 'trips.driver_id']) as $allocation) {
            DB::table('allocations')
                ->where('id', $allocation->id)
                ->update([
                    'vehicle_id' => $allocation->vehicle_id,
                    'driver_id' => $allocation->driver_id,
                ]);
        }

        Schema::table('allocations', function (Blueprint $table) {
            $table->unsignedBigInteger('vehicle_id')->nullable(false)->change();
            $table->unsignedBigInteger('driver_id')->nullable(false)->change();
        });
    }
};
