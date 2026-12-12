<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\ResourceUnavailability;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleMaintenance;
use App\Models\VehicleRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ResourceUnavailabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_unavailability_blocks_new_assignments_only_for_its_date_range(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
        $vehicle = $this->createVehicle();
        $driver = $this->makeDriver(['first_name' => 'Taylor', 'last_name' => 'Driver']);
        $date = now()->addDays(5)->toDateString();
        $nextDate = now()->addDays(6)->toDateString();
        $request = $this->createApprovedRequest($date);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/resource-unavailabilities', [
                'resource_type' => 'vehicle',
                'resource_id' => $vehicle->id,
                'start_date' => $date,
                'end_date' => $date,
                'reason' => 'Inspection',
            ])
            ->assertCreated()
            ->assertJsonPath('data.resource_label', 'Test vehicle (TEST-001)');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/allocation-options?' . http_build_query([
                'start_date' => $date,
                'end_date' => $date,
                'skip_completion' => 1,
            ]))
            ->assertOk()
            ->assertJsonPath('vehicles.0.available', false)
            ->assertJsonPath('vehicles.0.unavailable_reason', "Admin-set period from {$date} through {$date}: Inspection");

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/allocations', [
                'vehicle_request_id' => $request->id,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('vehicle_id');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/allocation-options?' . http_build_query([
                'start_date' => $nextDate,
                'end_date' => $nextDate,
                'skip_completion' => 1,
            ]))
            ->assertOk()
            ->assertJsonPath('vehicles.0.available', true);
    }

    public function test_unavailability_period_cannot_overlap_an_existing_trip_for_the_resource(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
        $vehicle = $this->createVehicle();
        $driver = $this->makeDriver();
        $date = now()->addDays(5)->toDateString();
        $request = $this->createApprovedRequest($date);
        Trip::create([
            'vehicle_request_id' => $request->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'trip_date' => $date,
            'departure_time' => '08:00:00',
            'estimated_return_time' => '17:00:00',
            'trip_status' => 'scheduled',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/resource-unavailabilities', [
                'resource_type' => 'driver',
                'resource_id' => $driver->id,
                'start_date' => $date,
                'end_date' => $date,
                'reason' => 'Leave',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('start_date')
            ->assertJsonPath('errors.start_date.0', "Reassign these scheduled or ongoing trips before marking the resource unavailable: Trip #1 ({$date} to {$date}).");

        $this->assertDatabaseCount('resource_unavailabilities', 0);
    }

    public function test_driver_unavailability_disables_assignments_only_during_its_period(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
        $vehicle = $this->createVehicle();
        $driver = $this->makeDriver();
        $date = now()->addDays(5)->toDateString();
        $nextDate = now()->addDays(6)->toDateString();
        $request = $this->createApprovedRequest($date);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/resource-unavailabilities', [
                'resource_type' => 'driver',
                'resource_id' => $driver->id,
                'start_date' => $date,
                'end_date' => $date,
                'reason' => 'Leave',
            ])
            ->assertCreated();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/allocation-options?' . http_build_query([
                'start_date' => $date,
                'end_date' => $date,
                'skip_completion' => 1,
            ]))
            ->assertOk()
            ->assertJsonPath('drivers.0.available', false);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/allocations', [
                'vehicle_request_id' => $request->id,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('driver_id');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/allocation-options?' . http_build_query([
                'start_date' => $nextDate,
                'end_date' => $nextDate,
                'skip_completion' => 1,
            ]))
            ->assertOk()
            ->assertJsonPath('drivers.0.available', true);
    }

    public function test_vehicle_unavailability_period_cannot_overlap_scheduled_maintenance(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $vehicle = $this->createVehicle();
        $date = now()->addDays(5)->toDateString();
        VehicleMaintenance::create([
            'vehicle_id' => $vehicle->id,
            'maintenance_type' => 'inspection',
            'maintenance_date' => $date,
            'status' => 'scheduled',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/resource-unavailabilities', [
                'resource_type' => 'vehicle',
                'resource_id' => $vehicle->id,
                'start_date' => $date,
                'end_date' => $date,
                'reason' => 'Out of service',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('start_date')
            ->assertJsonPath('errors.start_date.0', "This vehicle already has blocking maintenance: scheduled maintenance on {$date} (record #1).");

        $this->assertDatabaseCount('resource_unavailabilities', 0);
    }

    public function test_admin_can_remove_a_period_to_make_a_resource_available_early(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
        $vehicle = $this->createVehicle();
        $date = now()->addDays(5)->toDateString();
        $period = ResourceUnavailability::create([
            'vehicle_id' => $vehicle->id,
            'start_date' => $date,
            'end_date' => $date,
            'reason' => 'Inspection',
            'created_by' => $admin->id,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/resource-unavailabilities/{$period->id}")
            ->assertOk();

        $this->assertDatabaseMissing('resource_unavailabilities', ['id' => $period->id]);
    }

    private function createVehicle(): Vehicle
    {
        return Vehicle::create([
            'plate_number' => 'TEST-001',
            'vehicle_model' => 'Test vehicle',
            'vehicle_type' => 'van',
            'capacity' => 12,
            'status' => 'available',
            'is_active' => true,
        ]);
    }

    private function createApprovedRequest(string $date): VehicleRequest
    {
        return VehicleRequest::factory()->create([
            'status' => 'approved',
            'trip_date' => $date,
            'trip_end_date' => $date,
            'departure_time' => '08:00:00',
            'estimated_return_time' => '17:00:00',
        ]);
    }
}
