<?php

namespace App\Http\Controllers;

use App\Http\Resources\TripResource;
use App\Models\Trip;
use App\Models\TripStatusUpdate;
use App\Models\User;
use App\Services\AllocationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Driver status updates during a trip.
 * The assigned driver sends them from My Trips; an Admin or staff can send them for the driver
 * (for example when the driver has no signal).
 *
 *   Departed campus            -> trip in progress; vehicle and driver unavailable
 *   Arrived at destination     -> still unavailable
 *   Staying with passengers    -> unavailable until the trip ends (multi-day trips)
 *   Returning to campus        -> needs the planned pickup date and time
 *   Back on campus             -> vehicle and driver AVAILABLE until the planned pickup
 *   Leaving to pick up         -> unavailable again
 *   Trip finished              -> trip completed; vehicle and driver available
 */
class TripStatusUpdateController extends Controller
{
    public function __construct(protected AllocationService $allocations)
    {
    }

    /**
     * POST /api/trips/{trip}/status-updates
     */
    public function store(Request $request, Trip $trip)
    {
        $user = $request->user();

        if ($user->hasRole(User::ROLE_DRIVER)) {
            abort_unless(
                $user->driver?->is_active && (int) $trip->driver_id === (int) $user->driver_id,
                403,
                'You may only update trips assigned to you.'
            );
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(array_keys(TripStatusUpdate::LABELS))],
            'planned_pickup_at' => [
                Rule::requiredIf($request->input('status') === TripStatusUpdate::RETURNING),
                'nullable',
                'date_format:Y-m-d H:i',
                'after:now',
            ],
            'note' => ['nullable', 'string', 'max:255'],
        ], [
            'planned_pickup_at.required' => 'Enter when you will leave campus to pick up the passengers.',
            'planned_pickup_at.after' => 'The pickup time must be later than now.',
        ]);

        $update = DB::transaction(function () use ($trip, $user, $validated) {
            $trip = Trip::whereKey($trip->id)->lockForUpdate()->with(['vehicleRequest', 'latestStatusUpdate'])->firstOrFail();
            $status = $validated['status'];
            $current = $trip->latestStatusUpdate?->status ?? '';

            if (! in_array($trip->trip_status, ['scheduled', 'in_progress'], true)) {
                throw ValidationException::withMessages([
                    'status' => "This trip is {$trip->trip_status} and can no longer be updated.",
                ]);
            }

            if (! in_array($status, TripStatusUpdate::NEXT[$current] ?? [], true)) {
                $currentLabel = $current === '' ? 'Not started' : TripStatusUpdate::LABELS[$current];
                throw ValidationException::withMessages([
                    'status' => "\"" . TripStatusUpdate::LABELS[$status] . "\" cannot follow \"{$currentLabel}\".",
                ]);
            }

            if ($status === TripStatusUpdate::DEPARTED) {
                if ($trip->vehicleRequest?->status !== 'approved') {
                    throw ValidationException::withMessages([
                        'status' => 'This trip\'s request is not approved, so the trip cannot start.',
                    ]);
                }
                if (now()->toDateString() < $trip->trip_date->toDateString()) {
                    throw ValidationException::withMessages([
                        'status' => 'This trip starts on ' . $trip->trip_date->format('F j, Y') . '.',
                    ]);
                }

                $trip->forceFill([
                    'trip_status' => 'in_progress',
                    'actual_departure_time' => now()->format('H:i:s'),
                ])->save();
            }

            if ($status === TripStatusUpdate::RETURNING) {
                $tripEnd = ($trip->vehicleRequest?->trip_end_date ?? $trip->trip_date)->toDateString()
                    . ' ' . ($trip->estimated_return_time ?: '23:59:59');
                if ($validated['planned_pickup_at'] > substr($tripEnd, 0, 16)) {
                    throw ValidationException::withMessages([
                        'planned_pickup_at' => 'The pickup must be before the trip ends.',
                    ]);
                }
            }

            $record = TripStatusUpdate::create([
                'trip_id' => $trip->id,
                'updated_by' => $user->id,
                'status' => $status,
                'planned_pickup_at' => $validated['planned_pickup_at'] ?? null,
                'note' => $validated['note'] ?? null,
                'recorded_at' => now(),
            ]);

            if ($status === TripStatusUpdate::FINISHED) {
                $trip->forceFill([
                    'trip_status' => 'completed',
                    'actual_return_time' => now()->format('H:i:s'),
                ])->save();
                // A completed trip is no longer active, so its vehicle and driver are free.
            }

            return $record;
        });

        $trip = $update->trip->load(TripResource::WITH_STATUS);

        return (new TripResource($trip))
            ->additional(['message' => TripStatusUpdate::LABELS[$update->status] . ' recorded.'])
            ->response()
            ->setStatusCode(201);
    }
}
