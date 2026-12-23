<?php

use App\Enums\AttendanceSource;
use App\Enums\AuditAction;
use App\Enums\LeaveStatus;
use App\Enums\LeaveType;
use App\Enums\LocationType;
use App\Enums\ScheduleSource;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Enums\VisitStatus;
use App\Mail\AttendanceRejectedMail;
use App\Models\AttendanceLog;
use App\Models\AttendanceRequest;
use App\Models\AuditLog;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\Location;
use App\Models\SalesVisit;
use App\Models\Shift;
use App\Models\ShiftPattern;
use App\Models\User;
use App\Models\UserShiftSchedule;
use App\Services\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

test('attendance:generate-schedules generates 90-day horizon, is idempotent, and preserves manual overrides', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-30 08:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'timezone' => 'Asia/Jakarta',
    ]);

    $shift = Shift::query()->create([
        'code' => 'SH-PAGI',
        'name' => 'Shift Pagi',
        'start_time' => '08:00:00',
        'end_time' => '17:00:00',
        'grace_period_minutes' => 15,
        'auto_close_hours' => 4,
    ]);

    $pattern = ShiftPattern::query()->create([
        'name' => 'Pola Pagi Mon-Fri',
        'mon_shift_id' => $shift->id,
        'tue_shift_id' => $shift->id,
        'wed_shift_id' => $shift->id,
        'thu_shift_id' => $shift->id,
        'fri_shift_id' => $shift->id,
        'sat_shift_id' => null,
        'sun_shift_id' => null,
    ]);

    $user = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => $pattern->id,
        'is_active' => true,
    ]);

    $overrideDate = '2026-12-02';
    UserShiftSchedule::query()->create([
        'user_id' => $user->id,
        'work_date' => $overrideDate,
        'shift_id' => null,
        'is_day_off' => true,
        'source' => ScheduleSource::MANUAL_OVERRIDE,
        'notes' => 'Ganti Hari',
        'created_by' => $user->id,
    ]);

    $this->artisan('attendance:generate-schedules')->assertSuccessful();

    $countAfterFirstRun = UserShiftSchedule::query()->where('user_id', $user->id)->count();
    expect($countAfterFirstRun)->toBe(91);

    $overrideRow = UserShiftSchedule::query()
        ->where('user_id', $user->id)
        ->whereDate('work_date', $overrideDate)
        ->firstOrFail();

    expect($overrideRow->source)->toBe(ScheduleSource::MANUAL_OVERRIDE)
        ->and($overrideRow->is_day_off)->toBeTrue()
        ->and($overrideRow->shift_id)->toBeNull()
        ->and($overrideRow->notes)->toBe('Ganti Hari');

    $this->artisan('attendance:generate-schedules')->assertSuccessful();

    expect(UserShiftSchedule::query()->where('user_id', $user->id)->count())->toBe($countAfterFirstRun);
    expect($overrideRow->fresh()?->source)->toBe(ScheduleSource::MANUAL_OVERRIDE);

    CarbonImmutable::setTestNow();
});

