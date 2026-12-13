<?php

namespace App\Http\Resources;

use App\Models\VehicleRequest;
use App\Models\RescheduleRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class VehicleRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $pendingModification = null;
        $trip = $this->trip;
        if ($trip) {
            $pendingModification = RescheduleRequest::where('trip_id', $trip->id)
                ->where('status', 'pending')
                ->latest('id')
                ->first();
        }
        // A request riding along on another request's shared trip has no trip of its own.
        $ride = $this->relationLoaded('ride') ? $this->ride : null;
        $rideTrip = $ride?->trip;

        return [
            'id' => $this->id,
            'status' => $this->status,
            'trip_status' => $trip?->trip_status ?? $rideTrip?->trip_status,
            'shared_ride' => $ride ? [
                'id' => $ride->id,
                'trip_id' => $ride->trip_id,
                'trip_status' => $rideTrip?->trip_status,
                'trip_date' => $rideTrip?->trip_date?->toDateString(),
                'departure_time' => $rideTrip?->departure_time,
                'estimated_return_time' => $rideTrip?->estimated_return_time,
                'stop' => $ride->relationLoaded('routeStop') ? $ride->routeStop?->name : null,
                'leg' => $ride->leg,
                'leg_label' => \App\Models\TripRider::LEG_LABELS[$ride->leg] ?? $ride->leg,
                'vehicle' => $rideTrip?->relationLoaded('vehicle') && $rideTrip->vehicle
                    ? "{$rideTrip->vehicle->vehicle_model} ({$rideTrip->vehicle->plate_number})"
                    : null,
                'driver' => $rideTrip?->relationLoaded('driver') ? $rideTrip->driver?->full_name : null,
                'driver_contact' => $rideTrip?->relationLoaded('driver') ? $rideTrip->driver?->contact_number : null,
            ] : null,
            'booking_source' => $this->booking_source ?? VehicleRequest::SOURCE_ONLINE,
            'requester_name' => $this->requester_name ?: $this->requester?->full_name,
            'requester_department' => $this->requester_department,
            'requester_contact' => $this->requester_contact,
            'destination' => $this->destination,
            'purpose' => $this->purpose,
            'trip_date' => $this->trip_date?->format('Y-m-d'),
            'trip_end_date' => $this->trip_end_date?->format('Y-m-d'),
            'travel_days' => $this->travel_days,
            'trip_type' => $this->trip_type,
            'departure_time' => $this->departure_time,
            'return_time' => $this->estimated_return_time,
            'passengers' => $this->passengers,
            'number_of_passengers' => $this->number_of_passengers,
            'disapproval_reason' => $this->disapproval_reason,
            // Reason the requester gave when editing the request after it was approved.
            // The requester's reason for a pending date change (kept once, on the date change record).
            'edit_reason' => $pendingModification?->reason,
            'approved_by' => $this->approved_by,
            'approved_date' => $this->approved_date?->toIso8601String(),
            'modification_pending' => $pendingModification !== null,
            'pending_modification_request' => $pendingModification ? [
                'id' => $pendingModification->id,
                'new_date' => $pendingModification->new_date?->toDateString(),
                'new_departure_time' => $pendingModification->new_departure_time,
                'new_estimated_return_time' => $pendingModification->new_estimated_return_time,
                'new_destination' => $pendingModification->new_destination,
                'new_purpose' => $pendingModification->new_purpose,
                'new_number_of_passengers' => $pendingModification->new_number_of_passengers,
                'reason' => $pendingModification->reason,
            ] : null,
            'requested_by' => $this->requester ? [
                'id' => $this->requester->id,
                'first_name' => $this->requester->first_name,
                'last_name' => $this->requester->last_name,
            ] : null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}