<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleMaintenance;
use App\Models\VehicleRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MaintenanceAllocationConflictTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_maintenance_makes_vehicle_unavailable_for_trip_allocation(): void
    {
        $administrator = User::factory()->create(['role' => 'administrator']);
        $date = now()->addDays(5)->toDateString();
        $vehicle = $this->createVehicle();
        $driver = $this->createDriver();
        $request = $this->createApprovedRequest($date);

        $this->createMaintenance($vehicle, $date);

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/allocation-options?' . http_build_query([
                'start_date' => $date,
                'end_date' => $date,
                'skip_completion' => 1,
            ]))
            ->assertOk()
            ->assertJsonPath('vehicles.0.available', false)
            ->assertJsonPath('vehicles.0.unavailable_reason', 'Scheduled maintenance on this date');

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/allocations', [
                'vehicle_request_id' => $request->id,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('vehicle_id');

        $this->assertDatabaseCount('trips', 0);
    }

    public function test_active_trip_prevents_scheduling_maintenance_on_its_date(): void
    {
        $administrator = User::factory()->create(['role' => 'administrator']);
        $date = now()->addDays(5)->toDateString();
        $vehicle = $this->createVehicle('available');
        $driver = $this->createDriver();
        $this->createTrip($vehicle, $driver, $date);

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/maintenance-logs', [
                'vehicle_id' => $vehicle->id,
                'type' => 'inspection',
                'date_performed' => $date,
                'status' => 'scheduled',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date_performed');

        $this->assertDatabaseCount('vehicle_maintenance', 0);
    }

    public function test_active_maintenance_cannot_be_moved_to_an_active_trip_date(): void
    {
        $administrator = User::factory()->create(['role' => 'administrator']);
        $maintenanceDate = now()->addDays(5)->toDateString();
        $tripDate = now()->addDays(6)->toDateString();
        $vehicle = $this->createVehicle('available');
        $driver = $this->createDriver();
        $maintenance = $this->createMaintenance($vehicle, $maintenanceDate);
        $this->createTrip($vehicle, $driver, $tripDate);

        $this->actingAs($administrator, 'sanctum')
            ->patchJson("/api/maintenance-logs/{$maintenance->id}", [
                'date_performed' => $tripDate,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date_performed');

        $this->assertDatabaseHas('vehicle_maintenance', [
            'id' => $maintenance->id,
            'maintenance_date' => $maintenanceDate,
        ]);
    }

    public function test_vehicle_and_driver_cannot_be_assigned_to_an_overlapping_trip(): void
    {
        $administrator = User::factory()->create(['role' => 'administrator']);
        $date = now()->addDays(5)->toDateString();
        $vehicle = $this->createVehicle('available');
        $driver = $this->createDriver();
        $this->createTrip($vehicle, $driver, $date, '08:00:00', '17:00:00', 'Main Campus');
        $nextRequest = $this->createApprovedRequest($date, '08:30:00', '10:00:00');

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/allocation-options?' . http_build_query([
                'start_date' => $date,
                'end_date' => $date,
                'start_time' => '08:30',
                'end_time' => '10:00',
                'skip_completion' => 1,
            ]))
            ->assertOk()
            ->assertJsonPath('vehicles.0.available', false)
            ->assertJsonPath('vehicles.0.scheduled_trips.0.destination', 'Main Campus')
            ->assertJsonPath('drivers.0.available', false);

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/allocations', [
                'vehicle_request_id' => $nextRequest->id,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
            ])
            ->assertStatus(422)
            ->assertJsonPath('conflicts.0.type', 'vehicle')
            ->assertJsonPath('conflicts.1.type', 'driver');

        $this->assertDatabaseCount('trips', 1);
    }

    public function test_back_to_back_trips_on_the_same_day_can_share_a_vehicle_and_driver(): void
    {
        $administrator = User::factory()->create(['role' => 'administrator']);
        $date = now()->addDays(5)->toDateString();
        $vehicle = $this->createVehicle('available');
        $driver = $this->createDriver();
        $this->createTrip($vehicle, $driver, $date, '08:00:00', '12:00:00');
        $nextRequest = $this->createApprovedRequest($date, '12:00:00', '15:00:00');

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/allocations', [
                'vehicle_request_id' => $nextRequest->id,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
            ])
            ->assertCreated();

        $this->assertDatabaseCount('trips', 2);
    }

    public function test_request_with_more_passengers_than_seats_cannot_be_allocated(): void
    {
        $administrator = User::factory()->create(['role' => 'administrator']);
        $date = now()->addDays(5)->toDateString();
        $vehicle = $this->createVehicle(capacity: 4);
        $driver = $this->createDriver();
        $request = $this->createApprovedRequest($date);
        $request->update(['number_of_passengers' => 13]);

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/allocation-options?' . http_build_query([
                'start_date' => $date,
                'passengers' => 13,
                'skip_completion' => 1,
            ]))
            ->assertOk()
            ->assertJsonPath('vehicles.0.available', false);

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/allocations', [
                'vehicle_request_id' => $request->id,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('vehicle_id');
    }

    private function createVehicle(string $status = 'available', ?int $capacity = null): Vehicle
    {
        return Vehicle::create([
            'plate_number' => 'TEST-001',
            'vehicle_model' => 'Test vehicle',
            'vehicle_type' => 'van',
            'capacity' => $capacity,
            'status' => $status,
            'is_active' => true,
        ]);
    }

    private function createDriver(): Driver
    {
        return $this->makeDriver([
            'first_name' => 'Taylor',
            'last_name' => 'Driver',
            'license_number' => 'TEST-LICENSE',
            'license_expiry_date' => now()->addYear()->toDateString(),
            'is_available' => true,
        ]);
    }

    private function createApprovedRequest(
        string $date,
        string $departureTime = '08:00:00',
        string $returnTime = '17:00:00'
    ): VehicleRequest
    {
        return VehicleRequest::factory()->create([
            'status' => 'approved',
            'trip_date' => $date,
            'trip_end_date' => $date,
            'departure_time' => $departureTime,
            'estimated_return_time' => $returnTime,
        ]);
    }

    private function createTrip(
        Vehicle $vehicle,
        Driver $driver,
        string $date,
        string $departureTime = '08:00:00',
        string $returnTime = '17:00:00',
        string $destination = 'Test destination'
    ): Trip
    {
        $request = $this->createApprovedRequest($date, $departureTime, $returnTime);
        $request->update(['destination' => $destination]);

        return Trip::create([
            'vehicle_request_id' => $request->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'trip_date' => $date,
            'departure_time' => $departureTime,
            'estimated_return_time' => $returnTime,
            'destination' => $destination,
            'purpose' => 'Test trip',
            'trip_status' => 'scheduled',
        ]);
    }

    private function createMaintenance(Vehicle $vehicle, string $date): VehicleMaintenance
    {
        return VehicleMaintenance::create([
            'vehicle_id' => $vehicle->id,
            'maintenance_type' => 'inspection',
            'maintenance_category' => 'preventive',
            'description' => 'Scheduled inspection',
            'maintenance_date' => $date,
            'status' => 'scheduled',
        ]);
    }
}
