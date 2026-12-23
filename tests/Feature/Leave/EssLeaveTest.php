<?php

use App\Enums\AttendanceSource;
use App\Enums\HolidayType;
use App\Enums\LeaveDayStatus;
use App\Enums\LeaveStatus;
use App\Enums\LeaveType;
use App\Enums\LocationType;
use App\Enums\ScheduleSource;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Models\AttendanceLog;
use App\Models\AuditLog;
use App\Models\Holiday;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestDay;
use App\Models\Location;
use App\Models\Shift;
use App\Models\ShiftPattern;
use App\Models\User;
use App\Models\UserShiftSchedule;
use App\Services\LeaveBalanceService;
use App\Services\ShiftScheduleGeneratorService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

function makePatternedUser(string $joinDate, UserRole $role = UserRole::EMPLOYEE): User
{
    $loc = Location::factory()->create(['timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $shift = Shift::query()->create([
        'code' => 'S-'.Str::random(4),
        'name' => 'Office',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
        'grace_period_minutes' => 10,
        'auto_close_hours' => 5,
        'is_active' => true,
    ]);
    $pattern = ShiftPattern::query()->create([
        'name' => 'Pat-'.Str::random(4),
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
        'role' => $role,
        'office_location_id' => $loc->id,
        'default_shift_pattern_id' => $pattern->id,
        'join_date' => $joinDate,
    ]);
}

test('proration follows <= 15th vs > 15th cutoff and < 1 year employees get 0 collective leave deduction', function () {
    $balService = app(LeaveBalanceService::class);

    $u1 = makePatternedUser('2025-07-10');
    $q1 = $balService->calculateAnnualQuotaAndProration($u1, 2026, CarbonImmutable::parse('2026-07-10'));
    expect($q1['base_quota'])->toBe(12.0)->and($q1['prorated_deduction'])->toBe(6.0);

    $u2 = makePatternedUser('2025-07-20');
    $q2 = $balService->calculateAnnualQuotaAndProration($u2, 2026, CarbonImmutable::parse('2026-07-20'));
    expect($q2['base_quota'])->toBe(12.0)->and($q2['prorated_deduction'])->toBe(7.0);

    $newHire = makePatternedUser('2026-06-01');
    Holiday::query()->create([
        'holiday_date' => '2026-03-20',
        'description' => 'Cuti Bersama',
        'holiday_type' => HolidayType::COLLECTIVE_LEAVE,
    ]);
    $bal = $balService->ensureBalanceForYear($newHire, 2026, CarbonImmutable::parse('2026-11-23'));
    expect((float) $bal->base_quota)->toBe(0.0)
        ->and((float) $bal->collective_leave_deduction)->toBe(0.0);
});

test('cross-year CUTI locks pending_days per year and survives Jan 1 annual maintenance reset', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-20 09:00:00', 'Asia/Jakarta'));

    $user = makePatternedUser('2024-01-01');
    app(ShiftScheduleGeneratorService::class)->generateForUser($user, CarbonImmutable::parse('2026-12-20', 'Asia/Jakarta'), 90);

    // 2026-12-30 (Wed), 2026-12-31 (Thu), 2027-01-01 (Fri) -> 2 days in 2026, 1 day in 2027
    $res = $this->actingAs($user)->postJson('/leave', [
        'type' => LeaveType::CUTI->value,
        'start_date' => '2026-12-30',
        'end_date' => '2027-01-01',
        'reason' => 'Liburan akhir tahun',
    ])->assertCreated();

    expect((float) $res->json('leave_request.total_days'))->toBe(3.0);

    $bal2026 = LeaveBalance::query()->where('user_id', $user->id)->where('year', 2026)->firstOrFail();
    $bal2027 = LeaveBalance::query()->where('user_id', $user->id)->where('year', 2027)->firstOrFail();

    expect((float) $bal2026->pending_days)->toBe(2.0)
        ->and((float) $bal2027->pending_days)->toBe(1.0);

    // Run Jan 1 maintenance -> pending_days in 2027 MUST be preserved
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-01 00:10:00', 'Asia/Jakarta'));
    $this->artisan('leave:annual-maintenance')->assertSuccessful();

    $bal2027->refresh();
    expect((float) $bal2027->base_quota)->toBe(12.0)
        ->and((float) $bal2027->pending_days)->toBe(1.0);

    CarbonImmutable::setTestNow();
});

