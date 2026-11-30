<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VehicleRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VehicleRequestTimeValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_faculty_can_create_overnight_request_with_return_time_before_departure_clock_time(): void
    {
        $faculty = User::factory()->create(['role' => 'faculty']);
        $startDate = now()->addDays(3)->toDateString();
        $payload = $this->requestData($startDate, now()->addDays(4)->toDateString());

        $response = $this->actingAs($faculty, 'sanctum')
            ->postJson('/api/vehicle-requests', $payload)
            ->assertOk();

        $this->assertSame('13:00', substr($response->json('data.return_time'), 0, 5));

        $this->actingAs($faculty, 'sanctum')
            ->postJson('/api/vehicle-requests', $this->requestData($startDate, $startDate))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('estimated_return_time');
    }

    public function test_pending_request_edit_allows_earlier_clock_time_only_for_later_end_date(): void
    {
        $faculty = User::factory()->create(['role' => 'faculty']);
        $startDate = now()->addDays(3)->toDateString();
        $vehicleRequest = VehicleRequest::factory()->create([
            'requester_id' => $faculty->id,
            'status' => 'pending',
            'trip_date' => $startDate,
            'trip_end_date' => $startDate,
        ]);

        $response = $this->actingAs($faculty, 'sanctum')
            ->putJson(
                "/api/vehicle-requests/{$vehicleRequest->id}/edit",
                $this->requestData($startDate, now()->addDays(4)->toDateString())
            )
            ->assertOk();

        $this->assertSame('13:00', substr($response->json('data.return_time'), 0, 5));

        $this->actingAs($faculty, 'sanctum')
            ->putJson(
                "/api/vehicle-requests/{$vehicleRequest->id}/edit",
                $this->requestData($startDate, $startDate)
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('estimated_return_time');
    }

    private function requestData(string $startDate, string $endDate): array
    {
        return [
            'destination' => 'Regional Office',
            'purpose' => 'Overnight outreach visit',
            'trip_date' => $startDate,
            'trip_end_date' => $endDate,
            'trip_type' => 'inclusive',
            'departure_time' => '15:00',
            'estimated_return_time' => '13:00',
            'passengers' => 'Outreach team',
            'number_of_passengers' => 3,
        ];
    }
}
