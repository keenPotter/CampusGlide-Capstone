<?php

namespace App\Services;

use App\Models\Allocation;
use App\Models\Driver;
use App\Models\RescheduleRequest;
use App\Models\ResourceUnavailability;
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
 * Rules checked before a vehicle and driver are assigned to a trip:
 *  - Vehicle maintenance and admin-set date ranges block the relevant resource.
 *  - Inclusive requests can reuse resources regardless of overlapping trips.
 *  - Exclusive requests can join an active exclusive assignment until vehicle capacity is reached.
 *
 * When an ACTIVE trip is reassigned, the vehicle or driver that is not being
 * replaced is not checked for "readiness" again. They are already marked
 * in use because of their own trip.
 */
class AllocationService
{
    /** Trip statuses included in schedule notices and active-resource tracking. */
    public const ACTIVE = ['scheduled', 'in_progress'];

    /**
     * Assigns a vehicle and driver to a request and schedules its trip.
     *
     * A request whose trip was cancelled for a date change reuses that trip row, so its
     * date change history stays attached. Its pending date change is then marked approved.
     */
    public function allocateRequest(
        VehicleRequest $vehicleRequest,
        Vehicle $vehicle,
        Driver $driver,
        int $allocatedBy,
        ?string $notes = null,
        bool $approvePending = false,
        ?string $decisionNote = null,
        ?string $scheduledDepartureTime = null,
        ?string $departureTimeAdjustmentReason = null
    ): Allocation {
        return DB::transaction(function () use (
            $vehicleRequest,
            $vehicle,
            $driver,
            $allocatedBy,
            $notes,
            $approvePending,
            $decisionNote,
            $scheduledDepartureTime,
            $departureTimeAdjustmentReason
        ) {
            $requestedDepartureTime = (string) ($vehicleRequest->departure_time ?: '00:00:00');
            $departureTimeChanged = $scheduledDepartureTime !== null
                && substr($scheduledDepartureTime, 0, 5) !== substr($requestedDepartureTime, 0, 5);
            $effectiveDepartureTime = $departureTimeChanged
                ? $scheduledDepartureTime
                : $requestedDepartureTime;

            $this->assertAssignable(
                $vehicleRequest,
                $vehicle,
                $driver,
                null,
                null,
                $approvePending,
                null,
                $departureTimeChanged ? $effectiveDepartureTime : null
            );

            if ($approvePending && $vehicleRequest->status === 'pending') {
                $vehicleRequest->update([
                    'status' => 'approved',
                    'disapproval_reason' => null,
                    'approved_by' => $allocatedBy,
                    'approved_date' => now(),
                ]);
            }

            $schedule = [
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
                'trip_date' => $vehicleRequest->trip_date,
                'departure_time' => $effectiveDepartureTime,
                'estimated_return_time' => $vehicleRequest->estimated_return_time,
                'trip_status' => 'scheduled',
            ];

            $cancelledTrip = Trip::where('vehicle_request_id', $vehicleRequest->id)
                ->where('trip_status', 'cancelled')
                ->lockForUpdate()
                ->first();

            if ($cancelledTrip) {
                $cancelledTrip->forceFill([
                    ...$schedule,
                    'cancellation_reason' => null,
                    'cancelled_by' => null,
                    'cancelled_at' => null,
                ])->save();
                $trip = $cancelledTrip;

                RescheduleRequest::where('trip_id', $trip->id)
                    ->where('status', 'pending')
                    ->update([
                        'status' => 'approved',
                        'handled_by' => $allocatedBy,
                        'handled_at' => now(),
                        'admin_reason' => $decisionNote,
                    ]);
            } else {
                $trip = Trip::create(['vehicle_request_id' => $vehicleRequest->id, ...$schedule]);
            }

            $allocationData = [
                'allocated_by' => $allocatedBy,
                'allocation_date' => now(),
                'notes' => $notes,
            ];
            if ($departureTimeChanged) {
                $allocationData['departure_time_adjustment_reason'] = $departureTimeAdjustmentReason;
            }

            $allocation = Allocation::updateOrCreate(['trip_id' => $trip->id], $allocationData);

            // Manual availability periods are independent from trip assignment records.
            return $allocation;
        });
    }