test('SAKIT requires SKD, monthly > 2 days requires HR override, and HR partial cancel works', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $office = makePatternedUser('2023-01-01', UserRole::EMPLOYEE);
    $hr = makePatternedUser('2023-01-01', UserRole::HR_ADMIN);
    $sales = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->office_location_id,
        'default_shift_pattern_id' => null,
    ]);

    app(ShiftScheduleGeneratorService::class)->generateForUser($office, CarbonImmutable::parse('2026-11-18', 'Asia/Jakarta'), 95);

    // SAKIT without attachment fails; with SKD succeeds (H-2 backdate allowed)
    $this->actingAs($office)->postJson('/leave', [
        'type' => LeaveType::SAKIT->value,
        'start_date' => '2026-11-20',
        'end_date' => '2026-11-20',
        'reason' => 'Demam',
    ])->assertUnprocessable();

    $this->actingAs($office)->postJson('/leave', [
        'type' => LeaveType::SAKIT->value,
        'start_date' => '2026-11-20',
        'end_date' => '2026-11-20',
        'reason' => 'Demam',
        'attachment' => UploadedFile::fake()->image('skd.jpg', 300, 300),
    ])->assertCreated();

    // 3-day CUTI triggers monthly limit soft warning + HR override confirmation (409 -> confirm -> 200)
    $cutiRes = $this->actingAs($office)->postJson('/leave', [
        'type' => LeaveType::CUTI->value,
        'start_date' => '2026-11-26',
        'end_date' => '2026-11-30',
        'reason' => 'Acara keluarga',
    ])->assertCreated()->assertJsonPath('monthly_limit_warning', true);

    $leaveId = (int) $cutiRes->json('leave_request.id');

    $this->actingAs($hr)
        ->postJson("/admin/leaves/{$leaveId}/approve")
        ->assertStatus(409)
        ->assertJsonPath('requires_override_confirmation', true);

    $this->actingAs($hr)
        ->postJson("/admin/leaves/{$leaveId}/approve", ['override_monthly_limit' => true])
        ->assertOk()
        ->assertJsonPath('leave_request.status', LeaveStatus::APPROVED->value);

    expect($office->notifications()->latest()->first()?->data['url'] ?? null)
        ->toBe(route('leave.index', absolute: false));

    // Partial cancel 1 day (2026-11-30) -> PARTIALLY_CANCELLED & used_days drops 3 -> 2
    $leave = LeaveRequest::query()->with('days')->findOrFail($leaveId);
    $lastDayId = $leave->days->firstWhere('leave_date', CarbonImmutable::parse('2026-11-30'))?->id;

    $this->actingAs($hr)
        ->postJson("/admin/leaves/{$leaveId}/partial-cancel", [
            'day_ids' => [$lastDayId],
            'cancel_reason' => 'Masuk kerja lebih cepat',
        ])
        ->assertOk()
        ->assertJsonPath('leave_request.status', LeaveStatus::PARTIALLY_CANCELLED->value);

    $bal = LeaveBalance::query()->where('user_id', $office->id)->where('year', 2026)->firstOrFail();
    expect((float) $bal->used_days)->toBe(2.0);
    expect($leave->fresh()?->days->where('status', LeaveDayStatus::CANCELLED)->count())->toBe(1);

    CarbonImmutable::setTestNow();
});

