<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Each driver is a Driver account (users 28-33, for example "juan.reyes") with a driver profile.
 * The account holds the name, contact number and active state; the profile holds only the
 * license details, the address and the on-leave flag. Admins pick the profiles when scheduling
 * trips; the Super Admin manages them on the Users page.
 * - Whether a driver is on a trip is read from their trips, not stored here.
 * - Driver 3's license expires in 20 days. Trips after that date show "License expires before the trip date".
 * - Driver 5 was marked unavailable by hand (on leave). This shows "Marked unavailable".
 */
class DriverSeeder extends Seeder
{
    public function run(): void
    {
        $created = SeedDates::at(-55, '08:00:00');
        $touched = SeedDates::at(-1, '07:10:00');

        // [id, first name, last name, license number, license expiry, mobile number, address, on leave]
        $drivers = [
            [1, 'Juan',     'Reyes',      'N02-19-012345', SeedDates::date(565),  '09181234503', 'Brgy. Bonfal West, Bayombong, Nueva Vizcaya',        false],
            [2, 'Pedro',    'Bautista',   'N02-17-067890', SeedDates::date(400),  '09181234504', 'Brgy. Magsaysay, Bayombong, Nueva Vizcaya',          false],
            [3, 'Carlos',   'Mendoza',    'N02-15-034567', SeedDates::date(20),   '09181234505', 'Brgy. Don Mariano Marcos, Bayombong, Nueva Vizcaya', false],
            [4, 'Ernesto',  'Villanueva', 'N02-20-045678', SeedDates::date(850),  '09181234506', 'Brgy. Ipil-Cuneg, Bambang, Nueva Vizcaya',          false],
            [5, 'Rolando',  'Dizon',      'N02-18-078901', SeedDates::date(700),  '09181234507', 'Brgy. Busilac, Bayombong, Nueva Vizcaya',            true],
            [6, 'Armando',  'Cabrera',    'N02-21-056789', SeedDates::date(1100), '09181234508', 'Brgy. Bonfal East, Bayombong, Nueva Vizcaya',        false],
        ];

        DB::table('drivers')->insert(array_map(fn (array $driver) => [
            'id' => $driver[0],
            'license_number' => $driver[3],
            'license_expiry_date' => $driver[4],
            'address' => $driver[6],
            'is_available' => ! $driver[7],
            'created_at' => $created,
            'updated_at' => $driver[7] ? $created : $touched,
        ], $drivers));

        $password = Hash::make('password');
        DB::table('users')->insert(array_map(fn (array $driver) => [
            'id' => 27 + $driver[0],
            'username' => strtolower($driver[1] . '.' . $driver[2]),
            'password' => $password,
            'first_name' => $driver[1],
            'last_name' => $driver[2],
            'position' => 'Driver',
            'phone_number' => $driver[5],
            'role' => 'driver',
            'driver_id' => $driver[0],
            'is_active' => true,
            'deletion_requested_at' => null,
            'created_at' => $created,
            'updated_at' => $created,
        ], $drivers));
    }
}
