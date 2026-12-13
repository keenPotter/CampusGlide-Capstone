<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Driver status updates for the seeded trips that already started (sent from the driver's account):
 *  - Completed trips: departed → arrived → (staying, for the overnight trip) → trip finished.
 *  - Request 5 (week-long, in progress): departed → arrived → staying with the passengers.
 *  - Request 6 (week-long, in progress): the driver dropped the passengers off yesterday, went back to
 *    campus and fetches them today at 15:00. Until then the Isuzu D-Max and its driver are free for
 *    other trips, and riders can join the drive out (see RideSharingSeeder).
 */
class TripStatusUpdateSeeder extends Seeder
{
    /** request id => list of [status, day offset, time, planned pickup [day, time] or null, note] */
    private const UPDATES = [
        1 => [['departed', -24, '08:05'], ['arrived', -24, '08:40'], ['finished', -24, '15:40']],
        2 => [['departed', -19, '05:10'], ['arrived', -19, '13:30'], ['staying', -19, '13:45', null, 'Overnight stay in Quezon City.'], ['finished', -18, '19:30']],
        3 => [['departed', -12, '09:05'], ['arrived', -12, '09:20'], ['finished', -12, '14:20']],
        4 => [['departed', -8, '08:35'], ['arrived', -8, '09:00'], ['finished', -8, '16:40']],
        27 => [['departed', -5, '08:05'], ['arrived', -5, '08:20'], ['finished', -5, '14:30']],
        5 => [['departed', -1, '07:35'], ['arrived', -1, '08:30'], ['staying', -1, '08:45', null, 'Staying with the practicum monitoring team.']],
        6 => [
            ['departed', -1, '08:05'],
            ['arrived', -1, '09:00'],
            ['returning_to_campus', -1, '09:15', [0, '15:00:00'], 'Passengers stay at the partner schools; pickup tomorrow afternoon.'],
            ['back_on_campus', -1, '10:20'],
        ],
    ];

    public function run(): void
    {
        $trips = DB::table('trips')->whereIn('vehicle_request_id', array_keys(self::UPDATES))->get()->keyBy('vehicle_request_id');
        $rows = [];

        foreach (self::UPDATES as $requestId => $updates) {
            $trip = $trips[$requestId] ?? null;
            if (! $trip) {
                continue;
            }

            $driverAccount = DB::table('users')->where('driver_id', $trip->driver_id)->value('id');

            foreach ($updates as $update) {
                [$status, $day, $time] = $update;
                $pickup = $update[3] ?? null;
                $at = SeedDates::at($day, "{$time}:00");

                $rows[] = [
                    'trip_id' => $trip->id,
                    'updated_by' => $driverAccount,
                    'status' => $status,
                    'planned_pickup_at' => $pickup ? SeedDates::at($pickup[0], $pickup[1]) : null,
                    'note' => $update[4] ?? null,
                    'recorded_at' => $at,
                    'created_at' => $at,
                    'updated_at' => $at,
                ];
            }
        }

        DB::table('trip_status_updates')->insert($rows);
    }
}