test('annual maintenance scheduler handles 1-year anniversary proration, Feb 29 leap rule, and Jan 1 reset for < 1 year employees', function () {
    $julyHire = makePatternedUser('2025-07-10');
    $leapHire = makePatternedUser('2024-02-29');
    $juniorNextYear = makePatternedUser('2026-06-01');

    // Pre-existing collective leave in Aug 2026 & Aug 2027
    Holiday::query()->create([
        'holiday_date' => '2026-08-18',
        'description' => 'Cuti Bersama 2026',
        'holiday_type' => HolidayType::COLLECTIVE_LEAVE,
    ]);
    Holiday::query()->create([
        'holiday_date' => '2027-08-18',
        'description' => 'Cuti Bersama 2027',
        'holiday_type' => HolidayType::COLLECTIVE_LEAVE,
    ]);

    // Feb 28, 2025: leapHire turns 1 year (Feb 29 -> Feb 28 in non-leap year 2025)
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2025-02-28 00:05:00', 'Asia/Jakarta'));
    $this->artisan('leave:annual-maintenance')->assertSuccessful();
    $leapBal = LeaveBalance::query()->where('user_id', $leapHire->id)->where('year', 2025)->firstOrFail();
    expect((float) $leapBal->base_quota)->toBe(12.0)->and((float) $leapBal->prorated_deduction)->toBe(2.0);

    // July 9, 2026 (day before anniversary): julyHire still has 0 quota & 0 collective deduction
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-09 00:05:00', 'Asia/Jakarta'));
    $this->artisan('leave:annual-maintenance')->assertSuccessful();
    $julyBal = LeaveBalance::query()->where('user_id', $julyHire->id)->where('year', 2026)->firstOrFail();
    expect((float) $julyBal->base_quota)->toBe(0.0)->and((float) $julyBal->collective_leave_deduction)->toBe(0.0);

    // July 10, 2026 (exact 1-year anniversary): julyHire gets 12 - 6 = 6 days & collective leave deduction 1
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-10 00:05:00', 'Asia/Jakarta'));
    $this->artisan('leave:annual-maintenance')->assertSuccessful();
    $this->artisan('leave:annual-maintenance')->assertSuccessful();
    $julyBal->refresh();
    expect((float) $julyBal->base_quota)->toBe(12.0)
        ->and((float) $julyBal->prorated_deduction)->toBe(6.0)
        ->and((float) $julyBal->collective_leave_deduction)->toBe(1.0);

    // Jan 1, 2027 reset:
    // - julyHire gets full 12 days (prorated_deduction = 0) + 2027 collective leave deduction = 1
    // - juniorNextYear (< 1 yr on 2027-01-01) gets base_quota = 0, prorated = 0, collective = 0 (not negative!)
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-01 00:05:00', 'Asia/Jakarta'));
    $this->artisan('leave:annual-maintenance')->assertSuccessful();

    $july2027 = LeaveBalance::query()->where('user_id', $julyHire->id)->where('year', 2027)->firstOrFail();
    $junior2027 = LeaveBalance::query()->where('user_id', $juniorNextYear->id)->where('year', 2027)->firstOrFail();

    expect((float) $july2027->base_quota)->toBe(12.0)
        ->and((float) $july2027->prorated_deduction)->toBe(0.0)
        ->and((float) $july2027->collective_leave_deduction)->toBe(1.0);
    expect((float) $junior2027->base_quota)->toBe(0.0)
        ->and((float) $junior2027->prorated_deduction)->toBe(0.0)
        ->and((float) $junior2027->collective_leave_deduction)->toBe(0.0);

    CarbonImmutable::setTestNow();
});

test('CUTI requires at least H-3 effective workdays before start', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $user = makePatternedUser('2024-01-01');
    app(ShiftScheduleGeneratorService::class)->generateForUser(
        $user,
        CarbonImmutable::parse('2026-11-20', 'Asia/Jakarta'),
        30,
    );

    // 2026-11-25 is only H-2 effective days away from Monday 2026-11-23.
    $this->actingAs($user)->postJson('/leave', [
        'type' => LeaveType::CUTI->value,
        'start_date' => '2026-11-25',
        'end_date' => '2026-11-25',
        'reason' => 'Keperluan keluarga',
    ])->assertUnprocessable()->assertJsonValidationErrors('start_date');

    // 2026-11-26 is exactly H-3 effective days away.
    $this->actingAs($user)->postJson('/leave', [
        'type' => LeaveType::CUTI->value,
        'start_date' => '2026-11-26',
        'end_date' => '2026-11-26',
        'reason' => 'Keperluan keluarga',
    ])->assertCreated();

    CarbonImmutable::setTestNow();
});

