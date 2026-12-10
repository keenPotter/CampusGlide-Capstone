<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

/**
 * The dispatch of a vehicle and driver for a vehicle request.
 * The destination and purpose belong to the request and are read from it.
 * The trip keeps its own schedule (date and times), which drivers' status updates
 * and future shared trips can change independently of the request.
 */
class Trip extends Model
{
    protected $table = 'trips';

    protected $fillable = [
        'vehicle_request_id',
        'vehicle_id',
        'driver_id',
        'is_shareable',
        'route_stop_id',
        'trip_date',
        'departure_time',
        'estimated_return_time',
        'trip_status',
        'actual_departure_time',
        'actual_return_time',
        'actual_mileage',
        'notes',
    ];

    // Added: trip_date was returned as plain text, so date methods such as
    // ->toDateString() failed in the reschedule code and in TripResource.
    protected function casts(): array
    {
        return [
            'trip_date' => 'date:Y-m-d',
            'is_shareable' => 'boolean',
        ];
    }

    public function vehicleRequest()
    {
        return $this->belongsTo(VehicleRequest::class, 'vehicle_request_id');
    }

    protected function destination(): Attribute
    {
        return Attribute::make(get: fn () => $this->vehicleRequest?->destination);
    }

    protected function purpose(): Attribute
    {
        return Attribute::make(get: fn () => $this->vehicleRequest?->purpose);
    }

    /** Matches a search term against the request's destination or purpose. */
    public function scopeMatchingDestinationOrPurpose(Builder $query, string $pattern): Builder
    {
        return $query->whereHas('vehicleRequest', fn (Builder $request) => $request
            ->where('destination', 'like', $pattern)
            ->orWhere('purpose', 'like', $pattern));
    }

    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }

    public function driver()
    {
        return $this->belongsTo(Driver::class, 'driver_id');
    }

    // The allocation record of this trip (used by the allocation module).
    public function allocation()
    {
        return $this->hasOne(Allocation::class);
    }

    public function cancelledBy()
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** Driver status updates, oldest first. */
    public function statusUpdates()
    {
        return $this->hasMany(TripStatusUpdate::class)->orderBy('recorded_at')->orderBy('id');
    }

    /** The trip's current driver status: its latest update. */
    public function latestStatusUpdate()
    {
        return $this->hasOne(TripStatusUpdate::class)->ofMany(['recorded_at' => 'max', 'id' => 'max']);
    }

    /**
     * When the driver went back to campus mid-trip and will fetch the passengers later,
     * the vehicle and driver are free from now until the planned pickup.
     * Returns that pickup time, or null when the trip occupies its whole interval.
     */
    public function freeUntil(): ?\Carbon\CarbonInterface
    {
        $latest = $this->latestStatusUpdate;

        return $latest?->status === TripStatusUpdate::BACK_ON_CAMPUS
            ? $this->statusUpdates
                ->where('status', TripStatusUpdate::RETURNING)
                ->last()?->planned_pickup_at
            : null;
    }

    /**
     * The free gap of a trip where the driver went back to campus between drop-off and pickup:
     * ['returning_at' => when they left the passengers, 'back_at' => back on campus (null until then),
     *  'until' => planned pickup]. Null when the driver never reported "Returning to campus".
     * Unlike freeUntil(), this stays filled after the pickup, so the gap can still be shown.
     */
    public function freeWindow(): ?array
    {
        if (! $this->relationLoaded('statusUpdates')) {
            return null;
        }

        $returning = $this->statusUpdates->where('status', TripStatusUpdate::RETURNING)->last();
        if (! $returning?->planned_pickup_at) {
            return null;
        }

        $back = $this->statusUpdates
            ->where('status', TripStatusUpdate::BACK_ON_CAMPUS)
            ->filter(fn (TripStatusUpdate $update) => $update->recorded_at?->gte($returning->recorded_at))
            ->last();

        return [
            'returning_at' => $returning->recorded_at,
            'back_at' => $back?->recorded_at,
            'until' => $returning->planned_pickup_at,
        ];
    }

    /** When the driver reported being back on campus (start of the free gap). */
    public function backOnCampusAt(): ?\Carbon\CarbonInterface
    {
        $latest = $this->latestStatusUpdate;

        return $latest?->status === TripStatusUpdate::BACK_ON_CAMPUS ? $latest->recorded_at : null;
    }
    /* ================= SHARED RIDES ================= */

    /** The farthest stop of a shareable trip (its route is the stop's route). */
    public function routeStop()
    {
        return $this->belongsTo(RouteStop::class);
    }

    /** Requests riding along on this trip. */
    public function riders()
    {
        return $this->hasMany(TripRider::class)->orderBy('id');
    }

    /** The last day of the trip (the end date is kept on the vehicle request). */
    public function endDate(): string
    {
        return ($this->vehicleRequest?->trip_end_date ?? $this->trip_date)->toDateString();
    }

    /**
     * Seats taken on each leg: the trip's own passengers plus the riders of that leg.
     *
     * While the driver is back on campus mid-trip, the "going" leg is the drive out to fetch the
     * passengers: the trip's own passengers are not on board, so only riders added since the
     * driver came back count on it.
     *
     * @return array{going: int, return: int}
     */
    public function seatLoads(): array
    {
        $own = (int) $this->vehicleRequest?->number_of_passengers;
        $backAt = $this->relationLoaded('latestStatusUpdate') ? $this->backOnCampusAt() : null;
        $riders = $this->relationLoaded('riders')
            ? $this->riders->loadMissing('vehicleRequest')
            : $this->riders()->with('vehicleRequest')->get();

        $going = $backAt
            ? $riders->filter(fn (TripRider $r) => $r->ridesGoing() && $r->created_at?->gte($backAt))
            : $riders->filter(fn (TripRider $r) => $r->ridesGoing());
        $return = $riders->filter(fn (TripRider $r) => $r->ridesReturn());

        $sum = fn ($list) => (int) $list->sum(fn (TripRider $r) => (int) $r->vehicleRequest?->number_of_passengers);

        return [
            'going' => ($backAt ? 0 : $own) + $sum($going),
            'return' => $own + $sum($return),
        ];
    }

    /** @return array{going: ?int, return: ?int} seats left on each leg, or null when the capacity is unknown */
    public function seatsLeft(): array
    {
        $capacity = $this->vehicle?->capacity;
        $loads = $this->seatLoads();

        return [
            'going' => $capacity ? max(0, (int) $capacity - $loads['going']) : null,
            'return' => $capacity ? max(0, (int) $capacity - $loads['return']) : null,
        ];
    }

    /**
     * Riders can join a shareable trip before it leaves, or while its driver is back on campus
     * mid-trip (they ride the drive out to fetch the passengers, and the return).
     */
    public function acceptsRiders(): bool
    {
        if (! $this->is_shareable || ! $this->route_stop_id) {
            return false;
        }

        return $this->trip_status === 'scheduled'
            || ($this->trip_status === 'in_progress' && $this->backOnCampusAt() !== null);
    }
}
