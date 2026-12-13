<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A predefined route from the campus; its stops are ordered outward from the campus. */
class Route extends Model
{
    protected $fillable = ['name', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function stops()
    {
        return $this->hasMany(RouteStop::class)->orderBy('stop_order');
    }

    /** True when a trip or a rider uses one of this route's stops. */
    public function isInUse(): bool
    {
        $stopIds = $this->stops()->pluck('id');

        return Trip::whereIn('route_stop_id', $stopIds)->exists()
            || TripRider::whereIn('route_stop_id', $stopIds)->exists();
    }
}
