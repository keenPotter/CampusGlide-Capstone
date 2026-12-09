<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TripReportShare extends Model
{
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
