<?php

namespace Tests\Feature;

use App\Models\Allocation;
use App\Models\Driver;
use App\Models\RescheduleRequest;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StaffReadOnlyAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_cannot_manage_accounts_or_audit_logs(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $administrator = User::factory()->create(['role' => 'administrator']);
        [$vehicleRequest, $trip, $allocation, $rescheduleRequest] = $this->createScheduledAllocation($administrator);
        $driverCount = Driver::count();
        $vehicleCount = Vehicle::count();

        $forbiddenRoutes = [
            ['GET', '/api/users', []],
            ['DELETE', "/api/users/{$administrator->id}", []],
            ['POST', '/api/register', []],
            ['GET', '/api/audit-logs', []],
        ];

        foreach ($forbiddenRoutes as [$method, $uri, $payload]) {
            $this->actingAs($staff, 'sanctum')
                ->json($method, $uri, $payload)
                ->assertForbidden();
        }

        $this->assertSame('scheduled', $trip->fresh()->trip_status);
        $this->assertSame('pending', $rescheduleRequest->fresh()->status);
        $this->assertSame($driverCount, Driver::count());
        $this->assertSame($vehicleCount, Vehicle::count());
    }

    public function test_staff_cannot_approve_requests_or_date_changes_but_can_allocate_approved_trips(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $pendingRequest = VehicleRequest::factory()->create([
            'status' => 'pending',
            'trip_date' => now()->addDays(2)->toDateString(),
            'trip_end_date' => now()->addDays(2)->toDateString(),
        ]);
        $allocationRequest = VehicleRequest::factory()->create([
            'status' => 'approved',
            'trip_date' => now()->addDays(3)->toDateString(),
            'trip_end_date' => now()->addDays(3)->toDateString(),
        ]);
        $vehicle = Vehicle::create([
            'plate_number' => 'STAFF-002',
            'vehicle_model' => 'Test Van',
            'vehicle_type' => 'van',
            'status' => 'available',
            'is_active' => true,
        ]);
        $driver = Driver::create([
            'first_name' => 'Staff',
            'last_name' => 'Driver',
            'license_number' => 'STAFF-LICENSE-002',
            'license_expiry_date' => '2030-12-31',
            'is_available' => true,
        ]);

        $this->actingAs($staff, 'sanctum')
            ->patchJson("/api/vehicle-requests/{$pendingRequest->id}/status", [
                'status' => 'approved',
            ])
            ->assertForbidden();

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/reschedule-requests')
            ->assertForbidden();

        $allocationResponse = $this->actingAs($staff, 'sanctum')
            ->postJson('/api/allocations', [
                'vehicle_request_id' => $allocationRequest->id,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
                'approve_request' => false,
            ])
            ->assertCreated();

        $this->actingAs($staff, 'sanctum')
            ->putJson("/api/allocations/{$allocationResponse->json('data.id')}", [
                'new_date' => now()->addDays(5)->toDateString(),
                'reason' => 'Staff must not approve date changes.',
            ])
            ->assertForbidden();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/allocations', [
                'vehicle_request_id' => $pendingRequest->id,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
                'approve_request' => true,
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('vehicle_requests', [
            'id' => $pendingRequest->id,
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('vehicle_requests', [
            'id' => $allocationRequest->id,
            'status' => 'approved',
        ]);

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/maintenance-logs', [
                'vehicle_id' => $vehicle->id,
                'type' => 'inspection',
                'date_performed' => now()->toDateString(),
            ])
            ->assertForbidden();
    }

    public function test_staff_cannot_reassign_an_allocated_trip(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $administrator = User::factory()->create(['role' => 'administrator']);
        [, $trip, $allocation] = $this->createScheduledAllocation($administrator);
        $replacementVehicle = Vehicle::create([
            'plate_number' => 'STAFF-REASSIGN-001',
            'vehicle_model' => 'Replacement Van',
            'vehicle_type' => 'van',
        ]);
        $replacementDriver = Driver::create([
            'first_name' => 'Replacement',
            'last_name' => 'Driver',
            'license_number' => 'STAFF-REASSIGN-LICENSE-001',
            'license_expiry_date' => '2030-12-31',
        ]);

        $this->actingAs($staff, 'sanctum')
            ->putJson("/api/allocations/{$allocation->id}", [
                'vehicle_id' => $replacementVehicle->id,
                'driver_id' => $replacementDriver->id,
            ])
            ->assertForbidden();

        $this->assertSame($trip->vehicle_id, $trip->fresh()->vehicle_id);
        $this->assertSame($trip->driver_id, $trip->fresh()->driver_id);

        $this->actingAs($administrator, 'sanctum')
            ->putJson("/api/allocations/{$allocation->id}", [
                'vehicle_id' => $replacementVehicle->id,
                'driver_id' => $replacementDriver->id,
            ])
            ->assertOk();

        $this->assertSame($replacementVehicle->id, $trip->fresh()->vehicle_id);
        $this->assertSame($replacementDriver->id, $trip->fresh()->driver_id);
    }

    public function test_only_super_admin_can_add_edit_and_remove_vehicles_and_drivers(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $administrator = User::factory()->create(['role' => 'administrator']);
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $vehicle = Vehicle::create([
            'plate_number' => 'FLEET-ROLE-001',
            'vehicle_model' => 'Support Van',
            'vehicle_type' => 'van',
            'status' => 'available',
            'is_active' => true,
        ]);
        $driver = Driver::create([
            'first_name' => 'Fleet',
            'last_name' => 'Support',
            'license_number' => 'FLEET-ROLE-LICENSE-001',
            'license_expiry_date' => '2030-12-31',
            'is_active' => true,
        ]);

        foreach ([$staff, $administrator] as $operator) {
            $this->actingAs($operator, 'sanctum')
                ->postJson('/api/allocation-vehicles', [
                    'plate_number' => 'FLEET-ROLE-002',
                    'vehicle_model' => 'Second Van',
                    'capacity' => 12,
                ])
                ->assertForbidden();
            $this->actingAs($operator, 'sanctum')
                ->putJson("/api/allocation-vehicles/{$vehicle->id}", [
                    'plate_number' => $vehicle->plate_number,
                    'vehicle_model' => 'Updated Van',
                    'capacity' => 12,
                ])
                ->assertForbidden();
            $this->actingAs($operator, 'sanctum')
                ->postJson('/api/allocation-drivers', [
                    'name' => 'New Driver',
                    'contact_number' => '09171234567',
                    'license_number' => 'FLEET-ROLE-LICENSE-002',
                    'license_expiry_date' => '2030-12-31',
                ])
                ->assertForbidden();
            $this->actingAs($operator, 'sanctum')
                ->putJson("/api/allocation-drivers/{$driver->id}", [
                    'first_name' => 'Fleet',
                    'last_name' => 'Support Updated',
                    'contact_number' => '09171234567',
                    'license_number' => $driver->license_number,
                    'license_expiry_date' => '2030-12-31',
                ])
                ->assertForbidden();
            $this->actingAs($operator, 'sanctum')
                ->postJson('/api/allocation-vehicles/remove', ['ids' => [$vehicle->id]])
                ->assertForbidden();
            $this->actingAs($operator, 'sanctum')
                ->postJson('/api/allocation-drivers/remove', ['ids' => [$driver->id]])
                ->assertForbidden();
        }

        $this->actingAs($superAdmin, 'sanctum')
            ->putJson("/api/allocation-vehicles/{$vehicle->id}", [
                'plate_number' => $vehicle->plate_number,
                'vehicle_model' => 'Updated Van',
                'capacity' => 12,
            ])
            ->assertOk();
        $this->actingAs($superAdmin, 'sanctum')
            ->putJson("/api/allocation-drivers/{$driver->id}", [
                'first_name' => 'Fleet',
                'last_name' => 'Support Updated',
                'contact_number' => '09171234567',
                'license_number' => $driver->license_number,
                'license_expiry_date' => '2030-12-31',
            ])
            ->assertOk();
        $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/allocation-vehicles/remove', ['ids' => [$vehicle->id]])
            ->assertOk();
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'REMOVE_VEHICLES',
            'target_table' => 'vehicles',
            'target_id' => (string) $vehicle->id,
        ]);
        $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/allocation-drivers/remove', ['ids' => [$driver->id]])
            ->assertOk();
    }

    public function test_staff_can_send_approved_trip_tickets_to_admins_and_super_admins(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $administrator = User::factory()->create(['role' => 'administrator']);
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        [, $trip, $allocation] = $this->createScheduledAllocation($administrator);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/admins')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonFragment(['id' => $superAdmin->id, 'name' => $superAdmin->full_name]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/allocations')
            ->assertOk();

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/allocation-options')
            ->assertOk();

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/trips')
            ->assertOk();

        $this->actingAs($staff, 'sanctum')
            ->getJson("/api/trips/{$trip->id}")
            ->assertOk();

        $this->actingAs($staff, 'sanctum')
            ->postJson("/api/trips/{$trip->id}/view")
            ->assertOk()
            ->assertJsonPath('viewed', true);

        $this->actingAs($staff, 'sanctum')
            ->get("/api/allocations/{$allocation->id}/print")
            ->assertOk();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/trip-request-shares', [
                'allocation_id' => $allocation->id,
                'recipient_id' => $administrator->id,
            ])
            ->assertCreated();
        $this->postJson('/api/trip-request-shares', [
            'allocation_id' => $allocation->id,
            'recipient_id' => $superAdmin->id,
        ])->assertCreated();

        $this->assertDatabaseHas('shares', [
            'share_type' => 'trip_request',
            'allocation_id' => $allocation->id,
            'sender_id' => $staff->id,
            'recipient_id' => $administrator->id,
        ]);

        $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/trip-request-shares')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sender.id', $staff->id)
            ->assertJsonPath('data.0.allocation.id', $allocation->id);
    }

    public function test_trip_request_inbox_is_paginated_and_recipients_can_remove_shares(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $administrator = User::factory()->create(['role' => 'administrator']);
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        [, , $allocation] = $this->createScheduledAllocation($administrator);

        foreach (range(1, 4) as $index) {
            $this->actingAs($staff, 'sanctum')
                ->postJson('/api/trip-request-shares', [
                    'allocation_id' => $allocation->id,
                    'recipient_id' => $superAdmin->id,
                ])
                ->assertCreated();
        }

        $inbox = $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/trip-request-shares')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('meta.per_page', 3);

        $shareId = $inbox->json('data.0.id');

        $this->actingAs($staff, 'sanctum')
            ->deleteJson("/api/trip-request-shares/{$shareId}")
            ->assertNotFound();

        $this->actingAs($superAdmin, 'sanctum')
            ->deleteJson("/api/trip-request-shares/{$shareId}")
            ->assertOk();

        $this->getJson('/api/trip-request-shares')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.total', 3);

        $this->assertDatabaseMissing('shares', [
            'share_type' => 'trip_request',
            'id' => $shareId,
            'dismissed_at' => null,
        ]);
    }

    /**
     * @return array{VehicleRequest, Trip, Allocation, RescheduleRequest}
     */
    private function createScheduledAllocation(User $administrator): array
    {
        $vehicle = Vehicle::create([
            'plate_number' => 'STAFF-001',
            'vehicle_model' => 'Test Van',
            'vehicle_type' => 'van',
        ]);
        $driver = Driver::create([
            'first_name' => 'Test',
            'last_name' => 'Driver',
            'license_number' => 'STAFF-LICENSE-001',
            'license_expiry_date' => '2030-12-31',
        ]);
        $vehicleRequest = VehicleRequest::factory()->create([
            'status' => 'approved',
            'trip_date' => now()->addDays(2)->toDateString(),
            'trip_end_date' => now()->addDays(2)->toDateString(),
        ]);
        $trip = Trip::create([
            'vehicle_request_id' => $vehicleRequest->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'trip_date' => $vehicleRequest->trip_date,
            'departure_time' => $vehicleRequest->departure_time,
            'estimated_return_time' => $vehicleRequest->estimated_return_time,
            'destination' => $vehicleRequest->destination,
            'purpose' => $vehicleRequest->purpose,
            'trip_status' => 'scheduled',
        ]);
        $allocation = Allocation::create([
            'trip_id' => $trip->id,
            'allocated_by' => $administrator->id,
            'allocation_date' => now(),
        ]);
        $rescheduleRequest = RescheduleRequest::create([
            'trip_id' => $trip->id,
            'requested_by' => $vehicleRequest->requester_id,
            'old_date' => $vehicleRequest->trip_date,
            'new_date' => now()->addDays(4)->toDateString(),
            'reason' => 'Schedule change',
            'status' => 'pending',
        ]);

        return [$vehicleRequest, $trip, $allocation, $rescheduleRequest];
    }
}
