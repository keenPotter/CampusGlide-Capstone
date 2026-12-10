<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A place that can be a stop on one or more routes. */
class Place extends Model
{
    protected $fillable = ['name'];

    public function routeStops()
    {
        return $this->hasMany(RouteStop::class);
    }
}
