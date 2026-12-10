<?php

namespace Tests\Feature;

use App\Models\Allocation;
use App\Models\RouteStop;
use App\Models\Trip;
use App\Models\TripRider;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class RideSharingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-10 08:00'));
        $this->admin = User::factory()->create(['role' => 'administrator']);
    }

    public function test_admin_marks_a_trip_shareable_and_adds_a_pending_request_as_rider(): void
    {
        [$trip, $allocation] = $this->hostTrip(capacity: 7, passengers: 3);
        $rider = $this->request('pending', 2, 'Municipal Hall, Aritao');

        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/trips/{$trip->id}/sharing", ['is_shareable' => true, 'route_stop_id' => $this->stop('Metro Manila')])
            ->assertOk()
            ->assertJsonPath('data.trip.sharing.is_shareable', true)
            ->assertJsonPath('data.trip.sharing.farthest_stop', 'Metro Manila')
            ->assertJsonPath('data.trip.sharing.seats_left.going', 4);

        // The request's options list the trip and suggest the Aritao stop from its destination.
        $this->getJson("/api/vehicle-requests/{$rider->id}/shared-rides")
            ->assertOk()
            ->assertJsonPath('data.0.trip_id', $trip->id)
            ->assertJsonPath('data.0.suggested_stop_id', $this->stop('Aritao'));

        $this->postJson("/api/trips/{$trip->id}/riders", [
            'vehicle_request_id' => $rider->id,
            'route_stop_id' => $this->stop('Aritao'),
            'leg' => 'both',
        ])
            ->assertOk()
            ->assertJsonPath('data.trip.sharing.riders.0.stop', 'Aritao')
            ->assertJsonPath('data.trip.sharing.seats_left.going', 2)
            ->assertJsonPath('data.trip.sharing.seats_left.return', 2);

        $this->assertSame('approved', $rider->fresh()->status);

        // A rider is not waiting for a vehicle, and cannot get its own allocation.
        $this->getJson('/api/vehicle-requests/approved')
            ->assertOk()
            ->assertJsonMissing(['id' => $rider->id]);
        $this->getJson("/api/vehicle-requests/{$rider->id}")
            ->assertOk()
            ->assertJsonPath('data.shared_ride.trip_id', $trip->id)
            ->assertJsonPath('data.trip_status', 'scheduled');
    }

    public function test_seats_route_and_dates_are_checked_for_each_leg(): void
    {
        [$trip] = $this->hostTrip(capacity: 7, passengers: 3, shareable: true);
        $big = $this->request('approved', 5, 'Santa Fe');

        $this->actingAs($this->admin, 'sanctum');

        // 5 passengers do not fit in the 4 seats left.
        $this->postJson("/api/trips/{$trip->id}/riders", [
            'vehicle_request_id' => $big->id, 'route_stop_id' => $this->stop('Santa Fe'), 'leg' => 'both',
        ])->assertUnprocessable()->assertJsonValidationErrors('leg');

        // A stop on another route is refused.
        $small = $this->request('approved', 2, 'Tuguegarao');
        $this->postJson("/api/trips/{$trip->id}/riders", [
            'vehicle_request_id' => $small->id, 'route_stop_id' => $this->stop('Tuguegarao City'), 'leg' => 'both',
        ])->assertUnprocessable()->assertJsonValidationErrors('route_stop_id');

        // A request on another day is refused.
        $otherDay = $this->request('approved', 2, 'Bambang', '2026-12-21');
        $this->postJson("/api/trips/{$trip->id}/riders", [
            'vehicle_request_id' => $otherDay->id, 'route_stop_id' => $this->stop('Bambang'), 'leg' => 'going',
        ])->assertUnprocessable()->assertJsonValidationErrors('leg');

        // Going-only and return-only riders take seats on their leg only.
        $goingOnly = $this->request('approved', 4, 'Bambang');
        $this->postJson("/api/trips/{$trip->id}/riders", [
            'vehicle_request_id' => $goingOnly->id, 'route_stop_id' => $this->stop('Bambang'), 'leg' => 'going',
        ])->assertOk()->assertJsonPath('data.trip.sharing.seats_left.going', 0)
            ->assertJsonPath('data.trip.sharing.seats_left.return', 4);
    }

    public function test_staff_add_only_approved_requests_and_sharing_cannot_be_turned_off_with_riders(): void
    {
        [$trip] = $this->hostTrip(capacity: 7, passengers: 3, shareable: true);
        $staff = User::factory()->create(['role' => 'staff']);
        $pending = $this->request('pending', 1, 'Bambang');

        $this->actingAs($staff, 'sanctum')
            ->postJson("/api/trips/{$trip->id}/riders", [
                'vehicle_request_id' => $pending->id, 'route_stop_id' => $this->stop('Bambang'), 'leg' => 'both',
            ])->assertForbidden();

        $approved = $this->request('approved', 1, 'Bambang');
        $response = $this->postJson("/api/trips/{$trip->id}/riders", [
            'vehicle_request_id' => $approved->id, 'route_stop_id' => $this->stop('Bambang'), 'leg' => 'both',
        ])->assertOk();

        $this->patchJson("/api/trips/{$trip->id}/sharing", ['is_shareable' => false])
            ->assertUnprocessable()->assertJsonValidationErrors('is_shareable');

        // The farthest stop cannot move before a rider's stop... Bambang is the first stop, so any stop works;
        // switching to another route does not.
        $this->patchJson("/api/trips/{$trip->id}/sharing", ['is_shareable' => true, 'route_stop_id' => $this->stop('Banaue')])
            ->assertUnprocessable()->assertJsonValidationErrors('route_stop_id');

        $riderId = $response->json('data.trip.sharing.riders.0.id');
        $this->deleteJson("/api/trips/{$trip->id}/riders/{$riderId}")->assertOk()
            ->assertJsonCount(0, 'data.trip.sharing.riders');
        $this->patchJson("/api/trips/{$trip->id}/sharing", ['is_shareable' => false])->assertOk()
            ->assertJsonPath('data.trip.sharing.is_shareable', false);

        // The removed request is back in the list of approved requests waiting for a vehicle.
        $this->getJson('/api/vehicle-requests/approved')->assertJsonFragment(['id' => $approved->id]);
    }

    public function test_reassigning_a_smaller_vehicle_must_still_seat_the_riders(): void
    {
        [$trip, $allocation] = $this->hostTrip(capacity: 7, passengers: 3, shareable: true);
        $rider = $this->request('approved', 3, 'Aritao');
        TripRider::create([
            'trip_id' => $trip->id, 'vehicle_request_id' => $rider->id,
            'route_stop_id' => $this->stop('Aritao'), 'leg' => 'both',
        ]);
        $small = Vehicle::create([
            'plate_number' => 'SMALL-1', 'vehicle_model' => 'Sedan', 'vehicle_type' => 'Sedan', 'capacity' => 4,
            'status' => 'available', 'is_active' => true,
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/allocations/{$allocation->id}", ['vehicle_id' => $small->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('vehicle_id');
    }

    public function test_host_date_change_drops_riders_and_rider_edit_leaves_the_ride(): void
    {
        [$trip] = $this->hostTrip(capacity: 7, passengers: 3, shareable: true);
        $riderA = $this->request('approved', 1, 'Bambang');
        $riderB = $this->request('approved', 1, 'Aritao');
        foreach ([[$riderA, 'Bambang'], [$riderB, 'Aritao']] as [$request, $stop]) {
            TripRider::create([
                'trip_id' => $trip->id, 'vehicle_request_id' => $request->id,
                'route_stop_id' => $this->stop($stop), 'leg' => 'both',
            ]);
        }

        // Rider B edits its request: it leaves the ride and is pending again.
        $this->actingAs($riderB->requester, 'sanctum')
            ->putJson("/api/vehicle-requests/{$riderB->id}/edit", [
                'destination' => 'Municipal Hall, Aritao',
                'purpose' => 'Updated purpose',
                'trip_date' => '2026-12-20',
                'trip_end_date' => '2026-12-20',
                'trip_type' => 'inclusive',
                'departure_time' => '07:00',
                'estimated_return_time' => '16:00',
                'passengers' => 'Two people',
                'number_of_passengers' => 2,
                'edit_reason' => 'One more passenger',
            ])
            ->assertOk();
        $this->assertSame('pending', $riderB->fresh()->status);
        $this->assertNull($riderB->fresh()->ride);

        // The host asks for a date change: the trip is released and rider A waits for a vehicle again.
        $host = $trip->vehicleRequest;
        $this->actingAs($host->requester, 'sanctum')
            ->putJson("/api/vehicle-requests/{$host->id}/edit", [
                'destination' => $host->destination,
                'purpose' => $host->purpose,
                'trip_date' => '2026-12-22',
                'trip_end_date' => '2026-12-22',
                'trip_type' => $host->trip_type,
                'departure_time' => '05:00',
                'estimated_return_time' => '20:00',
                'passengers' => $host->passengers,
                'number_of_passengers' => 3,
                'edit_reason' => 'Meeting moved',
            ])
            ->assertOk();

        $this->assertSame('cancelled', $trip->fresh()->trip_status);
        $this->assertSame(0, TripRider::count());
        $this->assertSame('approved', $riderA->fresh()->status);
    }

    public function test_riders_join_the_pickup_run_while_the_driver_is_back_on_campus(): void
    {
        [$trip] = $this->hostTrip(capacity: 7, passengers: 6, shareable: true, date: '2026-12-10');
        $trip->update(['trip_status' => 'in_progress']);
        $rider = $this->request('approved', 5, 'Aritao', '2026-12-10');

        // While the trip is out with 6 passengers it cannot take riders.
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/trips/{$trip->id}/riders", [
                'vehicle_request_id' => $rider->id, 'route_stop_id' => $this->stop('Aritao'), 'leg' => 'going',
            ])->assertUnprocessable()->assertJsonValidationErrors('trip_id');

        foreach (['departed', 'arrived'] as $status) {
            $trip->statusUpdates()->create(['status' => $status, 'recorded_at' => now()]);
        }
        $trip->statusUpdates()->create(['status' => 'returning_to_campus', 'recorded_at' => now(), 'planned_pickup_at' => '2026-12-10 16:00']);
        Carbon::setTestNow(Carbon::parse('2026-12-10 10:00'));
        $trip->statusUpdates()->create(['status' => 'back_on_campus', 'recorded_at' => now()]);

        // The drive out to fetch the passengers is empty, so 5 riders fit going (not on the full return).
        $this->postJson("/api/trips/{$trip->id}/riders", [
            'vehicle_request_id' => $rider->id, 'route_stop_id' => $this->stop('Aritao'), 'leg' => 'both',
        ])->assertUnprocessable()->assertJsonValidationErrors('leg');

        $this->postJson("/api/trips/{$trip->id}/riders", [
            'vehicle_request_id' => $rider->id, 'route_stop_id' => $this->stop('Aritao'), 'leg' => 'going',
        ])->assertOk()->assertJsonPath('data.trip.sharing.seats_left.going', 2);
    }

    public function test_routes_used_by_trips_keep_their_stops(): void
    {
        $this->actingAs($this->admin, 'sanctum');

        $id = $this->postJson('/api/routes', ['name' => 'East', 'stops' => ['Solano', 'Diadi']])
            ->assertCreated()
            ->assertJsonPath('data.stops.0.name', 'Solano')
            ->json('data.id');

        // Solano is already a place, so it is reused rather than stored twice.
        $this->assertSame(1, \App\Models\Place::where('name', 'Solano')->count());

        [$trip] = $this->hostTrip(capacity: 7, passengers: 3);
        $diadi = RouteStop::where('route_id', $id)->where('stop_order', 2)->value('id');
        $trip->update(['is_shareable' => true, 'route_stop_id' => $diadi]);

        $this->putJson("/api/routes/{$id}", ['name' => 'East', 'stops' => ['Solano']])
            ->assertUnprocessable()->assertJsonValidationErrors('stops');
        $this->putJson("/api/routes/{$id}", ['name' => 'East (old)', 'stops' => ['Solano', 'Diadi']])->assertOk();
        $this->deleteJson("/api/routes/{$id}")->assertOk()->assertJsonPath('archived', true);

        $this->actingAs(User::factory()->create(['role' => 'staff']), 'sanctum')
            ->postJson('/api/routes', ['name' => 'X', 'stops' => ['Y']])
            ->assertForbidden();
    }

    public function test_rider_sees_the_shared_trip_in_my_trips(): void
    {
        [$trip] = $this->hostTrip(capacity: 7, passengers: 3, shareable: true);
        $rider = $this->request('approved', 1, 'Bambang');
        TripRider::create([
            'trip_id' => $trip->id, 'vehicle_request_id' => $rider->id,
            'route_stop_id' => $this->stop('Bambang'), 'leg' => 'both',
        ]);

        $this->actingAs($rider->requester, 'sanctum')
            ->getJson('/api/my-trips')
            ->assertOk()
            ->assertJsonPath('data.0.id', $trip->id)
            ->assertJsonPath('data.0.sharing.riders.0.requester_id', $rider->requester_id);
    }

    /** @return array{0: Trip, 1: Allocation} */
    private function hostTrip(int $capacity, int $passengers, bool $shareable = false, string $date = '2026-12-20'): array
    {
        $vehicle = Vehicle::create([
            'plate_number' => 'HOST-' . $capacity, 'vehicle_model' => 'Fortuner', 'vehicle_type' => 'SUV', 'capacity' => $capacity,
            'status' => 'available', 'is_active' => true,
        ]);
        $driver = $this->makeDriver([
            'first_name' => 'Juan', 'last_name' => 'Reyes', 'license_number' => 'SHARE-1',
            'license_expiry_date' => '2030-01-01',
        ]);
        $host = VehicleRequest::factory()->create([
            'status' => 'approved', 'trip_date' => $date, 'trip_end_date' => $date,
            'departure_time' => '05:00', 'estimated_return_time' => '20:00',
            'destination' => 'DBM, Manila', 'trip_type' => 'exclusive', 'number_of_passengers' => $passengers,
        ]);
        $trip = Trip::create([
            'vehicle_request_id' => $host->id, 'vehicle_id' => $vehicle->id, 'driver_id' => $driver->id,
            'trip_date' => $date, 'departure_time' => '05:00', 'estimated_return_time' => '20:00',
            'trip_status' => 'scheduled',
            'is_shareable' => $shareable,
            'route_stop_id' => $shareable ? $this->stop('Metro Manila') : null,
        ]);
        $allocation = Allocation::create(['trip_id' => $trip->id, 'allocated_by' => $this->admin->id, 'allocation_date' => now()]);

        return [$trip, $allocation];
    }

    private function request(string $status, int $passengers, string $destination, string $date = '2026-12-20'): VehicleRequest
    {
        return VehicleRequest::factory()->create([
            'status' => $status, 'trip_date' => $date, 'trip_end_date' => $date,
            'departure_time' => '07:00', 'estimated_return_time' => '16:00', 'trip_type' => 'inclusive',
            'destination' => $destination, 'number_of_passengers' => $passengers,
        ]);
    }

    private function stop(string $place): int
    {
        return RouteStop::whereHas('place', fn ($query) => $query->where('name', $place))->value('id');
    }
}
