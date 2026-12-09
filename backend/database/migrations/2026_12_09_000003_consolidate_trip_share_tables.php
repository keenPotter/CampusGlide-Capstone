<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shares', function (Blueprint $table) {
            $table->id();
            $table->string('share_type', 32);
            $table->foreignId('allocation_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('sender_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $table->json('filters')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamps();
            $table->index(['share_type', 'recipient_id', 'created_at']);
        });

        if (Schema::hasTable('trip_request_shares')) {
            foreach (DB::table('trip_request_shares')->orderBy('id')->get() as $share) {
                DB::table('shares')->insert([
                    'share_type' => 'trip_request',
                    'allocation_id' => $share->allocation_id,
                    'sender_id' => $share->sender_id,
                    'recipient_id' => $share->recipient_id,
                    'filters' => null,
                    'dismissed_at' => $share->dismissed_at,
                    'created_at' => $share->created_at,
                    'updated_at' => $share->updated_at,
                ]);
            }
        }

        if (Schema::hasTable('trip_report_shares')) {
            foreach (DB::table('trip_report_shares')->orderBy('id')->get() as $share) {
                DB::table('shares')->insert([
                    'share_type' => 'trip_report',
                    'allocation_id' => null,
                    'sender_id' => $share->sender_id,
                    'recipient_id' => $share->recipient_id,
                    'filters' => $share->filters,
                    'dismissed_at' => $share->dismissed_at,
                    'created_at' => $share->created_at,
                    'updated_at' => $share->updated_at,
                ]);
            }
        }

        Schema::dropIfExists('trip_request_shares');
        Schema::dropIfExists('trip_report_shares');
    }

    public function down(): void
    {
        Schema::create('trip_request_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('allocation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sender_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamps();
            $table->index(['recipient_id', 'created_at']);
        });

        Schema::create('trip_report_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sender_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $table->json('filters');
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamps();
            $table->index(['recipient_id', 'created_at']);
        });

        if (Schema::hasTable('shares')) {
            foreach (DB::table('shares')->where('share_type', 'trip_request')->orderBy('id')->get() as $share) {
                DB::table('trip_request_shares')->insert([
                    'allocation_id' => $share->allocation_id,
                    'sender_id' => $share->sender_id,
                    'recipient_id' => $share->recipient_id,
                    'dismissed_at' => $share->dismissed_at,
                    'created_at' => $share->created_at,
                    'updated_at' => $share->updated_at,
                ]);
            }

            foreach (DB::table('shares')->where('share_type', 'trip_report')->orderBy('id')->get() as $share) {
                DB::table('trip_report_shares')->insert([
                    'sender_id' => $share->sender_id,
                    'recipient_id' => $share->recipient_id,
                    'filters' => $share->filters,
                    'dismissed_at' => $share->dismissed_at,
                    'created_at' => $share->created_at,
                    'updated_at' => $share->updated_at,
                ]);
            }
        }

        Schema::dropIfExists('shares');
    }
};
