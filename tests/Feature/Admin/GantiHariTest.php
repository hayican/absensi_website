<?php

use App\Enums\AttendanceSource;
use App\Enums\AuditAction;
use App\Enums\LeaveDayStatus;
use App\Enums\LeaveStatus;
use App\Enums\LeaveType;
use App\Enums\LocationType;
use App\Enums\ScheduleSource;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Models\AttendanceLog;
use App\Models\AuditLog;
use App\Models\GantiHariRequest;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestDay;
use App\Models\Location;
use App\Models\Shift;
use App\Models\ShiftPattern;
use App\Models\User;
use App\Models\UserShiftSchedule;
use App\Services\ShiftScheduleGeneratorService;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia;

test('office ganti hari requires a valid origin and cannot reuse it', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'timezone' => 'Asia/Jakarta',
        'work_days' => [1, 2, 3, 4, 5],
    ]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);

    AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-22',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-22 09:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::APPROVED,
        'clock_in_anomaly_flags' => ['OFF_DAY_ATTENDANCE'],
        'clock_out_at' => CarbonImmutable::parse('2026-11-22 17:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::APPROVED,
    ]);

    $payload = [
        'work_date' => '2026-11-24',
        'is_day_off' => true,
        'replacement_for_date' => '2026-11-22',
        'notes' => 'Ganti hari libur 22 November',
    ];

    $this->actingAs($hr)
        ->postJson("/admin/users/{$employee->id}/schedule-override", [...$payload, 'notes' => ''])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('notes');

    $this->actingAs($hr)
        ->postJson("/admin/users/{$employee->id}/schedule-override", $payload)
        ->assertOk();

    $schedule = UserShiftSchedule::query()
        ->where('user_id', $employee->id)
        ->whereDate('work_date', '2026-11-24')
        ->firstOrFail();
    expect($schedule->is_day_off)->toBeTrue()
        ->and($schedule->source)->toBe(ScheduleSource::MANUAL_OVERRIDE)
        ->and($schedule->compensation_source_date?->toDateString())->toBe('2026-11-22')
        ->and($schedule->compensation_source_type)->toBe('ATTENDANCE_LOG')
        ->and($schedule->compensation_source_id)->not->toBeNull()
        ->and($schedule->notes)->toBe('Ganti hari libur 22 November');

    $this->actingAs($hr)
        ->postJson("/admin/users/{$employee->id}/schedule-override", [
            ...$payload,
            'work_date' => '2026-11-25',
        ])->assertUnprocessable()->assertJsonValidationErrors('replacement_for_date');

    $this->actingAs($hr)
        ->postJson("/admin/users/{$employee->id}/schedule-override", [
            ...$payload,
            'work_date' => '2026-11-25',
            'replacement_for_date' => '2026-11-21',
            'notes' => 'Origin tanpa kehadiran',
        ])->assertUnprocessable()->assertJsonValidationErrors('replacement_for_date');

    CarbonImmutable::setTestNow();
});

