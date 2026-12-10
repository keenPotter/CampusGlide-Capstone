<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trip_request_shares', function (Blueprint $table) {
            $table->timestamp('dismissed_at')->nullable();
        });

        Schema::table('trip_report_shares', function (Blueprint $table) {
            $table->timestamp('dismissed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('trip_request_shares', function (Blueprint $table) {
            $table->dropColumn('dismissed_at');
        });

        Schema::table('trip_report_shares', function (Blueprint $table) {
            $table->dropColumn('dismissed_at');
        });
    }
};
