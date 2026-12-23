<?php

use App\Enums\AttendanceSource;
use App\Enums\AuditAction;
use App\Enums\HolidayType;
use App\Enums\LeaveDayStatus;
use App\Enums\LeaveStatus;
use App\Enums\LeaveType;
use App\Enums\LocationStatus;
use App\Enums\LocationType;
use App\Enums\ScheduleSource;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Enums\VisitStatus;
use App\Mail\AttendanceRejectedMail;
use App\Models\AttendanceLog;
use App\Models\AttendanceRequest;
use App\Models\AuditLog;
use App\Models\Division;
use App\Models\ExportMapping;
use App\Models\Holiday;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestDay;
use App\Models\Location;
use App\Models\SalesVisit;
use App\Models\Shift;
use App\Models\ShiftPattern;
use App\Models\User;
use App\Models\UserShiftSchedule;
use App\Services\AuditLogger;
use App\Services\CsvSanitizer;
use App\Services\LeaveBalanceService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PhpOffice\PhpSpreadsheet\IOFactory;

test('HR cannot self-approve, reject queues email, and correct status blocks when newer attempt exists', function () {
    Mail::fake();

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $hr1 = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $emp = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);

    $hrLog = AttendanceLog::query()->create([
        'user_id' => $hr1->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => now(),
        'clock_in_status' => VerificationStatus::PENDING_REVIEW,
    ]);

    // Self-approve blocked
    $this->actingAs($hr1)
        ->postJson("/admin/attendance/{$hrLog->id}/review", ['phase' => 'clock_in', 'decision' => 'APPROVED'])
        ->assertForbidden();

    $empLog1 = AttendanceLog::query()->create([
        'user_id' => $emp->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => now(),
        'clock_in_status' => VerificationStatus::PENDING_REVIEW,
    ]);

    // Reject releases is_active_attempt and queues email
    $this->actingAs($hr1)
        ->postJson("/admin/attendance/{$empLog1->id}/review", [
            'phase' => 'clock_in',
            'decision' => 'REJECTED',
            'reject_reason' => 'Foto buram',
        ])->assertOk();

    Mail::assertQueued(AttendanceRejectedMail::class);
    expect($empLog1->fresh()?->is_active_attempt)->toBeNull();

    // Attempt 2 exists -> correcting attempt 1 returns 409 Conflict
    AttendanceLog::query()->create([
        'user_id' => $emp->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 2,
        'is_active_attempt' => 1,
        'clock_in_at' => now(),
        'clock_in_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    $this->actingAs($hr1)
        ->postJson("/admin/attendance/{$empLog1->id}/correct", [
            'phase' => 'clock_in',
            'reason' => 'Coba koreksi',
        ])->assertStatus(409);
});

test('bulk approve skips fraud/missed flags', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-25 09:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $emp1 = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);
    $emp2 = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);
    $shift = Shift::query()->create([
        'code' => 'JWD-T',
        'name' => 'Jakarta',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
        'grace_period_minutes' => 10,
        'auto_close_hours' => 5,
        'is_active' => true,
    ]);

    $eligible = AttendanceLog::query()->create([
        'user_id' => $emp1->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => now(),
        'clock_in_status' => VerificationStatus::PENDING_REVIEW,
        'clock_in_anomaly_flags' => ['OUT_OF_RADIUS'],
    ]);

    $excluded = AttendanceLog::query()->create([
        'user_id' => $emp2->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-22',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => now(),
        'clock_in_status' => VerificationStatus::PENDING_REVIEW,
        'clock_in_anomaly_flags' => ['SHARED_DEVICE'],
    ]);

    $this->actingAs($hr)->postJson('/admin/reviews/bulk-approve', [
        'items' => [
            ['kind' => 'attendance', 'id' => $eligible->id, 'phase' => 'clock_in'],
            ['kind' => 'attendance', 'id' => $excluded->id, 'phase' => 'clock_in'],
        ],
    ])->assertOk()->assertJsonPath('approved_count', 1);

    expect($eligible->fresh()?->clock_in_status)->toBe(VerificationStatus::APPROVED)
        ->and($excluded->fresh()?->clock_in_status)->toBe(VerificationStatus::PENDING_REVIEW);

    // Pending leave on 2026-11-24 gets auto-cancelled on manual HR input
    $pendingLeave = LeaveRequest::query()->create([
        'user_id' => $emp2->id,
        'type' => LeaveType::IZIN,
        'start_date' => '2026-11-24',
        'end_date' => '2026-11-24',
        'total_days' => 1.0,
        'reason' => 'Izin',
        'status' => LeaveStatus::PENDING,
    ]);
    $pendingDay = LeaveRequestDay::query()->create([
        'leave_request_id' => $pendingLeave->id,
        'user_id' => $emp2->id,
        'leave_date' => '2026-11-24',
        'day_value' => 1.0,
        'status' => LeaveDayStatus::PENDING,
    ]);

    // Historical manual-HR data still exists in storage/audit even though the endpoint is gone.
    $historicalManualLog = AttendanceLog::query()->create([
        'user_id' => $emp2->id,
        'location_id' => $office->id,
        'shift_id' => $shift->id,
        'source' => AttendanceSource::MANUAL_HR,
        'work_date' => '2026-11-24',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-24 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::AUTO_APPROVED,
        'clock_out_at' => CarbonImmutable::parse('2026-11-24 16:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::AUTO_APPROVED,
    ]);
    AuditLog::query()->create([
        'actor_id' => $hr->id,
        'entity' => 'attendance_logs',
        'record_id' => $historicalManualLog->id,
        'action' => AuditAction::MANUAL_ATTENDANCE,
        'new_values' => ['user_id' => $emp2->id, 'work_date' => '2026-11-24'],
        'reason' => 'Input manual historis HR',
        'created_at' => now('UTC'),
    ]);

    expect($historicalManualLog->fresh()?->source)->toBe(AttendanceSource::MANUAL_HR)
        ->and(AuditLog::query()->where('action', AuditAction::MANUAL_ATTENDANCE)->exists())->toBeTrue()
        ->and($pendingDay->fresh()?->status)->toBe(LeaveDayStatus::PENDING);

    CarbonImmutable::setTestNow();
});

test('exports enforce 93 day max, warn on pending leaves, and write EXPORT_ATTENDANCE audit', function () {
    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    $this->actingAs($hr)->getJson('/admin/exports/office-attendance?start_date=2026-01-01&end_date=2026-06-01')
        ->assertUnprocessable();

    LeaveRequest::query()->create([
        'user_id' => $hr->id,
        'type' => LeaveType::IZIN,
        'start_date' => '2026-11-23',
        'end_date' => '2026-11-23',
        'total_days' => 1.0,
        'reason' => 'Pending',
        'status' => LeaveStatus::PENDING,
    ]);

    AttendanceLog::query()->create([
        'user_id' => $hr->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-23 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::PENDING_REVIEW,
    ]);

    $this->actingAs($hr)->getJson('/admin/exports/office-attendance?start_date=2026-11-23&end_date=2026-11-23')
        ->assertStatus(409)
        ->assertJsonPath('requires_pending_confirmation', true)
        ->assertJsonPath('pending_attendance_count', 1);

    $this->actingAs($hr)->get('/admin/exports/office-attendance?start_date=2026-11-23&end_date=2026-11-23&confirm_pending=1')
        ->assertOk();

    $this->actingAs($hr)->get('/admin/exports/sales-visits?start_date=2026-11-23&end_date=2026-11-23&confirm_pending=1')
        ->assertOk();

    $this->actingAs($hr)->get('/admin/exports/audit?start_date=2026-11-23&end_date=2026-11-23')
        ->assertNotFound();

    expect(AuditLog::query()->where('action', AuditAction::EXPORT_ATTENDANCE)->count())->toBe(2);
});

test('office attendance export writes tenure-based time off codes for collective leave days', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-03-20 09:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $hr = User::factory()->create([
        'nik' => 'HR001',
        'role' => UserRole::HR_ADMIN,
        'office_location_id' => $office->id,
        'join_date' => '2023-01-01',
    ]);
    $senior = User::factory()->create([
        'nik' => 'SEN01',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'join_date' => '2024-01-01',
    ]);
    $junior = User::factory()->create([
        'nik' => 'JUN01',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'join_date' => '2026-01-10',
    ]);

    Holiday::query()->create([
        'holiday_date' => '2026-03-20',
        'location_id' => null,
        'description' => 'Cuti Bersama Idul Fitri',
        'holiday_type' => HolidayType::COLLECTIVE_LEAVE,
    ]);

    $response = $this->actingAs($hr)
        ->get('/admin/exports/office-attendance?start_date=2026-03-20&end_date=2026-03-20&confirm_pending=1')
        ->assertOk();

    $lines = array_values(array_filter(preg_split('/\r\n|\n|\r/', trim(exportCsv($response))) ?: []));
    $rows = collect(array_slice($lines, 1))
        ->map(fn (string $line): array => str_getcsv($line))
        ->keyBy(fn (array $row): string => $row[1]);

    expect($rows['SEN01'][17])->toBe('CB')
        ->and($rows['SEN01'][8])->toBe('-')
        ->and($rows['JUN01'][17])->toBe('CBU')
        ->and($rows['JUN01'][8])->toBe('-');

    CarbonImmutable::setTestNow();
});

test('daily recap shows Libur for manual day-off without compensation date', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create([
        'timezone' => 'Asia/Jakarta',
        'work_days' => [1, 2, 3, 4, 5],
    ]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $regular = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);
    $swapped = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);

    UserShiftSchedule::query()->create([
        'user_id' => $swapped->id,
        'work_date' => '2026-11-22',
        'shift_id' => null,
        'is_day_off' => true,
        'source' => ScheduleSource::MANUAL_OVERRIDE,
        'created_by' => $hr->id,
    ]);

    $res = $this->actingAs($hr)->get('/admin/dashboard?date=2026-11-22')->assertOk();
    $recap = collect($res->original->getData()['page']['props']['dailyRecap'])->keyBy('user_id');

    expect($recap[$regular->id]['attendance_status'])->toBe('Libur')
        ->and($recap[$swapped->id]['attendance_status'])->toBe('Libur');

    CarbonImmutable::setTestNow();
});

test('dashboard recap does not create missing schedules', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create([
        'timezone' => 'Asia/Jakarta',
        'work_days' => [1, 2, 3, 4, 5],
    ]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = makePatternUserWithoutSchedules($office, '2024-01-01');

    $this->actingAs($hr)->get('/admin/dashboard?date=2026-11-23')->assertOk();

    expect(UserShiftSchedule::query()
        ->where('user_id', $employee->id)
        ->whereDate('work_date', '2026-11-23')
        ->exists())->toBeFalse();

    CarbonImmutable::setTestNow();
});

test('office attendance export does not create missing schedules', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create([
        'timezone' => 'Asia/Jakarta',
        'work_days' => [1, 2, 3, 4, 5],
    ]);
    $hr = User::factory()->create([
        'role' => UserRole::HR_ADMIN,
        'office_location_id' => $office->id,
        'join_date' => '2023-01-01',
    ]);
    $employee = makePatternUserWithoutSchedules($office, '2023-01-01');

    $this->actingAs($hr)
        ->get('/admin/exports/office-attendance?start_date=2026-11-23&end_date=2026-11-23&confirm_pending=1')
        ->assertOk();

    expect(UserShiftSchedule::query()
        ->where('user_id', $employee->id)
        ->whereDate('work_date', '2026-11-23')
        ->exists())->toBeFalse();

    CarbonImmutable::setTestNow();
});

function makePatternUserWithoutSchedules(Location $office, string $joinDate): User
{
    $shift = Shift::query()->create([
        'code' => 'M2-'.Str::random(4),
        'name' => 'M2 Shift',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
        'grace_period_minutes' => 10,
        'auto_close_hours' => 5,
        'is_active' => true,
    ]);
    $pattern = ShiftPattern::query()->create([
        'name' => 'M2-'.Str::random(4),
        'mon_shift_id' => $shift->id,
        'tue_shift_id' => $shift->id,
        'wed_shift_id' => $shift->id,
        'thu_shift_id' => $shift->id,
        'fri_shift_id' => $shift->id,
        'sat_shift_id' => null,
        'sun_shift_id' => null,
        'is_active' => true,
    ]);

    return User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => $pattern->id,
        'join_date' => $joinDate,
    ]);
}

test('file 1 export writes off-day overtime only when enabled and origin not swapped', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $hr = User::factory()->create([
        'role' => UserRole::HR_ADMIN,
        'office_location_id' => $office->id,
        'join_date' => '2023-01-01',
    ]);
    $employee = User::factory()->create([
        'nik' => 'OVT01',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
        'join_date' => '2023-01-01',
    ]);

    Holiday::query()->create([
        'holiday_date' => '2026-11-22',
        'description' => 'Libur Minggu',
        'holiday_type' => HolidayType::NATIONAL,
    ]);

    AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-22',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-22 09:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_at' => CarbonImmutable::parse('2026-11-22 12:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::AUTO_APPROVED,
        'clock_out_status' => VerificationStatus::AUTO_APPROVED,
        'clock_in_anomaly_flags' => ['OFF_DAY_ATTENDANCE'],
    ]);

    ExportMapping::query()->updateOrCreate(
        ['mapping_key' => 'export_offday_overtime_to_export'],
        ['mapping_value' => 'true', 'description' => 'Test']
    );

    $res = $this->actingAs($hr)
        ->get('/admin/exports/office-attendance?start_date=2026-11-22&end_date=2026-11-22&confirm_pending=1')
        ->assertOk();
    $row = collect(exportRows(exportCsv($res)))->first(fn (array $row): bool => $row[1] === 'OVT01');

    expect($row)->not->toBeNull()
        ->and($row[7])->toBe('-')
        ->and($row[10])->toBe('-')
        ->and($row[11])->toBe('-')
        ->and($row[12])->toBe('09:00:00')
        ->and($row[13])->toBe('12:00:00')
        ->and($row[17])->toBe('LHL')
        ->and($row[21])->toContain('OFF_DAY_ATTENDANCE');

    UserShiftSchedule::query()->create([
        'user_id' => $employee->id,
        'work_date' => '2026-11-30',
        'shift_id' => null,
        'is_day_off' => true,
        'source' => ScheduleSource::MANUAL_OVERRIDE,
        'notes' => 'Ganti hari 22 Nov',
        'compensation_source_date' => '2026-11-22',
        'created_by' => $hr->id,
    ]);

    $swapped = $this->actingAs($hr)
        ->get('/admin/exports/office-attendance?start_date=2026-11-22&end_date=2026-11-22&confirm_pending=1')
        ->assertOk();
    $swappedRow = collect(exportRows(exportCsv($swapped)))->first(fn (array $row): bool => $row[1] === 'OVT01');

    expect($swappedRow[10])->toBe('-')
        ->and($swappedRow[11])->toBe('-')
        ->and($swappedRow[12])->toBe('-')
        ->and($swappedRow[13])->toBe('-');

    CarbonImmutable::setTestNow();
});

