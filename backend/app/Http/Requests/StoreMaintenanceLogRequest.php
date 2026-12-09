<?php

namespace App\Http\Requests;

use App\Models\VehicleMaintenance;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMaintenanceLogRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasRole('super_admin', 'administrator', 'staff') ?? false;
    }

    public function rules(): array
    {
        return [
            'vehicle_id' => ['required', 'integer', 'exists:vehicles,id'],
            'type' => ['required', Rule::in(VehicleMaintenance::TYPES)],
            'maintenance_category' => ['sometimes', Rule::in(['preventive', 'corrective'])],
            'description' => ['nullable', 'string', 'max:500'],
            'date_performed' => ['required', 'date'],
            'cost' => ['nullable', 'decimal:0,2', 'min:0'],
            'next_due_date' => ['nullable', 'date', 'after_or_equal:date_performed'],
            'status' => ['sometimes', Rule::in(VehicleMaintenance::STATUSES)],
        ];
    }
}