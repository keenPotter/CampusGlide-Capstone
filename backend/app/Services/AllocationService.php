<?php

namespace App\Services;

use App\Models\Allocation;
use App\Models\Driver;
use App\Models\RescheduleRequest;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleMaintenance;
use App\Models\VehicleRequest;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Vehicle maintenance blocks assignments for the full maintenance date.
 * Existing trips are informational and do not prevent reusing a vehicle or driver.
 *
 * A multi-day trip is shown across its full date range. Multiple trips may use the
 * same vehicle or driver, even when their times overlap.
 *
 * When an ACTIVE trip is reassigned, the vehicle or driver that is not being
 * replaced is not checked for "readiness" again. They are already marked
 * in use because of their own trip.
 */
class AllocationService
{
    /** Trip statuses included in schedule notices and active-resource tracking. */
    public const ACTIVE = ['scheduled', 'in_progress'];

    public function allocateRequest(
        VehicleRequest $vehicleRequest,
        Vehicle $vehicle,
        Driver $driver,
        int $allocatedBy,
        ?string $notes = null,
        bool $approvePending = false
    ): Allocation {
        return DB::transaction(function () use ($vehicleRequest, $vehicle, $driver, $allocatedBy, $notes, $approvePending) {
            $this->assertAssignable($vehicleRequest, $vehicle, $driver, null, null, $approvePending);

            if ($approvePending && $vehicleRequest->status === 'pending') {
                $vehicleRequest->update([
                    'status' => 'approved',
                    'disapproval_reason' => null,
                    'approved_by' => $allocatedBy,
                    'approved_date' => now(),
                ]);
            }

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
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
                'allocated_by' => $allocatedBy,
                'allocation_date' => now(),
                'notes' => $notes,
            ]);

            Vehicle::whereKey($vehicle->id)->update(['status' => 'in_use']);
            Driver::whereKey($driver->id)->update([
                'is_available' => false,
                'assigned_vehicle_id' => $vehicle->id,
            ]);

            return $allocation;
        });
    }

    /**
     * Shape of a vehicle in the dropdown (and in the quick-add response).
     * $scheduledTrips describes active trips on the selected dates.
     */
    public static function vehicleOption(
        Vehicle $v,
        ?string $unavailableReason = null,
        array $scheduledTrips = []
    ): array
    {
        return [
            'id' => $v->id,
            'label' => "{$v->plate_number} — {$v->vehicle_model}" . ($v->capacity ? " ({$v->capacity} seats)" : ''),
            'vehicle_model' => $v->vehicle_model,
            'plate_number' => $v->plate_number,
            'vehicle_type' => $v->vehicle_type,
            'color' => $v->color,
            'capacity' => $v->capacity,
            'available' => $unavailableReason === null,
            'unavailable_reason' => $unavailableReason,
            'scheduled_trips' => $scheduledTrips,
        ];
    }

    /** Shape of a driver in the dropdown: name and contact number. */
    public static function driverOption(
        Driver $d,
        ?string $unavailableReason = null,
        array $scheduledTrips = []
    ): array
    {
        $name = $d->full_name ?: "Driver #{$d->id}";
        $expiry = $d->license_expiry_date;

        return [
            'id' => $d->id,
            'label' => $name
                . ($d->contact_number ? " · {$d->contact_number}" : '')
                . ($expiry ? ' (Lic. exp. ' . $expiry->format('M Y') . ')' : ''),
            'name' => $name,
            'first_name' => $d->first_name,
            'last_name' => $d->last_name,
            'contact_number' => $d->contact_number,
            'license_number' => $d->license_number,
            'license_expiry_date' => $expiry?->toDateString(),
            'address' => $d->address,
            'available' => $unavailableReason === null,
            'unavailable_reason' => $unavailableReason,
            'scheduled_trips' => $scheduledTrips,
        ];
    }

    /**
     * Marks every trip whose return time has passed as completed, and frees its vehicle and driver.
     * A pending date-change request pauses completion until it is reviewed.
     *
     * The end of a trip is the END date of its request plus the estimated return time,
     * so a multi-day trip is not completed on its first day.
     * A trip with no estimated return time is left alone, because its end is not known.
     *
     * The scheduler runs this once a minute; allocation and trip list requests
     * also call it so newly finished trips are reflected immediately.
     *
     * @return int number of trips that were completed
     */
    public function completeFinishedTrips(): int
    {
        $now = now();

        $finished = Trip::with('vehicleRequest')
            ->whereIn('trip_status', self::ACTIVE)
            ->whereNotIn('id', RescheduleRequest::select('trip_id')->where('status', 'pending'))
            ->whereNotNull('estimated_return_time')
            ->whereDate('trip_date', '<=', $now->toDateString())
            ->get()
            ->filter(function (Trip $trip) use ($now) {
                $endDate = $trip->vehicleRequest?->trip_end_date ?? $trip->trip_date;
                $end = Carbon::parse($endDate->toDateString() . ' ' . $trip->estimated_return_time);

                return $end->lte($now);
            });

        if ($finished->isEmpty()) {
            return 0;
        }

        DB::transaction(function () use ($finished) {
            Trip::whereIn('id', $finished->pluck('id'))->update(['trip_status' => 'completed']);

            foreach ($finished as $trip) {
                $this->releaseVehicleAndDriverIfUnused((int) $trip->vehicle_id, (int) $trip->driver_id);
            }
        });

        return $finished->count();
    }

    /**
     * Frees a vehicle and a driver, unless another active trip still uses them.
     * Only an "in use" vehicle is reset, so a vehicle under maintenance keeps its status.
     */
    public function releaseVehicleAndDriverIfUnused(int $vehicleId, int $driverId): void
    {
        $stillUsed = fn (string $column, int $id) => Trip::where($column, $id)
            ->whereIn('trip_status', self::ACTIVE)
            ->exists();

        if (! $stillUsed('vehicle_id', $vehicleId)) {
            Vehicle::where('id', $vehicleId)->where('status', 'in_use')->update(['status' => 'available']);
        }

        if (! $stillUsed('driver_id', $driverId)) {
            Driver::where('id', $driverId)->update(['is_available' => true, 'assigned_vehicle_id' => null]);
        }
    }

    /**
     * The first and last day of a request's trip.
     * When $newDate is given, the whole range is moved so it starts on that date.
     *
     * @return array{0: string, 1: string} [start, end] as YYYY-MM-DD
     */
    public function tripRange(
        VehicleRequest $vehicleRequest,
        ?string $newDate = null,
        ?string $newEndDate = null
    ): array {
        $start = Carbon::parse($vehicleRequest->trip_date)->toDateString();
        $end = Carbon::parse($vehicleRequest->trip_end_date ?? $vehicleRequest->trip_date)->toDateString();

        if ($newDate) {
            $shift = (int) Carbon::parse($start)->diffInDays(Carbon::parse($newDate), false);
            $end = Carbon::parse($end)->addDays($shift)->toDateString();
            $start = $newDate;
        }

        if ($newEndDate) {
            $end = Carbon::parse($newEndDate)->toDateString();
        }

        return [$start, $end];
    }

    /**
     * Move the date of a SCHEDULED trip (and of its vehicle request).
     * The vehicle must not have maintenance on the new dates.
     *
     * @return string the old date (YYYY-MM-DD)
     */
    public function moveTrip(Trip $trip, string $newDate): string
    {
        if ($trip->trip_status !== 'scheduled') {
            throw ValidationException::withMessages([
                'new_date' => "Only scheduled trips can have their date changed (this trip is {$trip->trip_status}).",
            ]);
        }

        $old = Carbon::parse($trip->trip_date)->toDateString();

        if ($newDate === $old) {
            throw ValidationException::withMessages(['new_date' => 'The new date is the same as the current date.']);
        }

        $driver = Driver::findOrFail($trip->driver_id);
        $vehicleRequest = VehicleRequest::findOrFail($trip->vehicle_request_id);
        [$startDate, $endDate] = $this->tripRange($vehicleRequest, $newDate);

        $this->assertLicenseValidOn($driver, $endDate);

        $this->assertNoMaintenance((int) $trip->vehicle_id, $startDate, $endDate);

        return $this->shiftTripDate($trip, $newDate);
    }

    /**
     * Writes the new date on the trip and on its vehicle request. No checks here.
     * The caller must check maintenance and license validity first.
     *
     * The end date moves by the same number of days unless an explicit end date is supplied.
     *
     * @return string the old date (YYYY-MM-DD)
     */
    public function shiftTripDate(Trip $trip, string $newDate, ?string $newEndDate = null): string
    {
        $old = Carbon::parse($trip->trip_date)->toDateString();
        $vehicleRequest = VehicleRequest::findOrFail($trip->vehicle_request_id);
        $shift = (int) Carbon::parse($old)->diffInDays(Carbon::parse($newDate), false);
        $endDate = $newEndDate
            ? Carbon::parse($newEndDate)->toDateString()
            : ($vehicleRequest->trip_end_date ?? Carbon::parse($old))
                ->copy()
                ->addDays($shift)
                ->toDateString();

        DB::transaction(function () use ($trip, $newDate, $vehicleRequest, $endDate) {
            Trip::where('id', $trip->id)->update(['trip_date' => $newDate]);

            $vehicleRequest->update([
                'trip_date' => $newDate,
                'trip_end_date' => $endDate,
            ]);
        });

        return $old;
    }

    /**
     * @param  Trip|null  $currentTrip  pass this when reassigning an existing trip
     * @param  string|null  $newDate  pass this (YYYY-MM-DD) when the trip is also moved to another date.
     *                              The checks then run against the new dates.
     * @param  bool  $allowPending  true when a pending request is approved together with its assignment
     * @param  string|null  $newEndDate  pass this when the trip's duration is also changed
     */
    public function assertAssignable(
        VehicleRequest $vehicleRequest,
        Vehicle $vehicle,
        Driver $driver,
        ?Trip $currentTrip = null,
        ?string $newDate = null,
        bool $allowPending = false,
        ?string $newEndDate = null
    ): void {
        $driverAccount = User::query()
            ->where('driver_id', $driver->id)
            ->where('role', User::ROLE_DRIVER)
            ->lockForUpdate()
            ->first();

        if ($driverAccount && ! $driverAccount->is_active) {
            throw ValidationException::withMessages([
                'driver_id' => 'This driver account is inactive and cannot be allocated.',
            ]);
        }

        [$startDate, $endDate] = $this->tripRange($vehicleRequest, $newDate, $newEndDate);
        $ignoreTripId = $currentTrip?->id;

        $this->assertRequestIsApproved($vehicleRequest, $allowPending);
        $this->assertNotAlreadyAllocated($vehicleRequest, $ignoreTripId);

        $this->assertNoMaintenance((int) $vehicle->id, $startDate, $endDate);

        if (! $currentTrip || (int) $vehicle->id !== (int) $currentTrip->vehicle_id) {
            $this->assertVehicleReady($vehicle);
        }

        if (! $currentTrip || (int) $driver->id !== (int) $currentTrip->driver_id) {
            $this->assertDriverReady($driver, $endDate);
        }

        // A driver who is kept on the trip still needs a valid license on the new dates.
        if ($newDate) {
            $this->assertLicenseValidOn($driver, $endDate);
        }
    }

    /**
     * Active trips that share at least one day with the given date range.
     * A trip covers its start date up to the end date of its vehicle request.
     */
    public function busyTrips(string $startDate, string $endDate, ?int $ignoreTripId = null): Builder
    {
        return Trip::query()
            ->select('trips.*')
            ->leftJoin('vehicle_requests', 'vehicle_requests.id', '=', 'trips.vehicle_request_id')
            ->whereIn('trips.trip_status', self::ACTIVE)
            ->whereDate('trips.trip_date', '<=', $endDate)
            ->whereRaw('DATE(COALESCE(vehicle_requests.trip_end_date, trips.trip_date)) >= ?', [$startDate])
            ->when($ignoreTripId, fn (Builder $q) => $q->where('trips.id', '!=', $ignoreTripId));
    }

    /**
     * Returns maintenance-based vehicle unavailability and active trip notices for both resources.
     *
     * @return array{
     *     unavailable: array{vehicles: array<int,string>, drivers: array<int,string>},
     *     scheduled_trips: array{
     *         vehicles: array<int,list<array{start_date:string,end_date:string,destination:string,status:string}>>,
     *         drivers: array<int,list<array{start_date:string,end_date:string,destination:string,status:string}>>
     *     }
     * }
     */
    public function availability(
        string $startDate,
        string $endDate,
        ?int $ignoreTripId = null
    ): array
    {
        $vehicles = [];
        $scheduledTrips = ['vehicles' => [], 'drivers' => []];

        foreach ($this->busyTrips($startDate, $endDate, $ignoreTripId)
            ->with('vehicleRequest')
            ->get() as $trip) {
            $tripStart = Carbon::parse($trip->trip_date)->toDateString();
            $tripEnd = $trip->vehicleRequest?->trip_end_date?->toDateString() ?? $tripStart;
            $schedule = [
                'start_date' => max($startDate, $tripStart),
                'end_date' => min($endDate, $tripEnd),
                'destination' => (string) $trip->destination,
                'status' => (string) $trip->trip_status,
            ];

            $scheduledTrips['vehicles'][(int) $trip->vehicle_id][] = $schedule;
            $scheduledTrips['drivers'][(int) $trip->driver_id][] = $schedule;
        }

        foreach ($this->maintenanceLogsBetweenDates($startDate, $endDate)->get() as $maintenance) {
            $vehicles[$maintenance->vehicle_id] = $maintenance->status === 'in_progress'
                ? 'Maintenance in progress on this date'
                : 'Scheduled maintenance on this date';
        }

        return [
            'unavailable' => ['vehicles' => $vehicles, 'drivers' => []],
            'scheduled_trips' => $scheduledTrips,
        ];
    }

    /**
     * A maintenance record has a date but no time range, so it blocks the vehicle for that full day.
     */
    public function assertMaintenanceDateDoesNotOverlapTrip(int $vehicleId, string $date): void
    {
        $trip = $this->busyTrips($date, $date)
            ->where('trips.vehicle_id', $vehicleId)
            ->first();

        if ($trip) {
            throw ValidationException::withMessages([
                'date_performed' => "This vehicle already has an active trip on {$date} and cannot be scheduled for maintenance that day.",
            ]);
        }
    }

    protected function assertRequestIsApproved(VehicleRequest $vehicleRequest, bool $allowPending = false): void
    {
        // A pending request may pass when it is being approved together with this assignment.
        if ($allowPending && $vehicleRequest->status === 'pending') {
            return;
        }

        if ($vehicleRequest->status !== 'approved') {
            throw ValidationException::withMessages([
                'vehicle_request_id' => 'Only approved vehicle requests can be allocated a vehicle and driver.',
            ]);
        }
    }

    protected function assertNotAlreadyAllocated(VehicleRequest $vehicleRequest, ?int $ignoreTripId): void
    {
        $existing = Trip::where('vehicle_request_id', $vehicleRequest->id)->first();

        if ($existing && $existing->id !== $ignoreTripId) {
            throw ValidationException::withMessages([
                'vehicle_request_id' => 'This request already has a trip allocated (trip #' . $existing->id . ').',
            ]);
        }
    }

    protected function assertVehicleReady(Vehicle $vehicle): void
    {
        // 'in_use' is allowed; maintenance dates are checked separately.
        if (! $vehicle->is_active || ! in_array($vehicle->status, ['available', 'in_use'], true)) {
            throw ValidationException::withMessages([
                'vehicle_id' => "This vehicle is currently '{$vehicle->status}' and is not ready for dispatch.",
            ]);
        }
    }

    /**
     * The license is checked against the LAST TRIP DATE, not today.
     */
    protected function assertDriverReady(Driver $driver, string $lastTripDate): void
    {
        // An active trip does not make the driver unavailable; a manual unavailable flag still does.
        if ($driver->is_active === false) {
            throw ValidationException::withMessages([
                'driver_id' => 'This driver has been removed from the motorpool.',
            ]);
        }

        $hasActiveTrip = Trip::where('driver_id', $driver->id)->whereIn('trip_status', self::ACTIVE)->exists();

        if (! $driver->is_available && ! $hasActiveTrip) {
            throw ValidationException::withMessages([
                'driver_id' => 'This driver is currently marked unavailable.',
            ]);
        }

        $this->assertLicenseValidOn($driver, $lastTripDate);
    }

    protected function assertLicenseValidOn(Driver $driver, string $date): void
    {
        $expiry = $driver->license_expiry_date?->toDateString();

        if ($expiry && $expiry < $date) {
            throw ValidationException::withMessages([
                'driver_id' => "This driver's license expires before the trip date.",
            ]);
        }
    }

    protected function assertNoMaintenance(int $vehicleId, string $startDate, string $endDate): void
    {
        $maintenance = $this->maintenanceLogsBetweenDates($startDate, $endDate)
            ->where('vehicle_id', $vehicleId)
            ->orderBy('maintenance_date')
            ->first();

        if ($maintenance) {
            $date = $maintenance->maintenance_date->toDateString();
            $reason = $maintenance->status === 'in_progress'
                ? 'has maintenance in progress'
                : 'has scheduled maintenance';

            throw ValidationException::withMessages([
                'vehicle_id' => "This vehicle {$reason} on {$date} and cannot be assigned for a trip that day.",
            ]);
        }
    }

    private function maintenanceLogsBetweenDates(string $startDate, string $endDate): Builder
    {
        return VehicleMaintenance::query()
            ->whereIn('status', VehicleMaintenance::BLOCKING_STATUSES)
            ->whereBetween('maintenance_date', [$startDate, $endDate]);
    }

}