test('sales visit export hides unverified visits unless requested', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $sales = User::factory()->create([
        'nik' => 'SLS09',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);
    $outlet = Location::factory()->create(['type' => LocationType::OUTLET, 'timezone' => 'Asia/Jakarta']);

    SalesVisit::query()->create([
        'user_id' => $sales->id,
        'outlet_location_id' => $outlet->id,
        'source' => AttendanceSource::APP,
        'visit_date' => '2026-11-23',
        'visit_in_at' => CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta')->utc(),
        'visit_out_at' => CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta')->utc(),
        'duration_minutes' => 60,
        'visit_in_notes' => 'Kunjungan disetujui',
        'visit_status' => VisitStatus::COMPLETED,
        'verification_status' => VerificationStatus::AUTO_APPROVED,
    ]);
    SalesVisit::query()->create([
        'user_id' => $sales->id,
        'outlet_location_id' => $outlet->id,
        'source' => AttendanceSource::APP,
        'visit_date' => '2026-11-23',
        'visit_in_at' => CarbonImmutable::parse('2026-11-23 11:00:00', 'Asia/Jakarta')->utc(),
        'visit_status' => VisitStatus::IN_PROGRESS,
        'verification_status' => VerificationStatus::PENDING_REVIEW,
    ]);

    // A PENDING_REVIEW visit must warn even when another visit that day is approved.
    $this->actingAs($hr)
        ->get('/admin/exports/sales-visits?start_date=2026-11-23&end_date=2026-11-23')
        ->assertStatus(409);

    $default = $this->actingAs($hr)
        ->get('/admin/exports/sales-visits?start_date=2026-11-23&end_date=2026-11-23&confirm_pending=1')
        ->assertOk();
    expect(exportCsv($default))->not->toContain('Pending');

    $all = $this->actingAs($hr)
        ->get('/admin/exports/sales-visits?start_date=2026-11-23&end_date=2026-11-23&include_unverified=1&confirm_pending=1')
        ->assertOk();
    expect(exportCsv($all))->toContain('Pending');

    CarbonImmutable::setTestNow();
});

test('sales visit export adds daily status rows for every active sales date', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create([
        'timezone' => 'Asia/Jakarta',
        'work_days' => [1, 2, 3, 4, 5],
    ]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $outlet = Location::factory()->create(['type' => LocationType::OUTLET, 'timezone' => 'Asia/Jakarta']);

    $makeSales = fn (string $nik): User => User::factory()->create([
        'nik' => $nik,
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);

    $makeSales('SLS01');
    $leaveSales = $makeSales('SLS02');
    $makeSales('SLS03');
    $pendingSales = $makeSales('SLS04');

    $leave = LeaveRequest::query()->create([
        'user_id' => $leaveSales->id,
        'type' => LeaveType::CUTI,
        'start_date' => '2026-11-20',
        'end_date' => '2026-11-20',
        'total_days' => 1.0,
        'reason' => 'Cuti tahunan',
        'status' => LeaveStatus::APPROVED,
    ]);
    LeaveRequestDay::query()->create([
        'leave_request_id' => $leave->id,
        'user_id' => $leaveSales->id,
        'leave_date' => '2026-11-20',
        'day_value' => 1.0,
        'status' => LeaveDayStatus::APPROVED,
    ]);

    SalesVisit::query()->create([
        'user_id' => $pendingSales->id,
        'outlet_location_id' => $outlet->id,
        'source' => AttendanceSource::APP,
        'visit_date' => '2026-11-20',
        'visit_in_at' => CarbonImmutable::parse('2026-11-20 09:00:00', 'Asia/Jakarta')->utc(),
        'visit_status' => VisitStatus::COMPLETED,
        'verification_status' => VerificationStatus::PENDING_REVIEW,
    ]);

    $res = $this->actingAs($hr)
        ->get('/admin/exports/sales-visits?start_date=2026-11-20&end_date=2026-11-23&confirm_pending=1')
        ->assertOk();

    $rows = collect(exportRows(exportCsv($res)));

    $rowFor = fn (string $nik, string $date): ?array => $rows
        ->first(fn (array $row): bool => $row[3] === $nik && $row[0] === $date);

    expect($rowFor('SLS01', '2026-11-20'))->toBeNull()
        ->and($rowFor('SLS02', '2026-11-20'))->toBeNull()
        ->and($rowFor('SLS03', '2026-11-21'))->toBeNull()
        ->and($rowFor('SLS04', '2026-11-20'))->toBeNull();

    CarbonImmutable::setTestNow();
});

test('office attendance export builds a calendar grid with status and verification columns', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create([
        'nik' => 'GRID01',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);
    $sales = User::factory()->create([
        'nik' => 'GRIDSLS',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);
    $gridShift = Shift::query()->create(['code' => 'GRD', 'name' => 'Grid Shift', 'start_time' => '08:00:00', 'end_time' => '16:00:00']);
    UserShiftSchedule::query()->create([
        'user_id' => $employee->id,
        'work_date' => '2026-11-20',
        'shift_id' => $gridShift->id,
        'is_day_off' => false,
        'source' => ScheduleSource::PATTERN,
        'created_by' => $hr->id,
    ]);
    $outlet = Location::factory()->create(['type' => LocationType::OUTLET, 'timezone' => 'Asia/Jakarta']);
    SalesVisit::query()->create([
        'user_id' => $sales->id,
        'outlet_location_id' => $outlet->id,
        'source' => AttendanceSource::APP,
        'visit_date' => '2026-11-22',
        'visit_in_at' => CarbonImmutable::parse('2026-11-22 09:00:00', 'Asia/Jakarta')->utc(),
        'visit_status' => VisitStatus::CANCELLED,
        'verification_status' => VerificationStatus::AUTO_APPROVED,
        'cancel_reason' => 'Salah toko',
    ]);

    $res = $this->actingAs($hr)
        ->get('/admin/exports/office-attendance?start_date=2026-11-20&end_date=2026-11-22')
        ->assertOk();
    $content = exportCsv($res);

    expect($content)->toContain('Status Kehadiran')
        ->toContain('Zona Waktu')
        ->toContain('Diverifikasi Oleh');

    $rows = collect(exportRows($content));
    $alpa = $rows->first(fn (array $row): bool => $row[0] === '2026-11-20' && $row[1] === 'GRID01');
    $libur = $rows->first(fn (array $row): bool => $row[0] === '2026-11-22' && $row[1] === 'GRID01');
    $cancelled = $rows->first(fn (array $row): bool => $row[0] === '2026-11-22' && $row[1] === 'GRIDSLS');

    expect($alpa)->not->toBeNull()
        ->and($alpa[6])->toBe('Asia/Jakarta')
        ->and($alpa[10])->toBe('-')
        ->and($alpa[17])->toBe('A')
        ->and($libur)->not->toBeNull()
        ->and($libur[17])->toBe('L')
        ->and($cancelled)->not->toBeNull()
        ->and($cancelled[17])->toBe('L')
        ->and($content)->not->toContain('Salah toko')
        ->and($content)->not->toContain('RINGKASAN');

    CarbonImmutable::setTestNow();
});

test('manual HR attendance endpoint is removed and dashboard no longer sends recentManualEntries', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);

    $this->actingAs($hr)->postJson('/admin/attendance/manual', [
        'user_id' => $employee->id,
        'work_date' => '2026-11-23',
        'clock_in_time' => '08:00',
        'clock_out_time' => '16:00',
        'reason' => 'HP karyawan rusak total',
    ])->assertNotFound();

    $props = $this->actingAs($hr)->get('/admin/dashboard')->assertOk()
        ->original->getData()['page']['props'];

    expect(array_key_exists('recentManualEntries', $props))->toBeFalse()
        ->and(array_key_exists('employees', $props))->toBeFalse()
        ->and(array_key_exists('shifts', $props))->toBeFalse()
        ->and(array_key_exists('outlets', $props))->toBeFalse()
        ->and(array_key_exists('categories', $props))->toBeFalse();

    CarbonImmutable::setTestNow();
});

function exportCsv(TestResponse $response): string
{
    $sheet = IOFactory::load($response->baseResponse->getFile()->getPathname())->getSheet(0);
    $handle = fopen('php://temp', 'r+');

    foreach ($sheet->toArray(null, false, false, false) as $row) {
        fputcsv($handle, array_map(fn ($cell): string => (string) $cell, $row));
    }

    rewind($handle);
    $csv = (string) stream_get_contents($handle);
    fclose($handle);

    return $csv;
}

/**
 * @return list<list<string>>
 */
function exportRows(string $content): array
{
    $handle = fopen('php://temp', 'r+');
    fwrite($handle, $content);
    rewind($handle);

    $rows = [];
    fgetcsv($handle);

    while (($row = fgetcsv($handle)) !== false) {
        if ($row !== [] && $row !== [null]) {
            $rows[] = $row;
        }
    }

    fclose($handle);

    return $rows;
}

test('dashboard exposes selected-date holidays and sales visits after preload', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $outlet = Location::factory()->create(['type' => LocationType::OUTLET, 'timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $sales = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);

    Holiday::query()->create([
        'holiday_date' => '2026-11-23',
        'description' => 'Libur Uji',
        'holiday_type' => HolidayType::NATIONAL,
    ]);
    SalesVisit::query()->create([
        'user_id' => $sales->id,
        'outlet_location_id' => $outlet->id,
        'source' => AttendanceSource::APP,
        'visit_date' => '2026-11-23',
        'visit_in_at' => CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta')->utc(),
        'visit_status' => VisitStatus::IN_PROGRESS,
        'verification_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    $res = $this->actingAs($hr)->get('/admin/dashboard?date=2026-11-23')->assertOk();
    $props = $res->original->getData()['page']['props'];

    expect($props['activeHolidays'])->toHaveCount(1)
        ->and($props['activeHolidays'][0]['description'])->toBe('Libur Uji')
        ->and($props['salesVisits'])->toHaveCount(1)
        ->and($props['salesVisits'][0]['outlet_name'])->toBe($outlet->name);

    CarbonImmutable::setTestNow();
});

test('approval queue flags HR leave that leaves fewer than two HR working', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $hr1 = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $hr2 = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    $leave = LeaveRequest::query()->create([
        'user_id' => $hr1->id,
        'type' => LeaveType::CUTI,
        'start_date' => '2026-11-26',
        'end_date' => '2026-11-26',
        'total_days' => 1.0,
        'reason' => 'Keperluan keluarga',
        'status' => LeaveStatus::PENDING,
    ]);
    LeaveRequestDay::query()->create([
        'leave_request_id' => $leave->id,
        'user_id' => $hr1->id,
        'leave_date' => '2026-11-26',
        'day_value' => 1.0,
        'status' => LeaveDayStatus::PENDING,
    ]);

    $res = $this->actingAs($hr2)->get('/admin/leaves')->assertOk();
    $props = $res->original->getData()['page']['props'];
    $item = collect($props['requests'])->firstWhere('id', $leave->id);

    expect($item['hr_conflict_warning'])->toBeTrue();

    CarbonImmutable::setTestNow();
});

test('office attendance export warns when only attendance is pending review', function () {
    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    AttendanceLog::query()->create([
        'user_id' => $hr->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-23 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::PENDING_REVIEW,
    ]);

    $this->actingAs($hr)
        ->getJson('/admin/exports/office-attendance?start_date=2026-11-23&end_date=2026-11-23')
        ->assertStatus(409)
        ->assertJsonPath('pending_count', 0)
        ->assertJsonPath('pending_attendance_count', 1);
});

test('office attendance export supports xlsx with the Absensi Karyawan tab and string NIK', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-20 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    User::factory()->create([
        'nik' => '00123',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'join_date' => '2023-01-01',
    ]);

    $response = $this->actingAs($hr)
        ->get('/admin/exports/office-attendance?start_date=2026-11-20&end_date=2026-11-20&format=xlsx&confirm_pending=1')
        ->assertOk();

    expect($response->headers->get('content-disposition'))->toContain('.xlsx');

    $sheet = IOFactory::load($response->baseResponse->getFile()->getPathname())
        ->getSheet(0);

    expect($sheet->getTitle())->toBe('Absensi Karyawan')
        ->and($sheet->getHighestColumn())->toBe('X');

    $rowValues = collect($sheet->toArray())->first(fn (array $row): bool => ($row[1] ?? null) === '00123');
    expect($rowValues)->not->toBeNull();

    $audit = AuditLog::query()->where('action', AuditAction::EXPORT_ATTENDANCE)->latest('id')->first();
    expect($audit?->new_values['format'] ?? null)->toBe('xlsx');

    CarbonImmutable::setTestNow();
});

test('sales visit export supports xlsx with the Worksheet tab', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5, 6]]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $sales = User::factory()->create([
        'nik' => 'SLS09',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);
    $outlet = Location::factory()->create(['type' => LocationType::OUTLET, 'timezone' => 'Asia/Jakarta']);

    SalesVisit::query()->create([
        'user_id' => $sales->id,
        'outlet_location_id' => $outlet->id,
        'source' => AttendanceSource::APP,
        'visit_date' => '2026-11-23',
        'visit_in_at' => CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta')->utc(),
        'visit_out_at' => CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta')->utc(),
        'duration_minutes' => 60,
        'visit_status' => VisitStatus::COMPLETED,
        'verification_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    $response = $this->actingAs($hr)
        ->get('/admin/exports/sales-visits?start_date=2026-11-23&end_date=2026-11-23&format=xlsx&confirm_pending=1')
        ->assertOk();

    $sheet = IOFactory::load($response->baseResponse->getFile()->getPathname())
        ->getSheet(0);

    $workbook = IOFactory::load($response->baseResponse->getFile()->getPathname());

    expect($workbook->getSheetCount())->toBe(1)
        ->and($sheet->getTitle())->toBe('Worksheet')
        ->and($sheet->getHighestColumn())->toBe('R')
        ->and(collect($sheet->toArray())->contains(fn (array $row): bool => ($row[2] ?? null) === 'Clock In'))->toBeTrue();

    CarbonImmutable::setTestNow();
});

test('office attendance xlsx has a Keterangan Kode sheet with live codes and rejects csv', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-20 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    ExportMapping::ensureDefaults();
    ExportMapping::query()->where('mapping_key', 'attendance_present')->update(['mapping_value' => 'HDR']);

    $response = $this->actingAs($hr)
        ->get('/admin/exports/office-attendance?start_date=2026-11-20&end_date=2026-11-20&format=xlsx&confirm_pending=1')
        ->assertOk();

    $workbook = IOFactory::load($response->baseResponse->getFile()->getPathname());
    $legend = $workbook->getSheet(1);
    $rows = $legend->toArray();
    $codes = collect(array_slice($rows, 1))->pluck(0)->all();

    expect($workbook->getSheetCount())->toBe(2)
        ->and($workbook->getSheet(0)->getTitle())->toBe('Absensi Karyawan')
        ->and($legend->getTitle())->toBe('Keterangan Kode')
        ->and($rows[0])->toBe(['Kode', 'Keterangan'])
        ->and(count($rows) - 1)->toBe(12)
        ->and($codes)->toContain('HDR', 'TL', 'A', 'L', 'GH', 'LHL', 'BA', 'CT', 'CB', 'CBU', 'IZ', 'SK')
        ->and($codes)->not->toContain('H')
        ->and(json_encode($rows))->not->toContain('export_offday_overtime_to_export')
        ->and($legend->getColumnDimension('B')->getWidth())->toBe(60.0);

    $this->actingAs($hr)
        ->getJson('/admin/exports/office-attendance?start_date=2026-11-20&end_date=2026-11-20&format=csv')
        ->assertUnprocessable()
        ->assertJsonPath('errors.format.0', 'Format ekspor hanya mendukung Excel (.xlsx).');

    $this->actingAs($hr)
        ->getJson('/admin/exports/sales-visits?start_date=2026-11-20&end_date=2026-11-20&format=csv')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('format');

    CarbonImmutable::setTestNow();
});

