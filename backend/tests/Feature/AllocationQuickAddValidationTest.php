<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AllocationQuickAddValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_vehicle_quick_add_requires_a_valid_capacity(): void
    {
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $payload = [
            'plate_number' => 'CAP-001',
            'vehicle_model' => 'Toyota HiAce',
        ];

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/allocation-vehicles', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('capacity');

        $this->postJson('/api/allocation-vehicles', [...$payload, 'capacity' => 15])
            ->assertCreated()
            ->assertJsonPath('data.capacity', 15);
    }

    public function test_driver_account_creates_its_driver_profile_and_requires_a_mobile_number(): void
    {
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $payload = [
            'first_name' => 'Jordan',
            'last_name' => 'Lee',
            'username' => 'jordan.lee',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => User::ROLE_DRIVER,
            'phone_number' => '0912345678',
            'license_number' => 'LICENSE-CAP-001',
            'license_expiry_date' => now()->addYear()->toDateString(),
        ];

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/register', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('phone_number');

        $this->postJson('/api/register', [...$payload, 'phone_number' => '09123456789'])
            ->assertCreated();

        $account = User::where('username', 'jordan.lee')->firstOrFail();
        // The profile holds the license; the name and number are stored once, on the account.
        $this->assertDatabaseHas('drivers', [
            'id' => $account->driver_id,
            'license_number' => 'LICENSE-CAP-001',
        ]);
        $this->assertSame('Jordan Lee', $account->driver->full_name);
        $this->assertSame('09123456789', $account->driver->contact_number);
    }

    public function test_driver_account_rejects_digits_in_the_name_and_requires_license_details(): void
    {
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/register', [
                'first_name' => 'Jordan2',
                'last_name' => 'Lee',
                'username' => 'jordan.lee',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'role' => User::ROLE_DRIVER,
                'phone_number' => '09123456789',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['first_name', 'license_number', 'license_expiry_date']);
    }
}
