<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Models\RescheduleRequest;
use App\Models\TripStatusUpdate;

/**
 * The field names match what the frontend trip schedule pages read
 * (vehicle_request, vehicle, driver).
 */
class TripResource extends JsonResource
{
    /** Relations to load for the driver status fields (driver_status, status_updates, next_statuses). */
    public const WITH_STATUS = [
        'allocation', 'driver', 'vehicle', 'vehicleRequest.requester', 'cancelledBy',
        'latestStatusUpdate', 'statusUpdates.updatedBy',
        ...self::WITH_SHARING_FOR_TRIP,
    ];

    /** Relations to load for the sharing fields, from a trip. */
    public const WITH_SHARING_FOR_TRIP = [
        'routeStop.route', 'routeStop.place', 'riders.vehicleRequest.requester', 'riders.routeStop.place',
    ];

    /**
     * Sharing fields: whether the trip is shareable, its route and farthest stop, seats left on each leg
     * and the requests riding along. Filled only when the sharing relations are loaded.
     */
    public static function sharing($trip): array
    {
        if (! $trip->relationLoaded('riders')) {
            return [];
        }

        $stop = $trip->routeStop;

        return [
            'sharing' => [
                'is_shareable' => (bool) $trip->is_shareable,
                'route_id' => $stop?->route_id,
                'route' => $stop?->route?->name,
                'route_stop_id' => $stop?->id,
                'farthest_stop' => $stop?->name,
                'seats_left' => $trip->seatsLeft(),
                'accepts_riders' => $trip->acceptsRiders(),
                'riders' => $trip->riders->map(fn (\App\Models\TripRider $rider) => [
                    'id' => $rider->id,
                    'vehicle_request_id' => $rider->vehicle_request_id,
                    'requester' => $rider->vehicleRequest?->requester?->full_name ?? $rider->vehicleRequest?->requester_name,
                    'requester_id' => $rider->vehicleRequest?->requester_id,
                    'destination' => $rider->vehicleRequest?->destination,
                    'number_of_passengers' => (int) $rider->vehicleRequest?->number_of_passengers,
                    'stop' => $rider->routeStop?->name,
                    'route_stop_id' => $rider->route_stop_id,
                    'leg' => $rider->leg,
                    'leg_label' => \App\Models\TripRider::LEG_LABELS[$rider->leg] ?? $rider->leg,
                ])->values(),
            ],
        ];
    }

    private static function freeWindow($trip): ?array
    {
        $window = $trip->freeWindow();
        if (! $window) {
            return null;
        }

        return [
            'returning_at' => $window['returning_at']?->toIso8601String(),
            'back_at' => $window['back_at']?->toIso8601String(),
            'until' => $window['until']?->format('Y-m-d H:i'),
            // Filled by My Trips for drivers: their other trips that start inside the gap.
            'trips' => $trip->relationLoaded('gapTrips')
                ? $trip->gapTrips->map(fn ($gapTrip) => [
                    'id' => $gapTrip->id,
                    'destination' => $gapTrip->destination,
                    'trip_date' => $gapTrip->trip_date?->toDateString(),
                    'departure_time' => $gapTrip->departure_time,
                    'estimated_return_time' => $gapTrip->estimated_return_time,
                    'trip_status' => $gapTrip->trip_status,
                ])->values()
                : null, // not looked up (only My Trips for drivers fills it)
        ];
    }

