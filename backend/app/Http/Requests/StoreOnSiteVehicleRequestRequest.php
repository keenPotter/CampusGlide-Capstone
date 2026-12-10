<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreOnSiteVehicleRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasRole('super_admin', 'administrator') ?? false;
    }

    public function rules(): array
    {
        $returnTimeRules = ['required', 'date_format:H:i'];
        if ($this->input('trip_end_date') === $this->input('trip_date')) {
            $returnTimeRules[] = 'after:departure_time';
        }

        return [
            'requester_name' => ['required', 'string', 'max:255', 'regex:/^[\p{L}\p{M}]+(?:[ .’\'-][\p{L}\p{M}]+)*$/u'],
            'requester_department' => ['required', 'string', 'max:255'],
            'requester_contact' => ['required', 'string', 'max:20', 'regex:/^(?=(?:[^0-9]*[0-9]){7})[0-9+(). -]{7,20}$/'],
            'destination' => ['required', 'string', 'max:255'],
            'purpose' => ['required', 'string', 'max:255'],
            'trip_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'trip_end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:trip_date'],
            'trip_type' => ['required', 'in:inclusive,exclusive'],
            'departure_time' => ['required', 'date_format:H:i'],
            'estimated_return_time' => $returnTimeRules,
            'passengers' => ['required', 'string', 'max:255'],
            'number_of_passengers' => ['required', 'integer', 'min:1'],
            'vehicle_id' => ['nullable', 'required_with:driver_id', 'integer', 'exists:vehicles,id'],
            'driver_id' => ['nullable', 'required_with:vehicle_id', 'integer', 'exists:drivers,id'],
        ];
    }
}