test('sales effective workday honors a manual day-off override', function () {
    $office = Location::factory()->create(['work_days' => [1, 2, 3, 4, 5]]);
    $sales = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);

    $service = app(LeaveBalanceService::class);
    expect($service->isEffectiveWorkDay($sales, '2026-11-23'))->toBeTrue();

    UserShiftSchedule::query()->create([
        'user_id' => $sales->id,
        'work_date' => '2026-11-23',
        'shift_id' => null,
        'is_day_off' => true,
        'source' => ScheduleSource::MANUAL_OVERRIDE,
        'created_by' => $sales->id,
    ]);

    expect($service->isEffectiveWorkDay($sales, '2026-11-23'))->toBeFalse();
});

test('leave page exposes calendar context and monthly cuti usage', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $user = makePatternedUser('2024-01-01');
    app(ShiftScheduleGeneratorService::class)->generateForUser(
        $user,
        CarbonImmutable::parse('2026-11-18', 'Asia/Jakarta'),
        95,
    );

    $leave = LeaveRequest::query()->create([
        'user_id' => $user->id,
        'type' => LeaveType::CUTI,
        'start_date' => '2026-11-20',
        'end_date' => '2026-11-20',
        'total_days' => 1.0,
        'reason' => 'Keperluan keluarga',
        'status' => LeaveStatus::APPROVED,
    ]);

    LeaveRequestDay::query()->create([
        'leave_request_id' => $leave->id,
        'user_id' => $user->id,
        'leave_date' => '2026-11-20',
        'day_value' => 1.0,
        'status' => LeaveDayStatus::APPROVED,
    ]);

    $this->actingAs($user)
        ->get('/leave')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('office/Pengajuan')
            ->where('calendar.requires_published_schedule', true)
            ->where('calendar.max_date', '2027-02-21')
            ->where('calendar.min_start_dates.CUTI', '2026-11-26')
            ->where('cutiDaysByMonth.2026-11', 1)
            ->where('calendar.work_dates', fn ($dates): bool => collect($dates)->contains('2026-11-24'))
        );

    CarbonImmutable::setTestNow();
});

test('leave page uses sales-specific page component for sales', function () {
    $office = Location::factory()->create();
    $sales = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);

    $this->actingAs($sales)
        ->get('/leave')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('office/Pengajuan')
        );
});

test('hr leave has separate mobile and desktop page components', function () {
    $hr = makePatternedUser('2024-01-01', UserRole::HR_ADMIN);

    $this->actingAs($hr)
        ->get('/leave')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/PengajuanSayaMobile')
        );

    $this->actingAs($hr)
        ->get('/admin/pengajuan-saya')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/PengajuanSaya')
        );
});

test('leave page forwards initial tab, date, and type query params', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $employee = makePatternedUser('2024-01-01');
    $hr = makePatternedUser('2024-01-01', UserRole::HR_ADMIN);
    app(ShiftScheduleGeneratorService::class)->generateForUser($employee);
    app(ShiftScheduleGeneratorService::class)->generateForUser($hr);

    $url = '/leave?tab=riwayat&date=2026-11-20&type=CUTI';

    $this->actingAs($employee)
        ->get($url)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('office/Pengajuan')
            ->where('initialTab', 'riwayat')
            ->where('initialDate', '2026-11-20')
            ->where('initialType', 'CUTI')
        );

    $this->actingAs($hr)
        ->get($url)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/PengajuanSayaMobile')
            ->where('initialTab', 'riwayat')
            ->where('initialDate', '2026-11-20')
            ->where('initialType', 'CUTI')
        );

    CarbonImmutable::setTestNow();
});

test('SAKIT and IZIN reject ancient start_date exceeding 90-day lookback guard', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $user = makePatternedUser('2024-01-01');
    app(ShiftScheduleGeneratorService::class)->generateForUser($user);

    $this->actingAs($user)
        ->postJson('/leave', [
            'type' => LeaveType::SAKIT->value,
            'start_date' => '1970-01-01',
            'end_date' => '2026-11-23',
            'reason' => 'Sakit berkepanjangan test',
            'attachment' => UploadedFile::fake()->create('skd.pdf', 100, 'application/pdf'),
        ])->assertUnprocessable()
        ->assertJsonValidationErrors('start_date');

    $this->actingAs($user)
        ->postJson('/leave', [
            'type' => LeaveType::IZIN->value,
            'start_date' => '1970-01-01',
            'end_date' => '2026-11-23',
            'reason' => 'Izin test batas tanggal',
        ])->assertUnprocessable()
        ->assertJsonValidationErrors('start_date');

    CarbonImmutable::setTestNow();
});