test('ganti hari enforces 25th-of-month cutoff including cross-year transition', function () {
    $office = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'timezone' => 'Asia/Jakarta',
        'work_days' => [1, 2, 3, 4, 5],
    ]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);

    // Origin 1..24 (2026-11-22) -> deadline 2026-11-25
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));
    AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-22',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-22 09:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::APPROVED,
        'clock_in_anomaly_flags' => ['OFF_DAY_ATTENDANCE'],
        'clock_out_at' => CarbonImmutable::parse('2026-11-22 17:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::APPROVED,
    ]);

    $this->actingAs($hr)
        ->postJson("/admin/users/{$employee->id}/schedule-override", [
            'work_date' => '2026-11-26',
            'is_day_off' => true,
            'replacement_for_date' => '2026-11-22',
            'notes' => 'Melewati batas 25 Nov',
        ])->assertUnprocessable()->assertJsonValidationErrors('replacement_for_date');

    // Origin 25..end (2026-11-28) -> deadline 2026-12-25
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-29 09:00:00', 'Asia/Jakarta'));
    AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-28',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-28 09:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::APPROVED,
        'clock_in_anomaly_flags' => ['OFF_DAY_ATTENDANCE'],
        'clock_out_at' => CarbonImmutable::parse('2026-11-28 17:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::APPROVED,
    ]);

    $this->actingAs($hr)
        ->postJson("/admin/users/{$employee->id}/schedule-override", [
            'work_date' => '2026-12-26',
            'is_day_off' => true,
            'replacement_for_date' => '2026-11-28',
            'notes' => 'Melewati batas 25 Des',
        ])->assertUnprocessable()->assertJsonValidationErrors('replacement_for_date');

    $this->actingAs($hr)
        ->postJson("/admin/users/{$employee->id}/schedule-override", [
            'work_date' => '2026-12-25',
            'is_day_off' => true,
            'replacement_for_date' => '2026-11-28',
            'notes' => 'Tepat di batas 25 Des',
        ])->assertOk();

    // Cross-year origin 2026-12-28 -> deadline 2027-01-25
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-29 09:00:00', 'Asia/Jakarta'));
    AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-12-28',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-12-28 09:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::APPROVED,
        'clock_in_anomaly_flags' => ['OFF_DAY_ATTENDANCE'],
        'clock_out_at' => CarbonImmutable::parse('2026-12-28 17:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::APPROVED,
    ]);

    $this->actingAs($hr)
        ->postJson("/admin/users/{$employee->id}/schedule-override", [
            'work_date' => '2027-01-26',
            'is_day_off' => true,
            'replacement_for_date' => '2026-12-28',
            'notes' => 'Melewati batas 25 Jan tahun depan',
        ])->assertUnprocessable()->assertJsonValidationErrors('replacement_for_date');

    $this->actingAs($hr)
        ->postJson("/admin/users/{$employee->id}/schedule-override", [
            'work_date' => '2027-01-25',
            'is_day_off' => true,
            'replacement_for_date' => '2026-12-28',
            'notes' => 'Tepat di batas 25 Jan tahun depan',
        ])->assertOk();

    CarbonImmutable::setTestNow();
});

