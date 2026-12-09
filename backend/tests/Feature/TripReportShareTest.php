<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TripReportShareTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_share_filtered_report_with_another_admin_or_super_admin(): void
    {
        $sender = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
        $administrator = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $faculty = User::factory()->create(['role' => User::ROLE_FACULTY]);

        $this->actingAs($sender, 'sanctum')
            ->getJson('/api/trip-report-recipients')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonMissing(['id' => $sender->id])
            ->assertJsonMissing(['id' => $faculty->id]);

        $share = $this->postJson('/api/trip-report-shares', [
            'recipient_id' => $superAdmin->id,
            'filters' => [
                'date_from' => '2099-01-01',
                'date_to' => '2099-01-31',
                'status' => 'completed',
            ],
        ])
            ->assertCreated()
            ->assertJsonPath('data.filters.date_from', '2099-01-01')
            ->assertJsonPath('data.sender.id', $sender->id);

        $this->postJson('/api/trip-report-shares', [
            'recipient_id' => $administrator->id,
            'filters' => ['status' => 'scheduled'],
        ])->assertCreated();

        $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/trip-report-shares')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $share->json('data.id'))
            ->assertJsonPath('data.0.sender.id', $sender->id);

        $this->actingAs($faculty, 'sanctum')
            ->getJson('/api/trip-report-shares')
            ->assertForbidden();
    }

    public function test_share_cannot_be_sent_to_inactive_or_non_admin_user(): void
    {
        $sender = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
        $faculty = User::factory()->create(['role' => User::ROLE_FACULTY]);
        $inactiveAdmin = User::factory()->create([
            'role' => User::ROLE_ADMINISTRATOR,
            'is_active' => false,
        ]);

        $this->actingAs($sender, 'sanctum')
            ->postJson('/api/trip-report-shares', [
                'recipient_id' => $faculty->id,
                'filters' => [],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('recipient_id');

        $this->postJson('/api/trip-report-shares', [
            'recipient_id' => $inactiveAdmin->id,
            'filters' => [],
        ])->assertUnprocessable()->assertJsonValidationErrors('recipient_id');
    }

    public function test_admin_cannot_share_report_with_self_or_invalid_date_range(): void
    {
        $administrator = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/trip-report-shares', [
                'recipient_id' => $administrator->id,
                'filters' => [],
            ])
            ->assertUnprocessable();

        $otherAdmin = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);

        $this->postJson('/api/trip-report-shares', [
            'recipient_id' => $otherAdmin->id,
            'filters' => [
                'date_from' => '2099-02-01',
                'date_to' => '2099-01-01',
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('filters.date_to');
    }

    public function test_recipient_can_remove_a_shared_report_from_their_inbox(): void
    {
        $sender = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
        $recipient = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);

        $shareResponse = $this->actingAs($sender, 'sanctum')
            ->postJson('/api/trip-report-shares', [
                'recipient_id' => $recipient->id,
                'filters' => [],
            ])
            ->assertCreated();
        $shareId = $shareResponse->json('data.id');

        $this->actingAs($sender, 'sanctum')
            ->deleteJson("/api/trip-report-shares/{$shareId}")
            ->assertNotFound();

        $this->actingAs($recipient, 'sanctum')
            ->deleteJson("/api/trip-report-shares/{$shareId}")
            ->assertOk();

        $this->getJson('/api/trip-report-shares')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->assertDatabaseHas('shares', [
            'share_type' => 'trip_report',
            'id' => $shareId,
            'recipient_id' => $recipient->id,
        ]);
        $this->assertDatabaseMissing('shares', [
            'id' => $shareId,
            'dismissed_at' => null,
        ]);
    }

    public function test_share_inboxes_only_return_their_own_share_type(): void
    {
        $sender = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
        $recipient = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);

        $this->actingAs($sender, 'sanctum')
            ->postJson('/api/trip-report-shares', [
                'recipient_id' => $recipient->id,
                'filters' => [],
            ])
            ->assertCreated();

        DB::table('shares')->insert([
            'share_type' => 'trip_request',
            'sender_id' => $sender->id,
            'recipient_id' => $recipient->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($recipient, 'sanctum')
            ->getJson('/api/trip-report-shares')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 1);
    }

    public function test_shared_reports_are_paginated_three_per_page(): void
    {
        $sender = User::factory()->create(['role' => User::ROLE_ADMINISTRATOR]);
        $recipient = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);

        foreach (range(1, 4) as $index) {
            $this->actingAs($sender, 'sanctum')
                ->postJson('/api/trip-report-shares', [
                    'recipient_id' => $recipient->id,
                    'filters' => ['status' => $index % 2 ? 'completed' : 'scheduled'],
                ])
                ->assertCreated();
        }

        $this->actingAs($recipient, 'sanctum')
            ->getJson('/api/trip-report-shares')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('meta.per_page', 3);

        $this->getJson('/api/trip-report-shares?page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.current_page', 2);
    }
}
