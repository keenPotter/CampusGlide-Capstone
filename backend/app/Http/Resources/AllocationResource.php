<?php

namespace App\Http\Resources;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AllocationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $trip = $this->trip;
        $vehicleRequest = $trip?->vehicleRequest;

        return [
            'id' => $this->id,
            'status' => $trip?->trip_status,
            'trip' => [
                'id' => $trip?->id,
                'trip_date' => $trip?->trip_date ? Carbon::parse($trip->trip_date)->toDateString() : null,
                // The last day of the trip (the end date is kept on the vehicle request).
                'trip_end_date' => $vehicleRequest?->trip_end_date
                    ? Carbon::parse($vehicleRequest->trip_end_date)->toDateString()
                    : ($trip?->trip_date ? Carbon::parse($trip->trip_date)->toDateString() : null),
                'departure_time' => $trip?->departure_time,
                'estimated_return_time' => $trip?->estimated_return_time,
                'destination' => $trip?->destination,
                'purpose' => $trip?->purpose,
                'status' => $trip?->trip_status,
                // Live driver status (departed, arrived, back on campus, ...).
                ...($trip ? array_intersect_key(
                    \App\Http\Resources\TripResource::driverStatus($trip),
                    array_flip(['driver_status', 'free_until', 'next_statuses'])
                ) : []),
                // Shared ride: shareable flag, route, seats left and riders.
                ...($trip ? \App\Http\Resources\TripResource::sharing($trip) : []),
            ],
            'vehicle_request' => [
                'id' => $vehicleRequest?->id,
                // The frontend shows the print button only for an approved request.
                'status' => $vehicleRequest?->status,
                // The frontend filters allocations by trip type.
                'trip_type' => $vehicleRequest?->trip_type,
                'booking_source' => $vehicleRequest?->booking_source ?? 'online',
                'requester' => $vehicleRequest?->requester?->full_name
                    ?? $vehicleRequest?->requester_name,
                'requester_department' => $vehicleRequest?->requester_department,
                'requester_contact' => $vehicleRequest?->requester_contact,
                // Shown in the allocation summary table.
                'number_of_passengers' => $vehicleRequest?->number_of_passengers,
            ],
            'vehicle' => [
                'id' => $trip?->vehicle?->id,
                'plate_number' => $trip?->vehicle?->plate_number,
                'vehicle_model' => $trip?->vehicle?->vehicle_model,
                'capacity' => $trip?->vehicle?->capacity,
            ],
            // Trips reference fleet driver profiles; login accounts are separate.
            'driver' => [
                'id' => $trip?->driver?->id,
                'name' => $trip?->driver?->full_name,
                'contact_number' => $trip?->driver?->contact_number,
                'license_number' => $trip?->driver?->license_number,
            ],
            'allocated_by' => $this->allocatedBy?->full_name,
            'allocation_date' => $this->allocation_date,
            'notes' => $this->notes,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}