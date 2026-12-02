<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('users:promote-super-admin {email}', function (string $email) {
    $result = \Illuminate\Support\Facades\DB::transaction(function () use ($email) {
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
            ->where('email', $email)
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
        $this->error('An active Admin account with that email was not found.');

        return \Symfony\Component\Console\Command\Command::FAILURE;
    }

    \Illuminate\Support\Facades\Log::notice('Super Admin bootstrap completed through Artisan.', [
        'user_id' => $result->id,
        'email' => $result->email,
    ]);

    $this->info("{$result->email} is now a Super Admin. This bootstrap action was written to Audit Logs.");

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
        $user->email = 'deleted-user-' . $user->id . '@deleted.invalid';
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
