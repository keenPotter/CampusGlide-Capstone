<?php

namespace App\Http\Controllers;

use App\Http\Resources\TripResource;
use App\Models\Trip;
use App\Services\AllocationService;
use Illuminate\Http\Request;

class TripReportController extends Controller
{
    private const WITH = ['allocation', 'driver', 'vehicle', 'vehicleRequest.requester', 'cancelledBy'];

    public function __construct(private AllocationService $allocations) {}

    /**
     * GET /api/trip-reports
     * Filtered trip activity with summary totals for the same filters.
     */
    public function index(Request $request)
    {
        $filters = $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'status' => ['nullable', 'in:scheduled,in_progress,completed,cancelled'],
            'vehicle_id' => ['nullable', 'integer', 'exists:vehicles,id'],
            'driver_id' => ['nullable', 'integer', 'exists:drivers,id'],
            'trip_type' => ['nullable', 'in:inclusive,exclusive'],
            'month_from' => ['nullable', 'integer', 'between:1,12'],
            'month_to' => ['nullable', 'integer', 'between:1,12'],
            'year_from' => ['nullable', 'integer', 'between:1900,2200'],
            'year_to' => ['nullable', 'integer', 'between:1900,2200'],
            'search' => ['nullable', 'string', 'max:255'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $this->allocations->completeFinishedTrips();

        $query = Trip::query()->with(self::WITH);

        if (! empty($filters['date_from'])) {
            $query->where('trip_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->where('trip_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['status'])) {
            $query->where('trip_status', $filters['status']);
        }
        if (! empty($filters['vehicle_id'])) {
            $query->where('vehicle_id', $filters['vehicle_id']);
        }
        if (! empty($filters['driver_id'])) {
            $query->where('driver_id', $filters['driver_id']);
        }
        if (! empty($filters['trip_type'])) {
            $query->whereHas('vehicleRequest', fn ($requestQuery) =>
                $requestQuery->where('trip_type', $filters['trip_type'])
            );
        }

        // Same month and year ranges as the other pages: each range is checked on its own.
        if (! empty($filters['month_from'])) {
            $query->whereMonth('trip_date', '>=', $filters['month_from']);
        }
        if (! empty($filters['month_to'])) {
            $query->whereMonth('trip_date', '<=', $filters['month_to']);
        }
        if (! empty($filters['year_from'])) {
            $query->whereYear('trip_date', '>=', $filters['year_from']);
        }
        if (! empty($filters['year_to'])) {
            $query->whereYear('trip_date', '<=', $filters['year_to']);
        }

        if (! empty($filters['search'])) {
            $pattern = '%' . trim($filters['search']) . '%';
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
                    );
            });
        }

        $summary = [
            'total_trips' => (clone $query)->count(),
            'completed_trips' => (clone $query)->where('trip_status', 'completed')->count(),
            'completed_mileage' => (clone $query)
                ->where('trip_status', 'completed')
                ->sum('actual_mileage'),
        ];

        $trips = $query
            ->orderByDesc('trip_date')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 15))
            ->appends($request->query());

        return TripResource::collection($trips)->additional(['summary' => $summary]);
    }
}