test('HR can cancel and reschedule ganti hari and MasterData exposes eligible origins and upcoming schedules', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'timezone' => 'Asia/Jakarta',
        'work_days' => [1, 2, 3, 4, 5],
    ]);
    $outlet = Location::factory()->create(['type' => LocationType::OUTLET, 'timezone' => 'Asia/Jakarta']);
    $shift = Shift::query()->create([
        'code' => 'REG',
        'name' => 'Reguler',
        'start_time' => '08:00:00',
        'end_time' => '17:00:00',
        'grace_period_minutes' => 15,
        'auto_close_hours' => 4,
        'is_active' => true,
    ]);
    $pattern = ShiftPattern::query()->create([
        'name' => 'Mon-Fri',
        'mon_shift_id' => $shift->id,
        'tue_shift_id' => $shift->id,
        'wed_shift_id' => $shift->id,
        'thu_shift_id' => $shift->id,
        'fri_shift_id' => $shift->id,
        'sat_shift_id' => null,
        'sun_shift_id' => null,
        'is_active' => true,
    ]);

    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => $pattern->id,
    ]);
    $sales = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => $pattern->id,
    ]);

    AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-22',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-22 09:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::APPROVED,
        'clock_in_anomaly_flags' => ['OFF_DAY_ATTENDANCE'],
        'clock_out_at' => CarbonImmutable::parse('2026-11-22 17:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::APPROVED,
    ]);
    AttendanceLog::query()->create([
        'user_id' => $sales->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-22',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-22 09:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::APPROVED,
        'clock_in_anomaly_flags' => ['OFF_DAY_ATTENDANCE'],
        'clock_out_at' => CarbonImmutable::parse('2026-11-22 17:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::APPROVED,
    ]);

    // MasterData exposes both eligible origins with deadline 2026-11-25
    $this->actingAs($hr)
        ->get('/admin/master-data')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('eligibleGantiHariOrigins', 2)
            ->where('eligibleGantiHariOrigins.0.deadline_date', '2026-11-25')
            ->has('upcomingGantiHari', 0)
        );

    // Schedule ganti hari for both
    $this->actingAs($hr)
        ->postJson("/admin/users/{$employee->id}/schedule-override", [
            'work_date' => '2026-11-24',
            'is_day_off' => true,
            'replacement_for_date' => '2026-11-22',
            'notes' => 'Ganti hari kantor',
        ])->assertOk();

    $this->actingAs($hr)
        ->postJson("/admin/users/{$sales->id}/schedule-override", [
            'work_date' => '2026-11-24',
            'is_day_off' => true,
            'replacement_for_date' => '2026-11-22',
            'notes' => 'Ganti hari sales',
        ])->assertOk();

    // Now eligible origins = 0 and upcomingGantiHari = 2
    $this->actingAs($hr)
        ->get('/admin/master-data')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('eligibleGantiHariOrigins', 0)
            ->has('upcomingGantiHari', 2)
        );

    // Self-cancel forbidden
    $this->actingAs($hr)
        ->postJson("/admin/users/{$hr->id}/schedule-override/cancel", ['work_date' => '2026-11-24'])
        ->assertForbidden();

    // Cancel office ganti hari -> reverts to PATTERN and frees origin for reschedule
    $this->actingAs($hr)
        ->postJson("/admin/users/{$employee->id}/schedule-override/cancel", [
            'work_date' => '2026-11-24',
            'reason' => 'Reschedule ke 25 Nov',
        ])->assertOk()->assertJsonPath('cancelled', true);

    $reverted = UserShiftSchedule::query()
        ->where('user_id', $employee->id)
        ->whereDate('work_date', '2026-11-24')
        ->firstOrFail();
    expect($reverted->source)->toBe(ScheduleSource::PATTERN)
        ->and($reverted->shift_id)->toBe($shift->id)
        ->and($reverted->is_day_off)->toBeFalse()
        ->and($reverted->compensation_source_date)->toBeNull()
        ->and($reverted->compensation_source_type)->toBeNull()
        ->and($reverted->compensation_source_id)->toBeNull()
        ->and($reverted->notes)->toBeNull()
        ->and($reverted->created_by)->toBeNull();

    expect(AuditLog::query()
        ->where('entity', 'user_shift_schedules')
        ->where('record_id', $reverted->id)
        ->where('action', AuditAction::UPDATE)
        ->where('reason', 'Reschedule ke 25 Nov')
        ->exists())->toBeTrue();

    // Reschedule same origin to 2026-11-25 succeeds
    $this->actingAs($hr)
        ->postJson("/admin/users/{$employee->id}/schedule-override", [
            'work_date' => '2026-11-25',
            'is_day_off' => true,
            'replacement_for_date' => '2026-11-22',
            'notes' => 'Reschedule ganti hari',
        ])->assertOk();

    // Cancel sales ganti hari -> reverts to PATTERN row
    $this->actingAs($hr)
        ->postJson("/admin/users/{$sales->id}/schedule-override/cancel", [
            'work_date' => '2026-11-24',
        ])->assertOk()->assertJsonPath('cancelled', true);

    expect(UserShiftSchedule::query()
        ->where('user_id', $sales->id)
        ->whereDate('work_date', '2026-11-24')
        ->first()?->source)->toBe(ScheduleSource::PATTERN);

    // Cancelling again when no MANUAL_OVERRIDE exists -> 422
    $this->actingAs($hr)
        ->postJson("/admin/users/{$sales->id}/schedule-override/cancel", [
            'work_date' => '2026-11-24',
        ])->assertUnprocessable()->assertJsonValidationErrors('work_date');

    CarbonImmutable::setTestNow();
});

test('schedule generator preserves manual overrides and clears created_by on pattern rows', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $shift = Shift::query()->create([
        'code' => 'GEN',
        'name' => 'Generator Shift',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
        'grace_period_minutes' => 10,
        'auto_close_hours' => 5,
        'is_active' => true,
    ]);
    $pattern = ShiftPattern::query()->create([
        'name' => 'Generator Pattern',
        'mon_shift_id' => $shift->id,
        'tue_shift_id' => $shift->id,
        'wed_shift_id' => $shift->id,
        'thu_shift_id' => $shift->id,
        'fri_shift_id' => $shift->id,
        'sat_shift_id' => null,
        'sun_shift_id' => null,
        'is_active' => true,
    ]);
    $user = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => $pattern->id,
    ]);

    $override = UserShiftSchedule::query()->create([
        'user_id' => $user->id,
        'work_date' => '2026-11-25',
        'shift_id' => null,
        'is_day_off' => true,
        'source' => ScheduleSource::MANUAL_OVERRIDE,
        'notes' => 'Libur manual',
        'created_by' => $user->id,
    ]);

    app(ShiftScheduleGeneratorService::class)->generateForUser($user, CarbonImmutable::parse('2026-11-23'), 4);

    expect($override->fresh()->source)->toBe(ScheduleSource::MANUAL_OVERRIDE)
        ->and($override->fresh()->is_day_off)->toBeTrue();

    $patternRow = UserShiftSchedule::query()
        ->where('user_id', $user->id)
        ->whereDate('work_date', '2026-11-24')
        ->firstOrFail();

    expect($patternRow->source)->toBe(ScheduleSource::PATTERN)
        ->and($patternRow->created_by)->toBeNull()
        ->and($patternRow->shift_id)->toBe($shift->id);

    CarbonImmutable::setTestNow();
});