test('approving a partly cancelled request marks it partially cancelled', function () {
    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);

    $leave = LeaveRequest::query()->create([
        'user_id' => $employee->id,
        'type' => LeaveType::CUTI,
        'start_date' => '2026-12-02',
        'end_date' => '2026-12-03',
        'total_days' => 1.0,
        'reason' => 'Keperluan keluarga',
        'status' => LeaveStatus::PENDING,
    ]);
    LeaveRequestDay::query()->create([
        'leave_request_id' => $leave->id,
        'user_id' => $employee->id,
        'leave_date' => '2026-12-02',
        'day_value' => 0.0,
        'status' => LeaveDayStatus::CANCELLED,
    ]);
    LeaveRequestDay::query()->create([
        'leave_request_id' => $leave->id,
        'user_id' => $employee->id,
        'leave_date' => '2026-12-03',
        'day_value' => 1.0,
        'status' => LeaveDayStatus::PENDING,
    ]);

    $this->actingAs($hr)->postJson("/admin/leaves/{$leave->id}/approve", [])->assertOk();

    expect($leave->fresh()?->status)->toBe(LeaveStatus::PARTIALLY_CANCELLED);
});

test('backdate validation never materialises missing schedules', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $user = makePatternedUser('2024-01-01');
    expect($user->shiftSchedules()->count())->toBe(0);

    $this->actingAs($user)->postJson('/leave', [
        'type' => LeaveType::IZIN->value,
        'start_date' => '2026-11-01',
        'end_date' => '2026-11-01',
        'reason' => 'Izin susulan terlambat',
    ])->assertUnprocessable();

    expect($user->shiftSchedules()->count())->toBe(0);

    CarbonImmutable::setTestNow();
});

test('horizon rejection never materialises missing schedules', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $user = makePatternedUser('2024-01-01');
    expect($user->shiftSchedules()->count())->toBe(0);

    $this->actingAs($user)->postJson('/leave', [
        'type' => LeaveType::CUTI->value,
        'start_date' => '2027-03-01',
        'end_date' => '2027-03-01',
        'reason' => 'Rencana cuti jauh',
    ])->assertUnprocessable();

    expect($user->shiftSchedules()->count())->toBe(0);

    CarbonImmutable::setTestNow();
});

test('HR leave queue surfaces rejected attendance and backdate labels', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);

    $leave = LeaveRequest::query()->create([
        'user_id' => $employee->id,
        'type' => LeaveType::SAKIT,
        'start_date' => '2026-11-21',
        'end_date' => '2026-11-21',
        'total_days' => 1,
        'reason' => 'Sakit susulan',
        'status' => LeaveStatus::PENDING,
    ]);
    LeaveRequestDay::query()->create([
        'leave_request_id' => $leave->id,
        'user_id' => $employee->id,
        'leave_date' => '2026-11-21',
        'day_value' => 1.0,
        'status' => LeaveDayStatus::PENDING,
    ]);
    AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-21',
        'attempt_no' => 1,
        'is_active_attempt' => null,
        'clock_in_status' => VerificationStatus::REJECTED,
    ]);

    $this->actingAs($hr)->get('/admin/leaves')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('admin/Leaves')
        ->where('todayDate', '2026-11-23')
        ->where('requests.0.backdate_label', 'Sakit (Susulan)')
        ->where('requests.0.backdate_day_status', 'ALPA')
        ->where('requests.0.rejected_attendance_warning', true)
    );

    CarbonImmutable::setTestNow();
});