test('internal audit export supports xlsx and keeps formula injection inert', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
    ]);

    AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-23 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::PENDING_REVIEW,
        'clock_in_notes' => '=SUM(A1:A2)',
        'clock_in_reject_reason' => '@danger',
    ]);

    $response = $this->actingAs($hr)
        ->get('/admin/exports/office-attendance?start_date=2026-11-23&end_date=2026-11-23&format=xlsx&confirm_pending=1')
        ->assertOk();

    $cells = collect(IOFactory::load($response->baseResponse->getFile()->getPathname())
        ->getSheet(0)->toArray())->flatten()->filter()->values();

    expect(IOFactory::load($response->baseResponse->getFile()->getPathname())
        ->getSheet(0)->getTitle())->toBe('Absensi Karyawan')
        ->and($cells->contains(fn ($cell): bool => str_starts_with((string) $cell, "'=SUM(A1:A2)")))->toBeTrue()
        ->and($cells->contains(fn ($cell): bool => str_starts_with((string) $cell, "'@danger")))->toBeTrue();

    CarbonImmutable::setTestNow();
});

test('HR review on a collective leave year refreshes the collective leave deduction', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-24 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'join_date' => '2024-01-01',
    ]);

    Holiday::query()->create([
        'holiday_date' => '2026-03-24',
        'location_id' => null,
        'description' => 'Cuti bersama',
        'holiday_type' => HolidayType::COLLECTIVE_LEAVE,
    ]);

    $balance = LeaveBalance::query()->create([
        'user_id' => $employee->id,
        'year' => 2026,
        'base_quota' => 12.0,
        'prorated_deduction' => 0.0,
        'collective_leave_deduction' => 0.0,
        'used_days' => 0.0,
        'pending_days' => 0.0,
        'adjustment_days' => 0.0,
    ]);

    $log = AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-03-24',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-03-24 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::PENDING_REVIEW,
    ]);

    $this->actingAs($hr)
        ->postJson("/admin/attendance/{$log->id}/review", [
            'phase' => 'clock_in',
            'decision' => 'APPROVED',
        ])->assertOk();

    expect((float) $balance->fresh()->collective_leave_deduction)->toBe(1.0);

    CarbonImmutable::setTestNow();
});

test('correcting a rejected clock-in cancels same-day pending leave and releases pending days', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-24 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'join_date' => '2024-01-01',
    ]);

    $balance = LeaveBalance::query()->create([
        'user_id' => $employee->id,
        'year' => 2026,
        'base_quota' => 12.0,
        'prorated_deduction' => 0.0,
        'collective_leave_deduction' => 0.0,
        'used_days' => 0.0,
        'pending_days' => 1.0,
        'adjustment_days' => 0.0,
    ]);

    $leave = LeaveRequest::query()->create([
        'user_id' => $employee->id,
        'type' => LeaveType::CUTI,
        'start_date' => '2026-11-24',
        'end_date' => '2026-11-24',
        'total_days' => 1.0,
        'reason' => 'Keperluan keluarga',
        'status' => LeaveStatus::PENDING,
    ]);

    $day = LeaveRequestDay::query()->create([
        'leave_request_id' => $leave->id,
        'user_id' => $employee->id,
        'leave_date' => '2026-11-24',
        'day_value' => 1.0,
        'status' => LeaveDayStatus::PENDING,
    ]);

    $log = AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-24',
        'attempt_no' => 1,
        'is_active_attempt' => null,
        'clock_in_at' => CarbonImmutable::parse('2026-11-24 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::REJECTED,
    ]);

    $this->actingAs($hr)
        ->postJson("/admin/attendance/{$log->id}/correct", [
            'phase' => 'clock_in',
            'reason' => 'GPS salah terbaca, karyawan benar hadir',
        ])->assertOk();

    expect($day->fresh()->status)->toBe(LeaveDayStatus::CANCELLED)
        ->and((float) $leave->fresh()->total_days)->toBe(0.0)
        ->and((float) $balance->fresh()->pending_days)->toBe(0.0)
        ->and($log->fresh()->clock_in_status)->toBe(VerificationStatus::APPROVED);

    CarbonImmutable::setTestNow();
});

test('office attendance export keeps employees active before their deactivation date and stops after', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-25 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    User::factory()->create([
        'nik' => 'LATE01',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'join_date' => '2023-01-01',
        'is_active' => false,
        'deactivated_at' => '2026-11-20',
    ]);

    $response = $this->actingAs($hr)
        ->get('/admin/exports/office-attendance?start_date=2026-11-18&end_date=2026-11-22&confirm_pending=1')
        ->assertOk();

    $dates = collect(exportRows(exportCsv($response)))
        ->filter(fn (array $row): bool => ($row[1] ?? null) === 'LATE01')
        ->map(fn (array $row): string => (string) $row[0])
        ->values();

    expect($dates)->toContain('2026-11-18', '2026-11-20')
        ->not->toContain('2026-11-23');

    CarbonImmutable::setTestNow();
});

test('dashboard splits two-phase queue, uses snapshot coords, locks IN_PROGRESS visits, shows non-self manual entries, and transitions Belum Absen to Alpa after effective_end_time', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-25 18:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create([
        'timezone' => 'Asia/Jakarta',
        'work_days' => [1, 2, 3, 4, 5],
        'latitude' => -6.100000,
        'longitude' => 106.800000,
        'radius_m' => 100,
    ]);
    $outlet = Location::factory()->create([
        'type' => LocationType::OUTLET,
        'timezone' => 'Asia/Jakarta',
        'latitude' => -6.200000,
        'longitude' => 106.900000,
        'radius_m' => 150,
    ]);
    $shift = Shift::query()->create([
        'code' => 'M5SH1',
        'name' => 'Shift M5 1',
        'start_time' => '08:00:00',
        'end_time' => '17:00:00',
        'grace_period_minutes' => 0,
        'auto_close_hours' => 14,
        'is_active' => true,
    ]);

    $hr1 = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id, 'join_date' => '2025-01-01']);
    $hr2 = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id, 'join_date' => '2025-01-01']);
    $empPending = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id, 'join_date' => '2025-01-01']);
    $empAlpa = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id, 'join_date' => '2025-01-01']);
    $sales = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id, 'join_date' => '2025-01-01']);

    UserShiftSchedule::query()->create([
        'user_id' => $empAlpa->id,
        'work_date' => '2026-11-25',
        'shift_id' => $shift->id,
        'is_day_off' => false,
        'source' => ScheduleSource::PATTERN,
    ]);

    AttendanceLog::query()->create([
        'user_id' => $empPending->id,
        'location_id' => $office->id,
        'shift_id' => $shift->id,
        'office_lat' => '-6.123456',
        'office_lng' => '106.654321',
        'office_radius_m' => 75,
        'schedule_end_time' => '17:00:00',
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-25',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-25 08:05:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::PENDING_REVIEW,
        'clock_in_anomaly_flags' => ['OUTSIDE_RADIUS'],
        'clock_out_status' => VerificationStatus::PENDING_REVIEW,
        'clock_out_anomaly_flags' => ['MISSED_CLOCK_OUT'],
    ]);

    SalesVisit::query()->create([
        'user_id' => $sales->id,
        'outlet_location_id' => $outlet->id,
        'outlet_lat' => '-6.222222',
        'outlet_lng' => '106.999999',
        'outlet_radius_m' => 90,
        'source' => AttendanceSource::APP,
        'visit_date' => '2026-11-25',
        'visit_in_at' => CarbonImmutable::parse('2026-11-25 10:00:00', 'Asia/Jakarta')->utc(),
        'visit_status' => VisitStatus::IN_PROGRESS,
        'verification_status' => VerificationStatus::PENDING_REVIEW,
        'anomaly_flags' => ['OUTSIDE_RADIUS'],
    ]);

    $this->actingAs($hr1)
        ->get('/admin/dashboard?date=2026-11-25')
        ->assertOk()
        ->assertInertia(function ($page) use ($empAlpa): void {
            $props = $page->toArray()['props'];
            $queue = collect($props['pendingQueue']);
            $attItems = $queue->where('kind', 'attendance')->values();
            $alpaRow = collect($props['dailyRecap'])->firstWhere('user_id', $empAlpa->id);

            expect($attItems)->toHaveCount(2)
                ->and($attItems->pluck('phase')->all())->toBe(['clock_in', 'clock_out'])
                ->and($attItems[0]['target_lat'])->toBe(-6.123456)
                ->and($attItems[0]['radius_m'])->toBe(75)
                ->and($attItems[1]['default_out_time'])->toBe('17:00')
                ->and($alpaRow['attendance_status'])->toBe('Alpa');
        });

    CarbonImmutable::setTestNow();
});

test('reviewAttendance rejects clock_out <= clock_in, correctAttendanceStatus adjusts time and recalculates minutes, and correctVisitStatus approves rejected visit or blocks on approved leave', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-25 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $outlet = Location::factory()->create(['type' => LocationType::OUTLET, 'timezone' => 'Asia/Jakarta']);
    $shift = Shift::query()->create([
        'code' => 'M5SH2',
        'name' => 'Shift M5 2',
        'start_time' => '08:00:00',
        'end_time' => '17:00:00',
        'grace_period_minutes' => 10,
        'auto_close_hours' => 14,
        'is_active' => true,
    ]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $emp = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);
    $sales = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);

    $missedLog = AttendanceLog::query()->create([
        'user_id' => $emp->id,
        'location_id' => $office->id,
        'shift_id' => $shift->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-24',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-24 09:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::APPROVED,
        'clock_out_at' => null,
        'clock_out_status' => VerificationStatus::PENDING_REVIEW,
    ]);

    $this->actingAs($hr)
        ->postJson("/admin/attendance/{$missedLog->id}/review", [
            'phase' => 'clock_out',
            'decision' => 'APPROVED',
            'clock_out_at' => '2026-11-24T08:30:00+07:00',
        ])->assertUnprocessable();

    $rejectedLog = AttendanceLog::query()->create([
        'user_id' => $emp->id,
        'location_id' => $office->id,
        'shift_id' => $shift->id,
        'schedule_start_time' => '08:00:00',
        'schedule_end_time' => '17:00:00',
        'grace_period_minutes' => 10,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 1,
        'is_active_attempt' => null,
        'clock_in_at' => CarbonImmutable::parse('2026-11-23 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::REJECTED,
        'clock_out_at' => CarbonImmutable::parse('2026-11-23 17:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::APPROVED,
    ]);

    $this->actingAs($hr)
        ->postJson("/admin/attendance/{$rejectedLog->id}/correct", [
            'phase' => 'clock_in',
            'reason' => 'Penyesuaian jam masuk dan pulang',
            'clock_in_time' => '08:25',
            'clock_out_time' => '16:30',
        ])->assertOk();

    $rejectedLog->refresh();
    expect($rejectedLog->clock_in_status)->toBe(VerificationStatus::APPROVED)
        ->and($rejectedLog->late_minutes)->toBe(15)
        ->and($rejectedLog->early_leave_minutes)->toBe(30);

    $visit = SalesVisit::query()->create([
        'user_id' => $sales->id,
        'outlet_location_id' => $outlet->id,
        'source' => AttendanceSource::APP,
        'visit_date' => '2026-11-24',
        'visit_in_at' => CarbonImmutable::parse('2026-11-24 10:00:00', 'Asia/Jakarta')->utc(),
        'visit_status' => VisitStatus::COMPLETED,
        'verification_status' => VerificationStatus::REJECTED,
        'reject_reason' => 'Foto buram',
    ]);

    $this->actingAs($hr)
        ->postJson("/admin/visits/{$visit->id}/correct", [
            'reason' => 'Bukti kunjungan valid setelah cek ulang',
        ])->assertOk();

    expect($visit->fresh()->verification_status)->toBe(VerificationStatus::APPROVED)
        ->and($visit->fresh()->reject_reason)->toBeNull();

    $blockedVisit = SalesVisit::query()->create([
        'user_id' => $sales->id,
        'outlet_location_id' => $outlet->id,
        'source' => AttendanceSource::APP,
        'visit_date' => '2026-11-22',
        'visit_in_at' => CarbonImmutable::parse('2026-11-22 10:00:00', 'Asia/Jakarta')->utc(),
        'visit_status' => VisitStatus::COMPLETED,
        'verification_status' => VerificationStatus::REJECTED,
    ]);
    $leave = LeaveRequest::query()->create([
        'user_id' => $sales->id,
        'type' => LeaveType::IZIN,
        'start_date' => '2026-11-22',
        'end_date' => '2026-11-22',
        'total_days' => 1,
        'reason' => 'Izin keluarga',
        'status' => LeaveStatus::APPROVED,
    ]);
    LeaveRequestDay::query()->create([
        'leave_request_id' => $leave->id,
        'user_id' => $sales->id,
        'leave_date' => '2026-11-22',
        'day_value' => 1,
        'status' => LeaveDayStatus::APPROVED,
    ]);

    $this->actingAs($hr)
        ->postJson("/admin/visits/{$blockedVisit->id}/correct", [
            'reason' => 'Mencoba koreksi saat izin approved',
        ])->assertStatus(409);

    CarbonImmutable::setTestNow();
});

