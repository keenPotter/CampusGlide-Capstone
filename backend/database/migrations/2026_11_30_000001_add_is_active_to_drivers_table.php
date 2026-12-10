<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A driver removed from the allocation page who still has trip history is archived
 * (is_active = false) instead of deleted, so past trips keep their driver.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            if (! Schema::hasColumn('drivers', 'is_active')) {
                $table->boolean('is_active')->default(true)->after('is_available');
            }
        });
    }

    public function down(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            if (Schema::hasColumn('drivers', 'is_active')) {
                $table->dropColumn('is_active');
            }
        });
    }
};