test('collective leave deduction only forgives fully approved attendance', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-03-01 09:00:00', 'Asia/Jakarta'));

    $user = makePatternedUser('2024-01-01', UserRole::EMPLOYEE);
    Holiday::query()->create([
        'holiday_date' => '2026-03-24',
        'description' => 'Cuti Bersama',
        'holiday_type' => HolidayType::COLLECTIVE_LEAVE,
    ]);

    $log = AttendanceLog::query()->create([
        'user_id' => $user->id,
        'location_id' => $user->office_location_id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-03-24',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-03-24 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::AUTO_APPROVED,
        'clock_out_at' => CarbonImmutable::parse('2026-03-24 16:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::APPROVED,
    ]);

    $service = app(LeaveBalanceService::class);

    expect($service->countCollectiveLeaveForUser($user, 2026))->toBe(1.0);

    $log->update(['clock_in_status' => VerificationStatus::APPROVED]);

    expect($service->countCollectiveLeaveForUser($user, 2026))->toBe(0.0);

    CarbonImmutable::setTestNow();
});

test('backdate labels are limited to genuinely late pending sakit and izin requests', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);

    $makeRequest = function (LeaveType $type, LeaveStatus $status, string $leaveDate, string $createdAt) use ($employee): LeaveRequest {
        $request = LeaveRequest::query()->create([
            'user_id' => $employee->id,
            'type' => $type,
            'start_date' => $leaveDate,
            'end_date' => $leaveDate,
            'total_days' => 1.0,
            'reason' => 'Uji label susulan',
            'status' => $status,
        ]);
        $request->forceFill(['created_at' => $createdAt])->saveQuietly();
        LeaveRequestDay::query()->create([
            'leave_request_id' => $request->id,
            'user_id' => $employee->id,
            'leave_date' => $leaveDate,
            'day_value' => 1.0,
            'status' => $status === LeaveStatus::PENDING ? LeaveDayStatus::PENDING : LeaveDayStatus::APPROVED,
        ]);

        return $request;
    };

    $approvedSakit = $makeRequest(LeaveType::SAKIT, LeaveStatus::APPROVED, '2026-11-21', '2026-11-23 08:00:00');
    $pendingCuti = $makeRequest(LeaveType::CUTI, LeaveStatus::PENDING, '2026-11-20', '2026-11-23 08:00:00');
    $preSubmittedIzin = $makeRequest(LeaveType::IZIN, LeaveStatus::PENDING, '2026-11-05', '2026-11-01 08:00:00');
    $lateIzin = $makeRequest(LeaveType::IZIN, LeaveStatus::PENDING, '2026-11-22', '2026-11-23 08:00:00');

    $response = $this->actingAs($hr)->get('/admin/leaves')->assertOk();
    $items = collect($response->original->getData()['page']['props']['requests'])->keyBy('id');

    expect($items[$approvedSakit->id]['is_backdate'])->toBeFalse()
        ->and($items[$approvedSakit->id]['backdate_label'])->toBeNull()
        ->and($items[$pendingCuti->id]['is_backdate'])->toBeFalse()
        ->and($items[$preSubmittedIzin->id]['is_backdate'])->toBeFalse()
        ->and($items[$lateIzin->id]['is_backdate'])->toBeTrue()
        ->and($items[$lateIzin->id]['backdate_label'])->toBe('Izin (Susulan)')
        ->and($items[$lateIzin->id]['backdate_day_status'])->toBe('ALPA');

    CarbonImmutable::setTestNow();
});

test('HR leave queue flags CUTI exceeding two days per month', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);

    $makeCuti = function (string $start, string $end) use ($employee): LeaveRequest {
        $request = LeaveRequest::query()->create([
            'user_id' => $employee->id,
            'type' => LeaveType::CUTI,
            'start_date' => $start,
            'end_date' => $end,
            'total_days' => 2.0,
            'reason' => 'Cuti bulanan',
            'status' => LeaveStatus::PENDING,
        ]);

        foreach ([$start, $end] as $date) {
            LeaveRequestDay::query()->create([
                'leave_request_id' => $request->id,
                'user_id' => $employee->id,
                'leave_date' => $date,
                'day_value' => 1.0,
                'status' => LeaveDayStatus::PENDING,
            ]);
        }

        return $request;
    };

    $first = $makeCuti('2026-11-24', '2026-11-25');
    $second = $makeCuti('2026-11-26', '2026-11-27');

    $response = $this->actingAs($hr)->get('/admin/leaves')->assertOk();
    $items = collect($response->original->getData()['page']['props']['requests'])->keyBy('id');

    expect($items[$first->id]['monthly_limit_warning'])->toBeTrue()
        ->and($items[$second->id]['monthly_limit_warning'])->toBeTrue();

    CarbonImmutable::setTestNow();
});

