<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Shared rides for testing. Runs last; its requests use ids 2411-2413 (after the UAT requests 2401-2410).
 *
 * Situation 1 – a shared ride along a route:
 *   The trip of request 7 (DBM Manila, Toyota Fortuner, 7 seats, 3 passengers) is shareable on the
 *   South – Metro Manila route up to Metro Manila.
 *   2411  approved, rides along to Aritao (going only, 2 passengers): 2 seats left going, 4 on the return.
 *   2412  pending, Cabanatuan City on the same day (2 passengers): add it with "Join a shared ride".
 *
 * Situation 2 – the vehicle went back to campus mid-trip:
 *   The trip of request 6 (Isuzu D-Max, 5 seats) is shareable on the South route up to Bambang. Its driver
 *   is back on campus and fetches the passengers today at 15:00 (see TripStatusUpdateSeeder), so the drive
 *   out is empty.
 *   2413  pending, Bambang today (2 passengers): it can join that drive out ("Going only").
 */
class RideSharingSeeder extends Seeder
{
    public function run(): void
    {
        $manila = DB::table('trips')->where('vehicle_request_id', 7)->first();
        $schools = DB::table('trips')->where('vehicle_request_id', 6)->first();
        $metroManila = $this->stop('South – Metro Manila', 'Metro Manila');
        $aritao = $this->stop('South – Metro Manila', 'Aritao');
        $bambang = $this->stop('South – Metro Manila', 'Bambang');

        if (! $manila || ! $schools || ! $metroManila || ! $aritao || ! $bambang) {
            return;
        }

        DB::table('trips')->where('id', $manila->id)->update(['is_shareable' => true, 'route_stop_id' => $metroManila]);
        DB::table('trips')->where('id', $schools->id)->update(['is_shareable' => true, 'route_stop_id' => $bambang]);

        $request = fn (int $id, string $date, int $requester, string $destination, string $purpose, string $passengers, string $status, array $times) => [
            'id' => $id,
            'requester_id' => $requester,
            'request_date' => SeedDates::at(-2, '09:30:00'),
            'trip_date' => $date,
            'trip_end_date' => $date,
            'trip_type' => 'inclusive',
            'departure_time' => $times[0],
            'estimated_return_time' => $times[1],
            'destination' => $destination,
            'purpose' => $purpose,
            'passengers' => $passengers,
            'number_of_passengers' => 2,
            'status' => $status,
            'approved_by' => $status === 'approved' ? 1 : null,
            'approved_date' => $status === 'approved' ? SeedDates::at(-1, '10:00:00') : null,
            'created_at' => SeedDates::at(-2, '09:30:00'),
            'updated_at' => SeedDates::at(-1, '10:00:00'),
        ];

        DB::table('vehicle_requests')->insert([
            $request(2411, $manila->trip_date, 5, 'Municipal Hall, Aritao, Nueva Vizcaya',
                'Turnover of the community learning center materials', 'Marife Aliaga and 1 faculty member',
                'approved', ['05:00:00', '17:00:00']),
            $request(2412, $manila->trip_date, 8, 'Central Luzon State University, Cabanatuan City',
                'Research collaboration meeting with CLSU faculty', 'Gwen Kyle Gagasa and 1 faculty member',
                'pending', ['05:00:00', '17:00:00']),
            $request(2413, SeedDates::date(0), 7, 'Bambang National High School, Bambang, Nueva Vizcaya',
                'Delivery of donated laboratory equipment to the partner school', 'Dennis Directo and 1 faculty member',
                'pending', ['14:30:00', '17:00:00']),
        ]);

        DB::table('trip_riders')->insert([
            'trip_id' => $manila->id,
            'vehicle_request_id' => 2411,
            'route_stop_id' => $aritao,
            'leg' => 'going',
            'added_by' => 1,
            'created_at' => SeedDates::at(-1, '10:00:00'),
            'updated_at' => SeedDates::at(-1, '10:00:00'),
        ]);
    }

    private function stop(string $route, string $place): ?int
    {
        return DB::table('route_stops')
            ->join('routes', 'routes.id', '=', 'route_stops.route_id')
            ->join('places', 'places.id', '=', 'route_stops.place_id')
            ->where('routes.name', $route)
            ->where('places.name', $place)
            ->value('route_stops.id');
    }
}
