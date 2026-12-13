<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Run: php artisan migrate:fresh --seed
 *
 * UatTesterSeeder adds the extra accounts and spare records so that 4 or more testers
 * can test each role (administrator, staff, faculty) at the same time.
 *
 * Optional bulk data for the ISO 25010 performance and capacity tests:
 *   php artisan db:seed --class=BulkRequestSeeder
 * Do not load the bulk data during the UAT. It is for the performance tests only.
 */
class DatabaseSeeder extends Seeder
{
    /**
     * Tables in dependency order (parents first).
     */
    private const TABLES = [
        'personal_access_tokens',
        'users',
        'vehicles',
        'drivers',
        'places',
        'routes',
        'route_stops',
        'vehicle_requests',
        'trips',
        'trip_status_updates',
        'trip_riders',
        'allocations',
        'reschedule_requests',
        'shares',
        'vehicle_maintenance',
        'post_travel_reports',
        'fuel_usage_records',
        'preventive_maintenance_checklists',
    ];

    public function run(): void
    {
        Schema::disableForeignKeyConstraints();

        foreach (array_reverse(self::TABLES) as $table) {
            DB::table($table)->truncate();
        }

        Schema::enableForeignKeyConstraints();

        DB::transaction(function () {
            $this->call([
                UserSeeder::class,
                VehicleSeeder::class,
                DriverSeeder::class,
                RouteSeeder::class,
                VehicleRequestSeeder::class,
                TripSeeder::class,
                AllocationSeeder::class,
                TripStatusUpdateSeeder::class,
                RescheduleRequestSeeder::class,
                TripRequestShareSeeder::class,
                VehicleMaintenanceSeeder::class,
                PostTravelReportSeeder::class,
                FuelUsageRecordSeeder::class,
                PreventiveMaintenanceChecklistSeeder::class,
                UatTesterSeeder::class,
                RideSharingSeeder::class,
            ]);
        });
    }
}
