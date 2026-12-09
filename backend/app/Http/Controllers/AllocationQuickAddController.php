<?php

namespace App\Http\Controllers;

use App\Models\Allocation;
use App\Models\Driver;
use App\Models\FuelUsageRecord;
use App\Models\PostTravelReport;
use App\Models\PreventiveMaintenanceChecklist;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleMaintenance;
use App\Services\AllocationService;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Add, edit and remove drivers and vehicles from the allocation page.
 * Administrators and staff (route middleware).
 *
 * Removing: a driver or vehicle with any history (trips, allocations, reports, maintenance)
 * is archived (is_active = false) so the old records keep it. One without history is deleted.
 * A driver or vehicle on a scheduled or ongoing trip cannot be removed.
 */
class AllocationQuickAddController extends Controller
{
    /**
     * POST /api/allocation-drivers
     */
    public function storeDriver(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            // Column length is 20 in the drivers table.
            'contact_number' => ['required', 'string', 'regex:/^09\d{9}$/'],
            'license_number' => ['required', 'string', 'max:50', 'unique:drivers,license_number'],
            'license_expiry_date' => ['required', 'date_format:Y-m-d'],
        ]);

        // The drivers table keeps first and last name in separate columns.
        // The last word is the last name. A single word is used for both.
        $parts = preg_split('/\s+/', trim($validated['name']));
        $lastName = count($parts) > 1 ? array_pop($parts) : $parts[0];
        $firstName = implode(' ', $parts);

        $driver = Driver::create([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'contact_number' => $validated['contact_number'],
            'license_number' => $validated['license_number'],
            'license_expiry_date' => $validated['license_expiry_date'],
            'is_available' => true,
            'is_active' => true,
        ]);

        return response()->json(['data' => AllocationService::driverOption($driver)], 201);
    }

    /**
     * PUT /api/allocation-drivers/{driver}
     */
    public function updateDriver(Request $request, Driver $driver): JsonResponse
    {
        $this->abortIfArchived($driver->is_active === false, 'driver');

        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'contact_number' => ['required', 'string', 'regex:/^09\d{9}$/'],
            'license_number' => [
                'required', 'string', 'max:50',
                Rule::unique('drivers', 'license_number')->ignore($driver->id),
            ],
            'license_expiry_date' => ['required', 'date_format:Y-m-d'],
            'address' => ['nullable', 'string', 'max:255'],
        ]);

        $driver->update($validated);

        return response()->json(['data' => AllocationService::driverOption($driver->fresh())]);
    }

    /**
     * POST /api/allocation-drivers/remove   { ids: [1, 2] }
     */
    public function destroyDrivers(Request $request): JsonResponse
    {
        $ids = $this->validatedIds($request, 'drivers');
        $drivers = Driver::whereIn('id', $ids)->where('is_active', true)->get();

        $busy = Trip::whereIn('driver_id', $drivers->pluck('id'))
            ->whereIn('trip_status', AllocationService::ACTIVE)
            ->pluck('driver_id')
            ->unique();

        if ($busy->isNotEmpty()) {
            $names = $drivers->whereIn('id', $busy)->map(fn (Driver $d) => $d->full_name)->join(', ');
            throw ValidationException::withMessages([
                'ids' => "Cannot remove {$names}: assigned to a scheduled or ongoing trip. Reassign the trip first.",
            ]);
        }

        $result = DB::transaction(function () use ($drivers) {
            $deleted = 0;
            $archived = 0;

            foreach ($drivers as $driver) {
                $hasHistory = Trip::where('driver_id', $driver->id)->exists()
                    || Allocation::where('driver_id', $driver->id)->exists()
                    || User::where('driver_id', $driver->id)->exists();

                if ($hasHistory) {
                    $driver->update(['is_active' => false, 'is_available' => false, 'assigned_vehicle_id' => null]);
                    $archived++;
                } else {
                    $driver->delete();
                    $deleted++;
                }
            }

            return compact('deleted', 'archived');
        });

        return response()->json([
            'data' => ['ids' => $drivers->pluck('id')->values(), ...$result],
        ]);
    }

    /**
     * POST /api/allocation-vehicles
     */
    public function storeVehicle(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'plate_number' => ['required', 'string', 'max:20', 'unique:vehicles,plate_number'],
            'vehicle_model' => ['required', 'string', 'max:100'],
            'vehicle_type' => ['nullable', 'string', 'max:50'],
            'capacity' => ['required', 'integer', 'min:1', 'max:100'],
        ]);

        $vehicle = Vehicle::create([
            ...$validated,
            // vehicle_type is required in the table, but the quick-add form does not ask for it.
            'vehicle_type' => $validated['vehicle_type'] ?? 'Not specified',
            'status' => 'available',
            'is_active' => true,
        ]);

        return response()->json(['data' => AllocationService::vehicleOption($vehicle)], 201);
    }

    /**
     * PUT /api/allocation-vehicles/{vehicle}
     */
    public function updateVehicle(Request $request, Vehicle $vehicle): JsonResponse
    {
        $this->abortIfArchived(! $vehicle->is_active, 'vehicle');

        $validated = $request->validate([
            'plate_number' => [
                'required', 'string', 'max:20',
                Rule::unique('vehicles', 'plate_number')->ignore($vehicle->id),
            ],
            'vehicle_model' => ['required', 'string', 'max:100'],
            'vehicle_type' => ['nullable', 'string', 'max:50'],
            'color' => ['nullable', 'string', 'max:50'],
            'capacity' => ['required', 'integer', 'min:1', 'max:100'],
        ]);

        $vehicle->update([
            ...$validated,
            // vehicle_type is required in the table.
            'vehicle_type' => filled($validated['vehicle_type'] ?? null) ? $validated['vehicle_type'] : 'Not specified',
        ]);

        return response()->json(['data' => AllocationService::vehicleOption($vehicle->fresh())]);
    }

    /**
     * POST /api/allocation-vehicles/remove   { ids: [1, 2] }
     */
    public function destroyVehicles(Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $ids = $this->validatedIds($request, 'vehicles');
        $vehicles = Vehicle::whereIn('id', $ids)->where('is_active', true)->get();

        $busy = Trip::whereIn('vehicle_id', $vehicles->pluck('id'))
            ->whereIn('trip_status', AllocationService::ACTIVE)
            ->pluck('vehicle_id')
            ->unique();

        if ($busy->isNotEmpty()) {
            $plates = $vehicles->whereIn('id', $busy)->pluck('plate_number')->join(', ');
            throw ValidationException::withMessages([
                'ids' => "Cannot remove {$plates}: assigned to a scheduled or ongoing trip. Reassign the trip first.",
            ]);
        }

        $result = DB::transaction(function () use ($vehicles, $request, $auditLogger) {
            $deleted = 0;
            $archived = 0;

            foreach ($vehicles as $vehicle) {
                // Maintenance logs count as history, so deleting never cascades them away.
                $hasHistory = Trip::where('vehicle_id', $vehicle->id)->exists()
                    || Allocation::where('vehicle_id', $vehicle->id)->exists()
                    || VehicleMaintenance::where('vehicle_id', $vehicle->id)->exists()
                    || PostTravelReport::where('vehicle_id', $vehicle->id)->exists()
                    || FuelUsageRecord::where('vehicle_id', $vehicle->id)->exists()
                    || PreventiveMaintenanceChecklist::where('vehicle_id', $vehicle->id)->exists();

                if ($hasHistory) {
                    $vehicle->update(['is_active' => false]);
                    $archived++;
                    $disposition = 'archived';
                } else {
                    $vehicle->delete();
                    $deleted++;
                    $disposition = 'deleted';
                }

                $auditLogger->logAction(
                    $request,
                    'REMOVE_VEHICLES',
                    'vehicles',
                    $vehicle->id,
                    metadata: ['disposition' => $disposition],
                );
            }

            return compact('deleted', 'archived');
        });

        return response()->json([
            'data' => ['ids' => $vehicles->pluck('id')->values(), ...$result],
        ]);
    }

    /** @return array<int, int> */
    private function validatedIds(Request $request, string $table): array
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer', 'distinct', Rule::exists($table, 'id')],
        ]);

        return $validated['ids'];
    }

    private function abortIfArchived(bool $archived, string $kind): void
    {
        if ($archived) {
            throw ValidationException::withMessages([
                'id' => "This {$kind} has been removed and can no longer be edited.",
            ]);
        }
    }
}
