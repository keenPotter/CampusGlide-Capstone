<?php

namespace App\Services;

use App\Models\RouteStop;
use App\Models\Trip;
use App\Models\TripRider;
use App\Models\User;
use App\Models\VehicleRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Shared rides: an Admin or staff marks a trip as shareable (after asking its requester) and sets the
 * farthest stop of its route. Other requests going to a stop on the way can then ride along instead of
 * getting their own vehicle, as long as there are seats left on the legs they ride.
 */
class RideSharingService
{
    /**
     * Turns sharing on or off for a trip and sets its farthest stop.
     * Sharing cannot be turned off while riders are on the trip, and the farthest stop cannot be
     * moved before a rider's stop or to another route.
     */
    public function updateSharing(Trip $trip, bool $shareable, ?int $routeStopId): Trip
    {
        if (! in_array($trip->trip_status, AllocationService::ACTIVE, true)) {
            throw ValidationException::withMessages([
                'is_shareable' => "This trip is already {$trip->trip_status}, so its sharing can no longer be changed.",
            ]);
        }

        $riders = $trip->riders()->with('routeStop')->get();

        if (! $shareable) {
            if ($riders->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'is_shareable' => 'Remove the riders first. This trip still carries ' . $riders->count() . ' shared request(s).',
                ]);
            }

            $trip->update(['is_shareable' => false, 'route_stop_id' => null]);

