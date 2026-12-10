<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MyTripTypeFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_faculty_can_filter_own_trips_by_trip_type(): void
    {
        $faculty = User::factory()->create(['role' => 'faculty']);
        $vehicle = Vehicle::create([
            'plate_number' => 'TYPE-001',
            'vehicle_model' => 'Test Van',
            'vehicle_type' => 'van',
        ]);
        $driver = $this->makeDriver([
            'first_name' => 'Test',
            'last_name' => 'Driver',
            'license_number' => 'TYPE-LICENSE-001',
            'license_expiry_date' => '2030-12-31',
        ]);

        $trips = [];
        foreach (['inclusive', 'exclusive'] as $tripType) {
            $request = VehicleRequest::factory()->create([
                'requester_id' => $faculty->id,
                'status' => 'approved',
                'trip_type' => $tripType,
                'trip_date' => now()->addDays(10)->toDateString(),
            ]);
            $trips[$tripType] = Trip::create([
                'vehicle_request_id' => $request->id,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
                'trip_date' => $request->trip_date,
                'departure_time' => $request->departure_time,
                'estimated_return_time' => $request->estimated_return_time,
                'destination' => $request->destination,
                'purpose' => $request->purpose,
                'trip_status' => 'scheduled',
            ]);
        }

        $this->actingAs($faculty, 'sanctum')
            ->getJson('/api/my-trips?trip_type=inclusive')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $trips['inclusive']->id)
            ->assertJsonPath('meta.total', 1);
    }

    public function test_my_trips_rejects_an_invalid_trip_type_filter(): void
    {
        $faculty = User::factory()->create(['role' => 'faculty']);

        $this->actingAs($faculty, 'sanctum')
            ->getJson('/api/my-trips?trip_type=invalid')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('trip_type');
    }

    public function test_my_trips_can_return_paginated_results(): void
    {
        $faculty = User::factory()->create(['role' => 'faculty']);
        $vehicle = Vehicle::create([
            'plate_number' => 'MY-TRIPS-PAGE-001',
            'vehicle_model' => 'Test Van',
            'vehicle_type' => 'van',
        ]);
        $driver = $this->makeDriver([
            'first_name' => 'Test',
            'last_name' => 'Driver',
            'license_number' => 'MY-TRIPS-PAGE-LICENSE',
            'license_expiry_date' => '2030-12-31',
        ]);

        $tripIds = [];
        foreach (range(1, 2) as $index) {
            $vehicleRequest = VehicleRequest::factory()->create([
                'requester_id' => $faculty->id,
                'status' => 'approved',
                'trip_date' => now()->addDays(10 + $index)->toDateString(),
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
            $tripIds[] = $trip->id;
        }

        $this->actingAs($faculty, 'sanctum')
            ->getJson('/api/my-trips?per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.per_page', 1);

        $this->actingAs($faculty, 'sanctum')
            ->getJson('/api/my-trips?per_page=1&page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $tripIds[0]);
    }

    public function test_driver_only_sees_trips_assigned_to_the_linked_driver_profile(): void
    {
        $driverProfile = $this->makeDriver([
            'first_name' => 'Assigned',
            'last_name' => 'Driver',
            'license_number' => 'MY-TRIPS-DRIVER-001',
            'license_expiry_date' => '2030-12-31',
        ], account: false);
        $otherDriver = $this->makeDriver([
            'first_name' => 'Other',
            'last_name' => 'Driver',
            'license_number' => 'MY-TRIPS-DRIVER-002',
            'license_expiry_date' => '2030-12-31',
        ]);
        $driverUser = User::factory()->create([
            'role' => User::ROLE_DRIVER,
            'driver_id' => $driverProfile->id,
        ]);
        $vehicle = Vehicle::create([
            'plate_number' => 'MY-TRIPS-001',
            'vehicle_model' => 'Test Van',
            'vehicle_type' => 'van',
        ]);

        $tripIds = [];
        foreach ([$driverProfile, $otherDriver] as $driver) {
            $vehicleRequest = VehicleRequest::factory()->create([
                'status' => 'approved',
                'trip_date' => now()->addDays(10)->toDateString(),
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
            $tripIds[$driver->id] = $trip->id;
        }

        $this->actingAs($driverUser, 'sanctum')
            ->getJson('/api/my-trips')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $tripIds[$driverProfile->id]);

        $this->actingAs($driverUser, 'sanctum')
            ->getJson('/api/trips')
            ->assertForbidden();
    }
}
