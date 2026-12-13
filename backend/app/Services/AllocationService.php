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
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Rules checked before a vehicle and driver are assigned to a trip:
 *  - Vehicle maintenance blocks the vehicle for the full maintenance date.
 *  - Seats: the request's passengers must fit in the vehicle's capacity.
 *  - Time overlap: a vehicle or driver cannot be on two active trips at the same time.
 *    Trips are compared by their full interval (start date/time to end date/time), so two
 *    trips on the same day are allowed when their times do not overlap, and a multi-day
 *    trip blocks every day it covers.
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
        ?string $decisionNote = null
    ): Allocation {
        return DB::transaction(function () use ($vehicleRequest, $vehicle, $driver, $allocatedBy, $notes, $approvePending, $decisionNote) {
            $this->assertAssignable($vehicleRequest, $vehicle, $driver, null, null, $approvePending);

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
                'departure_time' => $vehicleRequest->departure_time,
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

            $allocation = Allocation::updateOrCreate(
                ['trip_id' => $trip->id],
                [
                    'allocated_by' => $allocatedBy,
                    'allocation_date' => now(),
                    'notes' => $notes,
                ]
            );

            // Whether the vehicle and driver are busy is read from their active trips; nothing else is stored.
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

            // Riders lose this ride; their requests stay approved and wait for a vehicle again.
            $trip->riders()->delete();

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

        $this->assertNoConflicts(
            (int) $trip->vehicle_id,
            (int) $trip->driver_id,
            $startDate,
            $endDate,
            $trip->id,
            substr((string) $trip->departure_time, 0, 5),
            $trip->estimated_return_time ? substr((string) $trip->estimated_return_time, 0, 5) : null
        );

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
        // A shared trip must also seat its riders on the fuller leg.
        $passengers = $currentTrip
            ? max($currentTrip->seatLoads())
            : (int) $vehicleRequest->number_of_passengers;
        $this->assertFitsCapacity($vehicle, $passengers);

        // Conflicts are reported together (vehicle and driver) so the conflict window lists them all.
        $this->assertNoConflicts(
            (int) $vehicle->id,
            (int) $driver->id,
            $startDate,
            $endDate,
            $ignoreTripId,
            substr((string) $vehicleRequest->departure_time, 0, 5),
            $vehicleRequest->estimated_return_time
                ? substr((string) $vehicleRequest->estimated_return_time, 0, 5)
                : null
        );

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
     * Vehicles and drivers that cannot be assigned for the given dates and times, with the reason,
     * plus every active trip on those dates (shown as a notice in the dropdowns).
     *
     * A trip whose time overlaps the requested times makes its vehicle and driver unavailable.
     * Without times, any trip on the same dates does.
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
        ?int $ignoreTripId = null,
        ?string $startTime = null,
        ?string $endTime = null
    ): array
    {
        $vehicles = [];
        $drivers = [];
        $scheduledTrips = ['vehicles' => [], 'drivers' => []];

        $mark = function (array &$list, int $id, Trip $trip) {
            $inProgress = $trip->trip_status === 'in_progress';

            // An in-progress trip is the stronger reason, so it replaces a "scheduled" one.
            if (! isset($list[$id]) || $inProgress) {
                $list[$id] = $inProgress ? 'On a trip (in progress) at this time' : 'Has a scheduled trip at this time';
            }
        };

        foreach ($this->busyTrips($startDate, $endDate, $ignoreTripId)
            ->with(['vehicleRequest', 'latestStatusUpdate', 'statusUpdates'])
            ->get() as $trip) {
            $overlaps = ! ($startTime && $endTime)
                || $this->timeRangesOverlap($trip, $startDate, $endDate, $startTime, $endTime);

            if ($overlaps) {
                $mark($vehicles, (int) $trip->vehicle_id, $trip);
                $mark($drivers, (int) $trip->driver_id, $trip);
            }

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
            'unavailable' => ['vehicles' => $vehicles, 'drivers' => $drivers],
            'scheduled_trips' => $scheduledTrips,
        ];
    }

    /**
     * Compares two complete trip intervals. Back-to-back trips are allowed when one
     * returns at exactly the time the next one departs.
     * A trip with no estimated return time is treated as lasting until the end of its last day.
     */
    protected function timeRangesOverlap(
        Trip $existingTrip,
        string $requestedStartDate,
        string $requestedEndDate,
        string $requestedStartTime,
        ?string $requestedEndTime
    ): bool {
        $existingStartDate = Carbon::parse($existingTrip->trip_date)->toDateString();
        $existingEndDate = $existingTrip->vehicleRequest?->trip_end_date?->toDateString() ?? $existingStartDate;
        $existingStartTime = substr((string) $existingTrip->departure_time, 0, 5);
        $existingEndTime = substr((string) ($existingTrip->estimated_return_time ?: '23:59:59'), 0, 8);

        $existingStart = Carbon::parse("{$existingStartDate} {$existingStartTime}");
        $existingEnd = Carbon::parse("{$existingEndDate} {$existingEndTime}");
        $requestedStart = Carbon::parse("{$requestedStartDate} {$requestedStartTime}");
        $requestedEnd = Carbon::parse("{$requestedEndDate} " . ($requestedEndTime ?: '23:59:59'));

        $overlaps = fn (Carbon $start, Carbon $end) => $start->lt($requestedEnd) && $end->gt($requestedStart);

        // The driver reported being back on campus mid-trip: the vehicle and driver are
        // free from that moment until the planned pickup.
        $backAt = $existingTrip->backOnCampusAt();
        $pickupAt = $existingTrip->freeUntil();
        if ($backAt && $pickupAt && $pickupAt->gt($backAt)) {
            return $overlaps($existingStart, Carbon::parse($backAt))
                || $overlaps(Carbon::parse($pickupAt), $existingEnd);
        }

        return $overlaps($existingStart, $existingEnd);
    }

    /**
     * The request's passengers must fit in the vehicle. A vehicle without a recorded capacity is not checked.
     */
    protected function assertFitsCapacity(Vehicle $vehicle, int $passengers): void
    {
        if ($vehicle->capacity && $passengers > (int) $vehicle->capacity) {
            throw ValidationException::withMessages([
                'vehicle_id' => "This vehicle seats {$vehicle->capacity} passengers, but the trip has {$passengers}. Choose a larger vehicle.",
            ]);
        }
    }

    /**
     * Checks the vehicle AND the driver together and reports every conflict in one 422 response.
     * Candidate trips are first selected by overlapping dates, then filtered by exact start/end times.
     *
     * The response has:
     *  - "conflicts": the full list (one entry for each conflicting trip and subject)
     *  - "conflict": the first entry, kept for code that reads a single conflict
     */
    protected function assertNoConflicts(
        int $vehicleId,
        int $driverId,
        string $startDate,
        string $endDate,
        ?int $ignoreTripId,
        ?string $startTime = null,
        ?string $endTime = null
    ): void {
        $conflicts = [];

        foreach (['vehicle_id' => $vehicleId, 'driver_id' => $driverId] as $column => $id) {
            $trips = $this->busyTrips($startDate, $endDate, $ignoreTripId)
                ->where("trips.{$column}", $id)
                ->with(['vehicle', 'driver', 'vehicleRequest', 'latestStatusUpdate', 'statusUpdates'])
                ->get();

            if ($startTime) {
                $trips = $trips->filter(fn (Trip $trip) => $this->timeRangesOverlap(
                    $trip, $startDate, $endDate, $startTime, $endTime
                ));
            }

            foreach ($trips as $trip) {
                $conflicts[] = $this->conflictDetails($column, $id, $trip);
            }
        }

        if (! $conflicts) {
            return;
        }

        $errors = [];
        foreach ($conflicts as $conflict) {
            $field = $conflict['type'] === 'vehicle' ? 'vehicle_id' : 'driver_id';
            $errors[$field][] = $conflict['message'];
        }

        // 422 with "conflicts" details for the conflict window of the frontend.
        throw new HttpResponseException(response()->json([
            'message' => implode(' ', array_column($conflicts, 'message')),
            'errors' => $errors,
            'conflict' => $conflicts[0],
            'conflicts' => $conflicts,
        ], 422));
    }

    /**
     * Details of one conflict, for the conflict window.
     *
     * @param  string  $column  'driver_id' or 'vehicle_id'
     * @param  Trip  $conflict  the trip that is already using the vehicle or driver
     */
    protected function conflictDetails(string $column, int $id, Trip $conflict): array
    {
        $conflict->loadMissing(['vehicle', 'driver', 'vehicleRequest']);

        $isVehicle = $column === 'vehicle_id';
        $vehicleLabel = $conflict->vehicle
            ? trim("{$conflict->vehicle->vehicle_model} ({$conflict->vehicle->plate_number})")
            : null;
        $driverLabel = $conflict->driver?->full_name;

        // The subject is the one being assigned, which is also the one already on the conflicting trip.
        $subjectName = $isVehicle ? ($vehicleLabel ?? 'Vehicle') : ($driverLabel ?: "Driver #{$id}");

        $startDate = Carbon::parse($conflict->trip_date)->toDateString();
        $endDate = Carbon::parse($conflict->vehicleRequest?->trip_end_date ?? $conflict->trip_date)->toDateString();

        $when = $endDate === $startDate
            ? Carbon::parse($startDate)->format('F j, Y')
            : Carbon::parse($startDate)->format('F j, Y') . ' to ' . Carbon::parse($endDate)->format('F j, Y');

        $message = "{$subjectName} is already scheduled on {$when} at {$conflict->departure_time}"
            . ($conflict->estimated_return_time ? " – {$conflict->estimated_return_time}" : '') . '.';

        return [
            'type' => $isVehicle ? 'vehicle' : 'driver',
            'subject' => $subjectName,
            'trip_id' => $conflict->id,
            'date' => $startDate,
            'end_date' => $endDate,
            'start' => $conflict->departure_time,
            'end' => $conflict->estimated_return_time,
            'destination' => $conflict->destination,
            'driver' => $driverLabel,
            'vehicle' => $vehicleLabel,
            'message' => $message,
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
        // A trip cancelled for a date change does not count; it is reused when the request is allocated again.
        $existing = Trip::where('vehicle_request_id', $vehicleRequest->id)
            ->where('trip_status', '!=', 'cancelled')
            ->first();

        if ($existing && $existing->id !== $ignoreTripId) {
            throw ValidationException::withMessages([
                'vehicle_request_id' => 'This request already has a trip allocated (trip #' . $existing->id . ').',
            ]);
        }

        $ride = \App\Models\TripRider::where('vehicle_request_id', $vehicleRequest->id)->first();
        if ($ride) {
            throw ValidationException::withMessages([
                'vehicle_request_id' => 'This request is riding along on shared trip #' . $ride->trip_id . '. Remove it from that trip first.',
            ]);
        }
    }

    protected function assertVehicleReady(Vehicle $vehicle): void
    {
        // Other trips are checked by time (assertNoConflicts) and maintenance by date.
        if (! $vehicle->is_active || $vehicle->status !== 'available') {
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
        // The driver's Driver account must be active.
        if (! $driver->is_active) {
            throw ValidationException::withMessages([
                'driver_id' => 'This driver\'s account is inactive, so they cannot be assigned.',
            ]);
        }

        // Set by hand (for example on leave). Other trips are checked by time (assertNoConflicts).
        if (! $driver->is_available) {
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