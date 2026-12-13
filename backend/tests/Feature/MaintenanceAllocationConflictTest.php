<?php

namespace Tests\Feature;

use App\Models\Allocation;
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
            ->assertJsonPath('vehicles.0.unavailable_reason', 'Under maintenance on ' . $date);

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

    public function test_exclusive_overlap_is_unavailable_when_existing_vehicle_has_too_few_seats(): void
    {
        $administrator = User::factory()->create(['role' => 'administrator']);
        $date = now()->addDays(5)->toDateString();
        $vehicle = $this->createVehicle('available', 4);
        $driver = $this->createDriver();
        $existingTrip = $this->createTrip($vehicle, $driver, $date, '08:00:00', '17:00:00', 'Main Campus');
        $existingTrip->vehicleRequest->update([
            'number_of_passengers' => 3,
            'trip_type' => 'exclusive',
        ]);
        $nextRequest = $this->createApprovedRequest($date, '08:30:00', '10:00:00');
        $nextRequest->update([
            'number_of_passengers' => 2,
            'trip_type' => 'exclusive',
        ]);

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/allocation-options?' . http_build_query([
                'start_date' => $date,
                'end_date' => $date,
                'start_time' => '08:30',
                'end_time' => '10:00',
                'trip_type' => 'exclusive',
                'destination' => $nextRequest->destination,
                'passengers' => 2,
                'skip_completion' => 1,
            ]))
            ->assertOk()
            ->assertJsonPath('vehicles.0.available', false)
            ->assertJsonPath('vehicles.0.unavailable_reason', 'Only 1 seat(s) remain for the exclusive trip to Main Campus.')
            ->assertJsonPath('drivers.0.available', false)
            ->assertJsonPath('drivers.0.unavailable_reason', 'Only 1 seat(s) remain for the exclusive trip to Main Campus.');

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/allocations', [
                'vehicle_request_id' => $nextRequest->id,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('vehicle_id');

        $this->assertDatabaseCount('trips', 1);
    }

    public function test_exclusive_trips_can_join_other_destinations_until_the_vehicle_is_full(): void
    {
        $administrator = User::factory()->create(['role' => 'administrator']);
        $date = now()->addDays(5)->toDateString();
        $destination = 'Tuguegarao City';
        $vehicle = $this->createVehicle('available', 4);
        $driver = $this->createDriver();
        $existingTrip = $this->createTrip($vehicle, $driver, $date, '08:00:00', '17:00:00', $destination);
        $existingTrip->vehicleRequest->update([
            'number_of_passengers' => 2,
            'trip_type' => 'exclusive',
        ]);
        $existingTrip->update(['trip_status' => 'in_progress']);
        $otherVehicle = $this->createVehicle('available', 4);
        $otherVehicle->update(['plate_number' => 'TEST-002']);
        $otherDriver = $this->makeDriver(['first_name' => 'Zulu', 'last_name' => 'Driver']);
        $otherInclusiveTrip = $this->createTrip(
            $otherVehicle,
            $otherDriver,
            $date,
            '08:00:00',
            '17:00:00',
            'Inclusive destination'
        );
        $otherInclusiveTrip->vehicleRequest->update(['trip_type' => 'inclusive']);
        $nextRequest = $this->createApprovedRequest($date, '08:22:00', '17:00:00');
        $nextRequest->update([
            'destination' => 'Another destination',
            'number_of_passengers' => 2,
            'trip_type' => 'exclusive',
        ]);
        $optionsUrl = '/api/allocation-options?' . http_build_query([
            'start_date' => $date,
            'end_date' => $date,
            'start_time' => '08:22',
            'end_time' => '17:00',
            'trip_type' => 'exclusive',
            'destination' => $nextRequest->destination,
            'passengers' => 2,
            'skip_completion' => 1,
        ]);

        $this->actingAs($administrator, 'sanctum')
            ->getJson($optionsUrl)
            ->assertOk()
            ->assertJsonPath('vehicles.0.available', true)
            ->assertJsonPath('vehicles.0.shared_trip.trip_id', $existingTrip->id)
            ->assertJsonPath('vehicles.0.shared_trip.remaining_seats', 2)
            ->assertJsonPath('vehicles.0.shared_trip.occupied_seats', 2)
            ->assertJsonPath('vehicles.0.shared_trip.destination', $destination)
            ->assertJsonPath('vehicles.0.allocation_count', 1)
            ->assertJsonPath('vehicles.0.active_trip.trip_type', 'exclusive')
            ->assertJsonPath('vehicles.0.active_trip.destination', $destination)
            ->assertJsonPath('vehicles.0.active_trip.passengers', 2)
            ->assertJsonPath('vehicles.0.active_trip.driver_name', $driver->full_name)
            ->assertJsonPath('drivers.0.shared_trip.vehicle_id', $vehicle->id)
            ->assertJsonPath('drivers.0.active_trip.vehicle_label', "{$vehicle->vehicle_model} ({$vehicle->plate_number})");

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/allocations', [
                'vehicle_request_id' => $nextRequest->id,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
            ])
            ->assertCreated();

        $lastRequest = $this->createApprovedRequest($date, '08:00:00', '17:00:00');
        $lastRequest->update([
            'destination' => $destination,
            'number_of_passengers' => 1,
            'trip_type' => 'exclusive',
        ]);

        $this->actingAs($administrator, 'sanctum')
            ->getJson(str_replace('passengers=2', 'passengers=1', $optionsUrl))
            ->assertOk()
            ->assertJsonPath('vehicles.0.available', false)
            ->assertJsonPath('vehicles.0.unavailable_reason', "Full for the exclusive trip to {$destination}: 4/4 seats occupied.");

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/allocations', [
                'vehicle_request_id' => $lastRequest->id,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('vehicle_id');

        $this->assertDatabaseCount('trips', 3);
    }

    public function test_inclusive_trip_can_be_reused_while_in_progress_and_its_seats_are_full(): void
    {
        $administrator = User::factory()->create(['role' => 'administrator']);
        $date = now()->addDays(5)->toDateString();
        $vehicle = $this->createVehicle('available', 4);
        $driver = $this->createDriver();
        $existingTrip = $this->createTrip($vehicle, $driver, $date, '08:00:00', '17:00:00');
        $existingTrip->vehicleRequest->update([
            'number_of_passengers' => 4,
            'trip_type' => 'inclusive',
        ]);
        $existingTrip->update(['trip_status' => 'in_progress']);
        $nextRequest = $this->createApprovedRequest($date, '08:30:00', '10:00:00');
        $nextRequest->update([
            'number_of_passengers' => 2,
            'trip_type' => 'inclusive',
        ]);

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/allocation-options?' . http_build_query([
                'start_date' => $date,
                'end_date' => $date,
                'start_time' => '08:30',
                'end_time' => '10:00',
                'trip_type' => 'inclusive',
                'destination' => $nextRequest->destination,
                'passengers' => 2,
                'skip_completion' => 1,
            ]))
            ->assertOk()
            ->assertJsonPath('vehicles.0.available', true)
            ->assertJsonPath('vehicles.0.availability_note', 'Available for another inclusive run to Test destination')
            ->assertJsonPath('vehicles.0.allocation_count', 1)
            ->assertJsonPath('vehicles.0.active_trip.trip_type', 'inclusive')
            ->assertJsonPath('vehicles.0.active_trip.destination', 'Test destination')
            ->assertJsonPath('vehicles.0.active_trip.passengers', 4)
            ->assertJsonPath('drivers.0.available', true);

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/allocations', [
                'vehicle_request_id' => $nextRequest->id,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
            ])
            ->assertCreated();

        $this->assertDatabaseCount('trips', 2);
    }

    public function test_inclusive_request_can_use_resources_on_an_overlapping_full_exclusive_trip(): void
    {
        $administrator = User::factory()->create(['role' => 'administrator']);
        $date = now()->addDays(5)->toDateString();
        $vehicle = $this->createVehicle('available', 4);
        $driver = $this->createDriver();
        $existingTrip = $this->createTrip($vehicle, $driver, $date, '08:00:00', '17:00:00');
        $existingTrip->vehicleRequest->update([
            'number_of_passengers' => 4,
            'trip_type' => 'exclusive',
        ]);
        $existingTrip->update(['trip_status' => 'in_progress']);
        $inclusiveRequest = $this->createApprovedRequest($date, '08:30:00', '10:00:00');
        $inclusiveRequest->update([
            'number_of_passengers' => 2,
            'trip_type' => 'inclusive',
        ]);

        $optionsUrl = '/api/allocation-options?' . http_build_query([
            'start_date' => $date,
            'end_date' => $date,
            'start_time' => '08:30',
            'end_time' => '10:00',
            'trip_type' => 'inclusive',
            'destination' => $inclusiveRequest->destination,
            'passengers' => 2,
            'skip_completion' => 1,
        ]);

        $this->actingAs($administrator, 'sanctum')
            ->getJson($optionsUrl)
            ->assertOk()
            ->assertJsonPath('vehicles.0.available', true)
            ->assertJsonPath('drivers.0.available', true);

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/allocations', [
                'vehicle_request_id' => $inclusiveRequest->id,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
            ])
            ->assertCreated();

        $this->assertDatabaseCount('trips', 2);
    }

    public function test_back_to_back_trips_on_the_same_day_can_share_a_vehicle_and_driver(): void
    {
        $administrator = User::factory()->create(['role' => 'administrator']);
        $date = now()->addDays(5)->toDateString();
        $vehicle = $this->createVehicle('available', 4);
        $driver = $this->createDriver();
        $existingTrip = $this->createTrip($vehicle, $driver, $date, '08:00:00', '12:00:00');
        $existingTrip->vehicleRequest->update([
            'number_of_passengers' => 4,
            'trip_type' => 'inclusive',
        ]);
        $nextRequest = $this->createApprovedRequest($date, '12:00:00', '15:00:00');
        $nextRequest->update([
            'number_of_passengers' => 4,
            'trip_type' => 'inclusive',
        ]);

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/allocation-options?' . http_build_query([
                'start_date' => $date,
                'end_date' => $date,
                'start_time' => '12:00',
                'end_time' => '15:00',
                'skip_completion' => 1,
            ]))
            ->assertOk()
            ->assertJsonPath('vehicles.0.available', true)
            ->assertJsonPath('drivers.0.available', true);

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/allocations', [
                'vehicle_request_id' => $nextRequest->id,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
            ])
            ->assertCreated();

        $this->assertDatabaseCount('trips', 2);
    }

    public function test_reassignment_options_ignore_the_current_trip(): void
    {
        $administrator = User::factory()->create(['role' => 'administrator']);
        $date = now()->addDays(5)->toDateString();
        $vehicle = $this->createVehicle('available');
        $driver = $this->createDriver();
        $trip = $this->createTrip($vehicle, $driver, $date, '08:00:00', '17:00:00');

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/allocation-options?' . http_build_query([
                'start_date' => $date,
                'end_date' => $date,
                'start_time' => '08:00',
                'end_time' => '17:00',
                'ignore_trip_id' => $trip->id,
                'skip_completion' => 1,
            ]))
            ->assertOk()
            ->assertJsonPath('vehicles.0.available', true)
            ->assertJsonPath('drivers.0.available', true);
    }

    public function test_a_scheduled_trip_cannot_be_moved_onto_an_overlapping_trip(): void
    {
        $administrator = User::factory()->create(['role' => 'administrator']);
        $occupiedDate = now()->addDays(5)->toDateString();
        $moveDate = now()->addDays(6)->toDateString();
        $vehicle = $this->createVehicle('available', 4);
        $driver = $this->createDriver();
        $occupiedTrip = $this->createTrip($vehicle, $driver, $occupiedDate, '08:00:00', '17:00:00');
        $occupiedTrip->vehicleRequest->update([
            'number_of_passengers' => 4,
            'trip_type' => 'exclusive',
        ]);
        $tripToMove = $this->createTrip($vehicle, $driver, $moveDate, '08:30:00', '10:00:00');
        $tripToMove->vehicleRequest->update([
            'number_of_passengers' => 1,
            'trip_type' => 'exclusive',
        ]);
        $allocation = Allocation::create([
            'trip_id' => $tripToMove->id,
            'allocated_by' => $administrator->id,
            'allocation_date' => now(),
        ]);

        $this->actingAs($administrator, 'sanctum')
            ->postJson("/api/allocations/{$allocation->id}/reschedule", [
                'new_date' => $occupiedDate,
                'reason' => 'The trip date changed.',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('vehicle_id');

        $this->assertDatabaseHas('trips', [
            'id' => $tripToMove->id,
            'trip_date' => $moveDate,
        ]);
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
            ->postJson('/api/allocations', [
                'vehicle_request_id' => $request->id,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('vehicle_id');

        $this->assertDatabaseCount('trips', 0);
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
