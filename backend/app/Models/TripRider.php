<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A vehicle request that rides along on another request's shared trip.
 * The seats it takes are its request's number_of_passengers.
 */
class TripRider extends Model
{
    public const LEG_BOTH = 'both';
    public const LEG_GOING = 'going';
    public const LEG_RETURN = 'return';

    public const LEGS = [self::LEG_BOTH, self::LEG_GOING, self::LEG_RETURN];

    public const LEG_LABELS = [
        self::LEG_BOTH => 'Going and return',
        self::LEG_GOING => 'Going only',
        self::LEG_RETURN => 'Return only',
    ];

    protected $fillable = ['trip_id', 'vehicle_request_id', 'route_stop_id', 'leg', 'added_by'];

    public function trip()
    {
        return $this->belongsTo(Trip::class);
    }

    public function vehicleRequest()
    {
        return $this->belongsTo(VehicleRequest::class);
    }

    public function routeStop()
    {
        return $this->belongsTo(RouteStop::class);
    }

    public function addedBy()
    {
        return $this->belongsTo(User::class, 'added_by');
    }

    public function ridesGoing(): bool
    {
        return $this->leg !== self::LEG_RETURN;
    }

    public function ridesReturn(): bool
    {
        return $this->leg !== self::LEG_GOING;
    }
}
