<?php

namespace App\Http\Controllers;

use App\Models\Driver;
use App\Models\ResourceUnavailability;
use App\Models\Vehicle;
use App\Models\VehicleMaintenance;
use App\Services\AllocationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ResourceUnavailabilityController extends Controller
{
    public function index(): JsonResponse
    {
        $periods = ResourceUnavailability::query()
            ->whereDate('end_date', '>=', now()->toDateString())
            ->with(['vehicle', 'driver.user'])
            ->orderBy('start_date')
            ->orderBy('id')
            ->get()
            ->map(fn (ResourceUnavailability $period) => $this->present($period));

        return response()->json(['data' => $periods]);
    }

    public function store(Request $request, AllocationService $allocations): JsonResponse
    {
        $resourceTable = $request->input('resource_type') === 'vehicle' ? 'vehicles' : 'drivers';
        $data = $request->validate([
            'resource_type' => ['required', Rule::in(['vehicle', 'driver'])],
            'resource_id' => ['required', 'integer', Rule::exists($resourceTable, 'id')],
            'start_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $period = DB::transaction(function () use ($data, $request, $allocations) {
            $resourceColumn = $data['resource_type'] === 'vehicle' ? 'vehicle_id' : 'driver_id';
            $resourceId = (int) $data['resource_id'];

            $resourceQuery = $data['resource_type'] === 'vehicle'
                ? Vehicle::query()
                : Driver::query();
            $resourceQuery->whereKey($resourceId)->lockForUpdate()->firstOrFail();

            $existingPeriod = ResourceUnavailability::query()
                ->where($resourceColumn, $resourceId)
                ->whereDate('start_date', '<=', $data['end_date'])
                ->whereDate('end_date', '>=', $data['start_date'])
                ->first();

            if ($existingPeriod) {
                throw ValidationException::withMessages([
                    'start_date' => "This resource already has an unavailable period from {$existingPeriod->start_date->toDateString()} through {$existingPeriod->end_date->toDateString()}.",
                ]);
            }

            $warnings = [];
            if ($data['resource_type'] === 'vehicle') {
                $maintenanceWarning = $this->vehicleMaintenanceConflict(
                    $resourceId,
                    $data['start_date'],
                    $data['end_date']
                );
                if ($maintenanceWarning) {
                    $warnings[] = $maintenanceWarning;
                }
            }

            $trips = $allocations->busyTrips($data['start_date'], $data['end_date'])
                ->where("trips.{$resourceColumn}", $resourceId)
                ->with('vehicleRequest')
                ->get();

            if ($trips->isNotEmpty()) {
                $tripList = $trips->map(function ($trip) {
                    $endDate = $trip->vehicleRequest?->trip_end_date?->toDateString()
                        ?? $trip->trip_date->toDateString();

                    return "Trip #{$trip->id} ({$trip->trip_date->toDateString()} to {$endDate})";
                })->implode(', ');

                $warnings[] = "Reassign these scheduled or ongoing trips before marking the resource unavailable: {$tripList}.";
            }

            if ($warnings) {
                throw ValidationException::withMessages([
                    'start_date' => implode(' ', $warnings),
                ]);
            }

            return ResourceUnavailability::create([
                $resourceColumn => $resourceId,
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
                'reason' => trim($data['reason']),
                'created_by' => $request->user()->id,
            ])->load(['vehicle', 'driver.user']);
        });

        return response()->json(['data' => $this->present($period)], 201);
    }

    public function destroy(ResourceUnavailability $resourceUnavailability): JsonResponse
    {
        $resourceUnavailability->delete();

        return response()->json(['message' => 'Unavailable period removed.']);
    }

    private function vehicleMaintenanceConflict(int $vehicleId, string $startDate, string $endDate): ?string
    {
        $maintenance = VehicleMaintenance::query()
            ->where('vehicle_id', $vehicleId)
            ->whereIn('status', VehicleMaintenance::BLOCKING_STATUSES)
            ->where(function ($query) use ($startDate, $endDate) {
                $query->where('status', 'in_progress')
                    ->orWhereBetween('maintenance_date', [$startDate, $endDate]);
            })
            ->orderBy('maintenance_date')
            ->get();

        if ($maintenance->isEmpty()) {
            return null;
        }

        $details = $maintenance->map(fn (VehicleMaintenance $record) => $record->status === 'in_progress'
                ? "maintenance in progress (record #{$record->id})"
                : "scheduled maintenance on {$record->maintenance_date->toDateString()} (record #{$record->id})"
            )->implode(', ');

        return "This vehicle already has blocking maintenance: {$details}.";
    }

    private function present(ResourceUnavailability $period): array
    {
        $isVehicle = $period->vehicle_id !== null;
        $resource = $isVehicle ? $period->vehicle : $period->driver;

        return [
            'id' => $period->id,
            'resource_type' => $isVehicle ? 'vehicle' : 'driver',
            'resource_id' => $isVehicle ? $period->vehicle_id : $period->driver_id,
            'resource_label' => $isVehicle
                ? trim("{$resource?->vehicle_model} ({$resource?->plate_number})")
                : ($resource?->full_name ?? "Driver #{$period->driver_id}"),
            'start_date' => $period->start_date?->toDateString(),
            'end_date' => $period->end_date?->toDateString(),
            'reason' => $period->reason,
        ];
    }
}
