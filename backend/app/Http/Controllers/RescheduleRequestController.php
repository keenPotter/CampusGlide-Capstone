<?php

namespace App\Http\Controllers;

use App\Http\Resources\RescheduleRequestResource;
use App\Models\Allocation;
use App\Models\Driver;
use App\Models\RescheduleRequest;
use App\Models\Vehicle;
use App\Services\AllocationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Date Change Requests.
 *  - Faculty ask for a change (POST allocations/{id}/trip-modification-requests). The trip is
 *    released and the vehicle request goes back to pending with the new details.
 *  - An Admin approves (re-assigns a vehicle and driver) or disapproves it.
 *    Undecided requests expire after the day before the requested new date.
 *  - An Admin can also move a trip's date directly with a reason.
 */
class RescheduleRequestController extends Controller
{
    private const WITH = [
        'trip.allocation',
        'trip.vehicle',
        'trip.driver',
        'trip.vehicleRequest',
        'requester',
        'handler',
    ];

    public function __construct(protected AllocationService $allocations)
    {
    }

    /**
     * GET /api/reschedule-requests
     * Administrators see all. Faculty see only their own. Optional: ?status=pending
     */
    public function index(Request $request)
    {
        $user = $request->user();
        // Requests past their decision deadline show as expired, even between scheduler runs.
        $this->allocations->expireOverdueDateChangeRequests();
        $query = RescheduleRequest::with(self::WITH);

        if ($user->hasRole('faculty')) {
            $query->whereHas('trip.vehicleRequest', fn ($q) => $q->where('requester_id', $user->id));
        }

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        $query->orderByDesc('created_at')->orderByDesc('id');

        return RescheduleRequestResource::collection($query->limit(100)->get());
    }

    /**
     * POST /api/allocations/{allocation}/reschedule-requests
     * Faculty only (route middleware).
     */
    public function store(Request $request, Allocation $allocation)
    {
        $user = $request->user();

        $allocation->loadMissing('trip.vehicleRequest');
        $trip = $allocation->trip;

        abort_unless(
            (int) $trip?->vehicleRequest?->requester_id === (int) $user->id,
            403,
            'You may only request date changes for your own trips.'
        );

        $validated = $request->validate([
            'new_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'time' => ['nullable', 'date_format:H:i'],
            'passengers' => ['nullable', 'integer', 'min:1'],
            'new_departure_time' => ['nullable', 'date_format:H:i'],
            'new_estimated_return_time' => ['nullable', 'date_format:H:i'],
            'new_destination' => ['nullable', 'string', 'max:255'],
            'new_purpose' => ['nullable', 'string', 'max:255'],
            'new_number_of_passengers' => ['nullable', 'integer', 'min:1'],
            'new_passengers' => ['nullable', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        abort_unless(
            $trip->trip_status === 'scheduled',
            422,
            "A {$trip->trip_status} trip can no longer be modified."
        );

        $new = array_filter([
            'trip_date' => $validated['new_date'] ?? $validated['date'] ?? null,
            'departure_time' => $validated['new_departure_time'] ?? $validated['time'] ?? null,
            'destination' => $validated['new_destination'] ?? null,
            'purpose' => $validated['new_purpose'] ?? null,
            'number_of_passengers' => $validated['new_number_of_passengers']
                ?? $validated['new_passengers']
                ?? $validated['passengers']
                ?? null,
        ], fn ($value) => $value !== null);

        if (array_key_exists('new_estimated_return_time', $validated)) {
            $new['estimated_return_time'] = $validated['new_estimated_return_time'];
        }

        $rescheduleRequest = $this->allocations->submitDateChange(
            $trip->vehicleRequest,
            $trip,
            $user,
            $new,
            $validated['reason']
        );

        return (new RescheduleRequestResource($rescheduleRequest->load(self::WITH)))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * POST /api/reschedule-requests/{rescheduleRequest}/approve
     * Approves the request again with the new details and assigns a vehicle and driver.
     * Without a vehicle_id / driver_id, the trip's previous vehicle and driver are tried.
     */
    public function approve(Request $request, RescheduleRequest $rescheduleRequest)
    {
        $validated = $request->validate([
            'vehicle_id' => ['nullable', 'integer', 'exists:vehicles,id'],
            'driver_id' => ['nullable', 'integer', 'exists:drivers,id'],
            'admin_reason' => ['nullable', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($request, $rescheduleRequest, $validated) {
            $rescheduleRequest = RescheduleRequest::whereKey($rescheduleRequest->id)
                ->lockForUpdate()
                ->firstOrFail();
            $this->assertPending($rescheduleRequest);

            $trip = $rescheduleRequest->trip()->lockForUpdate()->first();
            $vehicleRequest = $trip->vehicleRequest()->lockForUpdate()->first();

            if ($vehicleRequest->status !== 'pending') {
                throw ValidationException::withMessages([
                    'vehicle_request_id' => "This request is already {$vehicleRequest->status}.",
                ]);
            }

            $this->allocations->allocateRequest(
                $vehicleRequest,
                Vehicle::findOrFail($validated['vehicle_id'] ?? $trip->vehicle_id),
                Driver::findOrFail($validated['driver_id'] ?? $trip->driver_id),
                (int) $request->user()->id,
                null,
                true,
                $request->input('admin_reason')
            );
        });

        return new RescheduleRequestResource($rescheduleRequest->fresh()->load(self::WITH));
    }

    /**
     * POST /api/reschedule-requests/{rescheduleRequest}/disapprove
     * The request is disapproved; its trip stays cancelled. The reason is required,
     * and the faculty member can see it.
     */
    public function disapprove(Request $request, RescheduleRequest $rescheduleRequest)
    {
        $this->assertPending($rescheduleRequest);

        $validated = $request->validate([
            'admin_reason' => ['required', 'string', 'max:500'],
        ]);

        $this->allocations->disapproveDateChange(
            $rescheduleRequest->trip->vehicleRequest,
            (int) $request->user()->id,
            $validated['admin_reason']
        );

        return new RescheduleRequestResource($rescheduleRequest->fresh()->load(self::WITH));
    }

    /**
     * POST /api/allocations/{allocation}/reschedule
     * Administrator reassigns the date directly. A reason is required.
     */
    public function reschedule(Request $request, Allocation $allocation)
    {
        $validated = $request->validate([
            'new_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $trip = $allocation->trip;
        $oldDate = $this->allocations->moveTrip($trip, $validated['new_date']);

        $rescheduleRequest = RescheduleRequest::create([
            'trip_id' => $trip->id,
            'requested_by' => $request->user()->id,
            'old_date' => $oldDate,
            'new_date' => $validated['new_date'],
            'reason' => $validated['reason'],
            'status' => 'approved',
            'handled_by' => $request->user()->id,
            'handled_at' => now(),
        ]);

        return (new RescheduleRequestResource($rescheduleRequest->load(self::WITH)))
            ->response()
            ->setStatusCode(201);
    }

    private function assertPending(RescheduleRequest $rescheduleRequest): void
    {
        // A request past its decision deadline expires instead of being decided late.
        if ($rescheduleRequest->status === 'pending' && $rescheduleRequest->isPastDecisionDeadline()) {
            $this->allocations->expireOverdueDateChangeRequests();
            $rescheduleRequest->refresh();
        }

        abort_unless($rescheduleRequest->status === 'pending', 422, "This request is already {$rescheduleRequest->status}.");
    }
}
