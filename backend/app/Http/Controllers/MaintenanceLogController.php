<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreMaintenanceLogRequest;
use App\Http\Requests\UpdateMaintenanceLogRequest;
use App\Http\Resources\MaintenanceLogResource;
use App\Models\VehicleMaintenance;
use App\Services\AllocationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MaintenanceLogController extends Controller
{
    public function __construct(private AllocationService $allocations)
    {
    }

    private const VEHICLE_COLUMNS = 'vehicle:id,plate_number,vehicle_model,mileage,status';

    /**
     * The API uses the names `type` and `date_performed`.
     * The database columns are `maintenance_type` and `maintenance_date`.
     */
    private const COLUMN_MAP = [
        'type' => 'maintenance_type',
        'date_performed' => 'maintenance_date',
    ];

    /**
     * GET /api/maintenance-logs
     * Query params: ?vehicle_id=3, ?type=repair, ?month=1, ?year=2026, ?page=1, ?per_page=10
     */
    public function index(Request $request)
    {
        $request->validate([
            'month' => ['nullable', 'integer', 'between:1,12'],
            'year' => ['nullable', 'integer', 'between:1900,2200'],
            'month_from' => ['nullable', 'integer', 'between:1,12'],
            'month_to' => ['nullable', 'integer', 'between:1,12'],
            'year_from' => ['nullable', 'integer', 'between:1900,2200'],
            'year_to' => ['nullable', 'integer', 'between:1900,2200'],
            'sort' => ['nullable', 'in:date,created'],
        ]);

        $query = VehicleMaintenance::query()->with(self::VEHICLE_COLUMNS);
        $today = now()->toDateString();

        if ($request->filled('vehicle_id')) {
            $query->where('vehicle_id', $request->query('vehicle_id'));
        }

        if ($request->filled('type')) {
            $query->where('maintenance_type', $request->query('type'));
        }

        if ($request->filled('status')) {
            match ($request->query('status')) {
                'upcoming' => $query->where('status', 'scheduled')->where(function ($dateQuery) use ($today) {
                    $dateQuery->whereDate('maintenance_date', '>=', $today)->orWhereNull('maintenance_date');
                }),
                'overdue' => $query->where('status', 'scheduled')->whereDate('maintenance_date', '<', $today),
                default => $query->where('status', $request->query('status')),
            };
        }

        if ($request->filled('search')) {
            $search = $request->query('search');
            $query->where(function ($searchQuery) use ($search) {
                $searchQuery
                    ->where('description', 'like', "%{$search}%")
                    ->orWhere('maintenance_type', 'like', "%{$search}%")
                    ->orWhereHas('vehicle', function ($vehicleQuery) use ($search) {
                        $vehicleQuery->where('plate_number', 'like', "%{$search}%")
                            ->orWhere('vehicle_model', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('year')) {
            $query->whereYear('maintenance_date', $request->query('year'));
        } elseif ($request->filled('year_from')) {
            $query->whereYear('maintenance_date', '>=', $request->query('year_from'));
        }
        if ($request->filled('year_to') && !$request->filled('year')) {
            $query->whereYear('maintenance_date', '<=', $request->query('year_to'));
        }

        if ($request->filled('month')) {
            $query->whereMonth('maintenance_date', $request->query('month'));
        } elseif ($request->filled('month_from')) {
            $query->whereMonth('maintenance_date', '>=', $request->query('month_from'));
        }
        if ($request->filled('month_to') && !$request->filled('month')) {
            $query->whereMonth('maintenance_date', '<=', $request->query('month_to'));
        }

        $summaryQuery = VehicleMaintenance::query();
        $summary = [
            'total' => (clone $summaryQuery)->count(),
            'this_month' => (clone $summaryQuery)->whereYear('maintenance_date', now()->year)
                ->whereMonth('maintenance_date', now()->month)->count(),
            'upcoming' => (clone $summaryQuery)->where('status', 'scheduled')->where(function ($dateQuery) use ($today) {
                $dateQuery->whereDate('maintenance_date', '>=', $today)->orWhereNull('maintenance_date');
            })->count(),
            'overdue' => (clone $summaryQuery)->where('status', 'scheduled')
                ->whereDate('maintenance_date', '<', $today)->count(),
        ];

        // Totals for the current filters (used by the Maintenance report on the Reports page).
        $results = [
            'total' => (clone $query)->count(),
            'completed' => (clone $query)->where('status', 'completed')->count(),
            'completed_cost' => (float) (clone $query)->where('status', 'completed')->sum('cost'),
        ];

        // The report lists records by maintenance date; the Maintenance page by newest entry.
        if ($request->query('sort') === 'date') {
            $query->orderByDesc('maintenance_date');
        }

        $perPage = min(max((int) $request->query('per_page', 10), 1), 100);
        $page = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->appends($request->query());

        return MaintenanceLogResource::collection($page)->additional([
            'summary' => $summary,
            'results' => $results,
        ]);
    }

    /**
     * POST /api/maintenance-logs
     */
    public function store(StoreMaintenanceLogRequest $request)
    {
        $columns = array_merge(['status' => 'scheduled', 'maintenance_category' => 'preventive'], $this->toColumns($request->validated()));
        $isCompleted = $columns['status'] === 'completed';

        if ($isCompleted) {
            $columns['completion_date'] = now()->toDateString();
        }

        $log = DB::transaction(function () use ($columns, $isCompleted) {
            if (in_array($columns['status'], VehicleMaintenance::BLOCKING_STATUSES, true)) {
                $this->allocations->assertMaintenanceDateDoesNotOverlapTrip(
                    (int) $columns['vehicle_id'],
                    $columns['maintenance_date']
                );
            }

            $log = VehicleMaintenance::create($columns);
            $log->load(self::VEHICLE_COLUMNS);


            if ($isCompleted) {
                $this->restoreVehicleAvailability($log);
            }

            return $log->fresh(self::VEHICLE_COLUMNS);
        });

        return (new MaintenanceLogResource($log))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * PATCH /api/maintenance-logs/{id}
     */
    public function update(UpdateMaintenanceLogRequest $request, VehicleMaintenance $maintenanceLog)
    {
        $columns = $this->toColumns($request->validated());
        $isCompleting = ($columns['status'] ?? $maintenanceLog->status) === 'completed'
            && $maintenanceLog->status !== 'completed';

        if ($isCompleting) {
            $columns['completion_date'] = now()->toDateString();
        }

        $vehicleId = (int) ($columns['vehicle_id'] ?? $maintenanceLog->vehicle_id);
        $maintenanceDate = $columns['maintenance_date']
            ?? $maintenanceLog->maintenance_date->toDateString();
        $status = $columns['status'] ?? $maintenanceLog->status;

        DB::transaction(function () use ($maintenanceLog, $columns, $isCompleting, $vehicleId, $maintenanceDate, $status) {
            if (in_array($status, VehicleMaintenance::BLOCKING_STATUSES, true)) {
                $this->allocations->assertMaintenanceDateDoesNotOverlapTrip($vehicleId, $maintenanceDate);
            }

            $maintenanceLog->update($columns);
            $maintenanceLog->load(self::VEHICLE_COLUMNS);


            if ($isCompleting) {
                $this->restoreVehicleAvailability($maintenanceLog);
            }
        });

        return new MaintenanceLogResource($maintenanceLog->fresh(self::VEHICLE_COLUMNS));
    }

    /**
     * Rename API field names to database column names.
     */
    private function toColumns(array $validated): array
    {
        $columns = [];

        foreach ($validated as $key => $value) {
            $columns[self::COLUMN_MAP[$key] ?? $key] = $value;
        }

        return $columns;
    }

    private function restoreVehicleAvailability(VehicleMaintenance $log): void
    {
        $vehicle = $log->vehicle;

        if (
            $vehicle->status === 'maintenance'
            && ! $vehicle->maintenanceLogs()->where('status', 'in_progress')->exists()
        ) {
            $vehicle->update(['status' => 'available']);
        }
    }
}