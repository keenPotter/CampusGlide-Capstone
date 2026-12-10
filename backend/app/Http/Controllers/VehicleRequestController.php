<?php

namespace App\Http\Controllers;

use App\Http\Requests\EditVehicleRequestRequest;
use App\Http\Requests\StoreOnSiteVehicleRequestRequest;
use App\Http\Requests\StoreVehicleRequestRequest;
use App\Http\Requests\UpdateVehicleRequestStatusRequest;
use App\Models\Allocation;
use App\Http\Resources\VehicleRequestResource;
use App\Models\Driver;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Models\VehicleRequest;
use App\Models\RescheduleRequest;
use App\Services\AllocationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class VehicleRequestController extends Controller
{
    public function __construct(protected AllocationService $allocations)
    {
    }

    /**
     * GET /api/vehicle-requests
     * Administrators see all. Faculty see only their own.
        * Query params: ?status=pending, ?trip_type=inclusive, ?month=1, ?year=2026
     *
     * Requests are ordered by submission time, newest first.
     */
    public function index(Request $request)
    {
        $request->validate([
            'status' => ['nullable', 'in:pending,approved,disapproved,completed'],
            'trip_type' => ['nullable', 'in:inclusive,exclusive'],
            'month' => ['nullable', 'integer', 'between:1,12'],
            'year' => ['nullable', 'integer', 'between:1900,2200'],
            'month_from' => ['nullable', 'integer', 'between:1,12'],
            'month_to' => ['nullable', 'integer', 'between:1,12'],
            'year_from' => ['nullable', 'integer', 'between:1900,2200'],
            'year_to' => ['nullable', 'integer', 'between:1900,2200'],
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $this->allocations->completeFinishedTrips();
        $user = $request->user();

        $query = VehicleRequest::query()
            ->select('vehicle_requests.*')
            ->with(['requester', 'trip', 'ride.trip'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($user->hasRole('faculty')) {
            $query->where('requester_id', $user->id);
        }

        if ($status = $request->query('status')) {
            if ($status === 'completed') {
                $query->where('status', 'approved')
                    ->where(fn ($own) => $own
                        ->whereHas('trip', fn ($tripQuery) => $tripQuery->where('trip_status', 'completed'))
                        ->orWhereHas('ride.trip', fn ($tripQuery) => $tripQuery->where('trip_status', 'completed')));
            } else {
                $query->where('status', $status);
                if ($status === 'approved') {
                    $query->whereDoesntHave('trip', fn ($tripQuery) => $tripQuery->where('trip_status', 'completed'))
                        ->whereDoesntHave('ride.trip', fn ($tripQuery) => $tripQuery->where('trip_status', 'completed'));
                }
            }
        }

        // The frontend sends trip_type, so the backend must filter by it too.
        if ($tripType = $request->query('trip_type')) {
            $query->where('trip_type', $tripType);
        }

        if ($request->filled('year')) {
            $query->whereYear('trip_date', $request->query('year'));
        } elseif ($request->filled('year_from')) {
            $query->whereYear('trip_date', '>=', $request->query('year_from'));
        }
        if ($request->filled('year_to') && !$request->filled('year')) {
            $query->whereYear('trip_date', '<=', $request->query('year_to'));
        }

        if ($request->filled('month')) {
            $query->whereMonth('trip_date', $request->query('month'));
        } elseif ($request->filled('month_from')) {
            $query->whereMonth('trip_date', '>=', $request->query('month_from'));
        }
        if ($request->filled('month_to') && !$request->filled('month')) {
            $query->whereMonth('trip_date', '<=', $request->query('month_to'));
        }

        if ($request->filled('search')) {
            $terms = preg_split('/\s+/', trim($request->query('search')));
            $query->where(function ($searchQuery) use ($terms) {
                foreach ($terms as $term) {
                    $searchQuery->where(function ($termQuery) use ($term) {
                        $pattern = "%{$term}%";
                        $termQuery
                            ->where('destination', 'like', $pattern)
                            ->orWhere('purpose', 'like', $pattern)
                            ->orWhere('disapproval_reason', 'like', $pattern)
                            ->orWhere('requester_name', 'like', $pattern)
                            ->orWhere('requester_department', 'like', $pattern)
                            ->orWhere('requester_contact', 'like', $pattern)
                            ->orWhereHas('requester', function ($requesterQuery) use ($pattern) {
                                $requesterQuery
                                    ->where('first_name', 'like', $pattern)
                                    ->orWhere('last_name', 'like', $pattern)
                                    ->orWhere('username', 'like', $pattern);
                            });
                    });
                }
            });
        }

        $perPage = $request->integer('per_page', 10);

        return VehicleRequestResource::collection(
            $query->paginate($perPage)->appends($request->query())
        );
    }

    /**
     * GET /api/vehicle-requests/approved
     * Approved requests that do not have a trip yet. Motorpool roles only (route middleware).
     */
    public function approved()
    {
        $requests = VehicleRequest::with('requester')
            ->where('status', 'approved')
            ->whereDoesntHave('trip')
            ->whereDoesntHave('ride')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return VehicleRequestResource::collection($requests);
    }

    public function store(StoreVehicleRequestRequest $request)
    {
        $vehicleRequest = VehicleRequest::create([
            'requester_id' => $request->user()->id,
            'booking_source' => VehicleRequest::SOURCE_ONLINE,
            'request_date' => now(),
            'destination' => $request->destination,
            'purpose' => $request->purpose,
            'trip_date' => $request->trip_date,
            'trip_end_date' => $request->trip_end_date,
            'trip_type' => $request->trip_type,
            'departure_time' => $request->departure_time,
            'estimated_return_time' => $request->estimated_return_time,
            'passengers' => $request->passengers,
            'number_of_passengers' => $request->number_of_passengers,
            'status' => 'pending',
        ]);

        return new VehicleRequestResource($vehicleRequest->load('requester'));
    }

    public function storeOnSite(StoreOnSiteVehicleRequestRequest $request)
    {
        $data = $request->validated();

        return DB::transaction(function () use ($data, $request) {
            $vehicleRequest = VehicleRequest::create([
                'requester_id' => null,
                'booking_source' => VehicleRequest::SOURCE_ON_SITE,
                'requester_name' => $data['requester_name'],
                'requester_department' => $data['requester_department'],
                'requester_contact' => $data['requester_contact'],
                'request_date' => now(),
                'destination' => $data['destination'],
                'purpose' => $data['purpose'],
                'trip_date' => $data['trip_date'],
                'trip_end_date' => $data['trip_end_date'],
                'trip_type' => $data['trip_type'],
                'departure_time' => $data['departure_time'],
                'estimated_return_time' => $data['estimated_return_time'],
                'passengers' => $data['passengers'],
                'number_of_passengers' => $data['number_of_passengers'],
                'status' => 'pending',
            ]);

            if (! empty($data['vehicle_id']) && ! empty($data['driver_id'])) {
                $this->allocations->allocateRequest(
                    $vehicleRequest,
                    Vehicle::findOrFail($data['vehicle_id']),
                    Driver::findOrFail($data['driver_id']),
                    (int) $request->user()->id,
                    approvePending: true
                );
            }

            return (new VehicleRequestResource($vehicleRequest->fresh('requester')))
                ->response()
                ->setStatusCode(201);
        });
    }

    public function show(Request $request, VehicleRequest $vehicleRequest)
    {
        $user = $request->user();

        if ($user->hasRole('faculty') && $vehicleRequest->requester_id !== $user->id) {
            abort(403, 'You are not authorized to view this request.');
        }

        $this->allocations->completeFinishedTrips();

        return new VehicleRequestResource($vehicleRequest->load(['requester', 'trip', 'ride.trip.vehicle', 'ride.trip.driver', 'ride.routeStop.place']));
    }

    public function updateStatus(UpdateVehicleRequestStatusRequest $request, VehicleRequest $vehicleRequest)
    {
        $isApproved = $request->status === 'approved';

        // A request pending because of a date change also closes its date change record.
        if (! $isApproved) {
            // A disapproved request no longer rides along on a shared trip.
            $vehicleRequest->ride()->delete();

            $this->allocations->disapproveDateChange(
                $vehicleRequest,
                (int) $request->user()->id,
                (string) $request->remarks
            );

            return new VehicleRequestResource($vehicleRequest->fresh('requester'));
        }

        $vehicleRequest->update([
            'status' => $request->status,
            'disapproval_reason' => $isApproved ? null : $request->remarks,
            'approved_by' => $request->user()->id,
            'approved_date' => $isApproved ? now() : null,
        ]);

        return new VehicleRequestResource($vehicleRequest->fresh('requester'));
    }

    /**
     * PUT /api/vehicle-requests/{id}/edit
     * Faculty edit their own request.
     * Editing an approved request (a reason is required) creates a pending Date Change Request.
     * The existing trip and its assignment stay in place until the date change is approved.
     */
    public function edit(EditVehicleRequestRequest $request, VehicleRequest $vehicleRequest)
    {
        $validated = $request->validated();
        $wasApproved = $vehicleRequest->status === 'approved';
        $trip = $vehicleRequest->trip;
        $user = $request->user();

        abort_unless(
            (int) $vehicleRequest->requester_id === (int) $user->id,
            403,
            'You may only edit your own vehicle requests.'
        );

        // A trip that already started or finished cannot be undone by editing the request.
        // A trip cancelled for a pending date change may still be edited (the request is pending).
        abort_if(
            $trip && ! in_array($trip->trip_status, ['scheduled', 'cancelled'], true),
            422,
            "This request can no longer be edited because its trip is already {$trip?->trip_status}."
        );

        // A request riding along on a shared trip: like editing a request, it leaves the ride and is
        // pending again, so an Admin can approve the new details and add it to a trip again.
        $ride = $vehicleRequest->ride()->with('trip')->first();
        if ($wasApproved && ! $trip && $ride) {
            abort_if(
                $ride->trip && ! in_array($ride->trip->trip_status, ['scheduled', 'cancelled'], true),
                422,
                "This request can no longer be edited because its shared trip is already {$ride->trip->trip_status}."
            );

            DB::transaction(function () use ($vehicleRequest, $ride, $validated) {
                $ride->delete();
                $vehicleRequest->update([
                    ...array_diff_key($validated, ['edit_reason' => true]),
                    'status' => 'pending',
                    'approved_by' => null,
                    'approved_date' => null,
                ]);
            });

            return response()->json([
                'message' => 'Request updated. It left the shared ride and is pending again until an Admin approves the new details.',
                'data' => new VehicleRequestResource($vehicleRequest->fresh(['requester', 'approver'])),
            ]);
        }

        if ($wasApproved) {
            abort_unless($trip, 422, 'An approved request with no trip cannot create a date change.');
            abort_if(
                in_array($trip->trip_status, ['in_progress', 'completed'], true),
                422,
                "This trip is already {$trip->trip_status} and cannot be modified."
            );
            // Same as a Date Change Request: the trip is released and the request is pending again.
            $this->allocations->submitDateChange(
                $vehicleRequest,
                $trip,
                $user,
                array_intersect_key($validated, array_flip([
                    'trip_date', 'trip_end_date', 'departure_time', 'estimated_return_time',
                    'destination', 'purpose', 'trip_type', 'passengers', 'number_of_passengers',
                ])),
                $validated['edit_reason']
            );
        } else {
            DB::transaction(function () use ($vehicleRequest, $trip, $validated) {
                if ($trip?->trip_status === 'cancelled') {
                    // Keep the cancelled trip (it holds the date change history); the pending
                    // date change now asks for the edited schedule, so its deadline follows it.
                    $vehicleRequest->update($validated);
                    RescheduleRequest::where('trip_id', $trip->id)
                        ->where('status', 'pending')
                        ->update([
                            'new_date' => $vehicleRequest->trip_date,
                            'new_trip_end_date' => $vehicleRequest->trip_end_date,
                            'new_departure_time' => substr((string) $vehicleRequest->departure_time, 0, 5),
                            'new_estimated_return_time' => $vehicleRequest->estimated_return_time
                                ? substr((string) $vehicleRequest->estimated_return_time, 0, 5)
                                : null,
                            'new_destination' => $vehicleRequest->destination,
                            'new_purpose' => $vehicleRequest->purpose,
                            'new_number_of_passengers' => $vehicleRequest->number_of_passengers,
                        ]);

                    return;
                }

                if ($trip) {
                    $this->releaseTrip($trip);
                }

                $vehicleRequest->update($validated);
            });
        }

        return response()->json([
            'message' => $wasApproved
                ? 'Date Change Request submitted. Your request is pending again until an Admin approves the new schedule.'
                : 'Vehicle request updated successfully.',
            'data' => new VehicleRequestResource($vehicleRequest->fresh(['requester', 'approver'])),
        ]);
    }

    /**
     * Deletes a trip and frees its vehicle and driver, unless another active trip still uses them.
     * The allocation record, date change requests and shared copies are deleted with the trip.
     */
    private function releaseTrip(Trip $trip): void
    {
        // Vehicle and driver availability is read from active trips, so deleting the trip frees them.
        $trip->delete();
    }
}