test('evidence:prune-orphans deletes stale orphans, keeps fresh and referenced files, and is idempotent', function () {
    Storage::fake('local');
    $disk = Storage::disk('local');

    $office = Location::factory()->create(['type' => LocationType::OFFICE]);
    $outlet = Location::factory()->create(['type' => LocationType::OUTLET]);
    $user = User::factory()->create(['office_location_id' => $office->id]);

    $refAttendance = 'evidence/attendance/ref-in.jpg';
    $refVisit = 'evidence/visits/ref-visit.jpg';
    $refLeave = 'evidence/leaves/ref-skd.pdf';
    $freshOrphan = 'evidence/attendance/fresh-orphan.jpg';
    $staleOrphan = 'evidence/attendance/stale-orphan.jpg';

    foreach ([$refAttendance, $refVisit, $refLeave, $freshOrphan, $staleOrphan] as $path) {
        $disk->put($path, 'binary-content');
    }

    $oldTime = now('UTC')->subHours(2)->getTimestamp();
    foreach ([$refAttendance, $refVisit, $refLeave, $staleOrphan] as $path) {
        touch($disk->path($path), $oldTime);
    }

    AttendanceLog::query()->create([
        'user_id' => $user->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-30',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => now('UTC'),
        'clock_in_photo_url' => $refAttendance,
        'clock_in_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    SalesVisit::query()->create([
        'user_id' => $user->id,
        'outlet_location_id' => $outlet->id,
        'visit_date' => '2026-11-30',
        'visit_in_at' => now('UTC'),
        'visit_in_photo_url' => $refVisit,
        'visit_status' => VisitStatus::IN_PROGRESS,
        'verification_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    LeaveRequest::query()->create([
        'user_id' => $user->id,
        'type' => LeaveType::SAKIT,
        'start_date' => '2026-11-30',
        'end_date' => '2026-11-30',
        'total_days' => 1,
        'reason' => 'Sakit demam',
        'attachment_path' => $refLeave,
        'status' => LeaveStatus::PENDING,
    ]);

    $this->artisan('evidence:prune-orphans')->assertSuccessful();

    expect($disk->exists($staleOrphan))->toBeFalse()
        ->and($disk->exists($freshOrphan))->toBeTrue()
        ->and($disk->exists($refAttendance))->toBeTrue()
        ->and($disk->exists($refVisit))->toBeTrue()
        ->and($disk->exists($refLeave))->toBeTrue();

    $this->artisan('evidence:prune-orphans')
        ->expectsOutputToContain('Deleted 0 orphan evidence file(s).')
        ->assertSuccessful();
});

