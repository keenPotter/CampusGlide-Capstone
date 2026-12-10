<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

/** One stop of a route. stop_order 1 is the first stop after the campus. */
class RouteStop extends Model
{
    protected $fillable = ['route_id', 'place_id', 'stop_order'];

    public function route()
    {
        return $this->belongsTo(Route::class);
    }

    public function place()
    {
        return $this->belongsTo(Place::class);
    }

    protected function name(): Attribute
    {
        return Attribute::make(get: fn () => $this->place?->name);
    }

    /** True when this stop is on the same route as $farthest and not past it. */
    public function isOnTheWayTo(RouteStop $farthest): bool
    {
        return (int) $this->route_id === (int) $farthest->route_id
            && (int) $this->stop_order <= (int) $farthest->stop_order;
    }

    public function toOption(): array
    {
        return [
            'id' => $this->id,
            'place_id' => $this->place_id,
            'name' => $this->name,
            'stop_order' => (int) $this->stop_order,
        ];
    }
}
