<?php

use App\Enums\AttendanceSource;
use App\Enums\LocationType;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Models\AttendanceLog;
use App\Models\Location;
use App\Models\User;
use Carbon\CarbonImmutable;

test('a day off the employee worked is coloured by attendance status, an unworked day off stays holiday', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-12 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'timezone' => 'Asia/Jakarta',
        'work_days' => [1, 2, 3, 4, 5],
    ]);
    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
        'join_date' => '2024-01-01',
    ]);

    $log = fn (string $date, VerificationStatus $in, ?VerificationStatus $out) => AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => $date,
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse("{$date} 09:00:00", 'Asia/Jakarta')->utc(),
        'clock_in_status' => $in,
        'clock_in_anomaly_flags' => ['OFF_DAY_ATTENDANCE'],
        'clock_out_at' => $out !== null ? CarbonImmutable::parse("{$date} 17:00:00", 'Asia/Jakarta')->utc() : null,
        'clock_out_status' => $out,
    ]);

    // Sundays: 6 Dec complete, 29 Nov waiting for review; 22 Nov and 13 Dec (future) untouched.
    $log('2026-12-06', VerificationStatus::APPROVED, VerificationStatus::APPROVED);
    $log('2026-11-29', VerificationStatus::PENDING_REVIEW, VerificationStatus::PENDING_REVIEW);

    $days = fn (string $month) => collect($this->actingAs($employee)->get("/attendance/history?month={$month}")->assertOk()
        ->original->getData()['page']['props']['calendarDays']);

    $december = $days('2026-12');
    expect($december->firstWhere('date', '2026-12-06'))->toMatchArray(['tone' => 'green', 'label' => 'Lengkap (Libur)'])
        ->and($december->firstWhere('date', '2026-12-13')['tone'])->toBe('holiday');

    $november = $days('2026-11');
    expect($november->firstWhere('date', '2026-11-29'))->toMatchArray(['tone' => 'yellow', 'label' => 'Menunggu Review (Libur)'])
        ->and($november->firstWhere('date', '2026-11-22'))->toMatchArray(['tone' => 'holiday', 'label' => 'Libur']);

    CarbonImmutable::setTestNow();
});
