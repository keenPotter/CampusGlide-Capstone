<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Removes tables and views the system does not use:
 *  - maintenance_schedule, pending_requests: leftover views from an old SQL import; nothing reads them.
 *  - password_reset_tokens: there is no "forgot password" feature (the Super Admin sets passwords).
 *  - sessions: login uses API tokens (personal_access_tokens); sessions are kept in files.
 *  - jobs, job_batches, failed_jobs: nothing is queued; queued work would run right away (sync).
 *
 * Fresh installs no longer create these tables (the jobs migration was removed and the users
 * migration no longer creates password_reset_tokens and sessions), so every drop uses "if exists".
 * down() restores the empty tables; the two views are not restored.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('DROP VIEW IF EXISTS `maintenance_schedule`');
            DB::statement('DROP VIEW IF EXISTS `pending_requests`');
        }

        foreach (['password_reset_tokens', 'sessions', 'jobs', 'job_batches', 'failed_jobs'] as $table) {
            Schema::dropIfExists($table);
        }

        // The removed jobs migration no longer has a file.
        DB::table('migrations')->where('migration', '0001_01_01_000002_create_jobs_table')->delete();
    }

    public function down(): void
    {
        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });

        Schema::create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedSmallInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        Schema::create('job_batches', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('name');
            $table->integer('total_jobs');
            $table->integer('pending_jobs');
            $table->integer('failed_jobs');
            $table->longText('failed_job_ids');
            $table->mediumText('options')->nullable();
            $table->integer('cancelled_at')->nullable();
            $table->integer('created_at');
            $table->integer('finished_at')->nullable();
        });

        Schema::create('failed_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->string('connection');
            $table->string('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();

            $table->index(['connection', 'queue', 'failed_at']);
        });
    }
};
