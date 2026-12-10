<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Vehicle extends Model
{
    use HasFactory;

    /**
     * Set by hand. Whether the vehicle is on a trip is not stored here; it is read from its
     * active trips (and their driver status updates).
     */
    public const STATUSES = [
        'available',
        'maintenance',
        'retired',
    ];

    protected $fillable = [
        'plate_number',
        'vehicle_model',
        'vehicle_type',
        'color',
        'manufacture_year',
        'capacity',
        'mileage',
        'status',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /** Date of the most recent completed maintenance, read from the maintenance logs. */
    protected function lastMaintenanceDate(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(get: function () {
            $log = $this->maintenanceLogs()
                ->where('status', 'completed')
                ->orderByDesc('maintenance_date')
                ->first();

            return $log ? ($log->completion_date ?? $log->maintenance_date) : null;
        });
    }

    /** Next due date set on the most recent maintenance log. */
    protected function nextMaintenanceDate(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            get: fn () => $this->latestMaintenanceLog?->next_due_date
        );
    }

    public function maintenanceLogs()
    {
        return $this->hasMany(VehicleMaintenance::class);
    }

    public function postTravelReports()
    {
        return $this->hasMany(PostTravelReport::class);
    }

    public function fuelUsageRecords()
    {
        return $this->hasMany(FuelUsageRecord::class);
    }

    public function preventiveMaintenanceChecklists()
    {
        return $this->hasMany(PreventiveMaintenanceChecklist::class);
    }

    /**
     * Most recent maintenance entry for this vehicle, by maintenance_date.
     */
    public function latestMaintenanceLog()
    {
        return $this->hasOne(VehicleMaintenance::class)
            ->latestOfMany('maintenance_date');
    }
}