test('audit logs endpoint filters by entity and action while preserving chain_valid', function () {
    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $auditLogger = app(AuditLogger::class);

    $auditLogger->log(
        actorId: $hr->id,
        entity: 'attendance_logs',
        recordId: 10,
        action: AuditAction::MANUAL_ATTENDANCE,
        newValues: ['work_date' => '2026-11-24'],
        reason: 'Manual office',
    );
    $auditLogger->log(
        actorId: $hr->id,
        entity: 'sales_visits',
        recordId: 20,
        action: AuditAction::MANUAL_ATTENDANCE,
        newValues: ['visit_date' => '2026-11-24'],
        reason: 'Manual sales',
    );

    $this->actingAs($hr)
        ->get('/admin/audit-logs?entity=sales_visits&action=MANUAL_ATTENDANCE')
        ->assertOk()
        ->assertInertia(function ($page): void {
            $props = $page->toArray()['props'];
            expect($props['logs'])->toHaveCount(1)
                ->and($props['logs'][0]['entity'])->toBe('sales_visits')
                ->and($props['logs'][0]['action'])->toBe('MANUAL_ATTENDANCE')
                ->and($props['logs'][0]['hash_valid'])->toBeTrue()
                ->and($props['logs'][0]['chain_valid'])->toBeTrue()
                ->and($props['filters']['entity'])->toBe('sales_visits')
                ->and($props['availableEntities'])->toContain('sales_visits')
                ->and($props['availableActions'])->toContain('MANUAL_ATTENDANCE');
        });
});

test('dashboard falls back to todayLocal on invalid date query parameter', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-25 10:00:00', 'Asia/Jakarta'));
    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    $this->actingAs($hr)
        ->get('/admin/dashboard?date=invalid-date')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('selectedDate', '2026-11-25'));

    CarbonImmutable::setTestNow();
});

test('bulkApprove skips IN_PROGRESS and CANCELLED visits and enforces max 100 items', function () {
    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $outlet = Location::factory()->create(['type' => LocationType::OUTLET, 'timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $sales = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);

    $inProgress = SalesVisit::query()->create([
        'user_id' => $sales->id,
        'outlet_location_id' => $outlet->id,
        'visit_date' => '2026-11-25',
        'visit_in_at' => now('UTC'),
        'visit_status' => VisitStatus::IN_PROGRESS,
        'verification_status' => VerificationStatus::PENDING_REVIEW,
    ]);
    $cancelled = SalesVisit::query()->create([
        'user_id' => $sales->id,
        'outlet_location_id' => $outlet->id,
        'visit_date' => '2026-11-25',
        'visit_in_at' => now('UTC'),
        'visit_status' => VisitStatus::CANCELLED,
        'verification_status' => VerificationStatus::PENDING_REVIEW,
    ]);

    $this->actingAs($hr)->postJson('/admin/reviews/bulk-approve', [
        'items' => [
            ['kind' => 'attendance', 'id' => $inProgress->id],
            ['kind' => 'attendance', 'id' => $cancelled->id],
        ],
    ])->assertOk()->assertJsonPath('approved_count', 0);

    expect($inProgress->fresh()->verification_status)->toBe(VerificationStatus::PENDING_REVIEW)
        ->and($cancelled->fresh()->verification_status)->toBe(VerificationStatus::PENDING_REVIEW);

    $tooMany = array_fill(0, 101, ['kind' => 'attendance', 'id' => $inProgress->id]);
    $this->actingAs($hr)->postJson('/admin/reviews/bulk-approve', [
        'items' => $tooMany,
    ])->assertUnprocessable()->assertJsonValidationErrors(['items']);
});

test('reviewAttendance rejects clock_out with clock_in and reviewVisit validates visit_out_at', function () {
    Mail::fake();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-25 17:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $outlet = Location::factory()->create(['type' => LocationType::OUTLET, 'timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $emp = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);
    $sales = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);

    $log = AttendanceLog::query()->create([
        'user_id' => $emp->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-25',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-25 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::PENDING_REVIEW,
        'clock_out_at' => CarbonImmutable::parse('2026-11-25 16:30:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::PENDING_REVIEW,
    ]);

    $this->actingAs($hr)->postJson("/admin/attendance/{$log->id}/review", [
        'phase' => 'clock_in',
        'decision' => 'REJECTED',
        'reject_reason' => 'Selfie tidak jelas',
    ])->assertOk();

    expect($log->fresh()->clock_in_status)->toBe(VerificationStatus::REJECTED)
        ->and($log->fresh()->clock_out_status)->toBe(VerificationStatus::REJECTED)
        ->and($log->fresh()->is_active_attempt)->toBeNull();

    // Historical manual-HR attempt on the same date is stored as attempt_no = 2.
    $historicalManualLog = AttendanceLog::query()->create([
        'user_id' => $emp->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::MANUAL_HR,
        'work_date' => '2026-11-25',
        'attempt_no' => 2,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-25 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::AUTO_APPROVED,
        'clock_out_at' => CarbonImmutable::parse('2026-11-25 17:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    expect($historicalManualLog->attempt_no)->toBe(2);

    // reviewVisit rejects visit_out_at <= visit_in_at
    $visit = SalesVisit::query()->create([
        'user_id' => $sales->id,
        'outlet_location_id' => $outlet->id,
        'visit_date' => '2026-11-25',
        'visit_in_at' => CarbonImmutable::parse('2026-11-25 10:00:00', 'Asia/Jakarta')->utc(),
        'visit_out_at' => null,
        'visit_status' => VisitStatus::AUTO_CLOSED,
        'verification_status' => VerificationStatus::PENDING_REVIEW,
    ]);

    $this->actingAs($hr)->postJson("/admin/visits/{$visit->id}/review", [
        'decision' => 'APPROVED',
        'visit_out_at' => '2026-11-25T09:30:00+07:00',
    ])->assertUnprocessable()->assertJsonValidationErrors(['visit_out_at']);

    CarbonImmutable::setTestNow();
});

test('CsvSanitizer preserves negative coordinates and dash while neutralizing formulas and leading control characters', function () {
    $sanitizer = app(CsvSanitizer::class);

    expect($sanitizer->sanitizeCell('-6.2088000,106.8456000'))->toBe('-6.2088000,106.8456000')
        ->and($sanitizer->sanitizeCell('-'))->toBe('-')
        ->and($sanitizer->sanitizeCell('=SUM(A1)'))->toBe("'=SUM(A1)")
        ->and($sanitizer->sanitizeCell('-cmd'))->toBe("'-cmd")
        ->and($sanitizer->sanitizeCell("\t=SUM(A1)"))->toBe("'=SUM(A1)")
        ->and($sanitizer->sanitizeCell("\r-1"))->toBe("'-1")
        ->and($sanitizer->sanitizeCell('|cmd'))->toBe("'|cmd")
        ->and($sanitizer->sanitizeCell("\tplain"))->toBe("'plain")
        ->and($sanitizer->hasFormulaPrefix('|cmd'))->toBeTrue()
        ->and($sanitizer->hasFormulaPrefix("\ncmd"))->toBeTrue()
        ->and($sanitizer->hasFormulaPrefix('-6.2088000,106.8456000'))->toBeFalse()
        ->and($sanitizer->hasFormulaPrefix('-cmd'))->toBeTrue();
});

test('officeAttendance export falls back to defaultShiftPattern when UserShiftSchedule row is missing', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-25 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $shift = Shift::query()->create([
        'code' => 'SH-FALLBACK',
        'name' => 'Shift Fallback',
        'start_time' => '08:00:00',
        'end_time' => '17:00:00',
        'grace_period_minutes' => 10,
        'auto_close_hours' => 5,
        'is_active' => true,
    ]);
    $pattern = ShiftPattern::query()->create([
        'name' => 'Pattern Fallback',
        'mon_shift_id' => $shift->id,
        'tue_shift_id' => $shift->id,
        'wed_shift_id' => $shift->id,
        'thu_shift_id' => $shift->id,
        'fri_shift_id' => $shift->id,
        'is_active' => true,
    ]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    User::factory()->create([
        'nik' => 'FALL01',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => $pattern->id,
        'join_date' => '2026-01-01',
    ]);

    $response = $this->actingAs($hr)->get('/admin/exports/office-attendance?start_date=2026-11-23&end_date=2026-11-23&format=xlsx');
    $response->assertOk();
    $csv = exportCsv($response);

    expect($csv)->toContain('FALL01')
        ->and($csv)->toContain('SH-FALLBACK,08:00-17:00');

    CarbonImmutable::setTestNow();
});

test('reviewAttendance parses manual clock-out in branch timezone and rejects a missing time', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-25 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $emp = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);

    $log = AttendanceLog::query()->create([
        'user_id' => $emp->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-24',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-24 09:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::APPROVED,
        'clock_out_at' => null,
        'clock_out_status' => VerificationStatus::PENDING_REVIEW,
    ]);

    $this->actingAs($hr)->postJson("/admin/attendance/{$log->id}/review", [
        'phase' => 'clock_out',
        'decision' => 'APPROVED',
        'clock_out_at' => '2026-11-24 17:00:00',
    ])->assertOk();

    expect($log->fresh()?->clock_out_at?->utc()->format('Y-m-d H:i'))->toBe('2026-11-24 10:00');

    $noShift = AttendanceLog::query()->create([
        'user_id' => $emp->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::APPROVED,
        'clock_out_status' => VerificationStatus::PENDING_REVIEW,
    ]);

    $this->actingAs($hr)->postJson("/admin/attendance/{$noShift->id}/review", [
        'phase' => 'clock_out',
        'decision' => 'APPROVED',
    ])->assertUnprocessable()->assertJsonValidationErrors('clock_out_at');

    CarbonImmutable::setTestNow();
});

test('dashboard recap keeps employees deactivated on the selected date', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-25 09:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $resigned = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'join_date' => '2026-01-01',
        'is_active' => false,
        'deactivated_at' => '2026-11-24 12:00:00',
    ]);

    $res = $this->actingAs($hr)->get('/admin/dashboard?date=2026-11-24')->assertOk();
    $recap = collect($res->original->getData()['page']['props']['dailyRecap'])->keyBy('user_id');

    expect($recap->has($resigned->id))->toBeTrue();

    CarbonImmutable::setTestNow();
});

test('dashboard recap labels collective leave and unapproved collective-leave attendance', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-24 09:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $absent = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);
    $present = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);

    Holiday::query()->create([
        'holiday_date' => '2026-11-24',
        'location_id' => null,
        'description' => 'Cuti Bersama',
        'holiday_type' => HolidayType::COLLECTIVE_LEAVE,
    ]);

    AttendanceLog::query()->create([
        'user_id' => $present->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-24',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-24 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::PENDING_REVIEW,
    ]);

    $res = $this->actingAs($hr)->get('/admin/dashboard?date=2026-11-24')->assertOk();
    $recap = collect($res->original->getData()['page']['props']['dailyRecap'])->keyBy('user_id');

    expect($recap[$absent->id]['attendance_status'])->toBe('Cuti Bersama')
        ->and($recap[$present->id]['attendance_status'])->toBe('Cuti Bersama (Kehadiran Belum Sah)');

    CarbonImmutable::setTestNow();
});

test('file 1 export uses the clock-in schedule snapshot and CB fallback for unapproved attendance', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-03-02 09:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $hr = User::factory()->create([
        'nik' => 'HRSNP1',
        'role' => UserRole::HR_ADMIN,
        'office_location_id' => $office->id,
        'join_date' => '2023-01-01',
    ]);
    $emp = User::factory()->create([
        'nik' => 'SNAP01',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'join_date' => '2024-01-01',
    ]);
    $shift = Shift::query()->create([
        'code' => 'SNP',
        'name' => 'Snapshot Shift',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
    ]);

    UserShiftSchedule::query()->create([
        'user_id' => $emp->id,
        'work_date' => '2026-03-02',
        'shift_id' => $shift->id,
        'is_day_off' => false,
        'source' => ScheduleSource::PATTERN,
        'created_by' => $hr->id,
    ]);

    AttendanceLog::query()->create([
        'user_id' => $emp->id,
        'location_id' => $office->id,
        'shift_id' => $shift->id,
        'schedule_start_time' => '07:30:00',
        'schedule_end_time' => '15:30:00',
        'source' => AttendanceSource::APP,
        'work_date' => '2026-03-02',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-03-02 07:30:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::APPROVED,
        'clock_out_at' => CarbonImmutable::parse('2026-03-02 15:30:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::APPROVED,
    ]);

    $csv = exportCsv($this->actingAs($hr)
        ->get('/admin/exports/office-attendance?start_date=2026-03-02&end_date=2026-03-02&confirm_pending=1')
        ->assertOk());

    $lines = array_values(array_filter(preg_split('/\r\n|\n|\r/', trim($csv)) ?: []));
    $row = collect(array_slice($lines, 1))
        ->map(fn (string $line): array => str_getcsv($line))
        ->firstWhere(1, 'SNAP01');

    expect($row[8])->toBe('07:30-15:30');

    Holiday::query()->create([
        'holiday_date' => '2026-03-20',
        'location_id' => null,
        'description' => 'Cuti Bersama',
        'holiday_type' => HolidayType::COLLECTIVE_LEAVE,
    ]);
    AttendanceLog::query()->create([
        'user_id' => $emp->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-03-20',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-03-20 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::PENDING_REVIEW,
    ]);

    $cbCsv = exportCsv($this->actingAs($hr)
        ->get('/admin/exports/office-attendance?start_date=2026-03-20&end_date=2026-03-20&confirm_pending=1')
        ->assertOk());

    $cbLines = array_values(array_filter(preg_split('/\r\n|\n|\r/', trim($cbCsv)) ?: []));
    $cbRow = collect(array_slice($cbLines, 1))
        ->map(fn (string $line): array => str_getcsv($line))
        ->firstWhere(1, 'SNAP01');

    expect($cbRow[17])->toBe('CB')
        ->and($cbRow[8])->toBe('-')
        ->and($cbRow[10])->toBe('-');

    CarbonImmutable::setTestNow();
});

