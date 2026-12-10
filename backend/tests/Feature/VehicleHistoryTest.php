<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\FuelUsageRecord;
use App\Models\PostTravelReport;
use App\Models\PreventiveMaintenanceChecklist;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleMaintenance;
use App\Models\VehicleRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class VehicleHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_view_a_vehicle_timeline_with_audit_and_operational_records(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
        $vehicle = $this->createVehicle();
        $vehicleRequest = VehicleRequest::factory()->create(['destination' => 'North Campus', 'purpose' => 'Equipment delivery']);
        $driver = $this->makeDriver([
            'first_name' => 'History',
            'last_name' => 'Driver',
            'license_number' => 'VH-HISTORY-DRIVER',
            'license_expiry_date' => '2030-12-31',
        ]);

        Trip::create([
            'vehicle_request_id' => $vehicleRequest->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'trip_date' => '2026-12-04',
            'departure_time' => '08:00:00',
            'destination' => 'North Campus',
            'purpose' => 'Equipment delivery',
            'trip_status' => 'completed',
        ]);
        VehicleMaintenance::create([
            'vehicle_id' => $vehicle->id,
            'maintenance_type' => 'repair',
            'maintenance_date' => '2026-12-08',
            'description' => 'Replaced brake pads',
            'status' => 'completed',
        ]);
        FuelUsageRecord::create([
            'vehicle_id' => $vehicle->id,
            'record_date' => '2026-12-07',
            'fuel_used' => 12.5,
        ]);
        PreventiveMaintenanceChecklist::create([
            'vehicle_id' => $vehicle->id,
            'inspection_date' => '2026-12-06',
            'inspector_mechanic' => 'Alex Mechanic',
        ]);
        PostTravelReport::create([
            'vehicle_id' => $vehicle->id,
            'travel_date_from' => '2026-12-05',
            'places_of_travel' => 'North Campus',
        ]);
        DB::table('audit_logs')->insert([
            'user_id' => $admin->id,
            'action' => 'UPDATE_VEHICLE',
            'target_table' => 'vehicles',
            'target_id' => (string) $vehicle->id,
            'created_at' => '2026-12-09 07:00:00',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/vehicles/{$vehicle->id}/history")
            ->assertOk()
            ->assertJsonCount(6, 'data')
            ->assertJsonPath('meta.total', 6)
            ->assertJsonPath('data.0.title', 'Vehicle details updated')
            ->assertJsonPath('data.0.actor', $admin->full_name)
            ->assertJsonFragment(['type' => 'trip', 'title' => 'Trip to North Campus'])
            ->assertJsonFragment(['type' => 'maintenance', 'title' => 'Repair'])
            ->assertJsonFragment(['type' => 'fuel', 'title' => 'Fuel usage record'])
            ->assertJsonFragment(['type' => 'inspection', 'title' => 'Preventive maintenance inspection'])
            ->assertJsonFragment(['type' => 'post_travel', 'title' => 'Post-travel report']);
    }

    public function test_vehicle_history_is_paginated_and_not_available_to_staff(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
        $staff = User::factory()->create(['role' => User::ROLE_STAFF]);
        $vehicle = $this->createVehicle();

        foreach (range(1, 11) as $index) {
            DB::table('audit_logs')->insert([
                'user_id' => $admin->id,
                'action' => 'UPDATE_VEHICLE',
                'target_table' => 'vehicles',
                'target_id' => (string) $vehicle->id,
                'created_at' => now()->subMinutes($index),
            ]);
        }

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/vehicles/{$vehicle->id}/history")
            ->assertOk()
            ->assertJsonCount(10, 'data')
            ->assertJsonPath('meta.total', 11)
            ->assertJsonPath('meta.per_page', 10);

        $this->getJson("/api/vehicles/{$vehicle->id}/history?page=2")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.current_page', 2);

        $this->actingAs($staff, 'sanctum')
            ->getJson("/api/vehicles/{$vehicle->id}/history")
            ->assertForbidden();
    }

    private function createVehicle(): Vehicle
    {
        return Vehicle::create([
            'plate_number' => 'VH-HISTORY-001',
            'vehicle_model' => 'History Test Van',
            'vehicle_type' => 'van',
            'capacity' => 12,
            'status' => 'available',
        ]);
    }
}