test('attendance:prune-retention, leave:annual-maintenance, and attendance:close-missed are idempotent', function () {
    Storage::fake('local');
    $disk = Storage::disk('local');

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-30 23:59:30', 'Asia/Jakarta'));

    $office = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'timezone' => 'Asia/Jakarta',
        'work_days' => [1, 2, 3, 4, 5],
    ]);
    $outlet = Location::factory()->create([
        'type' => LocationType::OUTLET,
        'timezone' => 'Asia/Jakarta',
    ]);
    $user = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'is_active' => true,
        'join_date' => '2024-01-10',
    ]);

    $expiredPhoto = 'evidence/attendance/expired.jpg';
    $disk->put($expiredPhoto, 'old-photo');

    $expiredLog = AttendanceLog::query()->create([
        'user_id' => $user->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2025-01-10',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2025-01-10 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_photo_url' => $expiredPhoto,
        'clock_in_status' => VerificationStatus::AUTO_APPROVED,
        'clock_out_at' => CarbonImmutable::parse('2025-01-10 17:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::AUTO_APPROVED,
    ]);
    DB::table('attendance_logs')
        ->where('id', $expiredLog->id)
        ->update(['created_at' => now('UTC')->subMonths(15)]);

    $openLog = AttendanceLog::query()->create([
        'user_id' => $user->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-29',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-29 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    $staleVisit = SalesVisit::query()->create([
        'user_id' => $user->id,
        'outlet_location_id' => $outlet->id,
        'visit_date' => '2026-11-29',
        'visit_in_at' => CarbonImmutable::parse('2026-11-29 10:00:00', 'Asia/Jakarta')->utc(),
        'visit_status' => VisitStatus::IN_PROGRESS,
        'verification_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    $this->artisan('attendance:prune-retention')->assertSuccessful();
    $this->artisan('attendance:prune-retention')->assertSuccessful();
    expect($disk->exists($expiredPhoto))->toBeFalse()
        ->and($expiredLog->fresh()?->clock_in_photo_url)->toBeNull();

    $this->artisan('leave:annual-maintenance')->assertSuccessful();
    $balanceCount = LeaveBalance::query()->where('user_id', $user->id)->where('year', 2026)->count();
    $this->artisan('leave:annual-maintenance')->assertSuccessful();
    expect(LeaveBalance::query()->where('user_id', $user->id)->where('year', 2026)->count())->toBe($balanceCount)
        ->and($balanceCount)->toBe(1);

    $this->artisan('attendance:close-missed')->assertSuccessful();
    expect($openLog->fresh()?->clock_out_status)->toBe(VerificationStatus::PENDING_REVIEW)
        ->and($staleVisit->fresh()?->visit_status)->toBe(VisitStatus::AUTO_CLOSED);

    $this->artisan('attendance:close-missed')
        ->expectsOutputToContain('Closed 0 missed clock-outs and 0 stale sales visits.')
        ->assertSuccessful();

    CarbonImmutable::setTestNow();
});

test('close-missed uses home office timezone for WIB employee clocked in at WITA location', function () {
    // 2026-11-23 16:30 WIB == 17:30 WITA; shift ends 17:00 with 0h auto-close.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:30:00', 'UTC'));

    $homeOffice = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'timezone' => 'Asia/Jakarta',
        'work_days' => [1, 2, 3, 4, 5],
    ]);
    $witaOffice = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'timezone' => 'Asia/Makassar',
        'work_days' => [1, 2, 3, 4, 5],
    ]);
    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $homeOffice->id,
    ]);

    $log = AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $witaOffice->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-23 01:00:00', 'UTC'),
        'clock_in_status' => VerificationStatus::APPROVED,
        'schedule_end_time' => '17:00:00',
        'auto_close_hours' => 0,
    ]);

    $this->artisan('attendance:close-missed')->assertSuccessful();

    // Home (WIB) deadline 17:00 has not passed at 16:30 WIB, so it stays open.
    expect($log->fresh()->clock_out_at)->toBeNull()
        ->and($log->fresh()->clock_out_status)->toBeNull();

    // History renders times in the home office timezone (08:00 WIB, not 09:00 WITA).
    $history = $this->actingAs($employee)->get('/attendance/history?month=2026-11')->assertOk();
    $items = $history->original->getData()['page']['props']['historyItems'] ?? $history->original->getData()['page']['props']['items'] ?? null;
    $item = collect($items)->firstWhere('id', $log->id);

    expect($item['clock_in_at'] ?? null)->toBe('08:00');

    CarbonImmutable::setTestNow();
});

test('AttendanceRejectedMail implements ShouldQueue with 3 tries and non-empty backoff', function () {
    $mail = new AttendanceRejectedMail(
        employeeName: 'Budi Santoso',
        dateLabel: '30 Nov 2026',
        phaseLabel: 'Clock-In',
        rejectReason: 'Foto tidak jelas',
    );

    expect($mail)->toBeInstanceOf(ShouldQueue::class)
        ->and($mail->tries)->toBe(3);

    $backoff = method_exists($mail, 'backoff') ? $mail->backoff() : $mail->backoff;
    expect($backoff)->toBeArray()->not->toBeEmpty();
});

test('audit_logs enforces append-only on model and MySQL trigger when driver is mysql', function () {
    $log = app(AuditLogger::class)->log(
        actorId: null,
        entity: 'users',
        recordId: 1,
        action: AuditAction::UPDATE,
        oldValues: ['name' => 'A'],
        newValues: ['name' => 'B'],
    );

    expect(fn () => $log->update(['reason' => 'tampered']))
        ->toThrow(RuntimeException::class, 'audit_logs is append-only');

    expect(fn () => $log->delete())
        ->toThrow(RuntimeException::class, 'audit_logs is append-only');

    if (DB::getDriverName() === 'mysql') {
        expect(fn () => DB::table('audit_logs')->where('id', $log->id)->update(['reason' => 'tampered']))
            ->toThrow(QueryException::class, '45000');

        expect(fn () => DB::table('audit_logs')->where('id', $log->id)->delete())
            ->toThrow(QueryException::class, '45000');
    }

    expect(AuditLog::query()->whereKey($log->id)->exists())->toBeTrue();
});

