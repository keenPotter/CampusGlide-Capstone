<?php

namespace App\Http\Controllers;

use App\Http\Resources\TripResource;
use App\Models\Trip;
use App\Services\AllocationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Read-only access to trips.
 * Trips are created and changed only through the allocation module
 * (AllocationController), so the vehicle, driver and allocation record stay in sync.
 */
class TripController extends Controller
{
    private const WITH = TripResource::WITH_STATUS;

    public function __construct(protected AllocationService $allocations)
    {
    }

    /**
     * GET /api/trips
     * All trips. Administrators and staff only (route middleware).
     * Trips that already passed their return time are marked completed first.
     */
    public function index(Request $request)
    {
        $this->allocations->completeFinishedTrips();

        $request->validate([
            'trip_type' => ['nullable', 'in:inclusive,exclusive'],
            'status' => ['nullable', 'in:scheduled,in_progress,completed'],
            'month' => ['nullable', 'integer', 'between:1,12'],
            'year' => ['nullable', 'integer', 'between:1900,2200'],
            'month_from' => ['nullable', 'integer', 'between:1,12'],
            'month_to' => ['nullable', 'integer', 'between:1,12'],
            'year_from' => ['nullable', 'integer', 'between:1900,2200'],
            'year_to' => ['nullable', 'integer', 'between:1900,2200'],
            'search' => ['nullable', 'string', 'max:255'],
            'vehicle_id' => ['nullable', 'integer'],
            'driver_id' => ['nullable', 'integer'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $query = Trip::with(self::WITH);
        if ($request->filled('vehicle_id')) {
            $query->where('vehicle_id', $request->query('vehicle_id'));
        }
        if ($request->filled('driver_id')) {
            $query->where('driver_id', $request->query('driver_id'));
        }
        if ($request->filled('status')) {
            $query->where('trip_status', $request->query('status'));
        } else {
            $query->whereIn('trip_status', AllocationService::ACTIVE);
        }

        if ($request->filled('trip_type')) {
            $query->whereHas('vehicleRequest', fn ($requestQuery) =>
                $requestQuery->where('trip_type', $request->query('trip_type'))
            );
        }

        if ($request->filled('month')) {
            $query->whereMonth('trip_date', $request->query('month'));
        } elseif ($request->filled('month_from')) {
            $query->whereMonth('trip_date', '>=', $request->query('month_from'));
        }
        if ($request->filled('month_to') && !$request->filled('month')) {
            $query->whereMonth('trip_date', '<=', $request->query('month_to'));
        }

        if ($request->filled('year')) {
            $query->whereYear('trip_date', $request->query('year'));
        } elseif ($request->filled('year_from')) {
            $query->whereYear('trip_date', '>=', $request->query('year_from'));
        }
        if ($request->filled('year_to') && !$request->filled('year')) {
            $query->whereYear('trip_date', '<=', $request->query('year_to'));
        }

        if ($request->filled('search')) {
            $pattern = '%' . trim($request->query('search')) . '%';
            $query->where(function ($searchQuery) use ($pattern) {
                $searchQuery
                    ->matchingDestinationOrPurpose($pattern)
                    ->orWhereHas('vehicle', fn ($vehicleQuery) =>
                        $vehicleQuery->where('vehicle_model', 'like', $pattern)
                            ->orWhere('plate_number', 'like', $pattern)
                    )
                    ->orWhereHas('driver', fn ($driverQuery) => $driverQuery->matching($pattern))
                    ->orWhereHas('vehicleRequest.requester', fn ($requesterQuery) =>
                        $requesterQuery->where('first_name', 'like', $pattern)
                            ->orWhere('last_name', 'like', $pattern)
                    )
                    ->orWhereHas('vehicleRequest', fn ($requestQuery) =>
                        $requestQuery->where('requester_name', 'like', $pattern)
                            ->orWhere('requester_department', 'like', $pattern)
                            ->orWhere('requester_contact', 'like', $pattern)
                    );
            });
        }

        if ($request->filled('per_page')) {
            return TripResource::collection(
                $query->orderByDesc('created_at')
                    ->orderByDesc('id')
                    ->paginate((int) $request->query('per_page'))
                    ->appends($request->query())
            );
        }

        $trips = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return TripResource::collection($trips);
    }

    /**
     * GET /api/my-trips
     * Trips of the authenticated faculty requester or assigned driver only.
     */
    public function myTrips(Request $request)
    {
        $this->allocations->completeFinishedTrips();

        $request->validate([
            'status' => ['nullable', 'in:scheduled,in_progress,completed'],
            'trip_type' => ['nullable', 'in:inclusive,exclusive'],
            'month' => ['nullable', 'integer', 'between:1,12'],
            'year' => ['nullable', 'integer', 'between:1900,2200'],
            'month_from' => ['nullable', 'integer', 'between:1,12'],
            'month_to' => ['nullable', 'integer', 'between:1,12'],
            'year_from' => ['nullable', 'integer', 'between:1900,2200'],
            'year_to' => ['nullable', 'integer', 'between:1900,2200'],
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $user = $request->user();
        $query = Trip::with(self::WITH)
            ->whereIn('trip_status', ['scheduled', 'in_progress', 'completed']);

        if ($user->hasRole('driver')) {
            abort_unless($user->driver?->is_active, 403, 'The linked driver profile is inactive or unavailable.');
            $query->where('driver_id', $user->driver_id ?? 0);
        } else {
            // Their own trips, and shared trips their requests ride along on.
            $query->where(fn ($own) => $own
                ->whereHas('vehicleRequest', fn ($query) => $query->where('requester_id', $user->id))
                ->orWhereHas('riders.vehicleRequest', fn ($query) => $query->where('requester_id', $user->id)));
        }

        if ($request->filled('status')) {
            $query->where('trip_status', $request->query('status'));
        }

        if ($request->filled('trip_type')) {
            $query->whereHas('vehicleRequest', fn ($requestQuery) =>
                $requestQuery->where('trip_type', $request->query('trip_type'))
            );
        }

        if ($request->filled('month')) {
            $query->whereMonth('trip_date', $request->query('month'));
        } elseif ($request->filled('month_from')) {
            $query->whereMonth('trip_date', '>=', $request->query('month_from'));
        }
        if ($request->filled('month_to') && !$request->filled('month')) {
            $query->whereMonth('trip_date', '<=', $request->query('month_to'));
        }

        if ($request->filled('year')) {
            $query->whereYear('trip_date', $request->query('year'));
        } elseif ($request->filled('year_from')) {
            $query->whereYear('trip_date', '>=', $request->query('year_from'));
        }
        if ($request->filled('year_to') && !$request->filled('year')) {
            $query->whereYear('trip_date', '<=', $request->query('year_to'));
        }

        if ($request->filled('search')) {
            $pattern = '%' . trim($request->query('search')) . '%';
            $query->where(function ($searchQuery) use ($pattern) {
                $searchQuery
                    ->matchingDestinationOrPurpose($pattern)
                    ->orWhereHas('vehicle', fn ($vehicleQuery) =>
                        $vehicleQuery->where('vehicle_model', 'like', $pattern)
                            ->orWhere('plate_number', 'like', $pattern)
                    )
                    ->orWhereHas('driver', fn ($driverQuery) => $driverQuery->matching($pattern));
            });
        }

        // Order by what needs attention: ongoing trips, then upcoming trips (soonest first),
        // then completed trips (most recent first).
        $page = $query
            ->orderByRaw("CASE trip_status WHEN 'in_progress' THEN 0 WHEN 'scheduled' THEN 1 ELSE 2 END")
            ->orderByRaw("CASE WHEN trip_status = 'completed' THEN NULL ELSE trip_date END ASC")
            ->orderByRaw("CASE WHEN trip_status = 'completed' THEN trip_date END DESC")
            ->orderBy('departure_time')
            ->orderByDesc('id')
            ->paginate((int) $request->input('per_page', 10))
            ->appends($request->query());

        // Drivers: show which of their other trips were booked in a trip's free gap
        // (after "Returning to campus", before the planned pickup).
        if ($user->hasRole('driver')) {
            $page->getCollection()->each(fn (Trip $trip) => $this->loadGapTrips($trip, (int) $user->driver_id));
        }

        return TripResource::collection($page);
    }

    /** The driver's other trips that start inside this trip's free gap (set as the gapTrips relation). */
    private function loadGapTrips(Trip $trip, int $driverId): void
    {
        $window = $trip->freeWindow();
        if (! $window) {
            return;
        }

        $from = ($window['back_at'] ?? $window['returning_at'])->format('Y-m-d H:i:s');
        $until = $window['until']->format('Y-m-d H:i:s');

        $trip->setRelation('gapTrips', Trip::query()
            ->where('driver_id', $driverId)
            ->whereKeyNot($trip->id)
            ->whereIn('trip_status', ['scheduled', 'in_progress', 'completed'])
            ->whereRaw('TIMESTAMP(trip_date, departure_time) >= ?', [$from])
            ->whereRaw('TIMESTAMP(trip_date, departure_time) < ?', [$until])
            ->orderBy('trip_date')
            ->orderBy('departure_time')
            ->with('vehicleRequest')
            ->get());
    }

    /**
     * GET /api/trips/{trip}
     */
    public function edit(Request $request, Trip $trip)
    {
        $user = $request->user();
        $vehicleRequest = $trip->vehicleRequest;

        abort_unless(
            (int) $vehicleRequest?->requester_id === (int) $user->id,
            403,
            'You may only edit your own trips.'
        );
        abort_if(
            in_array($trip->trip_status, ['in_progress', 'completed'], true)
                || $vehicleRequest?->status === 'approved',
            422,
            'This trip can no longer be edited directly. Use Date Change Request instead.'
        );

        $validated = $request->validate([
            'trip_date' => ['nullable', 'date_format:Y-m-d'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'departure_time' => ['nullable', 'date_format:H:i'],
            'time' => ['nullable', 'date_format:H:i'],
            'estimated_return_time' => ['nullable', 'date_format:H:i'],
            'destination' => ['nullable', 'string', 'max:255'],
            'purpose' => ['nullable', 'string', 'max:255'],
            'number_of_passengers' => ['nullable', 'integer', 'min:1'],
            'passengers' => ['nullable', 'integer', 'min:1'],
        ]);

        DB::transaction(function () use ($request, $trip, $vehicleRequest, $validated) {
            $tripUpdates = array_filter([
                'trip_date' => $validated['trip_date'] ?? $validated['date'] ?? null,
                'departure_time' => $validated['departure_time'] ?? $validated['time'] ?? null,
                'estimated_return_time' => $validated['estimated_return_time'] ?? null,
                'destination' => $validated['destination'] ?? null,
                'purpose' => $validated['purpose'] ?? null,
            ], fn ($value) => $value !== null);

            if ($tripUpdates) {
                // The destination and purpose are stored only on the request.
                $trip->update(array_diff_key($tripUpdates, array_flip(['destination', 'purpose'])));
                $vehicleRequestUpdates = [];
                if (isset($tripUpdates['trip_date'])) {
                    $vehicleRequestUpdates['trip_date'] = $tripUpdates['trip_date'];
                }
                if (isset($tripUpdates['departure_time'])) {
                    $vehicleRequestUpdates['departure_time'] = $tripUpdates['departure_time'];
                }
                if (isset($tripUpdates['estimated_return_time'])) {
                    $vehicleRequestUpdates['estimated_return_time'] = $tripUpdates['estimated_return_time'];
                }
                if (isset($tripUpdates['destination'])) {
                    $vehicleRequestUpdates['destination'] = $tripUpdates['destination'];
                }
                if (isset($tripUpdates['purpose'])) {
                    $vehicleRequestUpdates['purpose'] = $tripUpdates['purpose'];
                }
                if ($vehicleRequestUpdates) {
                    $vehicleRequest->update($vehicleRequestUpdates);
                }
            }

            $passengerCount = $validated['number_of_passengers'] ?? $validated['passengers'] ?? null;
            if ($passengerCount !== null) {
                $vehicleRequest->update([
                    'number_of_passengers' => $passengerCount,
                ]);
            }
        });

        return new TripResource($trip->fresh(self::WITH));
    }

    public function show(Trip $trip)
    {
        return new TripResource($trip->load(self::WITH));
    }
}