<?php

namespace App\Http\Controllers;

use App\Http\Resources\AllocationResource;
use App\Models\Trip;
use App\Models\TripRider;
use App\Models\VehicleRequest;
use App\Services\RideSharingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Shared rides. Admins and staff mark a trip as shareable (after asking its requester) and add other
 * requests to it. Staff may add only requests an Admin already approved, the same rule as allocating.
 */
class TripSharingController extends Controller
{
    private const ALLOCATION_WITH = [
        'trip.vehicleRequest.requester', 'trip.vehicle', 'trip.driver', 'trip.latestStatusUpdate', 'trip.statusUpdates',
        'trip.routeStop.route', 'trip.routeStop.place', 'trip.riders.vehicleRequest.requester', 'trip.riders.routeStop.place',
        'allocatedBy',
    ];

    public function __construct(protected RideSharingService $sharing)
    {
    }

    /** PATCH /api/trips/{trip}/sharing  { is_shareable, route_stop_id } */
    public function update(Request $request, Trip $trip): AllocationResource
    {
        $data = $request->validate([
            'is_shareable' => ['required', 'boolean'],
            'route_stop_id' => ['nullable', 'integer', Rule::exists('route_stops', 'id')],
        ]);

        $this->sharing->updateSharing($trip, $data['is_shareable'], $data['route_stop_id'] ?? null);

        return $this->allocationOf($trip);
    }

    /** GET /api/vehicle-requests/{vehicleRequest}/shared-rides  Shareable trips the request could join. */
    public function options(VehicleRequest $vehicleRequest): JsonResponse
    {
        return response()->json(['data' => $this->sharing->optionsFor($vehicleRequest)]);
    }

    /** POST /api/trips/{trip}/riders  { vehicle_request_id, route_stop_id, leg } */
    public function storeRider(Request $request, Trip $trip): AllocationResource
    {
        $data = $request->validate([
            'vehicle_request_id' => ['required', 'integer', Rule::exists('vehicle_requests', 'id')],
            'route_stop_id' => ['required', 'integer', Rule::exists('route_stops', 'id')],
            'leg' => ['required', Rule::in(TripRider::LEGS)],
        ]);

        $vehicleRequest = VehicleRequest::findOrFail($data['vehicle_request_id']);
        abort_if(
            $request->user()->hasRole('staff') && $vehicleRequest->status !== 'approved',
            403,
            'Staff may add only requests already approved by an Admin.'
        );

        $this->sharing->addRider($trip, $vehicleRequest, (int) $data['route_stop_id'], $data['leg'], $request->user());

        return $this->allocationOf($trip);
    }

    /** DELETE /api/trips/{trip}/riders/{rider} */
    public function destroyRider(Trip $trip, TripRider $rider): AllocationResource
    {
        abort_unless((int) $rider->trip_id === (int) $trip->id, 404);
        abort_unless(
            in_array($trip->trip_status, ['scheduled', 'in_progress'], true),
            422,
            "This trip is already {$trip->trip_status}, so its riders can no longer change."
        );

        $this->sharing->removeRider($rider);

        return $this->allocationOf($trip);
    }

    private function allocationOf(Trip $trip): AllocationResource
    {
        $allocation = $trip->allocation()->firstOrFail();

        return new AllocationResource($allocation->load(self::ALLOCATION_WITH));
    }
}
