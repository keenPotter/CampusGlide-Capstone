<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // A date change request that no Admin decided by the day before the trip expires on its own.
    public function up(): void
    {
        Schema::table('reschedule_requests', function (Blueprint $table) {
            $table->enum('status', ['pending', 'approved', 'disapproved', 'cancelled', 'expired'])
                ->default('pending')
                ->change();
        });
    }

    public function down(): void
    {
        DB::table('reschedule_requests')->where('status', 'expired')->update(['status' => 'disapproved']);

        Schema::table('reschedule_requests', function (Blueprint $table) {
            $table->enum('status', ['pending', 'approved', 'disapproved', 'cancelled'])
                ->default('pending')
                ->change();
        });
    }
};
