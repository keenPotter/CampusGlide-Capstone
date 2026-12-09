<?php

namespace App\Models;

class TripRequestShare extends Share
{
    public const TYPE = 'trip_request';

    protected $fillable = [
        'allocation_id',
        'sender_id',
        'recipient_id',
    ];

    public function allocation()
    {
        return $this->belongsTo(Allocation::class);
    }
}