test('schedule generator refreshes existing pattern rows and clears created_by on update', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $admin = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $shift = Shift::query()->create([
        'code' => 'GEN2',
        'name' => 'Generator Refresh Shift',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
        'grace_period_minutes' => 10,
        'auto_close_hours' => 5,
        'is_active' => true,
    ]);
    $pattern = ShiftPattern::query()->create([
        'name' => 'Generator Refresh Pattern',
        'mon_shift_id' => $shift->id,
        'tue_shift_id' => $shift->id,
        'wed_shift_id' => $shift->id,
        'thu_shift_id' => $shift->id,
        'fri_shift_id' => $shift->id,
        'sat_shift_id' => null,
        'sun_shift_id' => null,
        'is_active' => true,
    ]);
    $user = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => $pattern->id,
    ]);

    $existing = UserShiftSchedule::query()->create([
        'user_id' => $user->id,
        'work_date' => '2026-11-24',
        'shift_id' => null,
        'is_day_off' => true,
        'source' => ScheduleSource::PATTERN,
        'created_by' => $admin->id,
    ]);

    app(ShiftScheduleGeneratorService::class)->generateForUser($user, CarbonImmutable::parse('2026-11-23'), 2);

    expect($existing->fresh()->source)->toBe(ScheduleSource::PATTERN)
        ->and($existing->fresh()->created_by)->toBeNull()
        ->and($existing->fresh()->shift_id)->toBe($shift->id)
        ->and($existing->fresh()->is_day_off)->toBeFalse();

    CarbonImmutable::setTestNow();
});

function makeGantiHariScenario(): array
{
    $office = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'timezone' => 'Asia/Jakarta',
        'work_days' => [1, 2, 3, 4, 5],
    ]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);

    AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-22',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-22 09:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::APPROVED,
        'clock_in_anomaly_flags' => ['OFF_DAY_ATTENDANCE'],
        'clock_out_at' => CarbonImmutable::parse('2026-11-22 17:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::APPROVED,
    ]);

    test()->actingAs($hr)
        ->postJson("/admin/users/{$employee->id}/schedule-override", [
            'work_date' => '2026-11-24',
            'is_day_off' => true,
            'replacement_for_date' => '2026-11-22',
            'notes' => 'Ganti hari pengganti 24 November',
        ])
        ->assertOk();

    $schedule = UserShiftSchedule::query()
        ->where('user_id', $employee->id)
        ->whereDate('work_date', '2026-11-24')
        ->firstOrFail();

    return [$office, $hr, $employee, $schedule];
}

test('holiday changes toggle needs_reschedule on ganti hari rows', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    [, $hr, , $schedule] = makeGantiHariScenario();
    expect($schedule->needs_reschedule)->toBeFalse();

    $created = $this->actingAs($hr)
        ->postJson('/admin/holidays', [
            'holiday_date' => '2026-11-24',
            'description' => 'Libur Uji',
            'holiday_type' => 'NATIONAL',
        ])
        ->assertCreated();

    expect($schedule->fresh()->needs_reschedule)->toBeTrue();

    $holidayId = (int) $created->json('holiday.id');

    $this->actingAs($hr)
        ->patchJson("/admin/holidays/{$holidayId}", [
            'holiday_date' => '2026-11-26',
            'description' => 'Libur Uji',
            'holiday_type' => 'NATIONAL',
        ])
        ->assertOk();

    expect($schedule->fresh()->needs_reschedule)->toBeFalse()
        ->and($schedule->fresh()->reschedule_deadline)->toBeNull();

    $this->actingAs($hr)
        ->patchJson("/admin/holidays/{$holidayId}", [
            'holiday_date' => '2026-11-24',
            'description' => 'Libur Uji',
            'holiday_type' => 'NATIONAL',
        ])
        ->assertOk();

    expect($schedule->fresh()->needs_reschedule)->toBeTrue();

    $this->actingAs($hr)
        ->deleteJson("/admin/holidays/{$holidayId}")
        ->assertOk();

    expect($schedule->fresh()->needs_reschedule)->toBeFalse()
        ->and($schedule->fresh()->reschedule_deadline)->toBeNull()
        ->and(Holiday::query()->where('id', $holidayId)->exists())->toBeFalse();

    CarbonImmutable::setTestNow();
});