test('attendance:prune-retention prunes attendance logs with only clock_out_lat/lng/ip populated', function () {
    Storage::fake('local');

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $user = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
    ]);

    $log = AttendanceLog::query()->create([
        'user_id' => $user->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2025-01-10',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2025-01-10 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_photo_url' => null,
        'clock_in_lat' => null,
        'clock_in_lng' => null,
        'clock_in_ip' => null,
        'clock_in_status' => VerificationStatus::AUTO_APPROVED,
        'clock_out_at' => CarbonImmutable::parse('2025-01-10 17:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_photo_url' => null,
        'clock_out_lat' => -6.2000000,
        'clock_out_lng' => 106.8166667,
        'clock_out_ip' => '203.0.113.42',
        'clock_out_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    DB::table('attendance_logs')
        ->where('id', $log->id)
        ->update(['created_at' => now('UTC')->subMonths(15)]);

    $this->artisan('attendance:prune-retention')->assertSuccessful();

    $fresh = $log->fresh();
    expect($fresh?->clock_out_lat)->toBeNull()
        ->and($fresh?->clock_out_lng)->toBeNull()
        ->and($fresh?->clock_out_ip)->toBeNull();
});

test('prune commands handle attachment arrays and attendance request files', function () {
    Storage::fake('local');
    $disk = Storage::disk('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $user = User::factory()->create(['office_location_id' => $office->id]);

    $leaveA = 'leave-attachments/'.$user->id.'/a.pdf';
    $leaveB = 'leave-attachments/'.$user->id.'/b.jpg';
    $requestA = 'attendance-requests/'.$user->id.'/c.jpg';
    $orphan = 'attendance-requests/'.$user->id.'/orphan.jpg';
    foreach ([$leaveA, $leaveB, $requestA, $orphan] as $path) {
        $disk->put($path, 'binary');
        touch($disk->path($path), now('UTC')->subHours(2)->getTimestamp());
    }

    $leave = LeaveRequest::query()->create([
        'user_id' => $user->id,
        'type' => LeaveType::SAKIT,
        'start_date' => '2025-01-10',
        'end_date' => '2025-01-10',
        'total_days' => 1,
        'reason' => 'Sakit',
        'attachment_path' => $leaveA,
        'attachment_paths' => [$leaveA, $leaveB],
        'status' => LeaveStatus::APPROVED,
    ]);
    $request = AttendanceRequest::query()->create([
        'user_id' => $user->id,
        'work_date' => '2025-01-10',
        'request_type' => 'CLOCK_IN',
        'clock_in_time' => '08:00',
        'reason' => 'Lupa absen',
        'attachment_path' => $requestA,
        'attachment_paths' => [$requestA],
        'status' => 'APPROVED',
    ]);
    DB::table('leave_requests')->where('id', $leave->id)->update(['created_at' => now('UTC')->subMonths(15)]);
    DB::table('attendance_requests')->where('id', $request->id)->update(['created_at' => now('UTC')->subMonths(15)]);

    $this->artisan('evidence:prune-orphans')->assertSuccessful();
    expect($disk->exists($leaveA))->toBeTrue()
        ->and($disk->exists($leaveB))->toBeTrue()
        ->and($disk->exists($requestA))->toBeTrue()
        ->and($disk->exists($orphan))->toBeFalse();

    $this->artisan('attendance:prune-retention')->assertSuccessful();
    expect($disk->exists($leaveA))->toBeFalse()
        ->and($disk->exists($leaveB))->toBeFalse()
        ->and($disk->exists($requestA))->toBeFalse()
        ->and($leave->fresh()->attachment_paths)->toBeNull()
        ->and($request->fresh()->attachment_paths)->toBeNull();

    CarbonImmutable::setTestNow();
});