            return $trip;
        }

        $stop = $routeStopId ? RouteStop::with('route')->find($routeStopId) : null;
        if (! $stop) {
            throw ValidationException::withMessages([
                'route_stop_id' => 'Choose the route and the farthest stop this trip goes to.',
            ]);
        }
        if (! $stop->route?->is_active && (int) $trip->route_stop_id !== (int) $stop->id) {
            throw ValidationException::withMessages(['route_stop_id' => 'This route is no longer in use.']);
        }

        foreach ($riders as $rider) {
            if (! $rider->routeStop->isOnTheWayTo($stop)) {
                throw ValidationException::withMessages([
                    'route_stop_id' => "A rider gets off at {$rider->routeStop->name}, which is not on the way to {$stop->name}.",
                ]);
            }
        }

        $trip->update(['is_shareable' => true, 'route_stop_id' => $stop->id]);

        return $trip;
    }

    /**
     * Adds a request to a shared trip. The request is approved by this step (staff may only add
     * requests an Admin already approved; the controller checks that).
     */
    public function addRider(Trip $trip, VehicleRequest $vehicleRequest, int $routeStopId, string $leg, User $by): TripRider
    {
        return DB::transaction(function () use ($trip, $vehicleRequest, $routeStopId, $leg, $by) {
            $trip = Trip::whereKey($trip->id)->lockForUpdate()->firstOrFail();
            $trip->load(['vehicle', 'vehicleRequest', 'routeStop', 'latestStatusUpdate', 'statusUpdates']);

            $this->assertCanRide($trip, $vehicleRequest, $routeStopId, $leg);

            $rider = TripRider::create([
                'trip_id' => $trip->id,
                'vehicle_request_id' => $vehicleRequest->id,
                'route_stop_id' => $routeStopId,
                'leg' => $leg,
                'added_by' => $by->id,
            ]);

            if ($vehicleRequest->status === 'pending') {
                $vehicleRequest->update([
                    'status' => 'approved',
                    'disapproval_reason' => null,
                    'approved_by' => $by->id,
                    'approved_date' => now(),
                ]);
            }

            return $rider;
        });
    }

    /**
     * Takes a request off a shared trip. It stays approved and goes back to the list of approved
     * requests waiting for a vehicle.
     */
    public function removeRider(TripRider $rider): void
    {
        $rider->delete();
    }

    /**
     * Removes every rider from a trip (the trip was cancelled or released). Their requests stay
     * approved and wait for a vehicle again.
     *
     * @return int number of riders removed
     */
    public function dropRiders(Trip $trip): int
    {
        return $trip->riders()->delete();
    }

    /**
     * Shareable trips a request could ride along on: active trips covering the request's dates,
     * with their stops on the way, seats left, and the stop whose name appears in the request's
     * destination (as a suggestion).
     */
    public function optionsFor(VehicleRequest $vehicleRequest): Collection
    {
        $start = $vehicleRequest->trip_date->toDateString();
        $end = ($vehicleRequest->trip_end_date ?? $vehicleRequest->trip_date)->toDateString();

        return app(AllocationService::class)
            ->busyTrips($start, $end, null)
            ->where('trips.is_shareable', true)
            ->whereNotNull('trips.route_stop_id')
            ->where('trips.vehicle_request_id', '!=', $vehicleRequest->id)
            ->with(['vehicle', 'driver', 'vehicleRequest.requester', 'routeStop.route.stops.place', 'latestStatusUpdate', 'statusUpdates'])
            ->get()
            ->filter(fn (Trip $trip) => $trip->acceptsRiders())
            ->map(function (Trip $trip) use ($vehicleRequest) {
                $stops = $trip->routeStop->route->stops
                    ->filter(fn (RouteStop $stop) => $stop->isOnTheWayTo($trip->routeStop))
                    ->values();
                $destination = mb_strtolower((string) $vehicleRequest->destination);
                $suggested = $stops
                    ->filter(fn (RouteStop $stop) => str_contains($destination, mb_strtolower($stop->name)))
                    ->last();
                $legs = collect(TripRider::LEGS)
                    ->filter(fn (string $leg) => $this->legProblem($trip, $vehicleRequest, $leg) === null)
                    ->values();

                return [
                    'trip_id' => $trip->id,
                    'trip_date' => $trip->trip_date->toDateString(),
                    'trip_end_date' => $trip->endDate(),
                    'departure_time' => $trip->departure_time,
                    'estimated_return_time' => $trip->estimated_return_time,
                    'trip_status' => $trip->trip_status,
                    'destination' => $trip->destination,
                    'requester' => $trip->vehicleRequest?->requester?->full_name ?? $trip->vehicleRequest?->requester_name,
                    'vehicle' => $trip->vehicle ? "{$trip->vehicle->vehicle_model} ({$trip->vehicle->plate_number})" : null,
                    'capacity' => $trip->vehicle?->capacity,
                    'driver' => $trip->driver?->full_name,
                    'route' => $trip->routeStop->route->name,
                    'farthest_stop' => $trip->routeStop->name,
                    'stops' => $stops->map->toOption()->all(),
                    'suggested_stop_id' => $suggested?->id,
                    'seats_left' => $trip->seatsLeft(),
                    'available_legs' => $legs->all(),
                    'back_on_campus' => $trip->backOnCampusAt() !== null,
                ];
            })
            ->filter(fn (array $option) => $option['available_legs'] !== [])
            ->values();
    }

    /**
     * Every rule a rider must meet. Throws a validation error naming the first one broken.
     */
    public function assertCanRide(Trip $trip, VehicleRequest $vehicleRequest, int $routeStopId, string $leg): void
    {
        $fail = fn (string $field, string $message) => throw ValidationException::withMessages([$field => $message]);

        if (! $trip->acceptsRiders()) {
            $fail('trip_id', $trip->is_shareable
                ? 'This trip can no longer take riders (it has left and its driver is not back on campus).'
                : 'This trip is not marked as shareable.');
        }

        if ((int) $trip->vehicle_request_id === (int) $vehicleRequest->id) {
            $fail('vehicle_request_id', 'A request cannot ride along on its own trip.');
        }

        if (! in_array($vehicleRequest->status, ['pending', 'approved'], true)) {
            $fail('vehicle_request_id', "This request is {$vehicleRequest->status} and cannot be added to a trip.");
        }

        if (Trip::where('vehicle_request_id', $vehicleRequest->id)->whereIn('trip_status', AllocationService::ACTIVE)->exists()) {
            $fail('vehicle_request_id', 'This request already has its own vehicle and driver.');
        }

        if (TripRider::where('vehicle_request_id', $vehicleRequest->id)->exists()) {
            $fail('vehicle_request_id', 'This request is already riding along on a shared trip.');
        }

        $stop = RouteStop::find($routeStopId);
        if (! $stop || ! $stop->isOnTheWayTo($trip->routeStop)) {
            $fail('route_stop_id', "Choose a stop on the way to {$trip->routeStop->name}.");
        }

        if ($problem = $this->legProblem($trip, $vehicleRequest, $leg)) {
            $fail('leg', $problem);
        }
    }

    /** Why a request cannot ride the given leg of a trip, or null when it can. */
    private function legProblem(Trip $trip, VehicleRequest $vehicleRequest, string $leg): ?string
    {
        if (! in_array($leg, TripRider::LEGS, true)) {
            return 'Choose which leg the request rides.';
        }

        $tripStart = $trip->trip_date->toDateString();
        $tripEnd = $trip->endDate();
        $requestStart = $vehicleRequest->trip_date->toDateString();
        $requestEnd = ($vehicleRequest->trip_end_date ?? $vehicleRequest->trip_date)->toDateString();

        // While the driver is back on campus, the drive out to fetch the passengers is the going leg.
        $goingDate = $trip->backOnCampusAt() ? ($trip->freeUntil()?->toDateString() ?? $tripStart) : $tripStart;

        if ($leg !== TripRider::LEG_RETURN && $requestStart !== $goingDate) {
            return 'The request\'s trip date must be the day the vehicle leaves (' . $goingDate . ').';
        }
        if ($leg === TripRider::LEG_RETURN && $requestStart !== $tripEnd && $requestEnd !== $tripEnd) {
            return "A return-only rider must travel on the day the vehicle comes back ({$tripEnd}).";
        }
        if ($leg !== TripRider::LEG_GOING && $requestEnd > $tripEnd) {
            return "The request ends after the vehicle comes back ({$tripEnd}).";
        }

        $seats = (int) $vehicleRequest->number_of_passengers;
        $left = $trip->seatsLeft();
        foreach (['going' => $leg !== TripRider::LEG_RETURN, 'return' => $leg !== TripRider::LEG_GOING] as $key => $rides) {
            if ($rides && $left[$key] !== null && $seats > $left[$key]) {
                $label = $key === 'going' ? 'going' : 'return';

                return "Only {$left[$key]} seat(s) are left on the {$label} leg, but the request has {$seats} passenger(s).";
            }
        }

        return null;
    }
}
