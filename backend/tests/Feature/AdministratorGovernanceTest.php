<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Driver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdministratorGovernanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_cannot_create_admin_or_super_admin_accounts(): void
    {
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/register', $this->registrationData('new.admin', User::ROLE_ADMINISTRATOR))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role');

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/register', $this->registrationData('new.super', User::ROLE_SUPER_ADMIN))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role');

        $this->assertSame(1, User::query()->activeAdministrators()->count());
    }

    public function test_admin_roles_cannot_be_assigned_or_removed_through_generic_user_edits(): void
    {
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $administrator = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
        $staff = User::factory()->create(['role' => User::ROLE_STAFF]);

        $this->actingAs($superAdmin, 'sanctum')
            ->putJson("/api/users/{$staff->id}", [
                'first_name' => $staff->first_name,
                'last_name' => $staff->last_name,
                'username' => $staff->username,
                'position' => $staff->position,
                'phone_number' => $staff->phone_number,
                'role' => User::ROLE_ADMINISTRATOR,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role');

        $this->assertSame(User::ROLE_STAFF, $staff->fresh()->role);

        $this->actingAs($superAdmin, 'sanctum')
            ->putJson("/api/users/{$administrator->id}", [
                'first_name' => $administrator->first_name,
                'last_name' => $administrator->last_name,
                'username' => $administrator->username,
                'position' => $administrator->position,
                'phone_number' => $administrator->phone_number,
                'role' => User::ROLE_STAFF,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role');

        $this->assertSame(User::ROLE_ADMINISTRATOR, $administrator->fresh()->role);
    }

    public function test_admin_cannot_manage_accounts_but_super_admin_can_manage_admin_accounts(): void
    {
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $administrator = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/users')
            ->assertForbidden();

        $this->actingAs($superAdmin, 'sanctum')
            ->putJson("/api/users/{$administrator->id}", [
                'first_name' => $administrator->first_name,
                'last_name' => $administrator->last_name,
                'username' => $administrator->username,
                'position' => $administrator->position,
                'phone_number' => $administrator->phone_number,
                'role' => User::ROLE_ADMINISTRATOR,
            ])
            ->assertOk()
            ->assertJsonPath('data.role', User::ROLE_ADMINISTRATOR);
    }

    public function test_super_admin_can_create_a_driver_login_linked_to_an_existing_driver_profile(): void
    {
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $driver = $this->makeDriver([
            'first_name' => 'Fleet',
            'last_name' => 'Driver',
            'license_number' => 'GOV-DRIVER-001',
            'license_expiry_date' => '2030-12-31',
        ], account: false);

        $response = $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/register', [
                ...$this->registrationData('driver.account', User::ROLE_DRIVER),
                'driver_id' => $driver->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.role', User::ROLE_DRIVER)
            ->assertJsonPath('data.driver_id', $driver->id);

        $this->assertDatabaseHas('users', [
            'id' => $response->json('data.id'),
            'role' => User::ROLE_DRIVER,
            'driver_id' => $driver->id,
        ]);
    }

    public function test_super_admin_cannot_manage_super_admin_accounts_through_user_management(): void
    {
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);

        $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/users')
            ->assertOk()
            ->assertJsonMissing(['id' => $superAdmin->id]);

        $this->actingAs($superAdmin, 'sanctum')
            ->deleteJson("/api/users/{$superAdmin->id}")
            ->assertForbidden();
    }

    public function test_super_admin_can_be_bootstrapped_from_an_active_admin_account(): void
    {
        $administrator = User::factory()->create([
            'username' => 'bootstrap.admin',
            'role' => User::ROLE_ADMINISTRATOR,
        ]);
        $secondAdministrator = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);

        $this->artisan('users:promote-super-admin', ['username' => $administrator->username])
            ->assertExitCode(0);

        $this->assertSame(User::ROLE_SUPER_ADMIN, $administrator->fresh()->role);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => null,
            'action' => 'BOOTSTRAP_SUPER_ADMIN',
            'target_table' => 'users',
            'target_id' => (string) $administrator->id,
        ]);

        $this->artisan('users:promote-super-admin', ['username' => $secondAdministrator->username])
            ->assertExitCode(1);
        $this->assertSame(User::ROLE_ADMINISTRATOR, $secondAdministrator->fresh()->role);
    }

    public function test_admin_account_cannot_be_deactivated_outside_the_transfer_workflow(): void
    {
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $administrator = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);

        $this->actingAs($superAdmin, 'sanctum')
            ->deleteJson("/api/users/{$administrator->id}")
            ->assertForbidden();

        $this->assertTrue($administrator->fresh()->is_active);
    }

    public function test_user_registration_rejects_digits_in_names_and_letters_in_phone_numbers(): void
    {
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/register', [
                ...$this->registrationData('invalid.name'),
                'first_name' => 'Test3',
                'phone_number' => '0917ABC1234',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['first_name', 'phone_number']);
    }

    public function test_user_updates_reject_digits_in_names_and_letters_in_phone_numbers(): void
    {
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $staff = User::factory()->create(['role' => User::ROLE_STAFF]);

        $this->actingAs($superAdmin, 'sanctum')
            ->putJson("/api/users/{$staff->id}", [
                'first_name' => 'Jordan2',
                'last_name' => $staff->last_name,
                'username' => $staff->username,
                'phone_number' => '0917ABC1234',
                'role' => User::ROLE_STAFF,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['first_name', 'phone_number']);
    }

    public function test_deactivation_revokes_tokens_but_retains_user_row(): void
    {
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $user = User::factory()->create(['role' => User::ROLE_FACULTY]);
        $token = $user->createToken('existing-device')->accessToken;

        $this->actingAs($superAdmin, 'sanctum')
            ->deleteJson("/api/users/{$user->id}")
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'username' => $user->username,
            'is_active' => false,
        ]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->id]);
    }

    private function registrationData(string $email, string $role = User::ROLE_FACULTY): array
    {
        return [
            'first_name' => 'Test',
            'last_name' => 'Administrator',
            'username' => $email,
            'password' => 'StrongPassword123!',
            'password_confirmation' => 'StrongPassword123!',
            'role' => $role,
        ];
    }
}
