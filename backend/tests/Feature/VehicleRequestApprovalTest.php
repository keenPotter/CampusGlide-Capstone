<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VehicleRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VehicleRequestApprovalTest extends TestCase
{
    use RefreshDatabase;

    public function test_request_cannot_be_approved_without_an_allocation(): void
    {
        $administrator = User::factory()->create(['role' => 'administrator']);
        $vehicleRequest = VehicleRequest::factory()->create(['status' => 'pending']);

        $this->actingAs($administrator, 'sanctum')
            ->patchJson("/api/vehicle-requests/{$vehicleRequest->id}/status", [
                'status' => 'approved',
            ])
            ->assertUnprocessable();

        $this->assertDatabaseHas('vehicle_requests', [
            'id' => $vehicleRequest->id,
            'status' => 'pending',
        ]);
        $this->assertDatabaseMissing('trips', [
            'vehicle_request_id' => $vehicleRequest->id,
        ]);
    }
}
