<?php

namespace Tests\Feature;

use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminDepartureTimeAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_adjust_departure_time_and_the_request_time_and_reason_are_preserved(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
        [$vehicle, $driver] = $this->resources();
        $request = $this->pendingRequest();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/allocations', [
                'vehicle_request_id' => $request->id,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
                'approve_request' => true,
                'scheduled_departure_time' => '08:00',
                'departure_time_adjustment_reason' => 'Join the shared 8 AM trip.',
            ])
            ->assertCreated()
            ->assertJsonPath('data.trip.departure_time', '08:00:00')
            ->assertJsonPath('data.departure_time_adjustment_reason', 'Join the shared 8 AM trip.');

        $this->assertSame('09:00:00', $request->fresh()->departure_time);
        $this->assertDatabaseHas('allocations', [
            'departure_time_adjustment_reason' => 'Join the shared 8 AM trip.',
        ]);
        $this->assertDatabaseHas('trips', [
            'vehicle_request_id' => $request->id,
            'departure_time' => '08:00:00',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/vehicle-requests/{$request->id}")
            ->assertOk()
            ->assertJsonPath('data.departure_time', '09:00:00')
            ->assertJsonPath('data.scheduled_departure_time', '08:00:00');
    }

    public function test_adjusted_departure_time_requires_a_reason(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
        [$vehicle, $driver] = $this->resources();
        $request = $this->pendingRequest();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/allocations', [
                'vehicle_request_id' => $request->id,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
                'approve_request' => true,
                'scheduled_departure_time' => '08:00',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('departure_time_adjustment_reason');

        $this->assertSame('pending', $request->fresh()->status);
        $this->assertDatabaseMissing('trips', ['vehicle_request_id' => $request->id]);
    }

    public function test_unchanged_departure_time_does_not_require_or_store_a_reason(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
        [$vehicle, $driver] = $this->resources();
        $request = $this->pendingRequest();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/allocations', [
                'vehicle_request_id' => $request->id,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
                'approve_request' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('data.trip.departure_time', '09:00:00')
            ->assertJsonPath('data.departure_time_adjustment_reason', null);

        $this->assertDatabaseHas('allocations', [
            'departure_time_adjustment_reason' => null,
        ]);
    }

    public function test_availability_checks_use_the_adjusted_departure_time(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
        [$vehicle, $driver] = $this->resources();
        $existingDriver = $this->makeDriver(account: false);
        $request = $this->pendingRequest();
        $existingRequest = VehicleRequest::factory()->create([
            'status' => 'approved',
            'trip_date' => $request->trip_date,
            'trip_end_date' => $request->trip_date,
            'departure_time' => '08:00:00',
            'estimated_return_time' => '08:45:00',
            'trip_type' => 'exclusive',
        ]);
        Trip::create([
            'vehicle_request_id' => $existingRequest->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $existingDriver->id,
            'trip_date' => $request->trip_date,
            'departure_time' => '08:00:00',
            'estimated_return_time' => '08:45:00',
            'trip_status' => 'scheduled',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/allocations', [
                'vehicle_request_id' => $request->id,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
                'approve_request' => true,
                'scheduled_departure_time' => '08:30',
                'departure_time_adjustment_reason' => 'Align with the other trip.',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('vehicle_id');

        $this->assertSame('pending', $request->fresh()->status);
    }

    private function pendingRequest(): VehicleRequest
    {
        $date = now()->addDays(5)->toDateString();

        return VehicleRequest::factory()->create([
            'status' => 'pending',
            'trip_date' => $date,
            'trip_end_date' => $date,
            'departure_time' => '09:00:00',
            'estimated_return_time' => '11:00:00',
            'trip_type' => 'exclusive',
        ]);
    }

    /** @return array{Vehicle, Driver} */
    private function resources(): array
    {
        $vehicle = Vehicle::create([
            'plate_number' => 'TIME-'.fake()->unique()->numerify('####'),
            'vehicle_model' => 'Test Van',
            'vehicle_type' => 'van',
            'status' => 'available',
            'capacity' => 12,
            'is_active' => true,
        ]);

        return [$vehicle, $this->makeDriver(account: false)];
    }
}