test('dashboard affectedGantiHari panel lists reschedule rows and clears after cancel', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    [, $hr, $employee, $schedule] = makeGantiHariScenario();

    $this->actingAs($hr)
        ->postJson('/admin/holidays', [
            'holiday_date' => '2026-11-24',
            'description' => 'Libur Uji',
            'holiday_type' => 'NATIONAL',
        ])
        ->assertCreated();

    $this->actingAs($hr)
        ->get('/admin/dashboard')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/Dashboard')
            ->has('affectedGantiHari', 1)
            ->where('affectedGantiHari.0.id', $schedule->id)
            ->where('affectedGantiHari.0.user_id', $employee->id)
            ->where('affectedGantiHari.0.user_nik', $employee->nik)
            ->where('affectedGantiHari.0.work_date', '2026-11-24')
            ->where('affectedGantiHari.0.compensation_source_date', '2026-11-22')
            ->where('affectedGantiHari.0.effective_deadline', '2026-11-25')
            ->where('affectedGantiHari.0.holiday_name', 'Libur Uji')
            ->where('affectedGantiHari.0.is_self', false));

    $this->actingAs($hr)
        ->postJson("/admin/users/{$employee->id}/schedule-override/cancel", [
            'work_date' => '2026-11-24',
        ])
        ->assertOk();

    $this->actingAs($hr)
        ->get('/admin/dashboard')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/Dashboard')
            ->where('affectedGantiHari', []));

    CarbonImmutable::setTestNow();
});

