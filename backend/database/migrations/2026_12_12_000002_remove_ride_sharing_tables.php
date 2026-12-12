<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('trip_riders');

        if (Schema::hasTable('trips')) {
            Schema::table('trips', function (Blueprint $table) {
                if (Schema::hasColumn('trips', 'route_stop_id')) {
                    $table->dropConstrainedForeignId('route_stop_id');
                }
                if (Schema::hasColumn('trips', 'is_shareable')) {
                    $table->dropColumn('is_shareable');
                }
            });
        }

        Schema::dropIfExists('route_stops');
        Schema::dropIfExists('routes');
        Schema::dropIfExists('places');
    }

    public function down(): void
    {
        Schema::create('places', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150)->unique();
            $table->timestamps();
        });

        Schema::create('routes', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150)->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('route_stops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('route_id')->constrained('routes')->cascadeOnDelete();
            $table->foreignId('place_id')->constrained('places')->restrictOnDelete();
            $table->unsignedSmallInteger('stop_order');
            $table->timestamps();
            $table->unique(['route_id', 'stop_order']);
            $table->unique(['route_id', 'place_id']);
        });

        Schema::table('trips', function (Blueprint $table) {
            $table->boolean('is_shareable')->default(false)->after('driver_id');
            $table->foreignId('route_stop_id')->nullable()->after('is_shareable')
                ->constrained('route_stops')->restrictOnDelete();
        });

        Schema::create('trip_riders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trip_id')->constrained('trips')->cascadeOnDelete();
            $table->foreignId('vehicle_request_id')->unique()->constrained('vehicle_requests')->cascadeOnDelete();
            $table->foreignId('route_stop_id')->constrained('route_stops')->restrictOnDelete();
            $table->string('leg', 10)->default('both');
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }
};