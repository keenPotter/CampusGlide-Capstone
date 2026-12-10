<?php

namespace Tests;

use App\Models\Driver;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Creates a driver profile and, unless $account is false, its Driver account.
     * The name, contact number and active state go to the account (where they are stored);
     * the license details, address and on-leave flag go to the profile.
     */
    protected function makeDriver(array $attributes = [], bool $account = true): Driver
    {
        static $sequence = 0;
        $sequence++;

        $driver = Driver::create([
            'license_number' => $attributes['license_number'] ?? "TEST-LICENSE-{$sequence}",
            'license_expiry_date' => $attributes['license_expiry_date'] ?? now()->addYears(2)->toDateString(),
            'address' => $attributes['address'] ?? null,
            'is_available' => $attributes['is_available'] ?? true,
        ]);

        if ($account) {
            User::factory()->create([
                'role' => User::ROLE_DRIVER,
                'driver_id' => $driver->id,
                'first_name' => $attributes['first_name'] ?? 'Test',
                'last_name' => $attributes['last_name'] ?? "Driver {$sequence}",
                'phone_number' => $attributes['contact_number'] ?? '09170000000',
                'is_active' => $attributes['is_active'] ?? true,
            ]);
        }

        return $driver->load('user');
    }
}