test('ganti hari deadline extension is one-time and requires no remaining effective work days', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    [, $hr, $employee, $schedule] = makeGantiHariScenario();

    $this->actingAs($hr)
        ->postJson('/admin/holidays', [
            'holiday_date' => '2026-11-24',
            'description' => 'Libur Uji',
            'holiday_type' => 'NATIONAL',
        ])
        ->assertCreated();

    $this->actingAs($hr)
        ->postJson("/admin/users/{$employee->id}/schedule-override/extend-deadline", ['work_date' => '2026-11-24'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('work_date');

    $this->actingAs($hr)
        ->postJson("/admin/users/{$employee->id}/schedule-override", [
            'work_date' => '2026-11-25',
            'is_day_off' => true,
            'notes' => 'Libur tambahan 25 November',
        ])
        ->assertOk();

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-25 09:00:00', 'Asia/Jakarta'));

    $this->actingAs($hr)
        ->postJson("/admin/users/{$employee->id}/schedule-override/extend-deadline", ['work_date' => '2026-11-24'])
        ->assertOk()
        ->assertJsonPath('reschedule_deadline', '2026-12-25');

    expect($schedule->fresh()->reschedule_deadline?->toDateString())->toBe('2026-12-25')
        ->and(AuditLog::query()->where('entity', 'user_shift_schedules')->where('reason', 'Penandaan ganti hari terdampak hari libur')->exists())->toBeTrue()
        ->and(AuditLog::query()->where('entity', 'user_shift_schedules')->where('reason', 'Perpanjangan batas ganti hari')->exists())->toBeTrue();

    $this->actingAs($hr)
        ->postJson("/admin/users/{$employee->id}/schedule-override/extend-deadline", ['work_date' => '2026-11-24'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('work_date');

    // End-to-end: after extending to 2026-12-25, HR can reschedule onto a December date atomically.
    $this->actingAs($hr)
        ->postJson("/admin/users/{$employee->id}/schedule-override", [
            'work_date' => '2026-12-02',
            'is_day_off' => true,
            'replacement_for_date' => '2026-11-22',
            'notes' => 'Jadwal ulang ganti hari ke 2 Desember',
        ])
        ->assertOk();

    $oldRow = $schedule->fresh();
    $newRow = UserShiftSchedule::query()
        ->where('user_id', $employee->id)
        ->whereDate('work_date', '2026-12-02')
        ->first();

    expect($oldRow === null || ($oldRow->compensation_source_date === null && ! $oldRow->needs_reschedule))->toBeTrue()
        ->and($newRow)->not->toBeNull()
        ->and($newRow->compensation_source_date?->toDateString())->toBe('2026-11-22')
        ->and($newRow->needs_reschedule)->toBeFalse()
        ->and($newRow->reschedule_deadline)->toBeNull();

    $selfSchedule = UserShiftSchedule::query()->create([
        'user_id' => $hr->id,
        'work_date' => '2026-11-26',
        'is_day_off' => true,
        'source' => ScheduleSource::MANUAL_OVERRIDE,
        'compensation_source_date' => '2026-11-22',
        'needs_reschedule' => true,
    ]);

    expect($selfSchedule->exists)->toBeTrue();

    $this->actingAs($hr)
        ->postJson("/admin/users/{$hr->id}/schedule-override/extend-deadline", ['work_date' => '2026-11-26'])
        ->assertForbidden();

    CarbonImmutable::setTestNow();
});

test('ganti hari gaps: self override forbidden, override refuses leave collision, export labels ganti hari', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'timezone' => 'Asia/Jakarta',
        'work_days' => [1, 2, 3, 4, 5],
    ]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);

    AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-22',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-22 09:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::APPROVED,
        'clock_in_anomaly_flags' => ['OFF_DAY_ATTENDANCE'],
        'clock_out_at' => CarbonImmutable::parse('2026-11-22 17:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::APPROVED,
    ]);

    $this->actingAs($hr)
        ->postJson("/admin/users/{$hr->id}/schedule-override", [
            'work_date' => '2026-11-26',
            'is_day_off' => true,
        ])
        ->assertForbidden();

    $this->actingAs($employee)
        ->postJson('/leave', [
            'type' => 'IZIN',
            'start_date' => '2026-11-24',
            'end_date' => '2026-11-24',
            'reason' => 'Cuti di tanggal ganti hari',
        ])
        ->assertCreated();

    // Override must now refuse instead of silently discarding the leave.
    $this->actingAs($hr)
        ->postJson("/admin/users/{$employee->id}/schedule-override", [
            'work_date' => '2026-11-24',
            'is_day_off' => true,
            'replacement_for_date' => '2026-11-22',
            'notes' => 'Ganti hari pengganti 24 November',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('work_date');

    $day = LeaveRequestDay::query()
        ->where('user_id', $employee->id)
        ->whereDate('leave_date', '2026-11-24')
        ->firstOrFail();

    expect((float) $day->day_value)->toBe(1.0);

    // A second employee without leave on the target still gets the ganti hari.
    $employee2 = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);
    AttendanceLog::query()->create([
        'user_id' => $employee2->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-22',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-22 09:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::APPROVED,
        'clock_in_anomaly_flags' => ['OFF_DAY_ATTENDANCE'],
        'clock_out_at' => CarbonImmutable::parse('2026-11-22 17:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::APPROVED,
    ]);

    $this->actingAs($hr)
        ->postJson("/admin/users/{$employee2->id}/schedule-override", [
            'work_date' => '2026-11-24',
            'is_day_off' => true,
            'replacement_for_date' => '2026-11-22',
            'notes' => 'Ganti hari pengganti 24 November',
        ])
        ->assertOk();

    $export = $this->actingAs($hr)
        ->get('/admin/exports/office-attendance?start_date=2026-11-24&end_date=2026-11-24&format=xlsx&confirm_pending=1')
        ->assertOk();

    expect(exportCsv($export))->toContain(',GH,');

    CarbonImmutable::setTestNow();
});

test('employee can submit multiple ganti hari pairs atomically and invalid item rolls back whole batch', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-16 09:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'timezone' => 'Asia/Jakarta',
        'work_days' => [1, 2, 3, 4, 5],
    ]);
    $shift = Shift::query()->create([
        'code' => 'MGH',
        'name' => 'Multi Ganti Hari Shift',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
        'grace_period_minutes' => 10,
        'auto_close_hours' => 5,
        'is_active' => true,
    ]);
    $pattern = ShiftPattern::query()->create([
        'name' => 'Pola Multi GH',
        'mon_shift_id' => $shift->id,
        'tue_shift_id' => $shift->id,
        'wed_shift_id' => $shift->id,
        'thu_shift_id' => $shift->id,
        'fri_shift_id' => $shift->id,
        'is_active' => true,
    ]);
    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => $pattern->id,
        'join_date' => '2024-01-01',
    ]);

    foreach (['2026-11-14', '2026-11-15'] as $offDay) {
        AttendanceLog::query()->create([
            'user_id' => $employee->id,
            'location_id' => $office->id,
            'source' => AttendanceSource::APP,
            'work_date' => $offDay,
            'attempt_no' => 1,
            'is_active_attempt' => 1,
            'clock_in_at' => CarbonImmutable::parse("{$offDay} 09:00:00", 'Asia/Jakarta')->utc(),
            'clock_in_status' => VerificationStatus::APPROVED,
            'clock_out_at' => CarbonImmutable::parse("{$offDay} 15:00:00", 'Asia/Jakarta')->utc(),
            'clock_out_status' => VerificationStatus::APPROVED,
            'clock_in_anomaly_flags' => ['OFF_DAY_ATTENDANCE'],
        ]);
    }

    // 1 invalid target (2026-11-21 = Saturday/off day) rolls back entire batch -> 0 rows created
    $this->actingAs($employee)
        ->postJson('/ganti-hari-requests', [
            'items' => [
                ['source_date' => '2026-11-14', 'target_date' => '2026-11-18'],
                ['source_date' => '2026-11-15', 'target_date' => '2026-11-21'],
            ],
            'reason' => 'Ganti hari 2 tanggal sekaligus',
        ])
        ->assertUnprocessable();

    expect(GantiHariRequest::query()->where('user_id', $employee->id)->count())->toBe(0);

    // Duplicate target_date in same batch -> 422
    $this->actingAs($employee)
        ->postJson('/ganti-hari-requests', [
            'items' => [
                ['source_date' => '2026-11-14', 'target_date' => '2026-11-18'],
                ['source_date' => '2026-11-15', 'target_date' => '2026-11-18'],
            ],
            'reason' => 'Ganti hari duplikat target',
        ])
        ->assertUnprocessable();

    // Valid 2-pair batch without reason (optional) -> 201 and 2 PENDING rows created
    $this->actingAs($employee)
        ->postJson('/ganti-hari-requests', [
            'items' => [
                ['source_date' => '2026-11-14', 'target_date' => '2026-11-18'],
                ['source_date' => '2026-11-15', 'target_date' => '2026-11-20'],
            ],
            'reason' => '',
        ])
        ->assertCreated()
        ->assertJsonCount(2, 'requests');

    expect(GantiHariRequest::query()->where('user_id', $employee->id)->where('status', 'PENDING')->count())->toBe(2);

    CarbonImmutable::setTestNow();
});