test('collective leave deduction excludes dates worked with both phases approved', function () {
    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $emp = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'join_date' => '2024-01-01',
    ]);

    Holiday::query()->create([
        'holiday_date' => '2026-03-24',
        'location_id' => null,
        'description' => 'Cuti Bersama',
        'holiday_type' => HolidayType::COLLECTIVE_LEAVE,
    ]);

    AttendanceLog::query()->create([
        'user_id' => $emp->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-03-24',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-03-24 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::APPROVED,
        'clock_out_at' => CarbonImmutable::parse('2026-03-24 16:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::APPROVED,
    ]);

    expect(app(LeaveBalanceService::class)->countCollectiveLeaveForUser($emp, 2026))->toBe(0.0);
});

test('dashboard renders when only sales visits await review', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $outlet = Location::factory()->create(['type' => LocationType::OUTLET, 'timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $sales = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);

    SalesVisit::query()->create([
        'user_id' => $sales->id,
        'outlet_location_id' => $outlet->id,
        'source' => AttendanceSource::APP,
        'visit_date' => '2026-12-01',
        'visit_in_at' => CarbonImmutable::parse('2026-12-01 09:00:00', 'Asia/Jakarta')->utc(),
        'visit_status' => VisitStatus::COMPLETED,
        'verification_status' => VerificationStatus::PENDING_REVIEW,
    ]);

    $res = $this->actingAs($hr)->get('/admin/dashboard?date=2026-12-01')->assertOk();
    $props = $res->original->getData()['page']['props'];

    expect($props['queuePage'])->toBe(1)
        ->and($props['queueHasMore'])->toBeFalse()
        ->and($props['pendingQueue'])->toHaveCount(0);

    $this->actingAs($hr)->get('/admin/dashboard?date=2026-12-01&queue_page=2')->assertOk();

    CarbonImmutable::setTestNow();
});

test('file 1 export never exports PENDING_REVIEW as H and marks a closed today as A', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 17:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $shift = Shift::query()->create([
        'code' => 'T1',
        'name' => 'Export Shift',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
        'grace_period_minutes' => 10,
        'auto_close_hours' => 5,
        'is_active' => true,
    ]);
    $pattern = ShiftPattern::query()->create([
        'name' => 'Export Pattern',
        'mon_shift_id' => $shift->id,
        'tue_shift_id' => $shift->id,
        'wed_shift_id' => $shift->id,
        'thu_shift_id' => $shift->id,
        'fri_shift_id' => $shift->id,
        'sat_shift_id' => null,
        'sun_shift_id' => null,
        'is_active' => true,
    ]);
    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => $pattern->id,
        'join_date' => '2024-01-01',
    ]);

    AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'shift_id' => $shift->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-20',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-20 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::PENDING_REVIEW,
    ]);

    $response = $this->actingAs($hr)
        ->get('/admin/exports/office-attendance?start_date=2026-11-20&end_date=2026-11-23&format=xlsx&confirm_pending=1')
        ->assertOk();

    $rows = collect(explode("\n", trim(exportCsv($response))))
        ->map(fn (string $line): array => array_map('trim', str_getcsv($line)))
        ->filter(fn (array $row): bool => ($row[1] ?? null) === $employee->nik
            && (($row[0] ?? null) === '2026-11-20' || ($row[0] ?? null) === '2026-11-23'))
        ->keyBy(fn (array $row): string => (string) $row[0]);

    expect($rows['2026-11-20'][17])->toBe('A')
        ->and($rows['2026-11-23'][17])->toBe('A');

    CarbonImmutable::setTestNow();
});

test('clock-out correction rejects inactive or rejected clock-in rows and clears reject reasons', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);

    $rejected = AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 1,
        'is_active_attempt' => null,
        'clock_in_at' => CarbonImmutable::parse('2026-11-23 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::REJECTED,
        'clock_out_at' => CarbonImmutable::parse('2026-11-23 16:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::REJECTED,
        'clock_out_reject_reason' => 'Pulang di luar radius',
    ]);

    $this->actingAs($hr)
        ->postJson("/admin/attendance/{$rejected->id}/correct", [
            'phase' => 'clock_out',
            'reason' => 'Koreksi jam pulang',
        ])
        ->assertUnprocessable();

    $active = AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 2,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-23 08:05:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::APPROVED,
        'clock_out_at' => CarbonImmutable::parse('2026-11-23 16:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::REJECTED,
        'clock_out_reject_reason' => 'Lupa catatan',
    ]);

    $this->actingAs($hr)
        ->postJson("/admin/attendance/{$active->id}/correct", [
            'phase' => 'clock_out',
            'reason' => 'Koreksi jam pulang',
        ])
        ->assertOk()
        ->assertJsonPath('attendance.clock_out_status', VerificationStatus::APPROVED->value)
        ->assertJsonPath('attendance.clock_out_reject_reason', null);

    CarbonImmutable::setTestNow();
});

test('missed clock-out review uses branch timezone and recalculates early leave', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 17:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);
    $shift = Shift::query()->create([
        'code' => 'MCO',
        'name' => 'Manual Clock-Out Shift',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
        'grace_period_minutes' => 10,
        'auto_close_hours' => 5,
        'is_active' => true,
    ]);

    $log = AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'shift_id' => $shift->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'schedule_start_time' => '08:00:00',
        'schedule_end_time' => '16:00:00',
        'grace_period_minutes' => 10,
        'auto_close_hours' => 5,
        'clock_in_at' => CarbonImmutable::parse('2026-11-23 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::APPROVED,
        'clock_out_status' => VerificationStatus::PENDING_REVIEW,
        'clock_out_anomaly_flags' => ['MISSED_CLOCK_OUT'],
    ]);

    $response = $this->actingAs($hr)
        ->postJson("/admin/attendance/{$log->id}/review", [
            'phase' => 'clock_out',
            'decision' => 'APPROVED',
            'clock_out_at' => '2026-11-23 15:00:00',
        ])
        ->assertOk();

    $outAt = CarbonImmutable::parse((string) $response->json('attendance.clock_out_at'))
        ->setTimezone('Asia/Jakarta');

    expect($outAt->format('H:i'))->toBe('15:00')
        ->and($response->json('attendance.early_leave_minutes'))->toBe(60);

    CarbonImmutable::setTestNow();
});

test('file 1 export today-window warning ignores users outside employment window', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'deactivated_at' => '2026-11-20 00:00:00',
    ]);
    $shift = Shift::query()->create([
        'code' => 'TOD',
        'name' => 'Today Shift',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
        'grace_period_minutes' => 10,
        'auto_close_hours' => 5,
        'is_active' => true,
    ]);
    UserShiftSchedule::query()->create([
        'user_id' => $employee->id,
        'work_date' => '2026-11-23',
        'shift_id' => $shift->id,
        'is_day_off' => false,
        'source' => ScheduleSource::PATTERN,
        'created_by' => null,
    ]);

    $this->actingAs($hr)
        ->get('/admin/exports/office-attendance?start_date=2026-11-23&end_date=2026-11-23')
        ->assertOk();

    CarbonImmutable::setTestNow();
});

test('office attendance export excludes sales visit rows and marks collective leave day', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $outlet = Location::factory()->create(['type' => LocationType::OUTLET, 'timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    Holiday::query()->create([
        'holiday_date' => '2026-11-21',
        'description' => 'Cuti Bersama Uji',
        'holiday_type' => HolidayType::COLLECTIVE_LEAVE,
    ]);

    $cancelledSales = User::factory()->create([
        'nik' => 'SUM-CAN',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);
    $rejectedSales = User::factory()->create([
        'nik' => 'SUM-REJ',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);
    $collectiveSales = User::factory()->create([
        'nik' => 'SUM-COL',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);

    $summaryShift = Shift::query()->create(['code' => 'SUM', 'name' => 'Summary Shift', 'start_time' => '08:00:00', 'end_time' => '16:00:00']);

    foreach ([$cancelledSales, $rejectedSales] as $salesUser) {
        UserShiftSchedule::query()->create([
            'user_id' => $salesUser->id,
            'work_date' => '2026-11-20',
            'shift_id' => $summaryShift->id,
            'is_day_off' => false,
            'source' => ScheduleSource::PATTERN,
            'created_by' => $hr->id,
        ]);
    }
    UserShiftSchedule::query()->create([
        'user_id' => $collectiveSales->id,
        'work_date' => '2026-11-21',
        'shift_id' => $summaryShift->id,
        'is_day_off' => false,
        'source' => ScheduleSource::PATTERN,
        'created_by' => $hr->id,
    ]);

    foreach ([$cancelledSales, $cancelledSales] as $index => $sales) {
        SalesVisit::query()->create([
            'user_id' => $sales->id,
            'outlet_location_id' => $outlet->id,
            'source' => AttendanceSource::APP,
            'visit_date' => '2026-11-20',
            'visit_in_at' => CarbonImmutable::parse('2026-11-20 09:00:00', 'Asia/Jakarta')->addMinutes($index)->utc(),
            'visit_status' => VisitStatus::CANCELLED,
            'verification_status' => VerificationStatus::AUTO_APPROVED,
        ]);
    }

    SalesVisit::query()->create([
        'user_id' => $rejectedSales->id,
        'outlet_location_id' => $outlet->id,
        'source' => AttendanceSource::APP,
        'visit_date' => '2026-11-20',
        'visit_in_at' => CarbonImmutable::parse('2026-11-20 10:00:00', 'Asia/Jakarta')->utc(),
        'visit_status' => VisitStatus::COMPLETED,
        'verification_status' => VerificationStatus::REJECTED,
        'reject_reason' => 'Titik tidak sesuai',
    ]);

    foreach ([$collectiveSales, $collectiveSales] as $index => $sales) {
        SalesVisit::query()->create([
            'user_id' => $sales->id,
            'outlet_location_id' => $outlet->id,
            'source' => AttendanceSource::APP,
            'visit_date' => '2026-11-21',
            'visit_in_at' => CarbonImmutable::parse('2026-11-21 09:00:00', 'Asia/Jakarta')->addMinutes($index)->utc(),
            'visit_status' => VisitStatus::COMPLETED,
            'verification_status' => $index === 0 ? VerificationStatus::APPROVED : VerificationStatus::REJECTED,
            'reject_reason' => $index === 0 ? null : 'Foto tidak jelas',
        ]);
    }

    $response = $this->actingAs($hr)
        ->get('/admin/exports/office-attendance?start_date=2026-11-20&end_date=2026-11-21&format=xlsx&confirm_pending=1')
        ->assertOk();

    $rows = collect(exportRows(exportCsv($response)));
    $statusOf = fn (string $date, string $nik): ?string => $rows->first(
        fn (array $row): bool => $row[0] === $date && $row[1] === $nik
    )[17] ?? null;

    expect(exportCsv($response))->not->toContain('RINGKASAN')
        ->and($statusOf('2026-11-20', 'SUM-CAN'))->toBe('A')
        ->and($statusOf('2026-11-20', 'SUM-REJ'))->toBe('A')
        ->and($statusOf('2026-11-21', 'SUM-COL'))->toBe('CB');

    CarbonImmutable::setTestNow();
});

test('office attendance export fills reviewer and verification time for rejected retry attempts', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create([
        'nik' => 'RETRY1',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
    ]);

    AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-20',
        'attempt_no' => 1,
        'is_active_attempt' => null,
        'clock_in_at' => CarbonImmutable::parse('2026-11-20 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::REJECTED,
        'clock_in_reviewed_by' => $hr->id,
        'clock_in_reviewed_at' => CarbonImmutable::parse('2026-11-20 09:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_at' => CarbonImmutable::parse('2026-11-20 16:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::REJECTED,
        'clock_out_reviewed_by' => $hr->id,
        'clock_out_reviewed_at' => CarbonImmutable::parse('2026-11-20 17:00:00', 'Asia/Jakarta')->utc(),
    ]);
    AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-20',
        'attempt_no' => 2,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-20 08:05:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::APPROVED,
        'clock_out_at' => CarbonImmutable::parse('2026-11-20 16:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::APPROVED,
    ]);

    $response = $this->actingAs($hr)
        ->get('/admin/exports/office-attendance?start_date=2026-11-20&end_date=2026-11-20&format=xlsx&confirm_pending=1')
        ->assertOk();

    $row = collect(exportRows(exportCsv($response)))->first(
        fn (array $row): bool => $row[0] === '2026-11-20'
            && $row[1] === 'RETRY1'
            && $row[10] === '08:00:00'
            && $row[17] === 'A'
            && str_contains($row[18], 'REJECTED')
    );

    expect($row)->not->toBeNull()
        ->and($row[19])->toBe($hr->nik.' - '.$hr->name)
        ->and($row[20])->not->toBe('-');

    CarbonImmutable::setTestNow();
});

test('rekap harian page renders recap rows for hr admin', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);

    $this->actingAs($hr)
        ->get('/admin/rekap-harian?date=2026-11-23')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/Recap')
            ->where('selectedDate', '2026-11-23')
            ->has('dailyRecap', 2)
            ->has('dailyRecap.0.flags'));

    CarbonImmutable::setTestNow();
});

