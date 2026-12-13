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

class OnSiteVehicleRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_administrator_can_record_an_unassigned_on_site_request(): void
    {
        $administrator = User::factory()->create(['role' => 'administrator']);

        $response = $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/vehicle-requests/on-site', $this->requestData())
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.booking_source', 'on_site')
            ->assertJsonPath('data.requester_name', 'Jordan Lee')
            ->assertJsonPath('data.requester_department', 'Community Outreach')
            ->assertJsonPath('data.requester_contact', '09123456789')
            ->assertJsonPath('data.requested_by', null);

        $requestId = $response->json('data.id');
        $this->assertDatabaseHas('vehicle_requests', [
            'id' => $requestId,
            'requester_id' => null,
            'booking_source' => 'on_site',
            'status' => 'pending',
        ]);
        $this->assertDatabaseMissing('trips', ['vehicle_request_id' => $requestId]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $administrator->id,
            'action' => 'CREATE_ON_SITE_BOOKING',
            'target_table' => 'vehicle_requests',
            'target_id' => (string) $requestId,
        ]);

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/vehicle-requests?search=Community%20Outreach')
            ->assertOk()
            ->assertJsonPath('data.0.booking_source', 'on_site')
            ->assertJsonPath('data.0.requester_name', 'Jordan Lee');
    }

    public function test_on_site_request_rejects_numbers_in_names_and_letters_in_contact_numbers(): void
    {
        $administrator = User::factory()->create(['role' => 'administrator']);

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/vehicle-requests/on-site', [
                ...$this->requestData(),
                'requester_name' => 'Jordan2 Lee',
                'requester_contact' => '09ABC456789',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['requester_name', 'requester_contact']);
    }

    public function test_on_site_request_allows_return_time_before_departure_on_a_later_date(): void
    {
        $administrator = User::factory()->create(['role' => 'administrator']);
        $startDate = now()->addDays(3)->toDateString();

        $response = $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/vehicle-requests/on-site', [
                ...$this->requestData(),
                'trip_date' => $startDate,
                'trip_end_date' => now()->addDays(4)->toDateString(),
                'departure_time' => '15:00',
                'estimated_return_time' => '13:00',
            ])
            ->assertCreated();

        $this->assertSame('13:00', substr($response->json('data.return_time'), 0, 5));
    }

    public function test_on_site_request_still_requires_a_later_return_time_on_the_same_date(): void
    {
        $administrator = User::factory()->create(['role' => 'administrator']);

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/vehicle-requests/on-site', [
                ...$this->requestData(),
                'departure_time' => '15:00',
                'estimated_return_time' => '13:00',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('estimated_return_time');
    }

    public function test_allocation_options_accept_earlier_return_time_for_a_later_end_date(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $startDate = now()->addDays(3)->toDateString();

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/allocation-options?' . http_build_query([
                'start_date' => $startDate,
                'end_date' => now()->addDays(4)->toDateString(),
                'start_time' => '15:00',
                'end_time' => '13:00',
                'skip_completion' => 1,
            ]))
            ->assertOk()
            ->assertJsonStructure(['vehicles', 'drivers']);
    }

    public function test_allocation_options_reject_earlier_return_time_on_the_same_date(): void
    {
        $administrator = User::factory()->create(['role' => 'administrator']);
        $date = now()->addDays(3)->toDateString();

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/allocation-options?' . http_build_query([
                'start_date' => $date,
                'end_date' => $date,
                'start_time' => '15:00',
                'end_time' => '13:00',
                'skip_completion' => 1,
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('end_time');
    }

    public function test_administrator_can_immediately_schedule_an_on_site_request(): void
    {
        $administrator = User::factory()->create(['role' => 'administrator']);
        $vehicle = Vehicle::create([
            'plate_number' => 'ONSITE-001',
            'vehicle_model' => 'Campus Van',
            'vehicle_type' => 'Van',
            'status' => 'available',
            'is_active' => true,
        ]);
        $driver = $this->makeDriver([
            'first_name' => 'Taylor',
            'last_name' => 'Driver',
            'license_number' => 'ONSITE-LICENSE-001',
            'license_expiry_date' => now()->addYear()->toDateString(),
            'is_available' => true,
        ]);

        $response = $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/vehicle-requests/on-site', [
                ...$this->requestData(),
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.booking_source', 'on_site');

        $requestId = $response->json('data.id');
        $trip = Trip::where('vehicle_request_id', $requestId)->firstOrFail();
        $allocation = Allocation::where('trip_id', $trip->id)->firstOrFail();

        $this->assertSame('scheduled', $trip->trip_status);
        $this->assertDatabaseHas('vehicle_requests', [
            'id' => $requestId,
            'requester_id' => null,
            'status' => 'approved',
            'approved_by' => $administrator->id,
        ]);
        $this->assertDatabaseHas('allocations', [
            'trip_id' => $trip->id,
            'allocated_by' => $administrator->id,
        ]);
        $this->assertDatabaseHas('trips', [
            'id' => $trip->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
        ]);
        $this->assertDatabaseHas('vehicles', [
            'id' => $vehicle->id,
            'status' => 'available',
        ]);
        $this->assertDatabaseHas('drivers', [
            'id' => $driver->id,
            'is_available' => true,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $administrator->id,
            'action' => 'CREATE_ON_SITE_BOOKING',
            'target_table' => 'vehicle_requests',
            'target_id' => (string) $requestId,
        ]);
        $this->getJson("/api/allocations/{$allocation->id}")
            ->assertOk()
            ->assertJsonPath('data.vehicle_request.booking_source', 'on_site')
            ->assertJsonPath('data.vehicle_request.requester', 'Jordan Lee')
            ->assertJsonPath('data.vehicle_request.requester_department', 'Community Outreach')
            ->assertJsonPath('data.vehicle_request.requester_contact', '09123456789');
        $this->get("/api/allocations/{$allocation->id}/print")
            ->assertOk()
            ->assertSee('On-Site')
            ->assertSee('Community Outreach')
            ->assertSee('09123456789');
        $this->getJson('/api/trips?search=Jordan')
            ->assertOk()
            ->assertJsonPath('data.0.vehicle_request.requester_name', 'Jordan Lee');

    }

    public function test_vehicle_and_driver_must_be_assigned_together(): void
    {
        $administrator = User::factory()->create(['role' => 'administrator']);
        $vehicle = Vehicle::create([
            'plate_number' => 'ONSITE-002',
            'vehicle_model' => 'Campus Van',
            'vehicle_type' => 'Van',
            'status' => 'available',
            'is_active' => true,
        ]);

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/vehicle-requests/on-site', [
                ...$this->requestData(),
                'vehicle_id' => $vehicle->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('driver_id');

        $this->assertDatabaseCount('vehicle_requests', 0);
    }

    public function test_on_site_inclusive_assignment_can_reuse_resources_on_a_full_exclusive_trip(): void
    {
        $administrator = User::factory()->create(['role' => 'administrator']);
        $date = now()->addDays(3)->toDateString();
        $vehicle = Vehicle::create([
            'plate_number' => 'ONSITE-003',
            'vehicle_model' => 'Campus Van',
            'vehicle_type' => 'Van',
            'capacity' => 4,
            'status' => 'available',
            'is_active' => true,
        ]);
        $driver = $this->makeDriver([
            'first_name' => 'Casey',
            'last_name' => 'Driver',
            'license_number' => 'ONSITE-LICENSE-003',
            'license_expiry_date' => now()->addYear()->toDateString(),
            'is_available' => true,
        ]);
        $existingRequest = VehicleRequest::factory()->create([
            'status' => 'approved',
            'trip_date' => $date,
            'trip_end_date' => $date,
            'departure_time' => '09:00:00',
            'estimated_return_time' => '16:00:00',
            'trip_type' => 'exclusive',
            'number_of_passengers' => 4,
        ]);
        Trip::create([
            'vehicle_request_id' => $existingRequest->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'trip_date' => $date,
            'departure_time' => '09:00:00',
            'estimated_return_time' => '16:00:00',
            'destination' => $existingRequest->destination,
            'purpose' => $existingRequest->purpose,
            'trip_status' => 'in_progress',
        ]);

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/vehicle-requests/on-site', [
                ...$this->requestData(),
                'trip_date' => $date,
                'trip_end_date' => $date,
                'trip_type' => 'inclusive',
                'number_of_passengers' => 2,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'approved');

        $this->assertDatabaseCount('trips', 2);
    }

    public function test_on_site_exclusive_assignment_cannot_exceed_shared_vehicle_capacity(): void
    {
        $administrator = User::factory()->create(['role' => 'administrator']);
        $date = now()->addDays(3)->toDateString();
        $vehicle = Vehicle::create([
            'plate_number' => 'ONSITE-004',
            'vehicle_model' => 'Campus Van',
            'vehicle_type' => 'Van',
            'capacity' => 4,
            'status' => 'available',
            'is_active' => true,
        ]);
        $driver = $this->makeDriver([
            'first_name' => 'Morgan',
            'last_name' => 'Driver',
            'license_number' => 'ONSITE-LICENSE-004',
            'license_expiry_date' => now()->addYear()->toDateString(),
            'is_available' => true,
        ]);
        $existingRequest = VehicleRequest::factory()->create([
            'status' => 'approved',
            'trip_date' => $date,
            'trip_end_date' => $date,
            'departure_time' => '09:00:00',
            'estimated_return_time' => '16:00:00',
            'trip_type' => 'exclusive',
            'number_of_passengers' => 2,
        ]);
        Trip::create([
            'vehicle_request_id' => $existingRequest->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'trip_date' => $date,
            'departure_time' => '09:00:00',
            'estimated_return_time' => '16:00:00',
            'destination' => $existingRequest->destination,
            'purpose' => $existingRequest->purpose,
            'trip_status' => 'in_progress',
        ]);

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/vehicle-requests/on-site', [
                ...$this->requestData(),
                'trip_date' => $date,
                'trip_end_date' => $date,
                'trip_type' => 'exclusive',
                'number_of_passengers' => 2,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
            ])
            ->assertCreated();

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/vehicle-requests/on-site', [
                ...$this->requestData(),
                'trip_date' => $date,
                'trip_end_date' => $date,
                'trip_type' => 'exclusive',
                'number_of_passengers' => 1,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('vehicle_id');

        $this->assertDatabaseCount('trips', 2);
    }

    private function requestData(): array
    {
        $tripDate = now()->addDays(3)->toDateString();

        return [
            'requester_name' => 'Jordan Lee',
            'requester_department' => 'Community Outreach',
            'requester_contact' => '09123456789',
            'destination' => 'Regional Office',
            'purpose' => 'Community outreach visit',
            'trip_date' => $tripDate,
            'trip_end_date' => $tripDate,
            'trip_type' => 'inclusive',
            'departure_time' => '09:00',
            'estimated_return_time' => '16:00',
            'passengers' => 'Outreach team',
            'number_of_passengers' => 3,
        ];
    }
}
