<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * 3NF cleanup: every fact is stored once.
 *
 *  trips                 destination, purpose        -> read from the trip's vehicle request
 *  drivers               first_name, last_name,      -> read from the driver's user account
 *                        contact_number, is_active      (users.first_name / last_name / phone_number / is_active)
 *  drivers               assigned_vehicle_id         -> derived from the driver's active trips
 *  vehicles              last/next_maintenance_date  -> derived from vehicle_maintenance
 *  vehicles.status       'in_use'                    -> derived from active trips (status keeps only
 *                                                        available / maintenance / retired)
 *  post_travel_reports,  drivers (free-text names)   -> driver_id (foreign key to drivers)
 *  fuel_usage_records
 *  vehicle_requests      edit_reason                 -> reschedule_requests.reason
 *
 * Every driver profile now needs a user account. A profile without one gets a Driver account
 * with a random password (the Super Admin sets a password from the Users page).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->giveEveryDriverAnAccount();
        $this->linkReportDrivers();

        Schema::table('trips', function (Blueprint $table) {
            $table->dropColumn(['destination', 'purpose']);
        });

        Schema::table('drivers', function (Blueprint $table) {
            $table->dropForeign(['assigned_vehicle_id']);
            $table->dropColumn(['first_name', 'last_name', 'contact_number', 'is_active', 'assigned_vehicle_id']);
        });

        DB::table('vehicles')->where('status', 'in_use')->update(['status' => 'available']);
        Schema::table('vehicles', function (Blueprint $table) {
            $table->dropColumn(['last_maintenance_date', 'next_maintenance_date']);
        });
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE vehicles MODIFY status ENUM('available', 'maintenance', 'retired') NOT NULL DEFAULT 'available'");
        }

        Schema::table('vehicle_requests', function (Blueprint $table) {
            $table->dropColumn('edit_reason');
        });
    }

    /**
     * Drivers keep only fleet details (license, address, on-leave flag). Their name, contact number
     * and active state live on the linked Driver account.
     */
    private function giveEveryDriverAnAccount(): void
    {
        $taken = DB::table('users')->pluck('username')->flip();

        foreach (DB::table('drivers')->orderBy('id')->get() as $driver) {
            $account = DB::table('users')->where('driver_id', $driver->id)->first();

            if (! $account) {
                $base = Str::slug("{$driver->first_name} {$driver->last_name}", '.') ?: "driver.{$driver->id}";
                $username = isset($taken[$base]) ? "{$base}.{$driver->id}" : $base;
                $taken[$username] = true;

                DB::table('users')->insert([
                    'username' => $username,
                    'password' => Hash::make(Str::random(40)),
                    'first_name' => $driver->first_name,
                    'last_name' => $driver->last_name,
                    'position' => 'Driver',
                    'phone_number' => $driver->contact_number,
                    'role' => 'driver',
                    'driver_id' => $driver->id,
                    'is_active' => (bool) $driver->is_active,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                continue;
            }

            // A removed (archived) driver profile means the account is inactive too.
            DB::table('users')->where('id', $account->id)->update(array_filter([
                'phone_number' => $account->phone_number ?: $driver->contact_number,
                'is_active' => $driver->is_active ? null : false,
            ], fn ($value) => $value !== null));
        }
    }

    /** Free-text driver names on the paper-form records become links to the driver profile. */
    private function linkReportDrivers(): void
    {
        $byName = DB::table('drivers')->get()->mapWithKeys(fn ($driver) => [
            Str::lower(trim("{$driver->first_name} {$driver->last_name}")) => $driver->id,
        ]);

        foreach (['post_travel_reports', 'fuel_usage_records'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->foreignId('driver_id')->nullable()->after('trip_id')->constrained('drivers')->nullOnDelete();
            });

            foreach (DB::table($table)->whereNotNull('drivers')->get(['id', 'drivers']) as $row) {
                $driverId = $byName[Str::lower(trim($row->drivers))] ?? null;
                if ($driverId) {
                    DB::table($table)->where('id', $row->id)->update(['driver_id' => $driverId]);
                }
            }

            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropColumn('drivers');
            });
        }
    }

    public function down(): void
    {
        Schema::table('vehicle_requests', function (Blueprint $table) {
            $table->string('edit_reason', 500)->nullable();
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE vehicles MODIFY status ENUM('available', 'in_use', 'maintenance', 'retired') NOT NULL DEFAULT 'available'");
        }
        Schema::table('vehicles', function (Blueprint $table) {
            $table->date('last_maintenance_date')->nullable();
            $table->date('next_maintenance_date')->nullable();
        });

        Schema::table('drivers', function (Blueprint $table) {
            $table->string('first_name', 100)->default('');
            $table->string('last_name', 100)->default('');
            $table->string('contact_number', 20)->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('assigned_vehicle_id')->nullable()->constrained('vehicles')->nullOnDelete();
        });
        foreach (DB::table('users')->whereNotNull('driver_id')->get() as $account) {
            DB::table('drivers')->where('id', $account->driver_id)->update([
                'first_name' => $account->first_name,
                'last_name' => $account->last_name,
                'contact_number' => $account->phone_number,
                'is_active' => $account->is_active,
            ]);
        }

        Schema::table('trips', function (Blueprint $table) {
            $table->string('destination')->default('');
            $table->string('purpose')->default('');
        });
        DB::statement('UPDATE trips JOIN vehicle_requests ON vehicle_requests.id = trips.vehicle_request_id
            SET trips.destination = vehicle_requests.destination, trips.purpose = vehicle_requests.purpose');

        foreach (['post_travel_reports', 'fuel_usage_records'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->string('drivers', 500)->nullable();
            });
            DB::statement("UPDATE {$table} JOIN users ON users.driver_id = {$table}.driver_id
                SET {$table}.drivers = CONCAT(users.first_name, ' ', users.last_name)");
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropConstrainedForeignId('driver_id');
            });
        }
    }
};
