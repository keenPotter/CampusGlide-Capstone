<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreAllocationRequest;
use App\Http\Requests\UpdateAllocationRequest;
use App\Http\Resources\AllocationResource;
use App\Models\Allocation;
use App\Models\Driver;
use App\Models\RescheduleRequest;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleRequest;
use App\Services\AllocationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AllocationController extends Controller
{
    private const WITH = [
        'trip.vehicleRequest.requester',
        'trip.vehicle',
        'trip.driver',
        'trip.latestStatusUpdate',
        'trip.statusUpdates',
        'allocatedBy',
    ];

    public function __construct(protected AllocationService $allocations)
    {
    }

    /**
     * GET /api/allocations
     * Administrators see everything. Faculty see only their own requests.
     * Query params: ?status=scheduled, ?per_page= (max 100, so the frontend stats are complete)
     *
     * Trips that already passed their return time are marked completed first,
     * so the list always shows the right status when the page loads or is refreshed.
     */
    public function index(Request $request)
    {
        $request->validate([
            'status' => ['nullable', 'in:scheduled,in_progress,completed'],
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $this->allocations->completeFinishedTrips();

        $user = $request->user();

        $query = Allocation::with(self::WITH);

        if ($user->hasRole('faculty')) {
            $query->whereHas('trip.vehicleRequest', fn ($q) => $q->where('requester_id', $user->id));
        }

        if ($status = $request->query('status')) {
            $query->whereHas('trip', fn ($q) => $q->where('trip_status', $status));
        }

        if ($request->filled('search')) {
            $pattern = '%' . trim($request->query('search')) . '%';
            $query->where(function ($searchQuery) use ($pattern) {
                $searchQuery
                    ->whereHas('trip', fn ($tripQuery) => $tripQuery->matchingDestinationOrPurpose($pattern))
                    ->orWhereHas('trip.vehicle', function ($vehicleQuery) use ($pattern) {
                        $vehicleQuery->where('vehicle_model', 'like', $pattern)
                            ->orWhere('plate_number', 'like', $pattern);
                    })
                    ->orWhereHas('trip.driver', fn ($driverQuery) => $driverQuery->matching($pattern))
                    ->orWhereHas('trip.vehicleRequest.requester', function ($requesterQuery) use ($pattern) {
                        $requesterQuery->where('first_name', 'like', $pattern)
                            ->orWhere('last_name', 'like', $pattern)
                            ->orWhere('username', 'like', $pattern);
                    })
                    ->orWhereHas('trip.vehicleRequest', function ($vehicleRequestQuery) use ($pattern) {
                        $vehicleRequestQuery->where('requester_name', 'like', $pattern)
                            ->orWhere('requester_department', 'like', $pattern)
                            ->orWhere('requester_contact', 'like', $pattern);
                    });
            });
        }

        $perPage = min(max((int) $request->query('per_page', 20), 1), 100);

        return AllocationResource::collection(
            $query
                ->orderByDesc('allocations.created_at')
                ->orderByDesc('allocations.id')
                ->paginate($perPage)
        );
    }

    /**
     * GET /api/allocations/{allocation}
     */
    public function show(Request $request, Allocation $allocation)
    {
        $user = $request->user();
        $allocation->load(self::WITH);

        if (
            $user->hasRole('faculty')
            && (int) $allocation->trip?->vehicleRequest?->requester_id !== (int) $user->id
        ) {
            abort(403, 'You may only view the trips of your own requests.');
        }

        return new AllocationResource($allocation);
    }

    /**
     * GET /api/allocation-options
     * Fills the allocation page's vehicle and driver choices (route middleware).
     * - vehicles and drivers: every fleet vehicle and driver profile
     * - active maintenance and admin-set unavailable periods block the selected dates
     * - inclusive requests may reuse resources despite overlapping trips
     * - exclusive requests may share an assignment until vehicle capacity is reached
     *
     * Query params (all optional):
     *   ?start_date=YYYY-MM-DD&end_date=YYYY-MM-DD  the dates to check (default: today)
     *   ?start_time=HH:MM&end_time=HH:MM            trip times for checking overlapping assignments
     *   ?ignore_trip_id=5                            the trip being reassigned, so it does not block itself
     *   ?trip_type=exclusive&destination=...&passengers=2  context for matching an exclusive trip
     */
    public function options(Request $request): JsonResponse
    {
        $request->validate(['skip_completion' => ['sometimes', 'boolean']]);
        if (! $request->boolean('skip_completion')) {
            $this->allocations->completeFinishedTrips();
        }

        $start = $request->query('start_date') ?: now()->toDateString();
        $end = $request->query('end_date') ?: $start;
        $endTimeRules = ['nullable', 'date_format:H:i'];
        if ($end === $start && $request->filled('start_time')) {
            $endTimeRules[] = 'after:start_time';
        }
        $request->validate([
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'start_time' => ['nullable', 'date_format:H:i'],
            'end_time' => $endTimeRules,
            'ignore_trip_id' => ['nullable', 'integer'],
            'trip_type' => ['nullable', 'in:inclusive,exclusive'],
            'destination' => ['nullable', 'string', 'max:255'],
            'passengers' => ['nullable', 'integer', 'min:1'],
        ]);

        $availability = $this->allocations->availability(
            $start,
            $end,
            $request->filled('start_time') ? (string) $request->query('start_time') : null,
            $request->filled('end_time') ? (string) $request->query('end_time') : null,
            $request->filled('ignore_trip_id') ? (int) $request->query('ignore_trip_id') : null,
            $request->query('trip_type'),
            $request->query('destination'),
            $request->filled('passengers') ? (int) $request->query('passengers') : null
        );
        $unavailable = $availability['unavailable'];
        $sharedTrips = $availability['shared_trips'];
        $availableNotes = $availability['available_notes'];
        $allocationCounts = $availability['allocation_counts'];
        $activeTrips = $availability['active_trips'];

        $vehicles = Vehicle::query()
            ->orderBy('plate_number')
            ->get()
            ->map(function (Vehicle $v) use ($unavailable, $sharedTrips, $availableNotes, $allocationCounts, $activeTrips) {
                $reason = $unavailable['vehicles'][$v->id] ?? null;

                return [
                    ...AllocationService::vehicleOption(
                        $v,
                        $reason,
                        $sharedTrips['vehicles'][$v->id] ?? null,
                        $availableNotes['vehicles'][$v->id] ?? null
                    ),
                    'allocation_count' => $allocationCounts['vehicles'][$v->id] ?? 0,
                    'active_trip' => $activeTrips['vehicles'][$v->id] ?? null,
                ];
            })
            ->values();

        // Inclusive trips may be reused; exclusive trips require remaining vehicle capacity.
        $drivers = Driver::query()
            ->with('user')
            ->orderByName()
            ->get()
            ->map(function (Driver $d) use ($unavailable, $sharedTrips, $availableNotes, $allocationCounts, $activeTrips) {
                return [
                    ...AllocationService::driverOption(
                        $d,
                        $unavailable['drivers'][$d->id] ?? null,
                        $sharedTrips['drivers'][$d->id] ?? null,
                        $availableNotes['drivers'][$d->id] ?? null
                    ),
                    'allocation_count' => $allocationCounts['drivers'][$d->id] ?? 0,
                    'active_trip' => $activeTrips['drivers'][$d->id] ?? null,
                ];
            })
            ->values();

        return response()->json(compact('vehicles', 'drivers'));
    }

    /**
     * POST /api/allocations
     * Creates the trip and the allocation record together.
     *
     * With approve_request = true, a PENDING request is approved in the same step.
     * The approval and the assignment are saved together, so a request is never
     * approved without a vehicle and driver.
     */
    public function store(StoreAllocationRequest $request)
    {
        $vehicleRequest = VehicleRequest::findOrFail($request->vehicle_request_id);
        if (
            $request->user()->hasRole('staff')
            && ($request->boolean('approve_request') || $vehicleRequest->status !== 'approved')
        ) {
            abort(403, 'Staff may allocate only requests already approved by an Admin.');
        }
        $vehicle = Vehicle::findOrFail($request->vehicle_id);
        $driver = Driver::findOrFail($request->driver_id);

        $approving = $request->boolean('approve_request') && $vehicleRequest->status === 'pending';
        $scheduledDepartureTime = $request->input('scheduled_departure_time');
        $adjustmentReason = trim((string) $request->input('departure_time_adjustment_reason', ''));

        if (
            $scheduledDepartureTime !== null
            && ! $request->user()->hasRole('super_admin', 'administrator')
        ) {
            abort(403, 'Only Admins may adjust a departure time during approval.');
        }

        $departureTimeChanged = $scheduledDepartureTime !== null
            && substr((string) $vehicleRequest->departure_time, 0, 5) !== $scheduledDepartureTime;

        if ($departureTimeChanged && ! $approving) {
            throw ValidationException::withMessages([
                'scheduled_departure_time' => 'Departure time can only be adjusted while approving a pending request.',
            ]);
        }

        if (! $departureTimeChanged && $request->filled('departure_time_adjustment_reason')) {
            throw ValidationException::withMessages([
                'departure_time_adjustment_reason' => 'A reason is only needed when the departure time changes.',
            ]);
        }

        if ($departureTimeChanged && $adjustmentReason === '') {
            throw ValidationException::withMessages([
                'departure_time_adjustment_reason' => 'Please provide a reason for changing the departure time.',
            ]);
        }

        if ($departureTimeChanged) {
            $endDate = $vehicleRequest->trip_end_date?->toDateString()
                ?? $vehicleRequest->trip_date?->toDateString();
            $returnTime = substr((string) $vehicleRequest->estimated_return_time, 0, 5);
            if (
                $endDate === $vehicleRequest->trip_date?->toDateString()
                && $returnTime !== ''
                && $scheduledDepartureTime >= $returnTime
            ) {
                throw ValidationException::withMessages([
                    'scheduled_departure_time' => 'Departure time must be before the estimated return time.',
                ]);
            }
        } else {
            $scheduledDepartureTime = null;
            $adjustmentReason = null;
        }

        $allocation = $this->allocations->allocateRequest(
            $vehicleRequest,
            $vehicle,
            $driver,
            (int) $request->user()->id,
            $request->notes,
            $approving,
            null,
            $scheduledDepartureTime,
            $adjustmentReason
        );

        return (new AllocationResource($allocation->load(self::WITH)))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * PUT /api/allocations/{allocation}
     * One call for everything on the Reassign window: vehicle, driver, trip date and trip status.
     * - A new date (new_date) needs a reason, and only a scheduled trip can be moved.
     * - The conflict check uses the new date together with the chosen vehicle and driver.
     * - A completed trip can no longer be changed, because that could free a
     *   vehicle or driver that another trip is already using.
     */
    public function update(UpdateAllocationRequest $request, Allocation $allocation)
    {
        $trip = $allocation->trip;

        $vehicle = $request->filled('vehicle_id') ? Vehicle::findOrFail($request->vehicle_id) : $trip->vehicle;
        $driver = $request->filled('driver_id') ? Driver::findOrFail($request->driver_id) : $trip->driver;

        $vehicleChanged = (int) $vehicle->id !== (int) $trip->vehicle_id;
        $driverChanged = (int) $driver->id !== (int) $trip->driver_id;
        $newStatus = $request->input('status', $trip->trip_status);
        $statusChanged = $newStatus !== $trip->trip_status;
        $wasActive = in_array($trip->trip_status, AllocationService::ACTIVE, true);

        $newDate = $request->input('new_date');
        $dateChanged = $newDate && $newDate !== Carbon::parse($trip->trip_date)->toDateString();

        if ($dateChanged && $trip->vehicleRequest?->status === 'approved') {
            throw ValidationException::withMessages([
                'new_date' => 'Approved trips cannot be updated directly. Submit a Date Change Request.',
            ]);
        }

        if (! $wasActive && ($vehicleChanged || $driverChanged || $statusChanged || $dateChanged)) {
            throw ValidationException::withMessages([
                'status' => "This trip is already {$trip->trip_status} and can no longer be changed. Create a new request instead.",
            ]);
        }

        // Only a scheduled trip can be moved to another date.
        if ($dateChanged && $trip->trip_status !== 'scheduled') {
            throw ValidationException::withMessages([
                'new_date' => "Only scheduled trips can have their date changed (this trip is {$trip->trip_status}).",
            ]);
        }

        DB::transaction(function () use ($request, $allocation, $trip, $vehicle, $driver, $vehicleChanged, $driverChanged, $newStatus, $dateChanged, $newDate, $wasActive) {
            if ($wasActive && ($vehicleChanged || $driverChanged || $dateChanged)) {
                $this->allocations->assertAssignable(
                    $trip->vehicleRequest,
                    $vehicle,
                    $driver,
                    $trip,
                    $dateChanged ? $newDate : null
                );
            }

            Trip::where('id', $trip->id)->update([
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver->id,
                'trip_status' => $newStatus,
            ]);

            $allocation->update([
                'notes' => $request->input('notes', $allocation->notes),
            ]);

            // The new date: move the trip and its request, and keep a record with the reason.
            if ($dateChanged) {
                $oldDate = $this->allocations->shiftTripDate($trip, $newDate);

                // A pending faculty request is no longer needed once the date is changed directly.
                RescheduleRequest::where('trip_id', $trip->id)->where('status', 'pending')->delete();

                RescheduleRequest::create([
                    'trip_id' => $trip->id,
                    'requested_by' => $request->user()->id,
                    'old_date' => $oldDate,
                    'new_date' => $newDate,
                    'reason' => $request->input('reason'),
                    'status' => 'approved',
                    'handled_by' => $request->user()->id,
                    'handled_at' => now(),
                ]);
            }
            // Trip assignments do not change the separate manual availability periods.
        });

        return new AllocationResource($allocation->fresh(self::WITH));
    }

}