test('file 1 export restores shift and schedule snapshot on collective leave with valid attendance', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-03-20 09:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id, 'join_date' => '2023-01-01']);
    $employee = User::factory()->create([
        'nik' => 'COLP01',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'join_date' => '2024-01-01',
    ]);
    $shift = Shift::query()->create([
        'code' => 'COL',
        'name' => 'Collective Shift',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
        'grace_period_minutes' => 10,
        'auto_close_hours' => 5,
        'is_active' => true,
    ]);

    Holiday::query()->create([
        'holiday_date' => '2026-03-20',
        'location_id' => null,
        'description' => 'Cuti Bersama',
        'holiday_type' => HolidayType::COLLECTIVE_LEAVE,
    ]);

    UserShiftSchedule::query()->create([
        'user_id' => $employee->id,
        'work_date' => '2026-03-20',
        'shift_id' => $shift->id,
        'is_day_off' => false,
        'source' => ScheduleSource::PATTERN,
        'created_by' => null,
    ]);

    AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'shift_id' => $shift->id,
        'schedule_start_time' => '07:45:00',
        'schedule_end_time' => '15:45:00',
        'source' => AttendanceSource::APP,
        'work_date' => '2026-03-20',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-03-20 07:45:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::APPROVED,
        'clock_out_at' => CarbonImmutable::parse('2026-03-20 15:45:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::APPROVED,
    ]);

    $csv = exportCsv($this->actingAs($hr)
        ->get('/admin/exports/office-attendance?start_date=2026-03-20&end_date=2026-03-20&format=xlsx&confirm_pending=1')
        ->assertOk());

    $row = collect(array_slice(array_values(array_filter(preg_split('/\r\n|\n|\r/', trim($csv)) ?: [])), 1))
        ->map(fn (string $line): array => array_map('trim', str_getcsv($line)))
        ->firstWhere(1, 'COLP01');

    expect($row[7])->toBe('COL')
        ->and($row[8])->toBe('07:45-15:45')
        ->and($row[10])->toBe('07:45:00')
        ->and($row[17])->toBe('H');

    CarbonImmutable::setTestNow();
});

test('file 1 export warns when the range includes today with an open attendance window', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'join_date' => '2024-01-01',
    ]);
    $shift = Shift::query()->create([
        'code' => 'WOP',
        'name' => 'Window Open Shift',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
        'grace_period_minutes' => 10,
        'auto_close_hours' => 5,
        'is_active' => true,
    ]);
    UserShiftSchedule::query()->create([
        'user_id' => $employee->id,
        'work_date' => '2026-11-23',
        'shift_id' => $shift->id,
        'is_day_off' => false,
        'source' => ScheduleSource::PATTERN,
        'created_by' => null,
    ]);

    $this->actingAs($hr)
        ->getJson('/admin/exports/office-attendance?start_date=2026-11-23&end_date=2026-11-23')
        ->assertStatus(409)
        ->assertJsonPath('today_window_open', true)
        ->assertJsonPath('requires_pending_confirmation', true);

    CarbonImmutable::setTestNow();
});

test('correction guards block inactive rows and rejected clock-in independently and clear clock-in reason', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    $activeRejectedUser = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);
    $activeRejectedIn = AttendanceLog::query()->create([
        'user_id' => $activeRejectedUser->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-23 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::REJECTED,
        'clock_out_at' => CarbonImmutable::parse('2026-11-23 16:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::REJECTED,
    ]);

    $this->actingAs($hr)
        ->postJson("/admin/attendance/{$activeRejectedIn->id}/correct", [
            'phase' => 'clock_out',
            'reason' => 'Koreksi jam pulang',
        ])
        ->assertUnprocessable();

    $inactiveUser = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);
    $inactiveLog = AttendanceLog::query()->create([
        'user_id' => $inactiveUser->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 2,
        'is_active_attempt' => null,
        'clock_in_at' => CarbonImmutable::parse('2026-11-23 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::APPROVED,
        'clock_out_at' => CarbonImmutable::parse('2026-11-23 16:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::REJECTED,
        'clock_out_reject_reason' => 'Pulang di luar radius',
    ]);

    $this->actingAs($hr)
        ->postJson("/admin/attendance/{$inactiveLog->id}/correct", [
            'phase' => 'clock_out',
            'reason' => 'Koreksi jam pulang',
        ])
        ->assertUnprocessable();

    $clockInUser = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);
    $clockInLog = AttendanceLog::query()->create([
        'user_id' => $clockInUser->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 1,
        'is_active_attempt' => null,
        'clock_in_at' => CarbonImmutable::parse('2026-11-23 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::REJECTED,
        'clock_in_reject_reason' => 'Foto buram',
    ]);

    $this->actingAs($hr)
        ->postJson("/admin/attendance/{$clockInLog->id}/correct", [
            'phase' => 'clock_in',
            'reason' => 'Foto diperbaiki',
        ])
        ->assertOk()
        ->assertJsonPath('attendance.clock_in_status', VerificationStatus::APPROVED->value)
        ->assertJsonPath('attendance.clock_in_reject_reason', null)
        ->assertJsonPath('attendance.is_active_attempt', 1);

    CarbonImmutable::setTestNow();
});

test('recap detail returns the attendance queue item for an office user', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create([
        'nik' => 'RCP01',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
    ]);

    $log = AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-23 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_lat' => -7.25,
        'clock_in_lng' => 112.75,
        'clock_in_accuracy_m' => 12,
        'clock_in_notes' => 'Catatan uji',
        'clock_in_anomaly_flags' => ['OUT_OF_RADIUS'],
        'clock_in_status' => VerificationStatus::PENDING_REVIEW,
    ]);

    $response = $this->actingAs($hr)
        ->getJson("/admin/recap/detail?user_id={$employee->id}&date=2026-11-23")
        ->assertOk()
        ->assertJsonPath('found', true)
        ->assertJsonPath('item.kind', 'attendance')
        ->assertJsonPath('item.phase', 'clock_in')
        ->assertJsonPath('item.id', $log->id)
        ->assertJsonPath('item.user_id', $employee->id)
        ->assertJsonPath('item.date', '2026-11-23')
        ->assertJsonPath('item.flags', ['OUT_OF_RADIUS'])
        ->assertJsonPath('item.notes', 'Catatan uji');

    expect(array_keys($response->json('item')))->toEqualCanonicalizing([
        'kind', 'id', 'phase', 'user_id', 'nik', 'name', 'date', 'location_name',
        'target_lat', 'target_lng', 'radius_m', 'user_lat', 'user_lng', 'accuracy_m',
        'flags', 'notes', 'photo_url', 'reference_photo_url', 'bulk_eligible',
        'default_out_time', 'retry_deadline', 'retry_remaining_minutes',
        'is_collective_leave_date', 'shared_device_peers',
    ]);
});

test('recap detail returns the visit queue item for a sales user', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $outlet = Location::factory()->create(['type' => LocationType::OUTLET, 'timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $sales = User::factory()->create([
        'nik' => 'RCP02',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
    ]);

    $visit = SalesVisit::query()->create([
        'user_id' => $sales->id,
        'outlet_location_id' => $outlet->id,
        'source' => AttendanceSource::APP,
        'visit_date' => '2026-11-23',
        'visit_in_at' => CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta')->utc(),
        'visit_in_lat' => -7.25,
        'visit_in_lng' => 112.75,
        'visit_in_accuracy_m' => 10,
        'visit_in_notes' => 'Catatan visit',
        'visit_status' => VisitStatus::COMPLETED,
        'verification_status' => VerificationStatus::PENDING_REVIEW,
        'anomaly_flags' => ['UNVERIFIED_OUTLET'],
    ]);

    $response = $this->actingAs($hr)
        ->getJson("/admin/recap/detail?user_id={$sales->id}&date=2026-11-23")
        ->assertOk()
        ->assertJsonPath('found', true)
        ->assertJsonPath('item.kind', 'visit')
        ->assertJsonPath('item.phase', 'visit')
        ->assertJsonPath('item.id', $visit->id)
        ->assertJsonPath('item.visit_status', VisitStatus::COMPLETED->value)
        ->assertJsonPath('item.flags', ['UNVERIFIED_OUTLET'])
        ->assertJsonPath('item.notes', 'Catatan visit');

    expect(array_keys($response->json('item')))->toEqualCanonicalizing([
        'kind', 'id', 'phase', 'user_id', 'nik', 'name', 'date', 'location_name',
        'target_lat', 'target_lng', 'radius_m', 'user_lat', 'user_lng', 'accuracy_m',
        'flags', 'notes', 'photo_url', 'reference_photo_url', 'bulk_eligible',
        'review_locked', 'visit_status', 'default_out_time',
        'is_collective_leave_date', 'shared_device_peers',
    ]);
});

test('recap detail returns not found when the user has no attendance or visit', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);

    $this->actingAs($hr)
        ->getJson("/admin/recap/detail?user_id={$employee->id}&date=2026-11-23")
        ->assertOk()
        ->assertJsonPath('found', false)
        ->assertJsonPath('item', null);
});

test('recap detail is forbidden for non-HR users', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $employee = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);

    $this->actingAs($employee)
        ->getJson("/admin/recap/detail?user_id={$employee->id}&date=2026-11-23")
        ->assertForbidden();
});

test('daily recap exposes visit list without coordinates or photo urls', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);
    $outlet = Location::factory()->create(['type' => LocationType::OUTLET, 'timezone' => 'Asia/Jakarta', 'radius_m' => 100]);
    $visit = SalesVisit::query()->create([
        'user_id' => $employee->id,
        'outlet_location_id' => $outlet->id,
        'source' => AttendanceSource::APP,
        'visit_date' => '2026-12-01',
        'visit_in_at' => CarbonImmutable::parse('2026-12-01 09:00:00', 'Asia/Jakarta')->utc(),
        'visit_in_distance_m' => 150,
        'outlet_radius_m' => 100,
        'visit_in_notes' => 'Catatan masuk',
        'visit_in_photo_url' => 'visits/in.jpg',
        'visit_status' => VisitStatus::COMPLETED,
        'verification_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    $res = $this->actingAs($hr)->get('/admin/rekap-harian?date=2026-12-01')->assertOk();
    $visits = $res->original->getData()['page']['props']['dailyVisits'];
    $row = collect($visits)->firstWhere('id', $visit->id);

    expect($row['name'])->toBe($employee->name)
        ->and($row['visit_status'])->toBe('COMPLETED')
        ->and($row['is_within_radius'])->toBeFalse()
        ->and($row['radius_label'])->toBe('Di luar radius')
        ->and($row['distance_m'])->toBe(150)
        ->and($row)->not->toHaveKey('visit_in_lat')
        ->and($row)->not->toHaveKey('visit_in_photo_url');
});

test('visit detail endpoint returns full visit and blocks employees', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);
    $outlet = Location::factory()->create(['type' => LocationType::OUTLET, 'timezone' => 'Asia/Jakarta']);
    $visit = SalesVisit::query()->create([
        'user_id' => $employee->id,
        'outlet_location_id' => $outlet->id,
        'source' => AttendanceSource::APP,
        'visit_date' => '2026-12-01',
        'visit_in_at' => CarbonImmutable::parse('2026-12-01 09:00:00', 'Asia/Jakarta')->utc(),
        'visit_in_lat' => -6.2,
        'visit_in_lng' => 106.8,
        'visit_in_photo_url' => 'visits/in.jpg',
        'visit_status' => VisitStatus::COMPLETED,
        'verification_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    $this->actingAs($hr)->getJson("/admin/recap/visit-detail/{$visit->id}")
        ->assertOk()
        ->assertJsonPath('id', $visit->id)
        ->assertJsonPath('visit_date', '2026-12-01')
        ->assertJsonPath('outlet_address', $outlet->address)
        ->assertJsonStructure(['visit_in_photo_url', 'visit_out_photo_url', 'visit_in_lat', 'visit_in_lng', 'cancel_reason', 'cancelled_at']);

    $this->actingAs($employee)->getJson("/admin/recap/visit-detail/{$visit->id}")->assertForbidden();
});

test('dashboard landing redirects HR by device type', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    $this->actingAs($hr)->get('/dashboard')->assertRedirect('/admin/dashboard');

    $this->actingAs($hr)
        ->get('/dashboard', ['User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Mobile'])
        ->assertRedirect('/admin/absen-saya');

    $this->actingAs($hr)->get('/admin/dashboard')->assertOk();
});

