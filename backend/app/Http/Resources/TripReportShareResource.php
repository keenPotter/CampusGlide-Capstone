<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TripReportShareResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'filters' => $this->filters,
            'created_at' => $this->created_at?->toISOString(),
            'read_at' => $this->read_at,
            'sender' => [
                'id' => $this->sender->id,
                'name' => $this->sender->full_name,
                'username' => $this->sender->username,
            ],
        ];
    }
}
