<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Predefined routes from the NVSU Bayombong campus. Stops are listed outward from the campus.
 * Solano and Bagabag are on two routes, so they are stored once in `places`.
 * Also run by the ride sharing migration; it skips routes that already exist.
 */
class RouteSeeder extends Seeder
{
    public const ROUTES = [
        'North – Cagayan Valley' => [
            'Solano', 'Bagabag', 'Cordon', 'Santiago City', 'Cauayan City', 'Ilagan City', 'Tuguegarao City',
        ],
        'South – Metro Manila' => [
            'Bambang', 'Aritao', 'Santa Fe', 'San Jose City', 'Cabanatuan City', 'Metro Manila',
        ],
        'Ifugao' => [
            'Solano', 'Bagabag', 'Lamut', 'Lagawe', 'Banaue',
        ],
    ];

    public function run(): void
    {
        $now = now();

        foreach (self::ROUTES as $routeName => $stops) {
            if (DB::table('routes')->where('name', $routeName)->exists()) {
                continue;
            }

            $routeId = DB::table('routes')->insertGetId([
                'name' => $routeName,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach (array_values($stops) as $index => $placeName) {
                $placeId = DB::table('places')->where('name', $placeName)->value('id')
                    ?? DB::table('places')->insertGetId(['name' => $placeName, 'created_at' => $now, 'updated_at' => $now]);

                DB::table('route_stops')->insert([
                    'route_id' => $routeId,
                    'place_id' => $placeId,
                    'stop_order' => $index + 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }
}
