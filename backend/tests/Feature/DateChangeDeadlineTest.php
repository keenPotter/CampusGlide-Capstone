<?php

namespace Tests\Feature;

use App\Models\Allocation;
use App\Models\Driver;
use App\Models\RescheduleRequest;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleRequest;
use App\Services\AllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DateChangeDeadlineTest extends TestCase
{
    use RefreshDatabase;

    public function test_faculty_cannot_request_a_change_less_than_three_days_before_the_trip(): void
    {
        [$faculty, $allocation] = $this->createAllocatedTrip(now()->addDays(2)->toDateString());

        $this->actingAs($faculty, 'sanctum')
            ->postJson("/api/allocations/{$allocation->id}/trip-modification-requests", [
                'new_date' => now()->addDays(10)->toDateString(),
                'reason' => 'Meeting moved',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('new_date');
    }

    public function test_new_date_must_also_be_at_least_three_days_away(): void
    {
        [$faculty, $allocation] = $this->createAllocatedTrip(now()->addDays(10)->toDateString());

        $this->actingAs($faculty, 'sanctum')
            ->postJson("/api/allocations/{$allocation->id}/trip-modification-requests", [
                'new_date' => now()->addDay()->toDateString(),
                'reason' => 'Meeting moved',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('new_date');

        $this->actingAs($faculty, 'sanctum')
            ->postJson("/api/allocations/{$allocation->id}/trip-modification-requests", [
                'new_date' => now()->addDays(12)->toDateString(),
                'reason' => 'Meeting moved',
            ])
            ->assertCreated()
            ->assertJsonPath('data.decision_deadline', now()->addDays(11)->toDateString());
    }

    public function test_requesting_a_change_releases_the_trip_and_makes_the_request_pending_again(): void
    {
        [$faculty, $allocation] = $this->createAllocatedTrip(now()->addDays(5)->toDateString());
        $newDate = now()->addDays(8)->toDateString();

        $this->actingAs($faculty, 'sanctum')
            ->postJson("/api/allocations/{$allocation->id}/trip-modification-requests", [
                'new_date' => $newDate,
                'reason' => 'Meeting moved',
            ])
            ->assertCreated();

        $trip = $allocation->trip->fresh();
        $this->assertSame('cancelled', $trip->trip_status);
        $this->assertSame('pending', $trip->vehicleRequest->status);
        $this->assertSame($newDate, $trip->vehicleRequest->trip_date->toDateString());
        $this->assertSame('available', Vehicle::find($trip->vehicle_id)->status);

        // An Admin approves it again: the same trip row is scheduled on the new date.
        $administrator = User::factory()->create(['role' => 'administrator']);
        $request = RescheduleRequest::firstOrFail();
        $this->actingAs($administrator, 'sanctum')
            ->postJson("/api/reschedule-requests/{$request->id}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $trip->refresh();
        $this->assertSame('scheduled', $trip->trip_status);
        $this->assertSame($newDate, $trip->trip_date->toDateString());
        $this->assertSame('approved', $trip->vehicleRequest->status);
        $this->assertSame(1, Trip::count());
    }

    public function test_undecided_request_expires_on_the_requested_date_and_cannot_be_approved(): void
    {
        [$faculty, $allocation] = $this->createAllocatedTrip(now()->addDays(5)->toDateString());

        $this->actingAs($faculty, 'sanctum')
            ->postJson("/api/allocations/{$allocation->id}/trip-modification-requests", [
                'new_date' => now()->addDays(8)->toDateString(),
                'reason' => 'Meeting moved',
            ])
            ->assertCreated()
            ->assertJsonPath('data.decision_deadline', now()->addDays(7)->toDateString());

        $request = RescheduleRequest::firstOrFail();

        // The day before the requested date, it is still pending.
        $this->travel(7)->days();
        $this->assertSame(0, app(AllocationService::class)->expireOverdueDateChangeRequests());

        // On the requested date, it expires and the vehicle request is disapproved.
        $this->travel(1)->days();
        $this->assertSame(1, app(AllocationService::class)->expireOverdueDateChangeRequests());
        $this->assertSame('expired', $request->fresh()->status);
        $this->assertSame('disapproved', $allocation->trip->vehicleRequest->fresh()->status);

        $administrator = User::factory()->create(['role' => 'administrator']);
        $this->actingAs($administrator, 'sanctum')
            ->postJson("/api/reschedule-requests/{$request->id}/approve")
            ->assertStatus(422);
    }

    /** @return array{0: User, 1: Allocation} */
    private function createAllocatedTrip(string $date): array
    {
        $faculty = User::factory()->create(['role' => 'faculty']);
        $vehicle = Vehicle::create([
            'plate_number' => 'TEST-002',
            'vehicle_model' => 'Test van',
            'vehicle_type' => 'van',
            'capacity' => 12,
            'status' => 'available',
            'is_active' => true,
        ]);
        $driver = $this->makeDriver([
            'first_name' => 'Taylor',
            'last_name' => 'Driver',
            'license_number' => 'TEST-LICENSE-2',
            'license_expiry_date' => now()->addYear()->toDateString(),
            'is_available' => true,
        ]);
        $vehicleRequest = VehicleRequest::factory()->create([
            'requester_id' => $faculty->id,
            'status' => 'approved',
            'trip_date' => $date,
            'trip_end_date' => $date,
            'departure_time' => '08:00:00',
            'estimated_return_time' => '17:00:00',
            'number_of_passengers' => 4,
        ]);
        $trip = Trip::create([
            'vehicle_request_id' => $vehicleRequest->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'trip_date' => $date,
            'departure_time' => '08:00:00',
            'estimated_return_time' => '17:00:00',
            'destination' => 'Bayombong',
            'purpose' => 'Meeting',
            'trip_status' => 'scheduled',
        ]);
        $allocation = Allocation::create([
            'trip_id' => $trip->id,
            'allocated_by' => User::factory()->create(['role' => 'administrator'])->id,
            'allocation_date' => now(),
        ]);

        return [$faculty, $allocation];
    }
}
