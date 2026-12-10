<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Whether a vehicle is on a trip is read from its trips, and its last and next maintenance
 * dates from its maintenance logs, so neither is stored here.
 * Vehicle 4 is under repair and vehicle 7 is retired.
 */
class VehicleSeeder extends Seeder
{
    public function run(): void
    {
        $columns = [
            'id', 'plate_number', 'vehicle_model', 'vehicle_type', 'color', 'manufacture_year',
            'capacity', 'mileage', 'status', 'is_active', 'created_at', 'updated_at',
        ];

        $created = SeedDates::at(-55, '08:00:00');
        $touched = SeedDates::at(-1, '07:10:00');

        $vehicles = [
            [1, 'SAA 1234', 'Toyota Hiace Commuter', 'Van',         'White',       2019, 15, 84500,  'available',   true,  $created, $touched],
            [2, 'NBC 5521', 'Toyota Innova',         'MPV',         'Silver',      2020, 7,  61200,  'available',   true,  $created, $touched],
            [3, 'NAB 7712', 'Mitsubishi L300 FB',    'Utility Van', 'White',       2018, 3,  102300, 'available',   true,  $created, $touched],
            [4, 'NCD 3345', 'Toyota Coaster',        'Bus',         'White',       2017, 30, 156800, 'maintenance', true,  $created, SeedDates::at(-31, '09:00:00')],
            [5, 'AEF 6098', 'Toyota Vios',           'Sedan',       'Black',       2021, 4,  38900,  'available',   true,  $created, $touched],
            [6, 'NGH 2271', 'Isuzu D-Max',           'Pickup',      'Gray',        2022, 5,  27400,  'available',   true,  $created, $touched],
            [7, 'ABK 4410', 'Nissan Urvan NV350',    'Van',         'Silver',      2016, 14, 189000, 'retired',     false, $created, $created],
            [8, 'NLM 8830', 'Toyota Fortuner',       'SUV',         'Pearl White', 2023, 7,  15600,  'available',   true,  $created, $touched],
        ];

        DB::table('vehicles')->insert(
            array_map(fn (array $row) => array_combine($columns, $row), $vehicles)
        );
    }
}