    /** Driver status fields; filled only when the status relations are loaded. */
    public static function driverStatus($trip): array
    {
        if (! $trip->relationLoaded('latestStatusUpdate')) {
            return [];
        }

        $latest = $trip->latestStatusUpdate;
        $next = in_array($trip->trip_status, ['scheduled', 'in_progress'], true)
            ? TripStatusUpdate::NEXT[$latest?->status ?? ''] ?? []
            : [];

        return [
            'driver_status' => $latest ? [
                'status' => $latest->status,
                'label' => $latest->label(),
                'recorded_at' => $latest->recorded_at?->toIso8601String(),
                'planned_pickup_at' => $latest->planned_pickup_at?->format('Y-m-d H:i'),
            ] : null,
            // Set while the driver is back on campus: the vehicle and driver are free until then.
            'free_until' => $trip->relationLoaded('statusUpdates') ? $trip->freeUntil()?->format('Y-m-d H:i') : null,
            // The gap between drop-off and pickup, and (for the driver's My Trips) the trips booked in it.
            'free_window' => self::freeWindow($trip),
            'next_statuses' => array_map(
                fn (string $status) => ['status' => $status, 'label' => TripStatusUpdate::LABELS[$status]],
                $next
            ),
            'status_updates' => $trip->relationLoaded('statusUpdates')
                ? $trip->statusUpdates->map(fn (TripStatusUpdate $update) => [
                    'status' => $update->status,
                    'label' => $update->label(),
                    'recorded_at' => $update->recorded_at?->toIso8601String(),
                    'planned_pickup_at' => $update->planned_pickup_at?->format('Y-m-d H:i'),
                    'note' => $update->note,
                    'updated_by' => $update->updatedBy?->full_name,
                ])->values()
                : [],
        ];
    }

    public function toArray(Request $request): array
    {
        $vehicleRequest = $this->vehicleRequest;
        $requester = $vehicleRequest?->requester;
        $pendingModification = RescheduleRequest::where('trip_id', $this->id)
            ->where('status', 'pending')
            ->latest('id')
            ->first();

        return [
            'id' => $this->id,
            'allocation_id' => $this->allocation?->id,
            'modification_pending' => $pendingModification !== null,
            'pending_modification_request' => $pendingModification ? [
                'id' => $pendingModification->id,
                'old_date' => $pendingModification->old_date?->toDateString(),
                'new_date' => $pendingModification->new_date?->toDateString(),
                'new_departure_time' => $pendingModification->new_departure_time,
                'new_estimated_return_time' => $pendingModification->new_estimated_return_time,
                'new_destination' => $pendingModification->new_destination,
                'new_purpose' => $pendingModification->new_purpose,
                'new_number_of_passengers' => $pendingModification->new_number_of_passengers,
                'reason' => $pendingModification->reason,
            ] : null,
            'vehicle_request_id' => $this->vehicle_request_id,
            'vehicle_id' => $this->vehicle_id,
            'driver_id' => $this->driver_id,
            'trip_date' => $this->trip_date?->toDateString(),
            'departure_time' => $this->departure_time,
            'estimated_return_time' => $this->estimated_return_time,
            'destination' => $this->destination,
            'purpose' => $this->purpose,
            'trip_status' => $this->trip_status,
            'actual_departure_time' => $this->actual_departure_time,
            'actual_return_time' => $this->actual_return_time,
            'actual_mileage' => $this->actual_mileage,
            'notes' => $this->notes,
            'vehicle_request' => $vehicleRequest ? [
                'id' => $vehicleRequest->id,
                'status' => $vehicleRequest->status,
                'trip_type' => $vehicleRequest->trip_type,
                'trip_date' => $vehicleRequest->trip_date?->toDateString(),
                'trip_end_date' => $vehicleRequest->trip_end_date?->toDateString(),
                'number_of_passengers' => $vehicleRequest->number_of_passengers,
                'booking_source' => $vehicleRequest->booking_source ?? 'online',
                'requester_name' => $vehicleRequest->requester_name ?: $requester?->full_name,
                'requester_department' => $vehicleRequest->requester_department,
                'requester_contact' => $vehicleRequest->requester_contact,
                'requester' => $requester ? [
                    'id' => $requester->id,
                    'first_name' => $requester->first_name,
                    'last_name' => $requester->last_name,
                ] : null,
            ] : null,
            'vehicle' => $this->vehicle ? [
                'id' => $this->vehicle->id,
                'plate_number' => $this->vehicle->plate_number,
                'vehicle_model' => $this->vehicle->vehicle_model,
            ] : null,
            'driver' => $this->driver ? [
                'id' => $this->driver->id,
                'first_name' => $this->driver->first_name,
                'last_name' => $this->driver->last_name,
                'name' => $this->driver->full_name,
                'contact_number' => $this->driver->contact_number,
            ] : null,
            ...self::driverStatus($this->resource),
            ...self::sharing($this->resource),
        ];
    }
}