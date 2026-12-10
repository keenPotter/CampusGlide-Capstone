<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('backups:create', function (\App\Services\SystemBackupService $backups) {
    $backup = $backups->create();
    \Illuminate\Support\Facades\DB::table('audit_logs')->insert([
        'user_id' => null,
        'action' => 'CREATE_DATABASE_BACKUP',
        'target_table' => 'system_backups',
        'target_id' => $backup['name'],
        'metadata' => json_encode(['size_bytes' => $backup['size_bytes']], JSON_THROW_ON_ERROR),
        'ip_address' => null,
        'created_at' => now(),
    ]);

    $this->info("Created encrypted database backup {$backup['name']}.");
})->purpose('Create an encrypted database backup');

Artisan::command('backups:restore {filename} {--force} {--restore-id=}', function (
    string $filename,
    \App\Services\SystemBackupService $backups,
    \App\Services\SystemBackupRestoreStatus $statuses,
) {
    if (! $this->option('force')) {
        $this->error('Restoring replaces the current database. Re-run with --force after verifying the backup filename.');

        return \Symfony\Component\Console\Command\Command::FAILURE;
    }

    try {
        $backups->assertRestorable($filename);
    } catch (\Throwable $exception) {
        $this->error($exception->getMessage());

        return \Symfony\Component\Console\Command\Command::FAILURE;
    }

    $wasInMaintenance = app()->isDownForMaintenance();
    if (! $wasInMaintenance) {
        Artisan::call('down');
    }

    $safetyBackup = null;
    $restoreCompleted = false;

    try {
        $safetyBackup = $backups->create($filename);
        $restoreId = $this->option('restore-id');
        if ($restoreId !== null && $restoreId !== '') {
            $statuses->update($restoreId, ['safety_backup' => $safetyBackup['name']]);
        }

        $restoreResult = $backups->restore($filename, $safetyBackup);
        $warnings = $restoreResult['warnings'];
        $restoreCompleted = true;

        \Illuminate\Support\Facades\DB::purge(config('database.default'));
        \Illuminate\Support\Facades\DB::table('audit_logs')->insert([
            'user_id' => null,
            'action' => 'RESTORE_DATABASE_BACKUP',
            'target_table' => 'system_backups',
            'target_id' => $filename,
            'metadata' => json_encode(['safety_backup' => $safetyBackup['name']], JSON_THROW_ON_ERROR),
            'ip_address' => null,
            'created_at' => now(),
        ]);

        $this->info("Restored {$filename}. Safety backup saved as {$safetyBackup['name']}.");
        if ($warnings !== []) {
            $this->warn('Restore warning - skipped views: ['.implode(', ', $warnings).'].');
        }

        if ($restoreId !== null && $restoreId !== '') {
            $statuses->update($restoreId, [
                'state' => $warnings === [] ? 'completed' : 'completed_with_warnings',
                'message' => $warnings === []
                    ? 'Restore completed successfully.'
                    : 'Restore completed, but these saved views could not be recreated: '.implode(', ', $warnings).'.',
                'safety_backup' => $safetyBackup['name'],
            ]);
        }
    } catch (\Throwable $exception) {
        \Illuminate\Support\Facades\Log::critical('Database backup restore command failed.', [
            'backup' => $filename,
            'exception' => $exception,
        ]);
        $this->error('Restore did not complete. Check the server logs; the application may still be in maintenance mode.');

        return \Symfony\Component\Console\Command\Command::FAILURE;
    } finally {
        if (($safetyBackup === null || $restoreCompleted) && ! $wasInMaintenance) {
            Artisan::call('up');
        }
    }

    return \Symfony\Component\Console\Command\Command::SUCCESS;
})->purpose('Restore a saved database backup while the application is in maintenance mode');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('users:promote-super-admin {username}', function (string $username) {
    $result = \Illuminate\Support\Facades\DB::transaction(function () use ($username) {
        $holders = \App\Models\User::query()
            ->whereIn('role', [
                \App\Models\User::ROLE_SUPER_ADMIN,
                \App\Models\User::ROLE_ADMINISTRATOR,
            ])
            ->where('is_active', true)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($holders->contains(fn ($holder) => $holder->role === \App\Models\User::ROLE_SUPER_ADMIN)) {
            return null;
        }

        $user = \App\Models\User::query()
            ->where('username', $username)
            ->where('role', \App\Models\User::ROLE_ADMINISTRATOR)
            ->where('is_active', true)
            ->lockForUpdate()
            ->first();

        if (! $user) {
            return false;
        }

        $user->update(['role' => \App\Models\User::ROLE_SUPER_ADMIN]);
        \Illuminate\Support\Facades\DB::table('audit_logs')->insert([
            'user_id' => null,
            'action' => 'BOOTSTRAP_SUPER_ADMIN',
            'target_table' => 'users',
            'target_id' => (string) $user->id,
            'ip_address' => null,
            'created_at' => now(),
        ]);

        return $user;
    });

    if ($result === null) {
        $this->error('An active Super Admin already exists. Use the role-transfer workflow instead.');

        return \Symfony\Component\Console\Command\Command::FAILURE;
    }

    if ($result === false) {
        $this->error('An active Admin account with that username was not found.');

        return \Symfony\Component\Console\Command\Command::FAILURE;
    }

    \Illuminate\Support\Facades\Log::notice('Super Admin bootstrap completed through Artisan.', [
        'user_id' => $result->id,
        'username' => $result->username,
    ]);

    $this->info("{$result->username} is now a Super Admin. This bootstrap action was written to Audit Logs.");

    return \Symfony\Component\Console\Command\Command::SUCCESS;
})->purpose('Bootstrap a Super Admin from an active Admin account');

// Process account deletion requests after the full 30-day recovery window.
// Account identity is anonymized instead of deleting the row so historical requests,
// allocations, trips, and audit references remain intact.
Artisan::command('users:process-deletions', function () {
    $users = \App\Models\User::whereNotNull('deletion_requested_at')
        ->where('deletion_requested_at', '<=', now()->subDays(30))->get();
    foreach ($users as $user) {
        if (in_array($user->role, [\App\Models\User::ROLE_ADMINISTRATOR, \App\Models\User::ROLE_SUPER_ADMIN], true)) continue;
        $user->tokens()->delete();
        $user->username = 'deleted-user-' . $user->id;
        $user->first_name = 'Deleted';
        $user->last_name = 'User';
        $user->position = null;
        $user->phone_number = null;
        $user->driver_id = null;
        $user->password = \Illuminate\Support\Str::random(64);
        $user->is_active = false;
        $user->deletion_requested_at = null;
        $user->save();
    }
    $this->info($users->count() . ' expired account deletion request(s) processed. Historical records were preserved.');
})->purpose('Anonymize accounts whose 30-day deletion period has expired');

Artisan::command('trips:complete-finished', function () {
    $count = app(\App\Services\AllocationService::class)->completeFinishedTrips();
    $this->info("{$count} finished trip(s) marked completed.");
})->purpose('Complete trips after their scheduled return time');
