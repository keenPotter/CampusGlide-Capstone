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

    public function test_allocation_options_hide_drivers_with_deactivated_accounts(): void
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
            ->assertJsonCount(1, 'drivers')
            ->assertJsonPath('drivers.0.id', $activeDriver->id);
    }

    public function test_driver_with_deactivated_account_cannot_be_allocated(): void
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
            ->assertUnprocessable()
            ->assertJsonValidationErrors('driver_id');

        $this->assertDatabaseMissing('trips', ['vehicle_request_id' => $vehicleRequest->id]);
    }

    public function test_driver_account_cannot_be_deactivated_until_scheduled_trips_are_reassigned(): void
    {
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $driver = $this->createDriver('Scheduled', 'Driver', 'ACCOUNT-ALLOC-004', [
            'is_available' => false,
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
            'status' => 'in_use',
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
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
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
                'email' => $driverAccount->email,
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
        return Driver::create(array_merge([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'license_number' => $license,
            'license_expiry_date' => now()->addYears(2)->toDateString(),
            'is_active' => true,
            'is_available' => true,
        ], $attributes));
    }
}
