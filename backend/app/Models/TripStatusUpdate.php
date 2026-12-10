<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One status update during a trip, sent by its driver (or by an Admin or staff for them).
 */
class TripStatusUpdate extends Model
{
    public const DEPARTED = 'departed';
    public const ARRIVED = 'arrived';
    public const STAYING = 'staying';
    public const RETURNING = 'returning_to_campus';
    public const BACK_ON_CAMPUS = 'back_on_campus';
    public const LEAVING_FOR_PICKUP = 'leaving_for_pickup';
    public const FINISHED = 'finished';

    public const LABELS = [
        self::DEPARTED => 'Departed campus',
        self::ARRIVED => 'Arrived at destination',
        self::STAYING => 'Staying with passengers',
        self::RETURNING => 'Returning to campus',
        self::BACK_ON_CAMPUS => 'Back on campus',
        self::LEAVING_FOR_PICKUP => 'Leaving to pick up passengers',
        self::FINISHED => 'Trip finished',
    ];

    /**
     * Which update may follow the current one. null = the trip has no update yet (still scheduled).
     */
    public const NEXT = [
        '' => [self::DEPARTED],
        self::DEPARTED => [self::ARRIVED, self::FINISHED],
        self::ARRIVED => [self::STAYING, self::RETURNING, self::FINISHED],
        self::STAYING => [self::RETURNING, self::FINISHED],
        self::RETURNING => [self::BACK_ON_CAMPUS],
        self::BACK_ON_CAMPUS => [self::LEAVING_FOR_PICKUP],
        self::LEAVING_FOR_PICKUP => [self::FINISHED],
        self::FINISHED => [],
    ];

    protected $fillable = [
        'trip_id',
        'updated_by',
        'status',
        'planned_pickup_at',
        'note',
        'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'planned_pickup_at' => 'datetime',
            'recorded_at' => 'datetime',
        ];
    }

    public function trip()
    {
        return $this->belongsTo(Trip::class);
    }

    public function updatedBy()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function label(): string
    {
        return self::LABELS[$this->status] ?? $this->status;
    }
}