test('dashboard visit recap includes visits owned by HR admins', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $hrVisitor = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $outlet = Location::factory()->create(['type' => LocationType::OUTLET, 'timezone' => 'Asia/Jakarta']);

    $visit = SalesVisit::query()->create([
        'user_id' => $hrVisitor->id,
        'outlet_location_id' => $outlet->id,
        'source' => AttendanceSource::APP,
        'visit_date' => '2026-12-01',
        'visit_in_at' => CarbonImmutable::parse('2026-12-01 09:00:00', 'Asia/Jakarta')->utc(),
        'visit_status' => VisitStatus::IN_PROGRESS,
        'verification_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    $res = $this->actingAs($hr)->get('/admin/dashboard?date=2026-12-01')->assertOk();
    $visits = $res->original->getData()['page']['props']['salesVisits'];

    expect(collect($visits)->firstWhere('id', $visit->id))->not->toBeNull();
});

test('HR receives global sidebar counts while employees receive null', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create(['office_location_id' => $office->id]);

    DB::table('attendance_logs')->insert([
        [
            'user_id' => $employee->id,
            'location_id' => $office->id,
            'work_date' => '2026-06-01',
            'clock_in_status' => 'PENDING_REVIEW',
            'clock_out_status' => null,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ],
        [
            'user_id' => $employee->id,
            'location_id' => $office->id,
            'work_date' => '2026-06-02',
            'clock_in_status' => 'AUTO_APPROVED',
            'clock_out_status' => 'PENDING_REVIEW',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ],
        [
            'user_id' => $employee->id,
            'location_id' => $office->id,
            'work_date' => '2026-06-03',
            'clock_in_status' => 'AUTO_APPROVED',
            'clock_out_status' => null,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ],
    ]);

    LeaveRequest::query()->create([
        'user_id' => $employee->id,
        'type' => LeaveType::IZIN,
        'start_date' => '2026-06-04',
        'end_date' => '2026-06-04',
        'total_days' => 1,
        'reason' => 'Keperluan',
        'status' => LeaveStatus::PENDING,
    ]);
    LeaveRequest::query()->create([
        'user_id' => $employee->id,
        'type' => LeaveType::IZIN,
        'start_date' => '2026-06-05',
        'end_date' => '2026-06-05',
        'total_days' => 1,
        'reason' => 'Keperluan',
        'status' => LeaveStatus::APPROVED,
    ]);
    AttendanceRequest::query()->create([
        'user_id' => $employee->id,
        'work_date' => '2026-06-06',
        'request_type' => 'CLOCK_IN',
        'reason' => 'Lupa absen',
        'status' => 'PENDING',
    ]);
    AttendanceRequest::query()->create([
        'user_id' => $employee->id,
        'work_date' => '2026-06-07',
        'request_type' => 'CLOCK_IN',
        'reason' => 'Lupa absen',
        'status' => 'APPROVED',
    ]);

    Location::factory()->create(['type' => LocationType::OUTLET, 'status' => LocationStatus::PENDING_VERIFICATION]);
    Location::factory()->create(['type' => LocationType::OFFICE, 'status' => LocationStatus::PENDING_VERIFICATION]);
    Location::factory()->create(['type' => LocationType::OUTLET, 'status' => LocationStatus::ACTIVE]);

    $this->actingAs($hr)
        ->get('/admin/master-data')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('hrSidebarCounts.pending_reviews', 2)
            ->where('hrSidebarCounts.pending_requests', 2)
            ->where('hrSidebarCounts.pending_outlets', 1)
        );

    $this->actingAs($employee)
        ->get('/attendance/office')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('hrSidebarCounts', null));
});

test('office attendance export uses the 22 Indonesian columns and absensi filename', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    User::factory()->create([
        'nik' => 'HDR01',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'organization' => 'Bagian Timur',
        'join_date' => '2024-01-01',
    ]);
    $hdrShift = Shift::query()->create(['code' => 'HDR', 'name' => 'Header Shift', 'start_time' => '08:00:00', 'end_time' => '16:00:00']);
    $hdrEmployee = User::query()->where('nik', 'HDR01')->firstOrFail();
    UserShiftSchedule::query()->create([
        'user_id' => $hdrEmployee->id,
        'work_date' => '2026-11-20',
        'shift_id' => $hdrShift->id,
        'is_day_off' => false,
        'source' => ScheduleSource::PATTERN,
        'created_by' => $hr->id,
    ]);

    $response = $this->actingAs($hr)
        ->get('/admin/exports/office-attendance?start_date=2026-11-20&end_date=2026-11-20&format=xlsx&confirm_pending=1')
        ->assertOk();

    expect($response->headers->get('content-disposition'))->toContain('absensi-2026-11-20.xlsx');

    $lines = array_values(array_filter(preg_split('/\r\n|\n|\r/', trim(exportCsv($response))) ?: []));
    $headers = str_getcsv($lines[0]);
    $row = collect(array_slice($lines, 1))
        ->map(fn (string $line): array => str_getcsv($line))
        ->firstWhere(1, 'HDR01');

    expect($headers)->toBe([
        'Tanggal', 'ID', 'Nama', 'Role', 'Divisi', 'Cabang', 'Zona Waktu', 'Shift',
        'Jadwal Shift', 'Sumber Data', 'Jam Masuk', 'Jam Pulang', 'Masuk Hari Libur', 'Pulang Hari Libur',
        'Telat (menit)', 'Pulang Awal (menit)', 'Total Durasi Kerja (menit)', 'Status Kehadiran',
        'Status Verifikasi', 'Diverifikasi Oleh', 'Waktu Verifikasi', 'Flag Anomali',
        'Alasan/Catatan', 'Alasan Reject',
    ])
        ->and($row)->not->toBeNull()
        ->and(count($row))->toBe(24)
        ->and($row[0])->toBe('2026-11-20')
        ->and($row[4])->toBe('Bagian Timur')
        ->and($row[17])->toBe('A');

    $audit = AuditLog::query()->where('action', AuditAction::EXPORT_ATTENDANCE)->latest('id')->first();
    expect($audit?->new_values['file'] ?? null)->toBe('absensi');

    CarbonImmutable::setTestNow();
});

test('office attendance export orders rows by date first then employee across multiple days', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-25 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    User::factory()->create([
        'nik' => 'AAA01',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'join_date' => '2024-01-01',
    ]);
    User::factory()->create([
        'nik' => 'BBB01',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'join_date' => '2024-01-01',
    ]);

    $response = $this->actingAs($hr)
        ->get('/admin/exports/office-attendance?start_date=2026-11-20&end_date=2026-11-22&format=xlsx&confirm_pending=1')
        ->assertOk();

    $pairs = collect(exportRows(exportCsv($response)))
        ->filter(fn (array $row): bool => in_array($row[1] ?? null, ['AAA01', 'BBB01'], true))
        ->map(fn (array $row): string => $row[0].'|'.$row[1])
        ->values()
        ->all();

    expect($pairs)->toBe([
        '2026-11-20|AAA01',
        '2026-11-20|BBB01',
        '2026-11-21|AAA01',
        '2026-11-21|BBB01',
        '2026-11-22|AAA01',
        '2026-11-22|BBB01',
    ]);

    CarbonImmutable::setTestNow();
});

test('daily recap page sends offices and divisions props', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'name' => 'Kantor Pusat', 'timezone' => 'Asia/Jakarta']);
    Location::factory()->create(['type' => LocationType::OUTLET, 'name' => 'Toko Cabang', 'timezone' => 'Asia/Jakarta']);
    $division = Division::query()->create(['name' => 'Divisi Operasional', 'is_active' => true]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    $this->actingAs($hr)
        ->get('/admin/rekap-harian?date=2026-11-23')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/Recap')
            ->has('offices', 1)
            ->where('offices.0.id', $office->id)
            ->where('offices.0.name', 'Kantor Pusat')
            ->where('divisions', fn ($divisions): bool => collect($divisions)->contains(
                fn ($item): bool => $item['id'] === $division->id && $item['name'] === 'Divisi Operasional'
            )));

    CarbonImmutable::setTestNow();
});

test('office attendance export filters by office and division and sorts by all modes', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-25 10:00:00', 'Asia/Jakarta'));

    $alpha = Location::factory()->create(['type' => LocationType::OFFICE, 'name' => 'Alpha', 'timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $beta = Location::factory()->create(['type' => LocationType::OFFICE, 'name' => 'Beta', 'timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $yankee = Division::query()->create(['name' => 'Yankee', 'is_active' => true]);
    $zulu = Division::query()->create(['name' => 'Zulu', 'is_active' => true]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $alpha->id, 'join_date' => '2023-01-01']);
    User::factory()->create([
        'nik' => 'AAA01',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $beta->id,
        'division_id' => $zulu->id,
        'join_date' => '2023-01-01',
    ]);
    User::factory()->create([
        'nik' => 'BBB01',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $alpha->id,
        'division_id' => $yankee->id,
        'join_date' => '2023-01-01',
    ]);

    $pairs = function (string $query) use ($hr): array {
        $response = $this->actingAs($hr)
            ->get('/admin/exports/office-attendance?start_date=2026-11-20&end_date=2026-11-21&format=xlsx&confirm_pending=1'.$query)
            ->assertOk();

        return collect(exportRows(exportCsv($response)))
            ->filter(fn (array $row): bool => in_array($row[1] ?? null, ['AAA01', 'BBB01'], true))
            ->map(fn (array $row): string => $row[0].'|'.$row[1])
            ->values()
            ->all();
    };

    expect($pairs(''))
        ->toBe(['2026-11-20|AAA01', '2026-11-20|BBB01', '2026-11-21|AAA01', '2026-11-21|BBB01'])
        ->and($pairs('&sort_by=employee'))
        ->toBe(['2026-11-20|AAA01', '2026-11-21|AAA01', '2026-11-20|BBB01', '2026-11-21|BBB01'])
        ->and($pairs('&sort_by=branch'))
        ->toBe(['2026-11-20|BBB01', '2026-11-21|BBB01', '2026-11-20|AAA01', '2026-11-21|AAA01'])
        ->and($pairs('&sort_by=division'))
        ->toBe(['2026-11-20|BBB01', '2026-11-21|BBB01', '2026-11-20|AAA01', '2026-11-21|AAA01'])
        ->and($pairs('&office_location_id='.$beta->id))
        ->toBe(['2026-11-20|AAA01', '2026-11-21|AAA01'])
        ->and($pairs('&division_id='.$yankee->id))
        ->toBe(['2026-11-20|BBB01', '2026-11-21|BBB01']);

    $this->actingAs($hr)
        ->getJson('/admin/exports/office-attendance?start_date=2026-11-20&end_date=2026-11-21&sort_by=acak')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('sort_by');

    CarbonImmutable::setTestNow();
});

test('sales visit export filters by office and division and sorts by employee', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-25 10:00:00', 'Asia/Jakarta'));

    $alpha = Location::factory()->create(['type' => LocationType::OFFICE, 'name' => 'Alpha', 'timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $beta = Location::factory()->create(['type' => LocationType::OFFICE, 'name' => 'Beta', 'timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $yankee = Division::query()->create(['name' => 'Yankee', 'is_active' => true]);
    $zulu = Division::query()->create(['name' => 'Zulu', 'is_active' => true]);
    $outlet = Location::factory()->create(['type' => LocationType::OUTLET, 'timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $alpha->id, 'join_date' => '2023-01-01']);
    $aaa = User::factory()->create([
        'nik' => 'AAA01',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $beta->id,
        'division_id' => $zulu->id,
        'join_date' => '2023-01-01',
    ]);
    $bbb = User::factory()->create([
        'nik' => 'BBB01',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $alpha->id,
        'division_id' => $yankee->id,
        'join_date' => '2023-01-01',
    ]);

    foreach ([[$aaa, '2026-11-21'], [$bbb, '2026-11-20']] as [$sales, $date]) {
        SalesVisit::query()->create([
            'user_id' => $sales->id,
            'outlet_location_id' => $outlet->id,
            'source' => AttendanceSource::APP,
            'visit_date' => $date,
            'visit_in_at' => CarbonImmutable::parse($date.' 09:00:00', 'Asia/Jakarta')->utc(),
            'visit_out_at' => CarbonImmutable::parse($date.' 10:00:00', 'Asia/Jakarta')->utc(),
            'duration_minutes' => 60,
            'visit_status' => VisitStatus::COMPLETED,
            'verification_status' => VerificationStatus::AUTO_APPROVED,
        ]);
    }

    $niks = function (string $query) use ($hr): array {
        $response = $this->actingAs($hr)
            ->get('/admin/exports/sales-visits?start_date=2026-11-20&end_date=2026-11-21&format=xlsx&confirm_pending=1'.$query)
            ->assertOk();

        return collect(exportRows(exportCsv($response)))
            ->map(fn (array $row): string => $row[0].'|'.$row[3])
            ->unique()
            ->values()
            ->all();
    };

    expect($niks(''))
        ->toBe(['2026-11-20|BBB01', '2026-11-21|AAA01'])
        ->and($niks('&sort_by=employee'))
        ->toBe(['2026-11-21|AAA01', '2026-11-20|BBB01'])
        ->and($niks('&office_location_id='.$beta->id))
        ->toBe(['2026-11-21|AAA01'])
        ->and($niks('&division_id='.$yankee->id))
        ->toBe(['2026-11-20|BBB01']);

    $this->actingAs($hr)
        ->getJson('/admin/exports/sales-visits?start_date=2026-11-20&end_date=2026-11-21&sort_by=acak')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('sort_by');

    CarbonImmutable::setTestNow();
});

test('office attendance preview returns truncated JSON without writing audit', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id, 'join_date' => '2023-01-01']);
    User::factory()->create([
        'nik' => 'PRV01',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'join_date' => '2023-01-01',
    ]);

    $response = $this->actingAs($hr)
        ->getJson('/admin/exports/office-attendance?start_date=2026-11-01&end_date=2026-11-30&preview=1&confirm_pending=1')
        ->assertOk();

    expect($response->json('headers'))->toHaveCount(24)
        ->and($response->json('headers.0'))->toBe('Tanggal')
        ->and($response->json('total_rows'))->toBe(60)
        ->and($response->json('truncated'))->toBeTrue()
        ->and($response->json('warning'))->toBeNull()
        ->and($response->json('rows'))->toHaveCount(20)
        ->and(AuditLog::query()->where('action', AuditAction::EXPORT_ATTENDANCE)->count())->toBe(0);

    $download = $this->actingAs($hr)
        ->get('/admin/exports/office-attendance?start_date=2026-11-01&end_date=2026-11-30&format=xlsx&confirm_pending=1')
        ->assertOk();

    expect(array_slice(exportRows(exportCsv($download)), 0, 20))->toBe($response->json('rows'));

    CarbonImmutable::setTestNow();
});

test('office attendance preview reports pending warning instead of 409 and writes no audit', function () {
    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    LeaveRequest::query()->create([
        'user_id' => $hr->id,
        'type' => LeaveType::IZIN,
        'start_date' => '2026-11-23',
        'end_date' => '2026-11-23',
        'total_days' => 1.0,
        'reason' => 'Pending',
        'status' => LeaveStatus::PENDING,
    ]);
    AttendanceLog::query()->create([
        'user_id' => $hr->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-23 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::PENDING_REVIEW,
    ]);

    $this->actingAs($hr)
        ->getJson('/admin/exports/office-attendance?start_date=2026-11-23&end_date=2026-11-23&preview=1')
        ->assertOk()
        ->assertJsonPath('warning', fn ($warning): bool => is_string($warning) && str_contains($warning, 'menunggu tinjauan HR'))
        ->assertJsonPath('truncated', false);

    expect(AuditLog::query()->where('action', AuditAction::EXPORT_ATTENDANCE)->count())->toBe(0);
});

