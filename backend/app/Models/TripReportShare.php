<?php

namespace App\Models;

class TripReportShare extends Share
{
    public const TYPE = 'trip_report';

    protected $fillable = [
        'sender_id',
        'recipient_id',
        'filters',
    ];

    protected function casts(): array
    {
        return [
            'filters' => 'array',
        ];
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function recipient()
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }
}