test('recalculation warns when the full calendar month including month-end exceeds two izin days', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $user = makePatternedUser('2024-01-01');

    $other = LeaveRequest::query()->create([
        'user_id' => $user->id,
        'type' => LeaveType::IZIN,
        'start_date' => '2026-11-09',
        'end_date' => '2026-11-30',
        'total_days' => 2.0,
        'reason' => 'Izin lain bulan ini',
        'status' => LeaveStatus::APPROVED,
    ]);
    foreach (['2026-11-09', '2026-11-30'] as $date) {
        LeaveRequestDay::query()->create([
            'leave_request_id' => $other->id,
            'user_id' => $user->id,
            'leave_date' => $date,
            'day_value' => 1.0,
            'status' => LeaveDayStatus::APPROVED,
        ]);
    }

    $target = LeaveRequest::query()->create([
        'user_id' => $user->id,
        'type' => LeaveType::IZIN,
        'start_date' => '2026-11-10',
        'end_date' => '2026-11-12',
        'total_days' => 2.0,
        'reason' => 'Izin yang direkalkulasi',
        'status' => LeaveStatus::PENDING,
    ]);
    $cancelledDay = LeaveRequestDay::query()->create([
        'leave_request_id' => $target->id,
        'user_id' => $user->id,
        'leave_date' => '2026-11-10',
        'day_value' => 1.0,
        'status' => LeaveDayStatus::PENDING,
    ]);
    LeaveRequestDay::query()->create([
        'leave_request_id' => $target->id,
        'user_id' => $user->id,
        'leave_date' => '2026-11-12',
        'day_value' => 1.0,
        'status' => LeaveDayStatus::PENDING,
    ]);

    UserShiftSchedule::query()->create([
        'user_id' => $user->id,
        'work_date' => '2026-11-10',
        'shift_id' => null,
        'is_day_off' => true,
        'source' => ScheduleSource::MANUAL_OVERRIDE,
        'created_by' => null,
    ]);

    $service = app(LeaveBalanceService::class);
    $service->recalculateLeaveRequestDays('2026-11-01', $user->id);

    expect((float) $cancelledDay->fresh()->day_value)->toBe(0.0)
        ->and((float) $target->fresh()->total_days)->toBe(1.0)
        ->and($service->recalculationWarnings)->not->toBeEmpty()
        ->and($service->recalculationWarnings[0]['warning'])->toContain('Akumulasi Izin bulan 2026-11')
        ->and(AuditLog::query()
            ->where('entity', 'leave_requests')
            ->where('record_id', $target->id)
            ->get()
            ->contains(fn (AuditLog $log): bool => str_contains(
                (string) ($log->new_values['recalculation_warning'] ?? ''),
                'Akumulasi Izin bulan 2026-11',
            )))->toBeTrue();

    CarbonImmutable::setTestNow();
});

test('SAKIT accepts multiple attachments and exposes signed urls', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $employee = makePatternedUser('2023-01-01');
    $hr = makePatternedUser('2023-01-01', UserRole::HR_ADMIN);
    app(ShiftScheduleGeneratorService::class)->generateForUser($employee, CarbonImmutable::parse('2026-11-18', 'Asia/Jakarta'), 95);

    $res = $this->actingAs($employee)->post('/leave', [
        'type' => LeaveType::SAKIT->value,
        'start_date' => '2026-11-20',
        'end_date' => '2026-11-20',
        'reason' => 'Demam tinggi',
        'attachments' => [
            UploadedFile::fake()->image('skd1.jpg', 300, 300),
            UploadedFile::fake()->image('skd2.png', 300, 300),
        ],
    ])->assertCreated();

    $request = LeaveRequest::query()->findOrFail($res->json('leave_request.id'));
    expect($request->attachment_paths)->toHaveCount(2);

    $mine = $this->actingAs($employee)->get('/leave')->assertOk();
    $myRequests = $mine->original->getData()['page']['props']['requests'];
    expect(collect($myRequests)->firstWhere('id', $request->id)['attachment_urls'])->toHaveCount(2);

    $queue = $this->actingAs($hr)->get('/admin/leaves')->assertOk();
    $hrRequests = $queue->original->getData()['page']['props']['requests'];
    expect(collect($hrRequests)->firstWhere('id', $request->id)['attachment_urls'])->toHaveCount(2);

    CarbonImmutable::setTestNow();
});

