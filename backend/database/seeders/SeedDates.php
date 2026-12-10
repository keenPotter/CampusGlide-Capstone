<?php

namespace Database\Seeders;

use Carbon\Carbon;

/**
 * Dates for the seeders, counted from the day the seeders are run.
 * date(0) is today, date(-5) is five days ago, date(7) is seven days from now.
 * This keeps trips scheduled, in progress or completed as intended during the whole testing week.
 */
class SeedDates
{
    public static function date(int $days): string
    {
        return Carbon::today()->addDays($days)->toDateString();
    }

    public static function at(int $days, string $time): string
    {
        return self::date($days) . ' ' . $time;
    }

    /** The driver profile id of a seeded Driver account, found by the driver's full name. */
    public static function driverId(?string $name): ?int
    {
        if ($name === null) {
            return null;
        }

        return \Illuminate\Support\Facades\DB::table('users')
            ->whereNotNull('driver_id')
            ->whereRaw("CONCAT(first_name, ' ', last_name) = ?", [$name])
            ->value('driver_id');
    }
}