test('override rejects ganti hari target colliding with approved leave', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'timezone' => 'Asia/Jakarta',
        'work_days' => [1, 2, 3, 4, 5],
    ]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);

    AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-22',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-22 09:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::APPROVED,
        'clock_in_anomaly_flags' => ['OFF_DAY_ATTENDANCE'],
        'clock_out_at' => CarbonImmutable::parse('2026-11-22 17:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::APPROVED,
    ]);

    $leave = LeaveRequest::query()->create([
        'user_id' => $employee->id,
        'type' => LeaveType::IZIN,
        'start_date' => '2026-11-24',
        'end_date' => '2026-11-24',
        'total_days' => 1.0,
        'reason' => 'Izin pada tanggal target',
        'status' => LeaveStatus::APPROVED,
    ]);
    LeaveRequestDay::query()->create([
        'leave_request_id' => $leave->id,
        'user_id' => $employee->id,
        'leave_date' => '2026-11-24',
        'day_value' => 1.0,
        'status' => LeaveDayStatus::APPROVED,
    ]);

    $this->actingAs($hr)
        ->postJson("/admin/users/{$employee->id}/schedule-override", [
            'work_date' => '2026-11-24',
            'is_day_off' => true,
            'replacement_for_date' => '2026-11-22',
            'notes' => 'Ganti hari bentrok cuti',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('work_date');

    expect(UserShiftSchedule::query()
        ->where('user_id', $employee->id)
        ->whereDate('work_date', '2026-11-24')
        ->whereNotNull('compensation_source_date')
        ->exists())->toBeFalse();

    CarbonImmutable::setTestNow();
});
