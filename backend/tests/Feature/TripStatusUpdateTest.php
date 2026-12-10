<?php

namespace Tests\Feature;

use App\Models\Allocation;
use App\Models\Driver;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class TripStatusUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_driver_back_on_campus_frees_the_vehicle_until_the_planned_pickup(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-14 07:30'));
        [$driverAccount, $trip, $vehicle, $driver] = $this->createTrip('2026-12-14', '08:00:00', '17:00:00');

        $this->actingAs($driverAccount, 'sanctum');
        $this->postJson("/api/trips/{$trip->id}/status-updates", ['status' => 'departed'])
            ->assertCreated()
            ->assertJsonPath('data.trip_status', 'in_progress')
            ->assertJsonPath('data.driver_status.status', 'departed');

        // Another request at 10:00-12:00 the same day clashes while the van is out.
        $administrator = User::factory()->create(['role' => 'administrator']);
        $other = $this->approvedRequest('2026-12-14', '10:00:00', '12:00:00');
        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/allocations', [
                'vehicle_request_id' => $other->id,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
            ])
            ->assertStatus(422);

        Carbon::setTestNow(Carbon::parse('2026-12-14 09:00'));
        $this->actingAs($driverAccount, 'sanctum');
        $this->postJson("/api/trips/{$trip->id}/status-updates", ['status' => 'arrived'])->assertCreated();
        $this->postJson("/api/trips/{$trip->id}/status-updates", ['status' => 'returning_to_campus'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('planned_pickup_at');
        $this->postJson("/api/trips/{$trip->id}/status-updates", [
            'status' => 'returning_to_campus',
            'planned_pickup_at' => '2026-12-14 16:00',
        ])->assertCreated();

        Carbon::setTestNow(Carbon::parse('2026-12-14 09:50'));
        $this->postJson("/api/trips/{$trip->id}/status-updates", ['status' => 'back_on_campus'])
            ->assertCreated()
            ->assertJsonPath('data.free_until', '2026-12-14 16:00');

        // Now the 10:00-12:00 trip fits in the gap before the 16:00 pickup.
        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/allocations', [
                'vehicle_request_id' => $other->id,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
            ])
            ->assertCreated();

        // A trip overlapping the pickup is still blocked.
        $late = $this->approvedRequest('2026-12-14', '15:00:00', '18:00:00');
        $this->postJson('/api/allocations', [
            'vehicle_request_id' => $late->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
        ])->assertStatus(422);

        Carbon::setTestNow(Carbon::parse('2026-12-14 16:00'));
        $this->actingAs($driverAccount, 'sanctum');
        $this->postJson("/api/trips/{$trip->id}/status-updates", ['status' => 'leaving_for_pickup'])->assertCreated();
        Carbon::setTestNow(Carbon::parse('2026-12-14 17:10'));
        $this->postJson("/api/trips/{$trip->id}/status-updates", ['status' => 'finished'])
            ->assertCreated()
            ->assertJsonPath('data.trip_status', 'completed')
            ->assertJsonCount(6, 'data.status_updates');
    }

    public function test_steps_must_follow_in_order_and_only_the_assigned_driver_can_update(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-14 07:30'));
        [$driverAccount, $trip] = $this->createTrip('2026-12-14', '08:00:00', '17:00:00');

        $this->actingAs($driverAccount, 'sanctum')
            ->postJson("/api/trips/{$trip->id}/status-updates", ['status' => 'back_on_campus'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $otherDriver = $this->makeDriver([
            'first_name' => 'Other', 'last_name' => 'Driver', 'license_number' => 'OTHER-1',
            'license_expiry_date' => '2030-01-01', 'is_available' => true,
        ]);
        $otherAccount = $otherDriver->user;
        $this->actingAs($otherAccount, 'sanctum')
            ->postJson("/api/trips/{$trip->id}/status-updates", ['status' => 'departed'])
            ->assertForbidden();

        // Staff can update for the driver.
        $staff = User::factory()->create(['role' => 'staff']);
        $this->actingAs($staff, 'sanctum')
            ->postJson("/api/trips/{$trip->id}/status-updates", ['status' => 'departed'])
            ->assertCreated();
    }

    public function test_trip_cannot_start_before_its_date(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-13 07:30'));
        [$driverAccount, $trip] = $this->createTrip('2026-12-14', '08:00:00', '17:00:00');

        $this->actingAs($driverAccount, 'sanctum')
            ->postJson("/api/trips/{$trip->id}/status-updates", ['status' => 'departed'])
            ->assertUnprocessable();
    }

    /** @return array{0: User, 1: Trip, 2: Vehicle, 3: Driver} */
    private function createTrip(string $date, string $departure, string $return): array
    {
        $vehicle = Vehicle::create([
            'plate_number' => 'STAT-001', 'vehicle_model' => 'Van', 'vehicle_type' => 'van',
            'capacity' => 12, 'status' => 'available', 'is_active' => true,
        ]);
        $driver = $this->makeDriver([
            'first_name' => 'Juan', 'last_name' => 'Reyes', 'license_number' => 'STAT-LIC-1',
            'license_expiry_date' => '2030-01-01',
        ]);
        $driverAccount = $driver->user;
        $request = $this->approvedRequest($date, $departure, $return);
        $trip = Trip::create([
            'vehicle_request_id' => $request->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'trip_date' => $date,
            'departure_time' => $departure,
            'estimated_return_time' => $return,
            'destination' => 'Bayombong',
            'purpose' => 'Meeting',
            'trip_status' => 'scheduled',
        ]);
        Allocation::create([
            'trip_id' => $trip->id,
            'allocated_by' => User::factory()->create(['role' => 'administrator'])->id,
            'allocation_date' => now(),
        ]);

        return [$driverAccount, $trip, $vehicle, $driver];
    }

    private function approvedRequest(string $date, string $departure, string $return): VehicleRequest
    {
        return VehicleRequest::factory()->create([
            'status' => 'approved',
            'trip_date' => $date,
            'trip_end_date' => $date,
            'departure_time' => $departure,
            'estimated_return_time' => $return,
            'number_of_passengers' => 4,
        ]);
    }
}