    /** Shape of a vehicle in the dropdown (and in the quick-add response). */
    public static function vehicleOption(
        Vehicle $v,
        ?string $unavailableReason = null,
        ?array $sharedTrip = null,
        ?string $availabilityNote = null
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
            'shared_trip' => $sharedTrip,
            'availability_note' => $availabilityNote,
        ];
    }

    /** Shape of a driver in the dropdown: name and contact number. */
    public static function driverOption(
        Driver $d,
        ?string $unavailableReason = null,
        ?array $sharedTrip = null,
        ?string $availabilityNote = null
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
            'shared_trip' => $sharedTrip,
            'availability_note' => $availabilityNote,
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
        // Expire undecided date change requests first, so their trips are no longer paused.
        $this->expireOverdueDateChangeRequests();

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

        // A completed trip no longer counts as active, so its vehicle and driver become free.
        Trip::whereIn('id', $finished->pluck('id'))->update(['trip_status' => 'completed']);

        return $finished->count();
    }

    /**
     * A requester asks to change an approved trip. Like editing a request:
     *  - the trip is cancelled and its vehicle and driver are released,
     *  - the request goes back to PENDING with the new details,
     *  - the old and new details are kept as a date change record.
     * An Admin then approves and assigns the request again (the cancelled trip row is reused).
     *
     * @param  array<string, mixed>  $new  new values: trip_date, trip_end_date, departure_time,
     *                                     estimated_return_time, destination, purpose,
     *                                     number_of_passengers (missing keys keep the current value)
     */
    public function submitDateChange(
        VehicleRequest $vehicleRequest,
        Trip $trip,
        User $requester,
        array $new,
        string $reason
    ): RescheduleRequest {
        $time = fn ($value) => $value ? substr((string) $value, 0, 5) : null;

        $old = [
            'trip_date' => $trip->trip_date->toDateString(),
            'trip_end_date' => $vehicleRequest->trip_end_date?->toDateString() ?? $trip->trip_date->toDateString(),
            'departure_time' => $time($trip->departure_time),
            'estimated_return_time' => $time($trip->estimated_return_time),
            'destination' => $vehicleRequest->destination,
            'purpose' => $vehicleRequest->purpose,
            'trip_type' => $vehicleRequest->trip_type,
            'passengers' => $vehicleRequest->passengers,
            'number_of_passengers' => (int) $vehicleRequest->number_of_passengers,
        ];

        $newDate = $new['trip_date'] ?? $old['trip_date'];
        [, $newEndDate] = $this->tripRange($vehicleRequest, $newDate, $new['trip_end_date'] ?? null);
        $changed = [
            'trip_date' => $newDate,
            'trip_end_date' => $newEndDate,
            'departure_time' => $time($new['departure_time'] ?? null) ?? $old['departure_time'],
            'estimated_return_time' => array_key_exists('estimated_return_time', $new)
                ? $time($new['estimated_return_time'])
                : $old['estimated_return_time'],
            'destination' => $new['destination'] ?? $old['destination'],
            'purpose' => $new['purpose'] ?? $old['purpose'],
            'trip_type' => $new['trip_type'] ?? $old['trip_type'],
            'passengers' => $new['passengers'] ?? $old['passengers'],
            'number_of_passengers' => (int) ($new['number_of_passengers'] ?? $old['number_of_passengers']),
        ];

        if ($changed == $old) {
            throw ValidationException::withMessages(['new_date' => 'No trip details were changed.']);
        }

        // Changes must be asked for at least LEAD_DAYS days ahead, for both the current and the new date.
        $leadDays = RescheduleRequest::LEAD_DAYS;
        $earliestDate = now()->addDays($leadDays)->toDateString();
        if ($old['trip_date'] < $earliestDate) {
            throw ValidationException::withMessages([
                'new_date' => "Trip changes must be requested at least {$leadDays} days before the trip date.",
            ]);
        }
        if ($changed['trip_date'] < $earliestDate) {
            throw ValidationException::withMessages([
                'new_date' => "The new date must be at least {$leadDays} days from today.",
            ]);
        }

        return DB::transaction(function () use ($vehicleRequest, $trip, $requester, $old, $changed, $reason) {
            $record = RescheduleRequest::create([
                'trip_id' => $trip->id,
                'requested_by' => $requester->id,
                'old_date' => $old['trip_date'],
                'new_date' => $changed['trip_date'],
                'old_trip_end_date' => $old['trip_end_date'],
                'new_trip_end_date' => $changed['trip_end_date'],
                'old_trip_type' => $old['trip_type'],
                'new_trip_type' => $changed['trip_type'],
                'old_authorized_passengers' => $old['passengers'],
                'new_authorized_passengers' => $changed['passengers'],
                'old_departure_time' => $old['departure_time'],
                'new_departure_time' => $changed['departure_time'],
                'old_estimated_return_time' => $old['estimated_return_time'],
                'new_estimated_return_time' => $changed['estimated_return_time'],
                'old_destination' => $old['destination'],
                'new_destination' => $changed['destination'],
                'old_purpose' => $old['purpose'],
                'new_purpose' => $changed['purpose'],
                'old_number_of_passengers' => $old['number_of_passengers'],
                'new_number_of_passengers' => $changed['number_of_passengers'],
                'reason' => $reason,
                'status' => 'pending',
            ]);

            // A cancelled trip is not active, so its vehicle and driver are free again.
            // The requester's reason is kept once, on the date change record.
            $trip->forceFill([
                'trip_status' => 'cancelled',
                'cancellation_reason' => 'Date change requested',
                'cancelled_by' => $requester->id,
                'cancelled_at' => now(),
            ])->save();

            $vehicleRequest->update([
                ...$changed,
                'status' => 'pending',
                'disapproval_reason' => null,
                'approved_by' => null,
                'approved_date' => null,
            ]);

            return $record;
        });
    }

    /**
     * Disapproves a request that is pending because of a date change, and closes its date change record.
     */
    public function disapproveDateChange(VehicleRequest $vehicleRequest, int $handledBy, string $reason): void
    {
        DB::transaction(function () use ($vehicleRequest, $handledBy, $reason) {
            $vehicleRequest->update([
                'status' => 'disapproved',
                'disapproval_reason' => $reason,
                'approved_by' => $handledBy,
                'approved_date' => null,
            ]);

            RescheduleRequest::whereIn('trip_id', Trip::select('id')->where('vehicle_request_id', $vehicleRequest->id))
                ->where('status', 'pending')
                ->update([
                    'status' => 'disapproved',
                    'handled_by' => $handledBy,
                    'handled_at' => now(),
                    'admin_reason' => $reason,
                ]);
        });
    }

    /**
     * A date change that no Admin approved by the day before the requested new date expires.
     * Its request is disapproved, because the trip was already released when the change was asked.
     *
     * @return int number of date change requests that expired
     */
    public function expireOverdueDateChangeRequests(): int
    {
        $overdue = RescheduleRequest::with('trip')
            ->where('status', 'pending')
            ->whereDate('new_date', '<=', now()->toDateString())
            ->get();

        $reason = 'Expired: no Admin decision was made by the day before the requested date.';

        DB::transaction(function () use ($overdue, $reason) {
            foreach ($overdue as $record) {
                $record->update([
                    'status' => 'expired',
                    'handled_at' => now(),
                    'admin_reason' => $reason,
                ]);

                VehicleRequest::whereKey($record->trip?->vehicle_request_id)
                    ->where('status', 'pending')
                    ->update([
                        'status' => 'disapproved',
                        'disapproval_reason' => $reason,
                    ]);
            }
        });

        return $overdue->count();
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
     * Move a SCHEDULED trip only when its assigned resources remain available.
     *
     * @return string the old date (YYYY-MM-DD)
     */
    public function moveTrip(Trip $trip, string $newDate): string
    {
        $lockedVehicleId = (int) $trip->vehicle_id;
        $lockedDriverId = (int) $trip->driver_id;

        return DB::transaction(function () use ($trip, $newDate, $lockedVehicleId, $lockedDriverId) {
            Vehicle::query()->whereKey($lockedVehicleId)->lockForUpdate()->firstOrFail();
            Driver::query()->whereKey($lockedDriverId)->lockForUpdate()->firstOrFail();
            $trip = Trip::query()->whereKey($trip->id)->lockForUpdate()->firstOrFail();
            if (
                (int) $trip->vehicle_id !== $lockedVehicleId
                || (int) $trip->driver_id !== $lockedDriverId
            ) {
                throw ValidationException::withMessages([
                    'new_date' => 'The trip assignment changed. Refresh and try again.',
                ]);
            }
            if ($trip->trip_status !== 'scheduled') {
                throw ValidationException::withMessages([
                    'new_date' => "Only scheduled trips can have their date changed (this trip is {$trip->trip_status}).",
                ]);
            }

            $old = Carbon::parse($trip->trip_date)->toDateString();

            if ($newDate === $old) {
                throw ValidationException::withMessages(['new_date' => 'The new date is the same as the current date.']);
            }

            $vehicleRequest = VehicleRequest::findOrFail($trip->vehicle_request_id);
            [$startDate, $endDate] = $this->tripRange($vehicleRequest, $newDate);

            $this->assertNoMaintenance((int) $trip->vehicle_id, $startDate, $endDate);
            $this->assertNoManualUnavailability('vehicle_id', (int) $trip->vehicle_id, $startDate, $endDate);
            $this->assertNoManualUnavailability('driver_id', (int) $trip->driver_id, $startDate, $endDate);
            $this->assertNoOverlappingAssignments(
                $vehicleRequest,
                Vehicle::findOrFail($trip->vehicle_id),
                Driver::findOrFail($trip->driver_id),
                $startDate,
                $endDate,
                (string) ($trip->departure_time ?: '00:00:00'),
                $trip->estimated_return_time,
                (int) $trip->id
            );

            return $this->shiftTripDate($trip, $newDate);
        });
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
        ?string $newEndDate = null,
        ?string $newDepartureTime = null
    ): void {
        Vehicle::query()->whereKey($vehicle->id)->lockForUpdate()->firstOrFail();
        Driver::query()->whereKey($driver->id)->lockForUpdate()->firstOrFail();

        [$startDate, $endDate] = $this->tripRange($vehicleRequest, $newDate, $newEndDate);

        $this->assertRequestIsApproved($vehicleRequest, $allowPending);
        $this->assertNotAlreadyAllocated($vehicleRequest, $currentTrip?->id);
        $this->assertVehicleCapacity($vehicleRequest, $vehicle);

        $this->assertNoMaintenance((int) $vehicle->id, $startDate, $endDate);
        $this->assertNoManualUnavailability('vehicle_id', (int) $vehicle->id, $startDate, $endDate);
        $this->assertNoManualUnavailability('driver_id', (int) $driver->id, $startDate, $endDate);
        $this->assertNoOverlappingAssignments(
            $vehicleRequest,
            $vehicle,
            $driver,
            $startDate,
            $endDate,
            $newDepartureTime ?? (string) ($vehicleRequest->departure_time ?: '00:00:00'),
            $vehicleRequest->estimated_return_time,
            $currentTrip?->id
        );
    }

    private function assertVehicleCapacity(VehicleRequest $vehicleRequest, Vehicle $vehicle): void
    {
        $capacity = $vehicle->capacity;
        $passengers = $vehicleRequest->number_of_passengers;
        if ($capacity === null || $passengers === null || (int) $passengers <= (int) $capacity) {
            return;
        }

        throw ValidationException::withMessages([
            'vehicle_id' => "This vehicle has {$capacity} seats, but the trip has {$passengers} passengers.",
        ]);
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
            ->when($ignoreTripId, fn (Builder $q) => $q->where('trips.id', '!=', $ignoreTripId))
            ->orderBy('trips.id');
    }

    /**
     * Maintenance and admin-set periods block resources. Inclusive requests can reuse resources;
     * exclusive requests can join an exclusive assignment only while vehicle seats remain.
     *
     * @return array{
     *     unavailable: array{vehicles: array<int,string>, drivers: array<int,string>},
     *     shared_trips: array{vehicles:array<int,array<string,mixed>>,drivers:array<int,array<string,mixed>>},
     *     available_notes: array{vehicles:array<int,string>,drivers:array<int,string>},
     *     allocation_counts: array{vehicles:array<int,int>,drivers:array<int,int>},
     *     active_trips: array{vehicles:array<int,array<string,mixed>>,drivers:array<int,array<string,mixed>>}
     * }
     */
    public function availability(
        string $startDate,
        string $endDate,
        ?string $startTime = null,
        ?string $endTime = null,
        ?int $ignoreTripId = null,
        ?string $tripType = null,
        ?string $destination = null,
        ?int $passengerCount = null
    ): array
    {
        $vehicles = [];
        $drivers = [];
        $sharedTrips = ['vehicles' => [], 'drivers' => []];
        $availableNotes = ['vehicles' => [], 'drivers' => []];
        $allocationCounts = ['vehicles' => [], 'drivers' => []];
        $activeTrips = ['vehicles' => [], 'drivers' => []];

        foreach ($this->maintenanceLogsBetweenDates($startDate, $endDate)->get() as $maintenance) {
            $date = $maintenance->maintenance_date->toDateString();
            $vehicles[$maintenance->vehicle_id] = $maintenance->status === 'in_progress'
                ? "Under maintenance in progress on {$date}"
                : "Under maintenance on {$date}";
        }

        foreach (ResourceUnavailability::query()
            ->whereNotNull('vehicle_id')
            ->whereDate('start_date', '<=', $endDate)
            ->whereDate('end_date', '>=', $startDate)
            ->orderBy('start_date')
            ->get() as $period) {
            if (! isset($vehicles[$period->vehicle_id])) {
                $vehicles[$period->vehicle_id] = $this->unavailabilityReason($period);
            }
        }

        foreach (ResourceUnavailability::query()
            ->whereNotNull('driver_id')
            ->whereDate('start_date', '<=', $endDate)
            ->whereDate('end_date', '>=', $startDate)
            ->orderBy('start_date')
            ->get() as $period) {
            if (! isset($drivers[$period->driver_id])) {
                $drivers[$period->driver_id] = $this->unavailabilityReason($period);
            }
        }

        if ($startTime !== null) {
            $trips = $this->busyTrips($startDate, $endDate, $ignoreTripId)
                ->with(['vehicleRequest', 'vehicle', 'driver', 'statusUpdates', 'latestStatusUpdate'])
                ->get();
            $overlappingTrips = $trips->filter(
                fn (Trip $trip) => $this->timeRangesOverlap(
                    $trip,
                    $startDate,
                    $endDate,
                    $startTime,
                    $endTime
                )
            )->values();

            foreach ($overlappingTrips as $trip) {
                $vehicleId = (int) $trip->vehicle_id;
                $driverId = (int) $trip->driver_id;
                $activeDestination = trim((string) ($trip->destination ?? ''));
                $activeTripType = (string) ($trip->vehicleRequest?->trip_type ?? '');
                $tripPassengers = (int) ($trip->vehicleRequest?->number_of_passengers ?? 0);
                $capacity = $trip->vehicle?->capacity;

                $allocationCounts['vehicles'][$vehicleId] = ($allocationCounts['vehicles'][$vehicleId] ?? 0) + 1;
                $allocationCounts['drivers'][$driverId] = ($allocationCounts['drivers'][$driverId] ?? 0) + 1;
                $activeTrips['vehicles'][$vehicleId] ??= [
                    'destination' => $activeDestination,
                    'trip_type' => $activeTripType,
                    'passengers' => $tripPassengers,
                    'capacity' => $capacity,
                    'driver_id' => $driverId,
                    'driver_name' => $trip->driver?->full_name,
                    'trip_id' => (int) $trip->id,
                ];
                $activeTrips['drivers'][$driverId] ??= [
                    'destination' => $activeDestination,
                    'trip_type' => $activeTripType,
                    'passengers' => $tripPassengers,
                    'capacity' => $capacity,
                    'vehicle_id' => $vehicleId,
                    'vehicle_label' => $trip->vehicle
                        ? "{$trip->vehicle->vehicle_model} ({$trip->vehicle->plate_number})"
                        : null,
                    'trip_id' => (int) $trip->id,
                ];
            }

            $reusableForRequest = fn (Trip $trip) => $tripType === 'inclusive'
                || $this->isReusableInclusiveTrip($trip);
            $blockingTrips = $overlappingTrips->reject($reusableForRequest)->values();
            $shareableGroups = [];
            $blockedGroupReasons = [];

            foreach ($overlappingTrips->filter($reusableForRequest) as $trip) {
                $note = 'Available for another inclusive run to ' . ($trip->destination ?: 'the scheduled destination');
                $availableNotes['vehicles'][$trip->vehicle_id] ??= $note;
                $availableNotes['drivers'][$trip->driver_id] ??= $note;
            }

            $exclusiveGroups = $blockingTrips
                ->filter(fn (Trip $trip) => $trip->vehicleRequest?->trip_type === 'exclusive')
                    ->groupBy(fn (Trip $trip) => "{$trip->vehicle_id}:{$trip->driver_id}");

            foreach ($exclusiveGroups as $key => $group) {
                $first = $group->first();
                $vehicleId = (int) $first->vehicle_id;
                $driverId = (int) $first->driver_id;
                $tripIds = $group->pluck('id')->all();
                $hasOtherConflict = $blockingTrips->contains(function (Trip $trip) use ($tripIds, $vehicleId, $driverId) {
                    if (in_array((int) $trip->id, $tripIds, true)) {
                        return false;
                    }

                    return (int) $trip->vehicle_id === $vehicleId
                        || (int) $trip->driver_id === $driverId;
                });

                if ($hasOtherConflict || isset($vehicles[$vehicleId]) || isset($drivers[$driverId])) {
                    $otherTrip = $blockingTrips->first(function (Trip $trip) use ($tripIds, $vehicleId, $driverId) {
                        return ! in_array((int) $trip->id, $tripIds, true)
                            && ((int) $trip->vehicle_id === $vehicleId || (int) $trip->driver_id === $driverId);
                    });
                    $otherDestination = trim((string) ($otherTrip?->destination ?? ''));
                    $blockedGroupReasons[$key] = $otherDestination !== ''
                        ? "Vehicle/driver is committed to another trip to {$otherDestination}."
                        : 'Vehicle/driver conflicts with another active trip.';
                    continue;
                }

                if ($tripType !== 'exclusive' || $passengerCount === null) {
                    $groupDestination = trim((string) ($first->destination ?? '')) ?: 'the scheduled destination';
                    $blockedGroupReasons[$key] = "Only exclusive requests can join the trip to {$groupDestination}.";
                    continue;
                }

                $capacity = $first->vehicle?->capacity;
                if ($capacity === null || (int) $capacity <= 0) {
                    $blockedGroupReasons[$key] = 'Vehicle capacity is not recorded, so available seats cannot be verified.';
                    continue;
                }

                $occupiedSeats = (int) $group->sum(
                    fn (Trip $trip) => (int) ($trip->vehicleRequest?->number_of_passengers ?? 0)
                );
                $remainingSeats = max(0, (int) $capacity - $occupiedSeats);
                $groupDestination = trim((string) ($first->destination ?? '')) ?: 'the scheduled destination';
                $activeTrips['vehicles'][$vehicleId]['passengers'] = $occupiedSeats;
                $activeTrips['vehicles'][$vehicleId]['capacity'] = (int) $capacity;
                $activeTrips['vehicles'][$vehicleId]['driver_id'] = $driverId;
                $activeTrips['vehicles'][$vehicleId]['driver_name'] = $first->driver?->full_name;
                $activeTrips['vehicles'][$vehicleId]['destination'] = $groupDestination;
                $activeTrips['vehicles'][$vehicleId]['trip_type'] = 'exclusive';
                $activeTrips['drivers'][$driverId]['passengers'] = $occupiedSeats;
                $activeTrips['drivers'][$driverId]['capacity'] = (int) $capacity;
                $activeTrips['drivers'][$driverId]['destination'] = $groupDestination;
                $activeTrips['drivers'][$driverId]['trip_type'] = 'exclusive';
                $activeTrips['drivers'][$driverId]['vehicle_label'] = $first->vehicle
                    ? "{$first->vehicle->vehicle_model} ({$first->vehicle->plate_number})"
                    : null;
                if ($remainingSeats < $passengerCount) {
                    $blockedGroupReasons[$key] = $remainingSeats === 0
                        ? "Full for the exclusive trip to {$groupDestination}: {$occupiedSeats}/{$capacity} seats occupied."
                        : "Only {$remainingSeats} seat(s) remain for the exclusive trip to {$groupDestination}.";
                    continue;
                }

                $sharedTrips['vehicles'][$vehicleId] = [
                    'trip_id' => (int) $first->id,
                    'driver_id' => $driverId,
                    'remaining_seats' => $remainingSeats,
                    'occupied_seats' => $occupiedSeats,
                    'capacity' => (int) $capacity,
                    'destination' => $groupDestination,
                    'trip_type' => 'exclusive',
                    'allocation_count' => $group->count(),
                    'driver_name' => $first->driver?->full_name,
                    'vehicle_label' => $first->vehicle
                        ? "{$first->vehicle->vehicle_model} ({$first->vehicle->plate_number})"
                        : null,
                ];
                $sharedTrips['drivers'][$driverId] = [
                    'trip_id' => (int) $first->id,
                    'vehicle_id' => $vehicleId,
                    'remaining_seats' => $remainingSeats,
                    'occupied_seats' => $occupiedSeats,
                    'capacity' => (int) $capacity,
                    'destination' => $groupDestination,
                    'trip_type' => 'exclusive',
                    'allocation_count' => $group->count(),
                    'vehicle_label' => $first->vehicle
                        ? "{$first->vehicle->vehicle_model} ({$first->vehicle->plate_number})"
                        : null,
                ];
                $shareableGroups[$key] = true;
            }

            foreach ($overlappingTrips as $trip) {
                if ($reusableForRequest($trip)) {
                    continue;
                }

                $key = "{$trip->vehicle_id}:{$trip->driver_id}";
                if (isset($shareableGroups[$key])) {
                    continue;
                }

                $reason = $blockedGroupReasons[$key]
                    ?? "The active trip to {$trip->destination} does not allow this assignment.";
                if (! isset($vehicles[$trip->vehicle_id])) {
                    $vehicles[$trip->vehicle_id] = $reason;
                }
                if (! isset($drivers[$trip->driver_id])) {
                    $drivers[$trip->driver_id] = $reason;
                }
            }
        }

        return [
            'unavailable' => ['vehicles' => $vehicles, 'drivers' => $drivers],
            'shared_trips' => $sharedTrips,
            'available_notes' => $availableNotes,
            'allocation_counts' => $allocationCounts,
            'active_trips' => $activeTrips,
        ];
    }

    private function assertNoOverlappingAssignments(
        VehicleRequest $vehicleRequest,
        Vehicle $vehicle,
        Driver $driver,
        string $startDate,
        string $endDate,
        string $startTime,
        ?string $endTime,
        ?int $ignoreTripId
    ): void {
        if ($vehicleRequest->trip_type === 'inclusive') {
            return;
        }

        $trips = $this->busyTrips($startDate, $endDate, $ignoreTripId)
            ->with(['vehicleRequest', 'statusUpdates', 'latestStatusUpdate'])
            ->get();

        $errors = [];
        $sharedTrips = collect();
        foreach ($trips as $trip) {
            if (! $this->timeRangesOverlap($trip, $startDate, $endDate, $startTime, $endTime)) {
                continue;
            }

            if ($this->isReusableInclusiveTrip($trip)) {
                continue;
            }

            $canJoinExclusiveTrip = (int) $trip->vehicle_id === (int) $vehicle->id
                && (int) $trip->driver_id === (int) $driver->id
                && $trip->vehicleRequest?->trip_type === 'exclusive'
                && $vehicleRequest->trip_type === 'exclusive';

            if ($canJoinExclusiveTrip) {
                $sharedTrips->push($trip);
                continue;
            }

            if ((int) $trip->vehicle_id === (int) $vehicle->id) {
                $errors['vehicle_id'] = "This vehicle conflicts with another active trip assignment (#{$trip->id}).";
            }
            if ((int) $trip->driver_id === (int) $driver->id) {
                $errors['driver_id'] = "This driver conflicts with another active trip assignment (#{$trip->id}).";
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        if ($sharedTrips->isNotEmpty()) {
            $capacity = $vehicle->capacity;
            if ($capacity === null) {
                throw ValidationException::withMessages([
                    'vehicle_id' => 'Vehicle capacity is not recorded, so this trip cannot accept additional passengers.',
                ]);
            }

            $occupiedSeats = (int) $sharedTrips->sum(
                fn (Trip $trip) => (int) ($trip->vehicleRequest?->number_of_passengers ?? 0)
            );
            $remainingSeats = max(0, (int) $capacity - $occupiedSeats);
            $passengers = (int) $vehicleRequest->number_of_passengers;
            if ($remainingSeats < $passengers) {
                $message = $remainingSeats === 0
                    ? "The exclusive trip is full: {$occupiedSeats}/{$capacity} seats occupied."
                    : "Only {$remainingSeats} seat(s) remain on the exclusive trip.";
                throw ValidationException::withMessages([
                    'vehicle_id' => $message,
                ]);
            }
        }
    }

    private function isReusableInclusiveTrip(Trip $trip): bool
    {
        return $trip->vehicleRequest?->trip_type === 'inclusive';
    }

    private function timeRangesOverlap(
        Trip $existingTrip,
        string $requestedStartDate,
        string $requestedEndDate,
        string $requestedStartTime,
        ?string $requestedEndTime
    ): bool {
        $existingStartDate = Carbon::parse($existingTrip->trip_date)->toDateString();
        $existingEndDate = $existingTrip->vehicleRequest?->trip_end_date?->toDateString() ?? $existingStartDate;
        $existingStartTime = substr((string) ($existingTrip->departure_time ?: '00:00:00'), 0, 8);
        $existingEndTime = substr((string) ($existingTrip->estimated_return_time ?: '23:59:59'), 0, 8);

        $existingStart = Carbon::parse("{$existingStartDate} {$existingStartTime}");
        $existingEnd = Carbon::parse("{$existingEndDate} {$existingEndTime}");
        $requestedStart = Carbon::parse("{$requestedStartDate} {$requestedStartTime}");
        $requestedEnd = Carbon::parse("{$requestedEndDate} " . ($requestedEndTime ?: '23:59:59'));

        $overlaps = fn (Carbon $start, Carbon $end) => $start->lt($requestedEnd) && $end->gt($requestedStart);

        $backAt = $existingTrip->backOnCampusAt();
        $pickupAt = $existingTrip->freeUntil();
        if ($backAt && $pickupAt && $pickupAt->gt($backAt)) {
            return $overlaps($existingStart, Carbon::parse($backAt))
                || $overlaps(Carbon::parse($pickupAt), $existingEnd);
        }

        return $overlaps($existingStart, $existingEnd);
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
        // A trip cancelled for a date change does not count; it is reused when the request is allocated again.
        $existing = Trip::where('vehicle_request_id', $vehicleRequest->id)
            ->where('trip_status', '!=', 'cancelled')
            ->first();

        if ($existing && $existing->id !== $ignoreTripId) {
            throw ValidationException::withMessages([
                'vehicle_request_id' => 'This request already has a trip allocated (trip #' . $existing->id . ').',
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
            ->where(function (Builder $query) use ($startDate, $endDate) {
                $query->where('status', 'in_progress')
                    ->orWhereBetween('maintenance_date', [$startDate, $endDate]);
            });
    }

    private function assertNoManualUnavailability(
        string $resourceColumn,
        int $resourceId,
        string $startDate,
        string $endDate
    ): void {
        $period = ResourceUnavailability::query()
            ->where($resourceColumn, $resourceId)
            ->whereDate('start_date', '<=', $endDate)
            ->whereDate('end_date', '>=', $startDate)
            ->orderBy('start_date')
            ->first();

        if ($period) {
            throw ValidationException::withMessages([
                $resourceColumn === 'vehicle_id' ? 'vehicle_id' : 'driver_id' =>
                    "This resource is marked unavailable from {$period->start_date->toDateString()} through {$period->end_date->toDateString()}: {$period->reason}",
            ]);
        }
    }

    private function unavailabilityReason(ResourceUnavailability $period): string
    {
        return "Admin-set period from {$period->start_date->toDateString()} through {$period->end_date->toDateString()}: {$period->reason}";
    }

}