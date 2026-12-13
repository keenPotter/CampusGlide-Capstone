<?php

namespace Tests\Feature;

use App\Models\Allocation;
use App\Models\Driver;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DriverAccountAllocationTest extends TestCase
{
    use RefreshDatabase;

    public function test_allocation_options_include_drivers_with_deactivated_accounts(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_STAFF]);
        $activeDriver = $this->createDriver('Active', 'Driver', 'ACCOUNT-ALLOC-001');
        $inactiveDriver = $this->createDriver('Inactive', 'Driver', 'ACCOUNT-ALLOC-002');

        User::factory()->create([
            'role' => User::ROLE_DRIVER,
            'driver_id' => $activeDriver->id,
            'is_active' => true,
        ]);
        User::factory()->create([
            'role' => User::ROLE_DRIVER,
            'driver_id' => $inactiveDriver->id,
            'is_active' => false,
        ]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/allocation-options?skip_completion=1')
            ->assertOk()
            ->assertJsonCount(2, 'drivers');
    }

    public function test_allocation_list_does_not_load_removed_route_sharing_relations(): void
    {
        $administrator = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
        $driver = $this->createDriver('Allocation', 'Driver', 'ACCOUNT-ALLOC-006');
        $vehicle = Vehicle::create([
            'plate_number' => 'ACCOUNT-ALLOC-006',
            'vehicle_model' => 'Test Van',
            'vehicle_type' => 'van',
            'status' => 'available',
            'is_active' => true,
        ]);
        $tripDate = now()->addDays(5)->toDateString();
        $vehicleRequest = VehicleRequest::factory()->create([
            'status' => 'approved',
            'trip_date' => $tripDate,
            'trip_end_date' => $tripDate,
        ]);
        $trip = Trip::create([
            'vehicle_request_id' => $vehicleRequest->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'trip_date' => $tripDate,
            'departure_time' => '09:00:00',
            'estimated_return_time' => '10:00:00',
            'destination' => 'Test destination',
            'purpose' => 'Test purpose',
            'trip_status' => 'scheduled',
        ]);
        Allocation::create([
            'trip_id' => $trip->id,
            'allocated_by' => $administrator->id,
            'allocation_date' => now(),
        ]);

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/allocations')
            ->assertOk()
            ->assertJsonPath('data.0.trip.id', $trip->id);
    }

    public function test_approved_vehicle_request_list_only_returns_requests_waiting_for_allocation(): void
    {
        $administrator = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
        $availableRequest = VehicleRequest::factory()->create(['status' => 'approved']);
        VehicleRequest::factory()->create(['status' => 'pending']);

        $driver = $this->createDriver('Approved', 'Driver', 'ACCOUNT-ALLOC-007');
        $vehicle = Vehicle::create([
            'plate_number' => 'ACCOUNT-ALLOC-007',
            'vehicle_model' => 'Test Van',
            'vehicle_type' => 'van',
            'status' => 'available',
            'is_active' => true,
        ]);
        $allocatedRequest = VehicleRequest::factory()->create([
            'status' => 'approved',
            'trip_date' => now()->addDays(5)->toDateString(),
            'trip_end_date' => now()->addDays(5)->toDateString(),
        ]);
        Trip::create([
            'vehicle_request_id' => $allocatedRequest->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'trip_date' => $allocatedRequest->trip_date,
            'departure_time' => '09:00:00',
            'estimated_return_time' => '10:00:00',
            'destination' => 'Test destination',
            'purpose' => 'Test purpose',
            'trip_status' => 'scheduled',
        ]);

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/vehicle-requests/approved')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $availableRequest->id);
    }

    public function test_driver_with_deactivated_account_can_still_be_allocated(): void
    {
        $administrator = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
        $driver = $this->createDriver('Inactive', 'Driver', 'ACCOUNT-ALLOC-003');
        User::factory()->create([
            'role' => User::ROLE_DRIVER,
            'driver_id' => $driver->id,
            'is_active' => false,
        ]);
        $vehicle = Vehicle::create([
            'plate_number' => 'ACCOUNT-ALLOC-001',
            'vehicle_model' => 'Test Van',
            'vehicle_type' => 'van',
            'status' => 'available',
            'is_active' => true,
        ]);
        $vehicleRequest = VehicleRequest::factory()->create([
            'status' => 'approved',
            'trip_date' => now()->addDays(5)->toDateString(),
            'trip_end_date' => now()->addDays(5)->toDateString(),
            'departure_time' => '09:00:00',
            'estimated_return_time' => '10:00:00',
        ]);

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/allocations', [
                'vehicle_request_id' => $vehicleRequest->id,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
            ])
            ->assertCreated();

        $this->assertDatabaseHas('trips', ['vehicle_request_id' => $vehicleRequest->id]);
    }

    public function test_driver_account_cannot_be_deactivated_until_scheduled_trips_are_reassigned(): void
    {
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $driver = $this->createDriver('Scheduled', 'Driver', 'ACCOUNT-ALLOC-004', [
            'is_available' => true,
        ]);
        $driverAccount = User::factory()->create([
            'role' => User::ROLE_DRIVER,
            'driver_id' => $driver->id,
        ]);
        $replacement = $this->createDriver('Replacement', 'Driver', 'ACCOUNT-ALLOC-005');
        User::factory()->create([
            'role' => User::ROLE_DRIVER,
            'driver_id' => $replacement->id,
        ]);
        $faculty = User::factory()->create(['role' => User::ROLE_FACULTY]);
        $vehicle = Vehicle::create([
            'plate_number' => 'ACCOUNT-ALLOC-002',
            'vehicle_model' => 'Test Van',
            'vehicle_type' => 'van',
            'status' => 'available',
            'is_active' => true,
        ]);
        $tripDate = now()->addDays(5)->toDateString();
        $vehicleRequest = VehicleRequest::factory()->create([
            'requester_id' => $faculty->id,
            'status' => 'approved',
            'trip_date' => $tripDate,
            'trip_end_date' => $tripDate,
            'departure_time' => '09:00:00',
            'estimated_return_time' => '10:00:00',
        ]);
        $trip = Trip::create([
            'vehicle_request_id' => $vehicleRequest->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'trip_date' => $tripDate,
            'departure_time' => '09:00:00',
            'estimated_return_time' => '10:00:00',
            'destination' => 'Test destination',
            'purpose' => 'Test purpose',
            'trip_status' => 'scheduled',
        ]);
        $allocation = Allocation::create([
            'trip_id' => $trip->id,
            'allocated_by' => $superAdmin->id,
            'allocation_date' => now(),
        ]);

        $this->actingAs($superAdmin, 'sanctum')
            ->deleteJson("/api/users/{$driverAccount->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('driver_id');

        $this->assertTrue($driverAccount->fresh()->is_active);

        $this->actingAs($superAdmin, 'sanctum')
            ->putJson("/api/users/{$driverAccount->id}", [
                'first_name' => $driverAccount->first_name,
                'last_name' => $driverAccount->last_name,
                'username' => $driverAccount->username,
                'role' => User::ROLE_STAFF,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('driver_id');

        $this->assertSame(User::ROLE_DRIVER, $driverAccount->fresh()->role);

        $this->actingAs($superAdmin, 'sanctum')
            ->putJson("/api/allocations/{$allocation->id}", [
                'driver_id' => $replacement->id,
            ])
            ->assertOk()
            ->assertJsonPath('data.driver.id', $replacement->id);

        $this->actingAs($superAdmin, 'sanctum')
            ->deleteJson("/api/users/{$driverAccount->id}")
            ->assertOk();

        $this->assertFalse($driverAccount->fresh()->is_active);
        $this->assertSame($replacement->id, $trip->fresh()->driver_id);
    }

    private function createDriver(string $firstName, string $lastName, string $license, array $attributes = []): Driver
    {
        return $this->makeDriver(array_merge([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'license_number' => $license,
            'license_expiry_date' => now()->addYears(2)->toDateString(),
            'is_active' => true,
            'is_available' => true,
        ], $attributes), account: false);
    }
}
