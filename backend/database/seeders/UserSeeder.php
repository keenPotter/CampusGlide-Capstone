<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * IDs: 1-2 Admins | 3 staff | 4-8 faculty (4 is the University President)
 *      9-10 test accounts for the UAT account tests (edit, delete, restore, deactivated sign-in)
 *      11 Super Admin (username "superadmin")
 *      14-17 extra staff for testers (5 staff in total)
 *      18-22 extra faculty for testers. Each one has its own requests (see UatTesterSeeder)
 *      23-27 practice accounts for TC-AD-19 (Deactivate account), one for each administrator tester
 *      28-33 Driver accounts, one for each driver profile (see DriverSeeder)
 * The Admins 1-2 are the Chief, Motorpool and the Unit Head-GSU printed on the request form.
 * Accounts sign in with a username (for example "tony.basatan"). All passwords = "password"
 */
class UserSeeder extends Seeder
{
    public function run(): void
    {
        $password = Hash::make('password');
        $ts = SeedDates::at(-55, '08:00:00');

        $columns = [
            'id', 'username', 'password', 'first_name', 'last_name', 'position',
            'phone_number', 'role', 'is_active', 'deletion_requested_at', 'created_at', 'updated_at',
        ];

        // [id, username, first name, last name, position, phone, role, active, days since deletion was requested]
        $users = [
            [1,  'tony.basatan',        'Tony',     'Basatan',      'Chief, Motorpool',     '09171234501', 'administrator', true,  null],
            [2,  'jayson.pimentel',     'Jayson',   'Pimentel',     'Unit Head-GSU',        '09171234502', 'administrator', true,  null],
            [3,  'reonel.makil',        'Reonel',   'Makil',        'Motorpool Staff',      '09171234503', 'staff',         true,  null],
            [4,  'wilfredo.dumale',     'Wilfredo', 'Dumale Jr.',   'University President', '09201234510', 'faculty',      true,  null],
            [5,  'marife.aliaga',       'Marife',   'Aliaga',       'Professor',            '09201234503', 'faculty',       true,  null],
            [6,  'krizsha.salinas',     'Krizsha Ellaine',      'Salinas',   'Instructor',  '09201234505', 'faculty',       true,  null],
            [7,  'dennis.directo',      'Dennis',   'Directo',      'Professor',            '09201234506', 'faculty',       true,  null],
            [8,  'gwen.gagasa',         'Gwen Kyle','Gagasa',       'Instructor',           '09201234508', 'faculty',       true,  null],
            // Test accounts. Use these to try Edit and Delete without touching the main accounts.
            [9,  'testuser1', 'Test',    'User One', 'Instructor I',        '09201234521', 'faculty',       true,  null],
            // Already scheduled for deletion 5 days ago (disabled). Use it for Cancel deletion and the deactivated sign-in test.
            [10, 'testuser2', 'Test',    'User Two', 'Instructor I',        '09201234522', 'faculty',       false, -5],

            // ---------- Super Admin: manages accounts (including Driver accounts), vehicles, audit logs and backups ----------
            [11, 'superadmin', 'System', 'Administrator', 'Super Admin', '09171234511', 'super_admin', true, null],

            // ---------- Extra staff (one for each staff tester) ----------
            [14, 'staff.tester1',   'Test', 'Staff One',   'Motorpool Staff (Tester)', '09171234514', 'staff', true, null],
            [15, 'staff.tester2',   'Test', 'Staff Two',   'Motorpool Staff (Tester)', '09171234515', 'staff', true, null],
            [16, 'staff.tester3',   'Test', 'Staff Three', 'Motorpool Staff (Tester)', '09171234516', 'staff', true, null],
            [17, 'staff.tester4',   'Test', 'Staff Four',  'Motorpool Staff (Tester)', '09171234517', 'staff', true, null],

            // ---------- Extra faculty (one for each faculty tester, each has its own requests) ----------
            [18, 'faculty.tester1', 'Test Faculty', 'One',   'Instructor I', '09201234531', 'faculty', true, null],
            [19, 'faculty.tester2', 'Test Faculty', 'Two',   'Instructor I', '09201234532', 'faculty', true, null],
            [20, 'faculty.tester3', 'Test Faculty', 'Three', 'Instructor I', '09201234533', 'faculty', true, null],
            [21, 'faculty.tester4', 'Test Faculty', 'Four',  'Instructor I', '09201234534', 'faculty', true, null],
            [22, 'faculty.tester5', 'Test Faculty', 'Five',  'Instructor I', '09201234535', 'faculty', true, null],

            // ---------- Practice accounts for "Deactivate account" (TC-AD-19). Do not sign in with these. ----------
            [23, 'delete.practice1', 'Practice', 'Delete One',   'Instructor I', '09201234541', 'faculty', true, null],
            [24, 'delete.practice2', 'Practice', 'Delete Two',   'Instructor I', '09201234542', 'faculty', true, null],
            [25, 'delete.practice3', 'Practice', 'Delete Three', 'Instructor I', '09201234543', 'faculty', true, null],
            [26, 'delete.practice4', 'Practice', 'Delete Four',  'Instructor I', '09201234544', 'faculty', true, null],
            [27, 'delete.practice5', 'Practice', 'Delete Five',  'Instructor I', '09201234545', 'faculty', true, null],
        ];

        $rows = array_map(
            fn (array $u) => array_combine($columns, [
                $u[0], $u[1], $password, $u[2], $u[3], $u[4], $u[5], $u[6], $u[7],
                $u[8] === null ? null : SeedDates::at($u[8], '10:00:00'),
                $ts, $ts,
            ]),
            $users
        );

        DB::table('users')->insert($rows);
    }
}