<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TripReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_administrator_can_filter_trip_report_and_get_matching_totals(): void
    {
        $administrator = User::factory()->create(['role' => 'administrator']);
        $vehicle = $this->createVehicle('REPORT-001');
        $driver = $this->createDriver('Report');
        $otherDriver = $this->createDriver('Other');
        $this->createTrip($vehicle, $driver, '2099-01-10', 'completed', 42);
        $this->createTrip($vehicle, $driver, '2099-01-10', 'scheduled', null);
        $this->createTrip($vehicle, $otherDriver, '2099-01-10', 'completed', 77);
        $this->createTrip($vehicle, $driver, '2099-01-11', 'completed', 88);
        $this->createTrip($this->createVehicle('REPORT-002'), $driver, '2099-01-10', 'completed', 100);

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/trip-reports?date_from=2099-01-10&date_to=2099-01-10&status=completed&vehicle_id='.$vehicle->id.'&driver_id='.$driver->id)
            ->assertOk()
            ->assertJsonPath('summary.total_trips', 1)
            ->assertJsonPath('summary.completed_trips', 1)
            ->assertJsonPath('summary.completed_mileage', 42)
            ->assertJsonPath('data.0.vehicle.plate_number', 'REPORT-001');
    }

    public function test_staff_and_faculty_cannot_access_trip_reports(): void
    {
        foreach (['staff', 'faculty'] as $role) {
            $user = User::factory()->create(['role' => $role]);

            $this->actingAs($user, 'sanctum')
                ->getJson('/api/trip-reports')
                ->assertForbidden();
        }
    }

    public function test_report_rejects_an_end_date_before_the_start_date(): void
    {
        $administrator = User::factory()->create(['role' => 'administrator']);

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/trip-reports?date_from=2099-01-10&date_to=2099-01-09')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date_to');
    }

    private function createVehicle(string $plateNumber): Vehicle
    {
        return Vehicle::create([
            'plate_number' => $plateNumber,
            'vehicle_model' => 'Report Van',
            'vehicle_type' => 'van',
            'status' => 'available',
            'is_active' => true,
        ]);
    }

    private function createDriver(string $lastName): Driver
    {
        return $this->makeDriver([
            'first_name' => 'Test',
            'last_name' => $lastName,
            'license_number' => "REPORT-LICENSE-{$lastName}",
            'license_expiry_date' => '2030-12-31',
            'is_active' => true,
        ]);
    }

    private function createTrip(
        Vehicle $vehicle,
        Driver $driver,
        string $date,
        string $status,
        ?int $mileage
    ): Trip {
        $request = VehicleRequest::factory()->create([
            'trip_date' => $date,
            'trip_end_date' => $date,
            'status' => 'approved',
        ]);

        return Trip::create([
            'vehicle_request_id' => $request->id,
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'trip_date' => $date,
            'departure_time' => '09:00:00',
            'estimated_return_time' => '17:00:00',
            'destination' => 'Test destination',
            'purpose' => 'Report test',
            'trip_status' => $status,
            'actual_mileage' => $mileage,
        ]);
    }
}
