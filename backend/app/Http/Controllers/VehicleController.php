<?php

namespace App\Http\Controllers;

use App\Http\Resources\VehicleResource;
use App\Models\Vehicle;

class VehicleController extends Controller
{
    /**
     * GET /api/vehicles
     * Administrators and staff can view vehicles (route middleware).
     */
    public function index()
    {
        // Removed vehicles are archived (is_active = false) and leave every vehicle list.
        return VehicleResource::collection(
            Vehicle::with('latestMaintenanceLog')
                ->where('is_active', true)
                ->orderBy('plate_number')
                ->get()
        );
    }

    /**
     * GET /api/vehicles/{id}/status
     *
     * The "is this vehicle ready to dispatch" check Sprint 4 depends on.
     */
    public function status(Vehicle $vehicle)
    {
        $latest = $vehicle->latestMaintenanceLog;

        return response()->json([
            'id' => $vehicle->id,
            'plate_number' => $vehicle->plate_number,
            'status' => $vehicle->status,
            'last_maintenance' => $latest ? [
                'type' => $latest->maintenance_type,
                'date_performed' => $latest->maintenance_date?->format('Y-m-d'),
            ] : null,
            'next_due_date' => $latest?->next_due_date?->format('Y-m-d'),
        ]);
    }
}