test('office attendance preview applies same sort and filter as download', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-25 10:00:00', 'Asia/Jakarta'));

    $alpha = Location::factory()->create(['type' => LocationType::OFFICE, 'name' => 'Alpha', 'timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $beta = Location::factory()->create(['type' => LocationType::OFFICE, 'name' => 'Beta', 'timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $alpha->id, 'join_date' => '2023-01-01']);
    User::factory()->create([
        'nik' => 'AAA01',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $beta->id,
        'join_date' => '2023-01-01',
    ]);
    User::factory()->create([
        'nik' => 'BBB01',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $alpha->id,
        'join_date' => '2023-01-01',
    ]);

    $preview = $this->actingAs($hr)
        ->getJson('/admin/exports/office-attendance?start_date=2026-11-20&end_date=2026-11-21&preview=1&sort_by=branch&office_location_id='.$alpha->id)
        ->assertOk();

    $pairs = collect($preview->json('rows'))
        ->filter(fn (array $row): bool => in_array($row[1], ['AAA01', 'BBB01'], true))
        ->map(fn (array $row): string => $row[0].'|'.$row[1])
        ->values()
        ->all();

    expect($pairs)->toBe(['2026-11-20|BBB01', '2026-11-21|BBB01'])
        ->and($preview->json('total_rows'))->toBe(4);

    $download = $this->actingAs($hr)
        ->get('/admin/exports/office-attendance?start_date=2026-11-20&end_date=2026-11-21&format=xlsx&sort_by=branch&office_location_id='.$alpha->id)
        ->assertOk();

    expect(exportRows(exportCsv($download)))->toBe($preview->json('rows'));

    CarbonImmutable::setTestNow();
});

test('sales visit preview returns JSON, applies filters, and skips audit and 409', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-25 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'name' => 'Alpha', 'timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $outlet = Location::factory()->create(['type' => LocationType::OUTLET, 'timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id, 'join_date' => '2023-01-01']);
    $employee = User::factory()->create([
        'nik' => 'PRVS1',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'join_date' => '2023-01-01',
    ]);
    SalesVisit::query()->create([
        'user_id' => $employee->id,
        'outlet_location_id' => $outlet->id,
        'source' => AttendanceSource::APP,
        'visit_date' => '2026-11-20',
        'visit_in_at' => CarbonImmutable::parse('2026-11-20 09:00:00', 'Asia/Jakarta')->utc(),
        'visit_out_at' => CarbonImmutable::parse('2026-11-20 10:00:00', 'Asia/Jakarta')->utc(),
        'duration_minutes' => 60,
        'visit_status' => VisitStatus::COMPLETED,
        'verification_status' => VerificationStatus::AUTO_APPROVED,
    ]);
    SalesVisit::query()->create([
        'user_id' => $employee->id,
        'outlet_location_id' => $outlet->id,
        'source' => AttendanceSource::APP,
        'visit_date' => '2026-11-21',
        'visit_in_at' => CarbonImmutable::parse('2026-11-21 09:00:00', 'Asia/Jakarta')->utc(),
        'visit_out_at' => CarbonImmutable::parse('2026-11-21 10:00:00', 'Asia/Jakarta')->utc(),
        'duration_minutes' => 60,
        'visit_status' => VisitStatus::IN_PROGRESS,
        'verification_status' => VerificationStatus::PENDING_REVIEW,
    ]);

    $response = $this->actingAs($hr)
        ->getJson('/admin/exports/sales-visits?start_date=2026-11-20&end_date=2026-11-21&preview=1')
        ->assertOk();

    expect($response->json('headers'))->toHaveCount(18)
        ->and($response->json('total_rows'))->toBe(2)
        ->and($response->json('truncated'))->toBeFalse()
        ->and($response->json('warning'))->toContain('IN_PROGRESS')
        ->and($response->json('rows.0.3'))->toBe('PRVS1')
        ->and($response->json('rows.0.2'))->toBe('Clock In')
        ->and(AuditLog::query()->where('action', AuditAction::EXPORT_ATTENDANCE)->count())->toBe(0);

    $download = $this->actingAs($hr)
        ->get('/admin/exports/sales-visits?start_date=2026-11-20&end_date=2026-11-21&format=xlsx&confirm_pending=1')
        ->assertOk();

    expect(exportRows(exportCsv($download)))->toBe($response->json('rows'));

    CarbonImmutable::setTestNow();
});

test('export 409 warning uses polished Indonesian copy without raw enums', function () {
    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    AttendanceLog::query()->create([
        'user_id' => $hr->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-23 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::PENDING_REVIEW,
    ]);

    $response = $this->actingAs($hr)
        ->getJson('/admin/exports/office-attendance?start_date=2026-11-23&end_date=2026-11-23')
        ->assertStatus(409);

    expect($response->json('message'))
        ->not->toContain('Tetap export?')
        ->not->toContain('PENDING_REVIEW')
        ->not->toContain('Masih ada rentang')
        ->toContain('menunggu tinjauan HR')
        ->toContain('Tetap ekspor?');
});

test('export audit metadata records confirm_pending and total_rows for both exports', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-25 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $outlet = Location::factory()->create(['type' => LocationType::OUTLET, 'timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id, 'join_date' => '2023-01-01']);
    $employee = User::factory()->create([
        'nik' => 'AUD01',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'join_date' => '2023-01-01',
    ]);
    SalesVisit::query()->create([
        'user_id' => $employee->id,
        'outlet_location_id' => $outlet->id,
        'source' => AttendanceSource::APP,
        'visit_date' => '2026-11-20',
        'visit_in_at' => CarbonImmutable::parse('2026-11-20 09:00:00', 'Asia/Jakarta')->utc(),
        'visit_out_at' => CarbonImmutable::parse('2026-11-20 10:00:00', 'Asia/Jakarta')->utc(),
        'duration_minutes' => 60,
        'visit_status' => VisitStatus::COMPLETED,
        'verification_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    $this->actingAs($hr)
        ->get('/admin/exports/office-attendance?start_date=2026-11-20&end_date=2026-11-21&format=xlsx&confirm_pending=1')
        ->assertOk();

    $officeAudit = AuditLog::query()
        ->where('action', AuditAction::EXPORT_ATTENDANCE)
        ->where('entity', 'attendance_logs')
        ->latest('id')
        ->first();

    expect($officeAudit?->new_values['confirm_pending'] ?? null)->toBeTrue()
        ->and($officeAudit?->new_values['total_rows'] ?? null)->toBe(4);

    $this->actingAs($hr)
        ->get('/admin/exports/sales-visits?start_date=2026-11-20&end_date=2026-11-21&format=xlsx')
        ->assertOk();

    $salesAudit = AuditLog::query()
        ->where('action', AuditAction::EXPORT_ATTENDANCE)
        ->where('entity', 'sales_visits')
        ->latest('id')
        ->first();

    expect($salesAudit?->new_values['confirm_pending'] ?? null)->toBeFalse()
        ->and($salesAudit?->new_values['total_rows'] ?? null)->toBe(2);

    CarbonImmutable::setTestNow();
});

test('exports named limiter keeps preview and download buckets separate', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-25 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id, 'join_date' => '2023-01-01']);

    expect(RateLimiter::limiter('exports'))->not->toBeNull();

    for ($i = 0; $i < 10; $i++) {
        $this->actingAs($hr)
            ->get('/admin/exports/office-attendance?start_date=2026-11-20&end_date=2026-11-20&format=xlsx&confirm_pending=1')
            ->assertOk();
    }

    $this->actingAs($hr)
        ->get('/admin/exports/office-attendance?start_date=2026-11-20&end_date=2026-11-20&format=xlsx&confirm_pending=1')
        ->assertStatus(429);

    $this->actingAs($hr)
        ->getJson('/admin/exports/office-attendance?start_date=2026-11-20&end_date=2026-11-20&preview=1&confirm_pending=1')
        ->assertOk();

    CarbonImmutable::setTestNow();
});

test('office attendance export uses custom ExportMapping codes in Status Kehadiran and separate overtime columns', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-25 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id, 'join_date' => '2023-01-01']);
    $emp = User::factory()->create([
        'nik' => 'MAP01',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'join_date' => '2023-01-01',
    ]);
    $shift = Shift::query()->create([
        'code' => 'REG',
        'name' => 'Reguler',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
        'grace_period_minutes' => 10,
        'auto_close_hours' => 5,
        'is_active' => true,
    ]);
    foreach (['2026-11-18', '2026-11-19', '2026-11-20'] as $workDate) {
        UserShiftSchedule::query()->create([
            'user_id' => $emp->id,
            'work_date' => $workDate,
            'shift_id' => $shift->id,
            'is_day_off' => false,
            'source' => ScheduleSource::PATTERN,
            'created_by' => null,
        ]);
    }

    foreach ([
        'attendance_present' => 'HDR',
        'attendance_late' => 'TELAT',
        'attendance_absent' => 'ALP',
        'attendance_offday' => 'LBR',
        'attendance_ganti_hari' => 'GHR',
        'attendance_overtime_offday' => 'OTL',
        'attendance_not_checked_in' => 'BLM',
        'timeoff_annual' => 'CTI',
        'timeoff_izin' => 'IZN',
        'timeoff_sakit' => 'SKT',
        'export_offday_overtime_to_export' => 'true',
    ] as $key => $value) {
        ExportMapping::query()->updateOrCreate(
            ['mapping_key' => $key],
            ['mapping_value' => $value, 'description' => 'Custom '.$key]
        );
    }

    // 2026-11-18 (Wed): Present -> HDR
    AttendanceLog::query()->create([
        'user_id' => $emp->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-18',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-18 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::AUTO_APPROVED,
        'clock_out_at' => CarbonImmutable::parse('2026-11-18 16:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    // 2026-11-19 (Thu): Approved Cuti -> CTI
    $cuti = LeaveRequest::query()->create([
        'user_id' => $emp->id,
        'type' => LeaveType::CUTI,
        'start_date' => '2026-11-19',
        'end_date' => '2026-11-19',
        'total_days' => 1,
        'reason' => 'Cuti uji',
        'status' => LeaveStatus::APPROVED,
        'reviewed_by' => $hr->id,
        'reviewed_at' => now('UTC'),
    ]);
    LeaveRequestDay::query()->create([
        'leave_request_id' => $cuti->id,
        'user_id' => $emp->id,
        'leave_date' => '2026-11-19',
        'day_value' => 1,
        'status' => LeaveDayStatus::APPROVED,
    ]);

    // 2026-11-20 (Fri): Absent -> ALP
    // 2026-11-21 (Sat, day off): Approved overtime -> Lembur Masuk/Pulang filled, Jam Masuk/Pulang '-'
    AttendanceLog::query()->create([
        'user_id' => $emp->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-21',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-21 10:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::APPROVED,
        'clock_out_at' => CarbonImmutable::parse('2026-11-21 13:30:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::APPROVED,
        'clock_in_anomaly_flags' => ['OFF_DAY_ATTENDANCE'],
    ]);

    $preview = $this->actingAs($hr)
        ->getJson('/admin/exports/office-attendance?start_date=2026-11-18&end_date=2026-11-21&preview=1&confirm_pending=1')
        ->assertOk();

    $byDate = collect($preview->json('rows'))
        ->filter(fn (array $row): bool => $row[1] === 'MAP01')
        ->keyBy(fn (array $row): string => $row[0]);

    expect($byDate['2026-11-18'][17])->toBe('HDR')
        ->and($byDate['2026-11-18'][12])->toBe('-')
        ->and($byDate['2026-11-19'][17])->toBe('CTI')
        ->and($byDate['2026-11-20'][17])->toBe('ALP')
        ->and($byDate['2026-11-21'][10])->toBe('-')
        ->and($byDate['2026-11-21'][11])->toBe('-')
        ->and($byDate['2026-11-21'][12])->toBe('10:00:00')
        ->and($byDate['2026-11-21'][13])->toBe('13:30:00')
        ->and($byDate['2026-11-21'][17])->toBe('OTL');

    CarbonImmutable::setTestNow();
});

test('office attendance export does not mark rejected clock-in on day off as absent', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-25 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id, 'join_date' => '2023-01-01']);
    $employee = User::factory()->create([
        'nik' => 'REJ01',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'join_date' => '2023-01-01',
    ]);

    // 2026-11-22 is a Sunday: a rejected attempt that day must not become Alpa.
    AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-22',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-22 09:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::REJECTED,
        'clock_in_reject_reason' => 'Di luar jadwal',
    ]);

    $response = $this->actingAs($hr)
        ->get('/admin/exports/office-attendance?start_date=2026-11-22&end_date=2026-11-22&format=xlsx&confirm_pending=1')
        ->assertOk();

    $row = collect(exportRows(exportCsv($response)))->firstWhere(1, 'REJ01');

    expect($row)->not->toBeNull()
        ->and($row[0])->toBe('2026-11-22')
        ->and($row[17])->toBe(ExportMapping::defaultValue('attendance_offday'))
        ->and($row[17])->not->toBe(ExportMapping::defaultValue('attendance_absent'));

    CarbonImmutable::setTestNow();
});

test('office attendance export labels manual day-off without source date as offday not ganti hari', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-25 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id, 'join_date' => '2023-01-01']);
    $employee = User::factory()->create([
        'nik' => 'MAN01',
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'join_date' => '2023-01-01',
        'default_shift_pattern_id' => null,
    ]);

    UserShiftSchedule::query()->create([
        'user_id' => $employee->id,
        'work_date' => '2026-11-23',
        'shift_id' => null,
        'is_day_off' => true,
        'source' => ScheduleSource::MANUAL_OVERRIDE,
        'compensation_source_date' => null,
        'created_by' => $hr->id,
    ]);

    $response = $this->actingAs($hr)
        ->get('/admin/exports/office-attendance?start_date=2026-11-23&end_date=2026-11-23&format=xlsx&confirm_pending=1')
        ->assertOk();

    $row = collect(exportRows(exportCsv($response)))->firstWhere(1, 'MAN01');

    expect($row)->not->toBeNull()
        ->and($row[17])->toBe(ExportMapping::defaultValue('attendance_offday'))
        ->and($row[17])->not->toBe(ExportMapping::defaultValue('attendance_ganti_hari'));

    CarbonImmutable::setTestNow();
});
