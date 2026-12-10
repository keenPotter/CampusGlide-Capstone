<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RoleTransferTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_transfer_downgrades_the_previous_holder_and_audits_both_holders(): void
    {
        $superAdmin = User::factory()->create([
            'role' => User::ROLE_SUPER_ADMIN,
            'password' => 'current-password',
        ]);
        $administrator = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
        $staff = User::factory()->create(['role' => User::ROLE_STAFF]);
        $outgoingToken = $administrator->createToken('admin-session')->accessToken;
        $initiatorToken = $superAdmin->createToken('super-admin-session')->plainTextToken;

        $this->withToken($initiatorToken)
            ->postJson('/api/users/role-transfers', [
                'role' => User::ROLE_ADMINISTRATOR,
                'target_user_id' => $staff->id,
                'outgoing_action' => User::ROLE_STAFF,
                'password' => 'current-password',
            ])
            ->assertOk()
            ->assertJsonPath('previous_holder.id', $administrator->id)
            ->assertJsonPath('new_holder.id', $staff->id)
            ->assertJsonPath('outgoing_status', User::ROLE_STAFF);

        $this->assertDatabaseHas('users', [
            'id' => $administrator->id,
            'role' => User::ROLE_STAFF,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $staff->id,
            'role' => User::ROLE_ADMINISTRATOR,
            'is_active' => true,
        ]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $outgoingToken->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_id' => $superAdmin->id]);

        $audit = DB::table('audit_logs')->where('action', 'TRANSFER_ADMINISTRATOR')->first();
        $this->assertNotNull($audit);
        $this->assertSame($superAdmin->id, $audit->user_id);
        $this->assertSame((string) $staff->id, $audit->target_id);
        $this->assertSame([
            'role_transferred' => User::ROLE_ADMINISTRATOR,
            'previous_holder_id' => $administrator->id,
            'previous_holder_name' => $administrator->full_name,
            'new_holder_id' => $staff->id,
            'new_holder_name' => $staff->full_name,
            'outgoing_status' => User::ROLE_STAFF,
        ], json_decode($audit->metadata, true));

        $this->withToken($initiatorToken)
            ->getJson('/api/audit-logs?action=TRANSFER_ADMINISTRATOR')
            ->assertOk()
            ->assertJsonPath('data.0.metadata.previous_holder_name', $administrator->full_name)
            ->assertJsonPath('data.0.metadata.new_holder_name', $staff->full_name)
            ->assertJsonPath('data.0.metadata.outgoing_status', User::ROLE_STAFF);
    }

    public function test_super_admin_transfer_deactivates_and_signs_out_the_outgoing_holder(): void
    {
        $superAdmin = User::factory()->create([
            'role' => User::ROLE_SUPER_ADMIN,
            'password' => 'current-password',
        ]);
        $staff = User::factory()->create(['role' => User::ROLE_STAFF]);
        $outgoingToken = $superAdmin->createToken('super-admin-session')->accessToken;
        $targetToken = $staff->createToken('staff-session')->accessToken;
        $initiatorToken = $superAdmin->createToken('confirmation-session')->plainTextToken;

        $this->withToken($initiatorToken)
            ->postJson('/api/users/role-transfers', [
                'role' => User::ROLE_SUPER_ADMIN,
                'target_user_id' => $staff->id,
                'outgoing_action' => 'inactive',
                'password' => 'current-password',
            ])
            ->assertOk()
            ->assertJsonPath('previous_holder.is_active', false)
            ->assertJsonPath('new_holder.role', User::ROLE_SUPER_ADMIN);

        $this->assertDatabaseHas('users', [
            'id' => $superAdmin->id,
            'role' => User::ROLE_SUPER_ADMIN,
            'is_active' => false,
            'deletion_requested_at' => null,
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $staff->id,
            'role' => User::ROLE_SUPER_ADMIN,
            'is_active' => true,
        ]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $outgoingToken->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $superAdmin->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $targetToken->id]);
        $this->assertSame(1, User::query()->where('role', User::ROLE_SUPER_ADMIN)->where('is_active', true)->count());
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $superAdmin->id,
            'action' => 'TRANSFER_SUPER_ADMIN',
            'target_table' => 'users',
            'target_id' => (string) $staff->id,
        ]);
    }

    public function test_role_transfer_requires_the_super_admin_password_and_rolls_back_on_failure(): void
    {
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $administrator = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
        $staff = User::factory()->create(['role' => User::ROLE_STAFF]);

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/users/role-transfers', [
                'role' => User::ROLE_ADMINISTRATOR,
                'target_user_id' => $staff->id,
                'outgoing_action' => 'inactive',
                'password' => 'wrong-password',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');

        $this->assertSame(User::ROLE_ADMINISTRATOR, $administrator->fresh()->role);
        $this->assertSame(User::ROLE_STAFF, $staff->fresh()->role);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'TRANSFER_ADMINISTRATOR']);
    }

    public function test_vacant_admin_role_can_be_assigned_through_the_transfer_workflow(): void
    {
        $superAdmin = User::factory()->create([
            'role' => User::ROLE_SUPER_ADMIN,
            'password' => 'current-password',
        ]);
        $staff = User::factory()->create(['role' => User::ROLE_STAFF]);

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/users/role-transfers', [
                'role' => User::ROLE_ADMINISTRATOR,
                'target_user_id' => $staff->id,
                'outgoing_action' => null,
                'password' => 'current-password',
            ])
            ->assertOk()
            ->assertJsonPath('previous_holder', null)
            ->assertJsonPath('new_holder.role', User::ROLE_ADMINISTRATOR)
            ->assertJsonPath('outgoing_status', 'none');

        $this->assertSame(1, User::query()->activeAdministrators()->count());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'TRANSFER_ADMINISTRATOR',
            'target_id' => (string) $staff->id,
        ]);
    }

    public function test_transfer_endpoints_are_super_admin_only_and_consolidate_duplicate_holders(): void
    {
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $administrator = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
        $duplicateAdministrator = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
        $staff = User::factory()->create(['role' => User::ROLE_STAFF]);

        $this->actingAs($administrator, 'sanctum')
            ->getJson('/api/users/role-transfer-options?role=administrator')
            ->assertForbidden();

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/users/role-transfers', [
                'role' => User::ROLE_ADMINISTRATOR,
                'target_user_id' => $staff->id,
                'outgoing_action' => User::ROLE_STAFF,
                'password' => 'password',
            ])
            ->assertOk()
            ->assertJsonPath('previous_holder', null)
            ->assertJsonCount(2, 'previous_holders');

        $this->assertSame(User::ROLE_STAFF, $administrator->fresh()->role);
        $this->assertSame(User::ROLE_STAFF, $duplicateAdministrator->fresh()->role);
        $this->assertSame(User::ROLE_ADMINISTRATOR, $staff->fresh()->role);
        $this->assertSame(1, User::query()->activeAdministrators()->count());
    }

    public function test_only_active_eligible_users_are_returned_as_transfer_candidates(): void
    {
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $administrator = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
        $staff = User::factory()->create(['role' => User::ROLE_STAFF]);
        $inactiveStaff = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => false]);

        $response = $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/users/role-transfer-options?role=administrator')
            ->assertOk()
            ->assertJsonPath('holder_count', 1)
            ->assertJsonPath('current_holder.id', $administrator->id)
            ->assertJsonFragment(['id' => $staff->id])
            ->assertJsonMissing(['id' => $inactiveStaff->id]);

        $this->assertCount(1, $response->json('candidates'));
    }
}
