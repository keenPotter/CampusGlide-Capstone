<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AuditLogResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'created_at' => $this->created_at?->toISOString(),
            'user_id' => $this->user_id,
            'user' => $this->user ? [
                'id' => $this->user->id,
                'name' => $this->user->full_name,
                'username' => $this->user->username,
            ] : null,
            'action' => $this->action,
            'target_table' => $this->target_table,
            'target_id' => $this->target_id,
            'metadata' => $this->metadata,
            'ip_address' => $this->ip_address,
        ];
    }
}
