<?php

namespace Database\Seeders;

use App\Enums\LocationStatus;
use App\Enums\LocationType;
use App\Enums\UserRole;
use App\Models\ActivityCategory;
use App\Models\ExportMapping;
use App\Models\LeaveBalance;
use App\Models\Location;
use App\Models\Shift;
use App\Models\ShiftPattern;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        $jakarta = Location::query()->firstOrCreate(
            ['code' => 'JKT'],
            [
                'name' => 'PT. Nusantara Demo Kantor Pusat',
                'type' => LocationType::OFFICE,
                'address' => 'Jl. Nusantara Demo No. 1, Jakarta',
                'latitude' => -6.2000000,
                'longitude' => 106.8000000,
                'radius_m' => 100,
                'timezone' => 'Asia/Jakarta',
                'work_days' => [1, 2, 3, 4, 5],
                'status' => LocationStatus::ACTIVE,
            ]
        );

        $cabangBarat = Location::query()->firstOrCreate(
            ['code' => 'BRW'],
            [
                'name' => 'PT. Nusantara Demo Cabang Barat',
                'type' => LocationType::OFFICE,
                'address' => 'Kawasan Industri Demo, Barat',
                'latitude' => -6.2100000,
                'longitude' => 106.8100000,
                'radius_m' => 100,
                'timezone' => 'Asia/Jakarta',
                'work_days' => [1, 2, 3, 4, 5, 6],
                'status' => LocationStatus::ACTIVE,
            ]
        );

        Location::query()->firstOrCreate(
            ['code' => 'TGH'],
            [
                'name' => 'PT. Nusantara Demo Cabang Tengah',
                'type' => LocationType::OFFICE,
                'address' => 'Jl. Nusantara Demo No. 2, Tengah',
                'latitude' => -6.2200000,
                'longitude' => 106.8200000,
                'radius_m' => 100,
                'timezone' => 'Asia/Jakarta',
                'work_days' => [1, 2, 3, 4, 5, 6],
                'status' => LocationStatus::ACTIVE,
            ]
        );

        Location::query()->firstOrCreate(
            ['code' => 'UTR'],
            [
                'name' => 'PT. Nusantara Demo Cabang Utara',
                'type' => LocationType::OFFICE,
                'address' => 'Jl. Nusantara Demo No. 3, Utara',
                'latitude' => -6.2300000,
                'longitude' => 106.8300000,
                'radius_m' => 100,
                'timezone' => 'Asia/Jakarta',
                'work_days' => [1, 2, 3, 4, 5, 6],
                'status' => LocationStatus::ACTIVE,
            ]
        );

        Location::query()->firstOrCreate(
            ['code' => 'TMR'],
            [
                'name' => 'PT. Nusantara Demo Cabang Timur',
                'type' => LocationType::OFFICE,
                'address' => 'Jl. Nusantara Demo No. 4, Timur',
                'latitude' => -8.6500000,
                'longitude' => 115.2200000,
                'radius_m' => 100,
                'timezone' => 'Asia/Makassar',
                'work_days' => [1, 2, 3, 4, 5, 6],
                'status' => LocationStatus::ACTIVE,
            ]
        );

        $shiftsData = [
            ['code' => 'JWD', 'name' => 'Pusat Weekday', 'start_time' => '08:00:00', 'end_time' => '16:00:00'],
            ['code' => 'BWD', 'name' => 'Barat Weekday', 'start_time' => '08:00:00', 'end_time' => '16:00:00'],
            ['code' => 'BWE', 'name' => 'Barat Sabtu', 'start_time' => '08:00:00', 'end_time' => '13:00:00'],
            ['code' => 'TWD', 'name' => 'Timur Weekday', 'start_time' => '08:00:00', 'end_time' => '16:00:00'],
            ['code' => 'TWE', 'name' => 'Timur Sabtu', 'start_time' => '08:00:00', 'end_time' => '13:00:00'],
            ['code' => 'UWD', 'name' => 'Utara Weekday', 'start_time' => '08:00:00', 'end_time' => '16:00:00'],
            ['code' => 'UWE', 'name' => 'Utara Sabtu', 'start_time' => '08:00:00', 'end_time' => '13:00:00'],
            ['code' => 'MKT', 'name' => 'Sales Lapangan', 'start_time' => '08:00:00', 'end_time' => '17:00:00'],
        ];

        $shifts = [];
        foreach ($shiftsData as $row) {
            $shifts[$row['code']] = Shift::query()->firstOrCreate(
                ['code' => $row['code']],
                [
                    'name' => $row['name'],
                    'start_time' => $row['start_time'],
                    'end_time' => $row['end_time'],
                    'grace_period_minutes' => 10,
                    'auto_close_hours' => 5,
                    'is_active' => true,
                ]
            );
        }

        $jktPattern = ShiftPattern::query()->firstOrCreate(
            ['name' => 'Office Pusat 5 Hari'],
            [
                'mon_shift_id' => $shifts['JWD']->id,
                'tue_shift_id' => $shifts['JWD']->id,
                'wed_shift_id' => $shifts['JWD']->id,
                'thu_shift_id' => $shifts['JWD']->id,
                'fri_shift_id' => $shifts['JWD']->id,
                'sat_shift_id' => null,
                'sun_shift_id' => null,
                'is_active' => true,
            ]
        );

        $baratPattern = ShiftPattern::query()->firstOrCreate(
            ['name' => 'Office Barat 6 Hari'],
            [
                'mon_shift_id' => $shifts['BWD']->id,
                'tue_shift_id' => $shifts['BWD']->id,
                'wed_shift_id' => $shifts['BWD']->id,
                'thu_shift_id' => $shifts['BWD']->id,
                'fri_shift_id' => $shifts['BWD']->id,
                'sat_shift_id' => $shifts['BWE']->id,
                'sun_shift_id' => null,
                'is_active' => true,
            ]
        );

        ShiftPattern::query()->firstOrCreate(
            ['name' => 'Office Timur 6 Hari'],
            [
                'mon_shift_id' => $shifts['TWD']->id,
                'tue_shift_id' => $shifts['TWD']->id,
                'wed_shift_id' => $shifts['TWD']->id,
                'thu_shift_id' => $shifts['TWD']->id,
                'fri_shift_id' => $shifts['TWD']->id,
                'sat_shift_id' => $shifts['TWE']->id,
                'sun_shift_id' => null,
                'is_active' => true,
            ]
        );

        ShiftPattern::query()->firstOrCreate(
            ['name' => 'Office Utara 6 Hari'],
            [
                'mon_shift_id' => $shifts['UWD']->id,
                'tue_shift_id' => $shifts['UWD']->id,
                'wed_shift_id' => $shifts['UWD']->id,
                'thu_shift_id' => $shifts['UWD']->id,
                'fri_shift_id' => $shifts['UWD']->id,
                'sat_shift_id' => $shifts['UWE']->id,
                'sun_shift_id' => null,
                'is_active' => true,
            ]
        );

        foreach ([
            ['name' => 'Cek Stok', 'exempt_short_duration' => false],
            ['name' => 'Order Barang', 'exempt_short_duration' => false],
            ['name' => 'Pajang Produk', 'exempt_short_duration' => false],
            ['name' => 'Toko Tutup', 'exempt_short_duration' => true],
        ] as $cat) {
            ActivityCategory::query()->firstOrCreate(
                ['name' => $cat['name']],
                ['exempt_short_duration' => $cat['exempt_short_duration'], 'is_active' => true]
            );
        }

        ExportMapping::ensureDefaults();

        $defaultPassword = Hash::make('password');

        $users = [
            [
                'nik' => 'HR001',
                'phone' => '081234567891',
                'nik_ktp' => '3171000000000001',
                'birth_date' => '1995-01-01',
                'marital_status' => 'BELUM_MENIKAH',
                'religion' => 'ISLAM',
                'ktp_address' => 'Jl. KTP Demo No. 1',
                'current_address' => 'Jl. Domisili Demo No. 1',
                'employment_status' => 'TETAP',
                'bank_account_number' => '1234567891',
                'bank_name' => 'BCA',
                'email' => 'hr1@example.com',
                'name' => 'HR Admin Pusat',
                'role' => UserRole::HR_ADMIN,
                'office_location_id' => $jakarta->id,
                'default_shift_pattern_id' => $jktPattern->id,
            ],
            [
                'nik' => 'HR002',
                'phone' => '081234567892',
                'nik_ktp' => '3171000000000002',
                'birth_date' => '1995-01-02',
                'marital_status' => 'BELUM_MENIKAH',
                'religion' => 'ISLAM',
                'ktp_address' => 'Jl. KTP Demo No. 2',
                'current_address' => 'Jl. Domisili Demo No. 2',
                'employment_status' => 'TETAP',
                'bank_account_number' => '1234567892',
                'bank_name' => 'BCA',
                'email' => 'hr2@example.com',
                'name' => 'HR Admin Cabang Barat',
                'role' => UserRole::HR_ADMIN,
                'office_location_id' => $cabangBarat->id,
                'default_shift_pattern_id' => $baratPattern->id,
            ],
            [
                'nik' => 'OFF001',
                'phone' => '081234567893',
                'nik_ktp' => '3171000000000003',
                'birth_date' => '1995-01-03',
                'marital_status' => 'BELUM_MENIKAH',
                'religion' => 'ISLAM',
                'ktp_address' => 'Jl. KTP Demo No. 3',
                'current_address' => 'Jl. Domisili Demo No. 3',
                'employment_status' => 'TETAP',
                'bank_account_number' => '1234567893',
                'bank_name' => 'BCA',
                'email' => 'office@example.com',
                'name' => 'Staf Kantor Pusat',
                'role' => UserRole::EMPLOYEE,
                'office_location_id' => $jakarta->id,
                'default_shift_pattern_id' => $jktPattern->id,
            ],
            [
                'nik' => 'SLS001',
                'phone' => '081234567894',
                'nik_ktp' => '3171000000000004',
                'birth_date' => '1995-01-04',
                'marital_status' => 'BELUM_MENIKAH',
                'religion' => 'ISLAM',
                'ktp_address' => 'Jl. KTP Demo No. 4',
                'current_address' => 'Jl. Domisili Demo No. 4',
                'employment_status' => 'TETAP',
                'bank_account_number' => '1234567894',
                'bank_name' => 'BCA',
                'email' => 'sales@example.com',
                'name' => 'Sales Lapangan Barat',
                'role' => UserRole::EMPLOYEE,
                'office_location_id' => $cabangBarat->id,
                'default_shift_pattern_id' => $baratPattern->id,
            ],
        ];

        foreach (Location::query()->where('type', 'OFFICE')->get() as $office) {
            $officePattern = str_contains(mb_strtolower($office->name), 'pusat') ? $jktPattern : $baratPattern;
            $office->update(['default_shift_pattern_id' => $officePattern->id]);
        }

        $currentYear = (int) now()->year;

        foreach ($users as $userData) {
            $user = User::query()->firstOrCreate(
                ['nik' => $userData['nik']],
                [
                    'email' => $userData['email'],
                    'name' => $userData['name'],
                    'password' => $defaultPassword,
                    'must_change_password' => false,
                    'role' => $userData['role'],
                    'office_location_id' => $userData['office_location_id'],
                    'default_shift_pattern_id' => $userData['default_shift_pattern_id'],
                    'join_date' => now()->subYears(2)->toDateString(),
                    'phone' => $userData['phone'],
                    'nik_ktp' => $userData['nik_ktp'],
                    'birth_date' => $userData['birth_date'],
                    'marital_status' => $userData['marital_status'],
                    'religion' => $userData['religion'],
                    'ktp_address' => $userData['ktp_address'],
                    'current_address' => $userData['current_address'],
                    'employment_status' => $userData['employment_status'],
                    'bank_account_number' => $userData['bank_account_number'],
                    'bank_name' => $userData['bank_name'],
                    'consent_accepted_at' => now(),
                    'is_active' => true,
                ]
            );

            if ($user->email_verified_at === null) {
                $user->forceFill(['email_verified_at' => now('UTC')])->save();
            }

            LeaveBalance::query()->firstOrCreate(
                ['user_id' => $user->id, 'year' => $currentYear],
                [
                    'base_quota' => 12.0,
                    'prorated_deduction' => 0.0,
                    'collective_leave_deduction' => 0.0,
                    'used_days' => 0.0,
                    'pending_days' => 0.0,
                    'adjustment_days' => 0.0,
                ]
            );
        }
    }
}
