<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A date change request for an approved trip (from faculty),
 * or the record of a direct change by an administrator (status 'approved' right away).
 */
class RescheduleRequest extends Model
{
    /**
     * A faculty member may ask for a change only when the trip is at least this many days away,
     * and the requested new date must also be at least this many days away.
     */
    public const LEAD_DAYS = 3;

    protected $fillable = [
        'trip_id', 'requested_by', 'old_date', 'new_date', 'reason',
        'status', 'handled_by', 'admin_reason', 'handled_at',
        'old_departure_time', 'new_departure_time',
        'old_estimated_return_time', 'new_estimated_return_time',
        'old_destination', 'new_destination',
        'old_purpose', 'new_purpose',
        'old_number_of_passengers', 'new_number_of_passengers',
        'old_trip_end_date', 'new_trip_end_date',
        'old_trip_type', 'new_trip_type',
        'old_authorized_passengers', 'new_authorized_passengers',
    ];

    protected function casts(): array
    {
        return [
            'old_date' => 'date:Y-m-d',
            'new_date' => 'date:Y-m-d',
            'old_trip_end_date' => 'date:Y-m-d',
            'new_trip_end_date' => 'date:Y-m-d',
            'handled_at' => 'datetime',
        ];
    }

    /**
     * The last day an Admin can approve or disapprove this request: the day before
     * the requested new date. A pending request still undecided after this day expires.
     */
    public function decisionDeadline(): ?string
    {
        return $this->new_date?->copy()->subDay()->toDateString();
    }

    public function isPastDecisionDeadline(): bool
    {
        $deadline = $this->decisionDeadline();

        return $deadline !== null && now()->toDateString() > $deadline;
    }

    public function trip()
    {
        return $this->belongsTo(Trip::class);
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function handler()
    {
        return $this->belongsTo(User::class, 'handled_by');
    }
}