test('leave attachment validation returns Indonesian messages', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $employee = makePatternedUser('2023-01-01');

    $payload = [
        'type' => LeaveType::SAKIT->value,
        'start_date' => '2026-11-23',
        'end_date' => '2026-11-23',
        'reason' => 'Demam tinggi',
    ];

    $this->actingAs($employee)->post('/leave', [
        ...$payload,
        'attachments' => [UploadedFile::fake()->image('besar.jpg', 300, 300)->size(3000)],
    ])->assertStatus(302)->assertSessionHasErrors([
        'attachments.0' => 'Ukuran tiap lampiran maksimal 2 MB.',
    ]);

    $this->actingAs($employee)->post('/leave', [
        ...$payload,
        'attachments' => [UploadedFile::fake()->create('catatan.txt', 10, 'text/plain')],
    ])->assertStatus(302)->assertSessionHasErrors([
        'attachments.0' => 'Lampiran harus berupa file JPG, JPEG, PNG, atau PDF.',
    ]);

    CarbonImmutable::setTestNow();
});

test('leave request rejects start date before join date', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $employee = makePatternedUser('2026-11-15');

    $this->actingAs($employee)->post('/leave', [
        'type' => LeaveType::IZIN->value,
        'start_date' => '2026-11-10',
        'end_date' => '2026-11-10',
        'reason' => 'Keperluan keluarga',
    ])->assertStatus(302)->assertSessionHasErrors('start_date');

    CarbonImmutable::setTestNow();
});

test('leave request allows start date equal to join date in Asia/Jakarta', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $employee = makePatternedUser('2026-11-20');
    app(ShiftScheduleGeneratorService::class)->generateForUser($employee, CarbonImmutable::parse('2026-11-20', 'Asia/Jakarta'), 95);

    $this->actingAs($employee)->post('/leave', [
        'type' => LeaveType::IZIN->value,
        'start_date' => '2026-11-20',
        'end_date' => '2026-11-20',
        'reason' => 'Keperluan keluarga tepat di tanggal masuk',
    ])->assertCreated();

    CarbonImmutable::setTestNow();
});

test('collective leave count ignores other branches and duplicate dates', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-25 09:00:00', 'Asia/Jakarta'));

    $officeA = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $officeB = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta', 'work_days' => [1, 2, 3, 4, 5]]);
    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $officeA->id,
        'join_date' => '2023-01-01',
        'default_shift_pattern_id' => null,
    ]);

    // 2026-11-26 is a Thursday (base work day).
    Holiday::query()->create([
        'holiday_date' => '2026-11-26',
        'location_id' => $officeA->id,
        'description' => 'Cuti Bersama A',
        'holiday_type' => HolidayType::COLLECTIVE_LEAVE,
    ]);
    Holiday::query()->create([
        'holiday_date' => '2026-11-26',
        'location_id' => null,
        'description' => 'Cuti Bersama nasional di tanggal yang sama',
        'holiday_type' => HolidayType::COLLECTIVE_LEAVE,
    ]);
    Holiday::query()->create([
        'holiday_date' => '2026-11-27',
        'location_id' => $officeB->id,
        'description' => 'Cuti Bersama B',
        'holiday_type' => HolidayType::COLLECTIVE_LEAVE,
    ]);
    Holiday::query()->create([
        'holiday_date' => '2026-11-28',
        'location_id' => null,
        'description' => 'Cuti Bersama Nasional',
        'holiday_type' => HolidayType::COLLECTIVE_LEAVE,
    ]);

    $count = app(LeaveBalanceService::class)->countCollectiveLeaveForUser($employee, 2026);

    // Only 2026-11-26 counts once; branch B (27th) is skipped and the
    // national date (28th, Saturday) is not a base work day.
    expect($count)->toBe(1.0);

    CarbonImmutable::setTestNow();
});
