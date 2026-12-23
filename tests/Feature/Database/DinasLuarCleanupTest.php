<?php

use App\Enums\LocationType;
use App\Models\Location;
use App\Models\User;
use Illuminate\Support\Facades\DB;

test('cleanup migration purges legacy dinas luar data and offsite mapping', function () {
    $user = User::factory()->create();
    $location = Location::factory()->create(['type' => LocationType::OFFICE]);
    $now = now('UTC');

    $leaveId = DB::table('leave_requests')->insertGetId([
        'user_id' => $user->id,
        'type' => 'DINAS_LUAR',
        'start_date' => '2026-01-05',
        'end_date' => '2026-01-05',
        'total_days' => 1.0,
        'reason' => 'Legacy dinas',
        'status' => 'APPROVED',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    DB::table('leave_request_days')->insert([
        'leave_request_id' => $leaveId,
        'user_id' => $user->id,
        'leave_date' => '2026-01-05',
        'day_value' => 1.0,
        'status' => 'APPROVED',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $logId = DB::table('attendance_logs')->insertGetId([
        'user_id' => $user->id,
        'location_id' => $location->id,
        'leave_request_id' => $leaveId,
        'work_date' => '2026-01-05',
        'clock_in_status' => 'AUTO_APPROVED',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    DB::table('export_mappings')->insert([
        'mapping_key' => 'use_offsite_schedule_for_export',
        'mapping_value' => 'true',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $migration = require database_path('migrations/2026_12_11_000000_purge_dinas_luar_data.php');
    $migration->up();

    expect(DB::table('attendance_logs')->where('id', $logId)->value('leave_request_id'))->toBeNull()
        ->and(DB::table('leave_request_days')->where('leave_request_id', $leaveId)->count())->toBe(0)
        ->and(DB::table('leave_requests')->where('id', $leaveId)->exists())->toBeFalse()
        ->and(DB::table('export_mappings')->where('mapping_key', 'use_offsite_schedule_for_export')->exists())->toBeFalse();
});
