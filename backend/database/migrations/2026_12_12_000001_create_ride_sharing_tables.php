<?php

use Database\Seeders\RouteSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Shared rides along predefined routes (3NF):
 *
 *  places       one row per place name (a place can be a stop on several routes)
 *  routes       a named route that starts at the campus
 *  route_stops  the ordered places of a route (stop_order 1 = first stop after the campus)
 *  trips        + is_shareable   set by an Admin or staff after asking the requester
 *               + route_stop_id  the farthest stop the vehicle goes to; the route follows from
 *                                the stop, so the route itself is not stored on the trip
 *  trip_riders  a request that rides along on another request's trip: its drop-off stop and
 *               the leg it rides (both ways, going only, return only). The seats it takes are
 *               the request's number_of_passengers and are not copied here.
 */
return new class extends Migration
{
    public function up(): void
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
            $table->string('leg', 10)->default('both'); // both, going, return
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Starting routes, so the live system has routes to pick from right away.
        (new RouteSeeder())->run();
    }

    public function down(): void
    {
        Schema::dropIfExists('trip_riders');

        Schema::table('trips', function (Blueprint $table) {
            $table->dropConstrainedForeignId('route_stop_id');
            $table->dropColumn('is_shareable');
        });

        Schema::dropIfExists('route_stops');
        Schema::dropIfExists('routes');
        Schema::dropIfExists('places');
    }
};
