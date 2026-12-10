<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'username' => $this->username,
            'role' => $this->role,
            'driver_id' => $this->driver_id,
            'position' => $this->position,
            'phone_number' => $this->phone_number,
            'is_active' => $this->is_active,
            'deletion_requested_at' => $this->deletion_requested_at,
            'deletion_due_at' => $this->deletion_requested_at?->copy()->addDays(30),
        ];
    }
}