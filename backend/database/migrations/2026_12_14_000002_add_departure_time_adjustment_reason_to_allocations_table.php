<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (
            Schema::hasTable('allocations')
            && ! Schema::hasColumn('allocations', 'departure_time_adjustment_reason')
        ) {
            Schema::table('allocations', function (Blueprint $table) {
                $table->string('departure_time_adjustment_reason', 500)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (
            Schema::hasTable('allocations')
            && Schema::hasColumn('allocations', 'departure_time_adjustment_reason')
        ) {
            Schema::table('allocations', function (Blueprint $table) {
                $table->dropColumn('departure_time_adjustment_reason');
            });
        }
    }
};
