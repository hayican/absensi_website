<?php

use App\Enums\AttendanceSource;
use App\Enums\AuditAction;
use App\Enums\HolidayType;
use App\Enums\ScheduleSource;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Enums\VisitStatus;
use App\Http\Middleware\EnsureDeviceCookie;
use App\Models\AttendanceLog;
use App\Models\AuditLog;
use App\Models\Holiday;
use App\Models\Location;
use App\Models\SalesVisit;
use App\Models\Shift;
use App\Models\ShiftPattern;
use App\Models\User;
use App\Models\UserShiftSchedule;
use App\Services\AntiFraudService;
use App\Services\TokenGuardService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

function setupOfficeUser(string $timezone = 'Asia/Jakarta', string $start = '08:00:00', string $end = '16:00:00'): array
{
    $location = Location::factory()->create([
        'latitude' => -6.2000000,
        'longitude' => 106.8166667,
        'radius_m' => 50,
        'timezone' => $timezone,
    ]);

    $shift = Shift::query()->create([
        'code' => 'TST-'.Str::random(4),
        'name' => 'Test Shift',
        'start_time' => $start,
        'end_time' => $end,
        'grace_period_minutes' => 10,
        'auto_close_hours' => 5,
        'is_active' => true,
    ]);

    $pattern = ShiftPattern::query()->create([
        'name' => 'Pattern '.Str::random(4),
        'mon_shift_id' => $shift->id,
        'tue_shift_id' => $shift->id,
        'wed_shift_id' => $shift->id,
        'thu_shift_id' => $shift->id,
        'fri_shift_id' => $shift->id,
        'sat_shift_id' => $shift->id,
        'sun_shift_id' => $shift->id,
        'is_active' => true,
    ]);

    $user = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $location->id,
        'default_shift_pattern_id' => $pattern->id,
    ]);

    return [$user, $location, $shift];
}

test('office clock-in validates radius vs accuracy, idempotency replay, and on-the-fly schedule fallback', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 08:05:00', 'Asia/Jakarta'));

    [$user, $location] = setupOfficeUser();
    $tokens = app(TokenGuardService::class);

    // d=40m (offset lat), R=50m, a=80m -> UNCERTAIN_ACCURACY -> requires notes
    $gps = $tokens->issueGpsSessionToken($user->id);
    $cam = $tokens->issueCameraToken($user->id);
    $idemKey = (string) Str::uuid();

    $response = $this->actingAs($user)
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, (string) Str::uuid())
        ->postJson('/attendance/office/clock-in', [
            'idempotency_key' => $idemKey,
            'lat' => -6.2003500,
            'lng' => 106.8166667,
            'accuracy_m' => 80,
            'gps_session_token' => $gps['token'],
            'camera_token' => $cam['token'],
            'photo' => UploadedFile::fake()->image('selfie.jpg', 320, 240),
            'notes' => 'Sinyal dalam gedung',
        ]);

    $response->assertCreated()
        ->assertJsonPath('attendance.clock_in_status', VerificationStatus::PENDING_REVIEW->value);

    expect($response->json('attendance.clock_in_anomaly_flags'))->toContain('UNCERTAIN_ACCURACY');

    // On-the-fly schedule fallback created user_shift_schedules row
    expect($user->shiftSchedules()->whereDate('work_date', '2026-11-23')->exists())->toBeTrue();

    // FR-5: Replaying same idempotency_key with already-consumed tokens returns 200 OK
    $this->actingAs($user)
        ->postJson('/attendance/office/clock-in', [
            'idempotency_key' => $idemKey,
            'lat' => -6.2003500,
            'lng' => 106.8166667,
            'accuracy_m' => 80,
            'gps_session_token' => $gps['token'],
            'camera_token' => $cam['token'],
            'photo' => UploadedFile::fake()->image('selfie.jpg', 320, 240),
            'notes' => 'Sinyal dalam gedung',
        ])->assertOk()->assertJsonPath('idempotent_replay', true);

    CarbonImmutable::setTestNow();
});

test('SHARED_DEVICE retroactively flags first user and IMPOSSIBLE_TRAVEL flags teleportation', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 08:05:00', 'Asia/Jakarta'));

    [$user1, $location] = setupOfficeUser();
    $user2 = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $location->id,
        'default_shift_pattern_id' => $user1->default_shift_pattern_id,
    ]);

    $deviceId = (string) Str::uuid();
    $tokens = app(TokenGuardService::class);

    $g1 = $tokens->issueGpsSessionToken($user1->id);
    $c1 = $tokens->issueCameraToken($user1->id);

    $res1 = $this->actingAs($user1)
        ->withCredentials()
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, $deviceId)
        ->postJson('/attendance/office/clock-in', [
            'idempotency_key' => (string) Str::uuid(),
            'lat' => -6.2000000,
            'lng' => 106.8166667,
            'accuracy_m' => 10,
            'gps_session_token' => $g1['token'],
            'camera_token' => $c1['token'],
            'photo' => UploadedFile::fake()->image('u1.jpg', 320, 240),
        ])->assertCreated();

    $log1Id = (int) $res1->json('attendance.id');
    expect($res1->json('attendance.clock_in_status'))->toBe(VerificationStatus::AUTO_APPROVED->value);

    // User 2 clocks in with the SAME device cookie -> both get SHARED_DEVICE + PENDING_REVIEW
    $g2 = $tokens->issueGpsSessionToken($user2->id);
    $c2 = $tokens->issueCameraToken($user2->id);

    $res2 = $this->actingAs($user2)
        ->withCredentials()
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, $deviceId)
        ->postJson('/attendance/office/clock-in', [
            'idempotency_key' => (string) Str::uuid(),
            'lat' => -6.2000000,
            'lng' => 106.8166667,
            'accuracy_m' => 10,
            'gps_session_token' => $g2['token'],
            'camera_token' => $c2['token'],
            'photo' => UploadedFile::fake()->image('u2.jpg', 320, 240),
        ])->assertCreated();

    expect($res2->json('attendance.clock_in_anomaly_flags'))->toContain('SHARED_DEVICE');

    $log1Fresh = AttendanceLog::query()->findOrFail($log1Id);
    expect($log1Fresh->clock_in_status)->toBe(VerificationStatus::PENDING_REVIEW)
        ->and($log1Fresh->clock_in_anomaly_flags)->toContain('SHARED_DEVICE');

    // User 1 clocks out 5 minutes later 100km away -> IMPOSSIBLE_TRAVEL
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 08:10:00', 'Asia/Jakarta'));
    $g3 = $tokens->issueGpsSessionToken($user1->id);
    $c3 = $tokens->issueCameraToken($user1->id);

    $resOut = $this->actingAs($user1)
        ->withCredentials()
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, $deviceId)
        ->postJson('/attendance/office/clock-out', [
            'idempotency_key' => (string) Str::uuid(),
            'lat' => -6.9175000,
            'lng' => 107.6191000,
            'accuracy_m' => 10,
            'gps_session_token' => $g3['token'],
            'camera_token' => $c3['token'],
            'photo' => UploadedFile::fake()->image('u1out.jpg', 320, 240),
            'notes' => 'Pulang darurat',
        ])->assertOk();

    expect($resOut->json('attendance.clock_out_anomaly_flags'))->toContain('IMPOSSIBLE_TRAVEL');

    CarbonImmutable::setTestNow();
});

test('attendance:close-missed command marks missed clock-outs as PENDING_REVIEW with MISSED_CLOCK_OUT', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 21:30:00', 'Asia/Jakarta'));

    [$user, $location, $shift] = setupOfficeUser('Asia/Jakarta', '08:00:00', '16:00:00');
    $log = AttendanceLog::query()->create([
        'user_id' => $user->id,
        'location_id' => $location->id,
        'shift_id' => $shift->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-23 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    $this->artisan('attendance:close-missed')->assertSuccessful();

    $log->refresh();
    expect($log->clock_out_status)->toBe(VerificationStatus::PENDING_REVIEW)
        ->and($log->clock_out_anomaly_flags)->toContain('MISSED_CLOCK_OUT')
        ->and($log->clock_out_at)->toBeNull();

    CarbonImmutable::setTestNow();
});

test('office clock-in stores snapshots and close-missed uses the snapshot deadline', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 08:05:00', 'Asia/Jakarta'));

    [$user, $location, $shift] = setupOfficeUser('Asia/Jakarta', '08:00:00', '16:00:00');
    $tokens = app(TokenGuardService::class);
    $gps = $tokens->issueGpsSessionToken($user->id);
    $cam = $tokens->issueCameraToken($user->id);

    $res = $this->actingAs($user)
        ->postJson('/attendance/office/clock-in', [
            'idempotency_key' => (string) Str::uuid(),
            'lat' => -6.2000000,
            'lng' => 106.8166667,
            'accuracy_m' => 10,
            'gps_session_token' => $gps['token'],
            'camera_token' => $cam['token'],
            'photo' => UploadedFile::fake()->image('selfie.jpg', 320, 240),
        ])->assertCreated();

    $log = AttendanceLog::query()->findOrFail((int) $res->json('attendance.id'));
    expect($log->schedule_start_time)->toBe('08:00:00')
        ->and($log->schedule_end_time)->toBe('16:00:00')
        ->and($log->grace_period_minutes)->toBe(10)
        ->and($log->auto_close_hours)->toBe(5)
        ->and((float) $log->office_lat)->toBe(-6.2)
        ->and((float) $log->office_lng)->toBe(106.8166667)
        ->and($log->office_radius_m)->toBe(50);

    $shift->update(['auto_close_hours' => 1]);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 17:30:00', 'Asia/Jakarta'));
    $this->artisan('attendance:close-missed')->assertSuccessful();
    expect($log->fresh()->clock_out_status)->toBeNull();

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 21:30:00', 'Asia/Jakarta'));
    $this->artisan('attendance:close-missed')->assertSuccessful();
    expect($log->fresh()->clock_out_status)->toBe(VerificationStatus::PENDING_REVIEW)
        ->and($log->fresh()->clock_out_anomaly_flags)->toContain('MISSED_CLOCK_OUT');

    CarbonImmutable::setTestNow();
});

test('late permission requires ten characters of notes and adds LATE_PERMISSION', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 08:30:00', 'Asia/Jakarta'));

    [$user] = setupOfficeUser('Asia/Jakarta', '08:00:00', '16:00:00');
    $tokens = app(TokenGuardService::class);
    $gps = $tokens->issueGpsSessionToken($user->id);
    $cam = $tokens->issueCameraToken($user->id);

    $payload = [
        'idempotency_key' => (string) Str::uuid(),
        'lat' => -6.2000000,
        'lng' => 106.8166667,
        'accuracy_m' => 10,
        'gps_session_token' => $gps['token'],
        'camera_token' => $cam['token'],
        'photo' => UploadedFile::fake()->image('selfie.jpg', 320, 240),
        'is_late_permission' => true,
    ];

    $this->actingAs($user)->postJson('/attendance/office/clock-in', [...$payload, 'notes' => 'Telat'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('notes');

    $res = $this->actingAs($user)->postJson('/attendance/office/clock-in', [...$payload, 'notes' => 'Sakit perut parah'])
        ->assertCreated()
        ->assertJsonPath('attendance.clock_in_status', VerificationStatus::PENDING_REVIEW->value)
        ->assertJsonPath('attendance.late_minutes', 20);

    expect($res->json('attendance.clock_in_anomaly_flags'))->toContain('LATE_PERMISSION');

    CarbonImmutable::setTestNow();
});

test('office clock-in on a master holiday succeeds as pending review, exposes isHoliday, and allows clock-out', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-22 09:00:00', 'Asia/Jakarta'));

    [$user, $location] = setupOfficeUser('Asia/Jakarta', '08:00:00', '16:00:00');
    Holiday::query()->create([
        'holiday_date' => '2026-11-22',
        'description' => 'Libur Nasional',
        'holiday_type' => HolidayType::NATIONAL,
    ]);

    $tokens = app(TokenGuardService::class);
    $payload = function () use ($tokens, $user): array {
        $gps = $tokens->issueGpsSessionToken($user->id);
        $cam = $tokens->issueCameraToken($user->id);

        return [
            'idempotency_key' => (string) Str::uuid(),
            'lat' => -6.2000000,
            'lng' => 106.8166667,
            'accuracy_m' => 10,
            'gps_session_token' => $gps['token'],
            'camera_token' => $cam['token'],
            'photo' => UploadedFile::fake()->image('selfie.jpg', 320, 240),
            'notes' => 'Lembur hari libur',
        ];
    };

    $response = $this->actingAs($user)
        ->postJson('/attendance/office/clock-in', $payload())
        ->assertCreated();

    $log = AttendanceLog::query()->where('user_id', $user->id)->firstOrFail();

    expect($log->clock_in_status)->toBe(VerificationStatus::PENDING_REVIEW)
        ->and($log->clock_in_anomaly_flags)->toContain('OFF_DAY_ATTENDANCE');

    $this->actingAs($user)
        ->get('/attendance/office')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('isHoliday', true));

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-22 17:00:00', 'Asia/Jakarta'));

    $this->actingAs($user)
        ->postJson('/attendance/office/clock-out', $payload())
        ->assertOk();

    expect($log->fresh()->clock_out_status)->toBe(VerificationStatus::PENDING_REVIEW)
        ->and($log->fresh()->clock_out_anomaly_flags)->toContain('OFF_DAY_ATTENDANCE');

    CarbonImmutable::setTestNow();
});

test('office page isHoliday is false on a plain weekly day off', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-22 09:00:00', 'Asia/Jakarta'));

    [$user] = setupOfficeUser('Asia/Jakarta', '08:00:00', '16:00:00');

    $this->actingAs($user)
        ->get('/attendance/office')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('isHoliday', false));

    CarbonImmutable::setTestNow();
});

test('office page exposes ui summary without leaking device credentials', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 08:05:00', 'Asia/Jakarta'));

    [$user, $location, $shift] = setupOfficeUser();

    AttendanceLog::query()->create([
        'user_id' => $user->id,
        'location_id' => $location->id,
        'shift_id' => $shift->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-23 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_photo_url' => 'evidence/secret.jpg',
        'clock_in_lat' => -6.2000000,
        'clock_in_lng' => 106.8166667,
        'clock_in_accuracy_m' => 150,
        'clock_in_device_id' => 'device-secret',
        'clock_in_ip' => '10.10.10.10',
        'clock_in_user_agent' => 'secret-agent',
        'clock_in_idempotency_key' => (string) Str::uuid(),
        'clock_in_status' => VerificationStatus::PENDING_REVIEW,
        'clock_in_anomaly_flags' => ['LOW_ACCURACY'],
    ]);

    $this->actingAs($user)
        ->get('/attendance/office')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('office/Absen')
            ->where('office.latitude', -6.2)
            ->where('office.longitude', 106.8166667)
            ->where('office.radius_m', 50)
            ->where('effectiveStartIso', '2026-11-23T08:00:00+07:00')
            ->where('effectiveEndIso', '2026-11-23T16:00:00+07:00')
            ->where('closeDeadlineIso', '2026-11-23T21:00:00+07:00')
            ->where('activeLog.attempt_no', 1)
            ->where('activeLog.clock_in_status', VerificationStatus::PENDING_REVIEW->value)
            ->where('activeLog.clock_in_anomaly_flags', ['LOW_ACCURACY'])
            ->has('recentLogs', 1)
            ->where('recentLogs.0.date', '2026-11-23')
            ->where('recentLogs.0.clock_in_status', VerificationStatus::PENDING_REVIEW->value)
            ->missing('activeLog.clock_in_device_id')
            ->missing('activeLog.clock_in_ip')
            ->missing('activeLog.clock_in_user_agent')
            ->missing('activeLog.clock_in_idempotency_key')
            ->missing('activeLog.clock_in_photo_url')
        );

    CarbonImmutable::setTestNow();
});

test('hr attendance uses admin-specific page component', function () {
    $location = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create([
        'role' => UserRole::HR_ADMIN,
        'office_location_id' => $location->id,
        'default_shift_pattern_id' => null,
    ]);

    $this->actingAs($hr)
        ->get('/attendance/office')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/AbsenSayaMobile')
        );
});

test('hr admin has a desktop attendance page', function () {
    $location = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create([
        'role' => UserRole::HR_ADMIN,
        'office_location_id' => $location->id,
        'default_shift_pattern_id' => null,
    ]);

    $this->actingAs($hr)
        ->get('/admin/absen-saya')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/AbsenSaya')
        );
});

test('422 validation failure on clock-in does not consume single-use gps or camera tokens', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 08:05:00', 'Asia/Jakarta'));

    [$user, $location] = setupOfficeUser();
    $tokens = app(TokenGuardService::class);
    $gps = $tokens->issueGpsSessionToken($user->id);
    $cam = $tokens->issueCameraToken($user->id);

    // Trigger 422 via OUT_OF_RADIUS (~78m with R=50m) without valid notes (>= 10 chars)
    $this->actingAs($user)
        ->postJson('/attendance/office/clock-in', [
            'idempotency_key' => (string) Str::uuid(),
            'lat' => -6.2007000,
            'lng' => (float) $location->longitude,
            'accuracy_m' => 15,
            'gps_session_token' => $gps['token'],
            'camera_token' => $cam['token'],
            'photo' => UploadedFile::fake()->image('selfie.jpg', 320, 240),
            'notes' => 'pendek',
        ])->assertUnprocessable()
        ->assertJsonValidationErrors('notes');

    // Same tokens must still work on retry with valid notes
    $this->actingAs($user)
        ->postJson('/attendance/office/clock-in', [
            'idempotency_key' => (string) Str::uuid(),
            'lat' => -6.2007000,
            'lng' => (float) $location->longitude,
            'accuracy_m' => 15,
            'gps_session_token' => $gps['token'],
            'camera_token' => $cam['token'],
            'photo' => UploadedFile::fake()->image('selfie.jpg', 320, 240),
            'notes' => 'Sedang berada di area parkir luar kantor',
        ])->assertCreated();

    CarbonImmutable::setTestNow();
});

test('camera token older than 120s does not trigger STALE_TIMESTAMP when gps token is fresh', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 08:00:00', 'Asia/Jakarta'));

    [$user, $location] = setupOfficeUser();
    $tokens = app(TokenGuardService::class);
    $cam = $tokens->issueCameraToken($user->id);

    // Advance 150s so camera token is > 120s, then issue a fresh GPS token
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 08:02:30', 'Asia/Jakarta'));
    $gps = $tokens->issueGpsSessionToken($user->id);

    $res = $this->actingAs($user)
        ->postJson('/attendance/office/clock-in', [
            'idempotency_key' => (string) Str::uuid(),
            'lat' => (float) $location->latitude,
            'lng' => (float) $location->longitude,
            'accuracy_m' => 10,
            'gps_session_token' => $gps['token'],
            'camera_token' => $cam['token'],
            'photo' => UploadedFile::fake()->image('selfie.jpg', 320, 240),
        ])->assertCreated()
        ->assertJsonPath('attendance.clock_in_status', VerificationStatus::AUTO_APPROVED->value);

    expect($res->json('attendance.clock_in_anomaly_flags'))->toBeNull();

    CarbonImmutable::setTestNow();
});

test('retry after rejected clock-in is blocked once effective_end_time passes and retryDeadlineIso is exposed', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 16:30:00', 'Asia/Jakarta'));

    [$user, $location, $shift] = setupOfficeUser('Asia/Jakarta', '08:00:00', '16:00:00');

    AttendanceLog::query()->create([
        'user_id' => $user->id,
        'location_id' => $location->id,
        'shift_id' => $shift->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 1,
        'is_active_attempt' => 0,
        'clock_in_at' => CarbonImmutable::parse('2026-11-23 08:05:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::REJECTED,
        'clock_in_reject_reason' => 'Foto buram',
    ]);

    $expectedRetryDeadline = CarbonImmutable::parse('2026-11-23 16:00:00', 'Asia/Jakarta')->toIso8601String();

    $this->actingAs($user)
        ->get('/attendance/office')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('retryDeadlineIso', $expectedRetryDeadline)
            ->where('canRetryRejected', false)
        );

    $tokens = app(TokenGuardService::class);
    $gps = $tokens->issueGpsSessionToken($user->id);
    $cam = $tokens->issueCameraToken($user->id);

    $this->actingAs($user)
        ->postJson('/attendance/office/clock-in', [
            'idempotency_key' => (string) Str::uuid(),
            'lat' => (float) $location->latitude,
            'lng' => (float) $location->longitude,
            'accuracy_m' => 10,
            'gps_session_token' => $gps['token'],
            'camera_token' => $cam['token'],
            'photo' => UploadedFile::fake()->image('retry.jpg', 320, 240),
            'notes' => 'Mencoba absen ulang setelah jam pulang shift',
        ])->assertUnprocessable()
        ->assertJsonValidationErrors('attendance');

    CarbonImmutable::setTestNow();
});

test('retry after rejected clock-in requires ten-character notes before effective end', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    [$user, $location, $shift] = setupOfficeUser('Asia/Jakarta', '08:00:00', '16:00:00');

    AttendanceLog::query()->create([
        'user_id' => $user->id,
        'location_id' => $location->id,
        'shift_id' => $shift->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 1,
        'is_active_attempt' => 0,
        'clock_in_at' => CarbonImmutable::parse('2026-11-23 08:05:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::REJECTED,
        'clock_in_reject_reason' => 'Foto buram',
    ]);

    $tokens = app(TokenGuardService::class);
    $gps = $tokens->issueGpsSessionToken($user->id);
    $cam = $tokens->issueCameraToken($user->id);

    $payload = [
        'lat' => (float) $location->latitude,
        'lng' => (float) $location->longitude,
        'accuracy_m' => 10,
        'gps_session_token' => $gps['token'],
        'camera_token' => $cam['token'],
        'photo' => UploadedFile::fake()->image('retry.jpg', 320, 240),
    ];

    $this->actingAs($user)
        ->postJson('/attendance/office/clock-in', [
            ...$payload,
            'idempotency_key' => (string) Str::uuid(),
            'notes' => 'pendek',
        ])->assertUnprocessable()
        ->assertJsonValidationErrors('notes');

    $this->actingAs($user)
        ->postJson('/attendance/office/clock-in', [
            ...$payload,
            'idempotency_key' => (string) Str::uuid(),
            'notes' => 'Foto lama buram, mohon absen ulang',
        ])->assertCreated()
        ->assertJsonPath('attendance.attempt_no', 2)
        ->assertJsonPath('attendance.clock_in_status', VerificationStatus::AUTO_APPROVED->value);

    CarbonImmutable::setTestNow();
});

test('close-missed command skips rejected clock-out rows and uses 23:59 deadline on holidays', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 22:00:00', 'Asia/Jakarta'));

    [$user, $location, $shift] = setupOfficeUser('Asia/Jakarta', '08:00:00', '16:00:00');
    [$user2, $location2, $shift2] = setupOfficeUser('Asia/Jakarta', '08:00:00', '16:00:00');

    // Mark 2026-11-23 as a holiday so user2's off-day log should not close before 23:59
    Holiday::query()->create([
        'holiday_date' => '2026-11-23',
        'description' => 'Cuti Bersama',
        'holiday_type' => HolidayType::COLLECTIVE_LEAVE,
        'location_id' => null,
    ]);

    $rejectedClockOutLog = AttendanceLog::query()->create([
        'user_id' => $user->id,
        'location_id' => $location->id,
        'shift_id' => $shift->id,
        'schedule_end_time' => '16:00:00',
        'auto_close_hours' => 5,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-23 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::AUTO_APPROVED,
        'clock_out_status' => VerificationStatus::REJECTED,
    ]);

    $holidayLog = AttendanceLog::query()->create([
        'user_id' => $user2->id,
        'location_id' => $location2->id,
        'shift_id' => $shift2->id,
        'schedule_end_time' => '16:00:00',
        'auto_close_hours' => 5,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::PENDING_REVIEW,
    ]);

    $this->artisan('attendance:close-missed')->assertSuccessful();

    expect($rejectedClockOutLog->fresh()->clock_out_status)->toBe(VerificationStatus::REJECTED)
        ->and($holidayLog->fresh()->clock_out_status)->toBeNull();

    // At 23:59:59 local time, holidayLog must close as MISSED_CLOCK_OUT
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 23:59:59', 'Asia/Jakarta'));
    $this->artisan('attendance:close-missed')->assertSuccessful();

    expect($holidayLog->fresh()->clock_out_status)->toBe(VerificationStatus::PENDING_REVIEW)
        ->and($holidayLog->fresh()->clock_out_anomaly_flags)->toContain('MISSED_CLOCK_OUT')
        ->and($rejectedClockOutLog->fresh()->clock_out_status)->toBe(VerificationStatus::REJECTED);

    CarbonImmutable::setTestNow();
});

test('IMPOSSIBLE_TRAVEL ignores current point when accuracy_m exceeds 500m', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 08:05:00', 'Asia/Jakarta'));

    [$user] = setupOfficeUser();
    $deviceId = (string) Str::uuid();
    $tokens = app(TokenGuardService::class);

    $g1 = $tokens->issueGpsSessionToken($user->id);
    $c1 = $tokens->issueCameraToken($user->id);

    $this->actingAs($user)
        ->withCredentials()
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, $deviceId)
        ->postJson('/attendance/office/clock-in', [
            'idempotency_key' => (string) Str::uuid(),
            'lat' => -6.2000000,
            'lng' => 106.8166667,
            'accuracy_m' => 10,
            'gps_session_token' => $g1['token'],
            'camera_token' => $c1['token'],
            'photo' => UploadedFile::fake()->image('in.jpg', 320, 240),
        ])->assertCreated();

    // 5 minutes later, ~100km away with extreme BTS inaccuracy (650m) -> no IMPOSSIBLE_TRAVEL, keeps OUT_OF_RADIUS
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 08:10:00', 'Asia/Jakarta'));
    $g2 = $tokens->issueGpsSessionToken($user->id);
    $c2 = $tokens->issueCameraToken($user->id);

    $resOut = $this->actingAs($user)
        ->withCredentials()
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, $deviceId)
        ->postJson('/attendance/office/clock-out', [
            'idempotency_key' => (string) Str::uuid(),
            'lat' => -6.9175000,
            'lng' => 107.6191000,
            'accuracy_m' => 650,
            'gps_session_token' => $g2['token'],
            'camera_token' => $c2['token'],
            'photo' => UploadedFile::fake()->image('out.jpg', 320, 240),
            'notes' => 'Sinyal BTS tidak stabil di gedung',
        ])->assertOk();

    expect($resOut->json('attendance.clock_out_anomaly_flags'))
        ->not->toContain('IMPOSSIBLE_TRAVEL')
        ->toContain('OUT_OF_RADIUS');

    CarbonImmutable::setTestNow();
});

test('failed clock-in with invalid photo does not retroactively mutate first user log on SHARED_DEVICE', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 08:05:00', 'Asia/Jakarta'));

    [$user1, $location] = setupOfficeUser();
    $user2 = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $location->id,
        'default_shift_pattern_id' => $user1->default_shift_pattern_id,
    ]);

    $deviceId = (string) Str::uuid();
    $tokens = app(TokenGuardService::class);

    $g1 = $tokens->issueGpsSessionToken($user1->id);
    $c1 = $tokens->issueCameraToken($user1->id);

    $res1 = $this->actingAs($user1)
        ->withCredentials()
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, $deviceId)
        ->postJson('/attendance/office/clock-in', [
            'idempotency_key' => (string) Str::uuid(),
            'lat' => -6.2000000,
            'lng' => 106.8166667,
            'accuracy_m' => 10,
            'gps_session_token' => $g1['token'],
            'camera_token' => $c1['token'],
            'photo' => UploadedFile::fake()->image('u1.jpg', 320, 240),
        ])->assertCreated();

    $log1Id = (int) $res1->json('attendance.id');
    expect($res1->json('attendance.clock_in_status'))->toBe(VerificationStatus::AUTO_APPROVED->value);

    // User 2 fails 422 on non-image photo with the same device cookie
    $g2 = $tokens->issueGpsSessionToken($user2->id);
    $c2 = $tokens->issueCameraToken($user2->id);

    $this->actingAs($user2)
        ->withCredentials()
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, $deviceId)
        ->postJson('/attendance/office/clock-in', [
            'idempotency_key' => (string) Str::uuid(),
            'lat' => -6.2000000,
            'lng' => 106.8166667,
            'accuracy_m' => 10,
            'gps_session_token' => $g2['token'],
            'camera_token' => $c2['token'],
            'photo' => UploadedFile::fake()->create('corrupt.txt', 10, 'text/plain'),
        ])->assertUnprocessable();

    $log1Fresh = AttendanceLog::query()->findOrFail($log1Id);
    expect($log1Fresh->clock_in_status)->toBe(VerificationStatus::AUTO_APPROVED)
        ->and($log1Fresh->clock_in_anomaly_flags)->toBeNull();

    CarbonImmutable::setTestNow();
});

test('office clock-in inside radius requires notes for UNCERTAIN_ACCURACY, LOW_ACCURACY, and OFF_DAY_ATTENDANCE', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 08:05:00', 'Asia/Jakarta'));

    [$user1, $location1] = setupOfficeUser();
    $tokens = app(TokenGuardService::class);
    $gps1 = $tokens->issueGpsSessionToken($user1->id);
    $cam1 = $tokens->issueCameraToken($user1->id);

    // 1a. Inside radius (d <= R) + accuracy_m = 120 (> 100m -> LOW_ACCURACY) without notes -> 422
    $this->actingAs($user1)
        ->postJson('/attendance/office/clock-in', [
            'idempotency_key' => (string) Str::uuid(),
            'lat' => (float) $location1->latitude,
            'lng' => (float) $location1->longitude,
            'accuracy_m' => 120,
            'gps_session_token' => $gps1['token'],
            'camera_token' => $cam1['token'],
            'photo' => UploadedFile::fake()->image('selfie1.jpg', 320, 240),
        ])->assertUnprocessable()
        ->assertJsonValidationErrors('notes');

    // 1b. With >= 10 char notes -> 201, PENDING_REVIEW, LOW_ACCURACY
    $res1 = $this->actingAs($user1)
        ->postJson('/attendance/office/clock-in', [
            'idempotency_key' => (string) Str::uuid(),
            'lat' => (float) $location1->latitude,
            'lng' => (float) $location1->longitude,
            'accuracy_m' => 120,
            'gps_session_token' => $gps1['token'],
            'camera_token' => $cam1['token'],
            'photo' => UploadedFile::fake()->image('selfie1.jpg', 320, 240),
            'notes' => 'Sinyal GPS di lantai basement kurang akurat',
        ])->assertCreated()
        ->assertJsonPath('attendance.clock_in_status', VerificationStatus::PENDING_REVIEW->value);

    expect($res1->json('attendance.clock_in_anomaly_flags'))->toContain('LOW_ACCURACY');

    // 2. Inside radius (d <= R=50) + accuracy_m = 80 (UNCERTAIN_ACCURACY) without notes -> 422
    [$userUncertain, $locationUncertain] = setupOfficeUser();
    $gpsU = $tokens->issueGpsSessionToken($userUncertain->id);
    $camU = $tokens->issueCameraToken($userUncertain->id);

    $this->actingAs($userUncertain)
        ->postJson('/attendance/office/clock-in', [
            'idempotency_key' => (string) Str::uuid(),
            'lat' => (float) $locationUncertain->latitude,
            'lng' => (float) $locationUncertain->longitude,
            'accuracy_m' => 80,
            'gps_session_token' => $gpsU['token'],
            'camera_token' => $camU['token'],
            'photo' => UploadedFile::fake()->image('selfie_u.jpg', 320, 240),
        ])->assertUnprocessable()
        ->assertJsonValidationErrors('notes');

    // 3. Inside radius (d <= R) on holiday/day off (OFF_DAY_ATTENDANCE) without notes -> 422, with notes -> 201
    [$user2, $location2] = setupOfficeUser();
    // Manual weekly day off (not a master holiday): overtime stays allowed with notes.
    UserShiftSchedule::query()->create([
        'user_id' => $user2->id,
        'work_date' => '2026-11-23',
        'is_day_off' => true,
        'source' => ScheduleSource::MANUAL_OVERRIDE,
        'created_by' => $user2->id,
    ]);
    $gps2 = $tokens->issueGpsSessionToken($user2->id);
    $cam2 = $tokens->issueCameraToken($user2->id);

    $this->actingAs($user2)
        ->postJson('/attendance/office/clock-in', [
            'idempotency_key' => (string) Str::uuid(),
            'lat' => (float) $location2->latitude,
            'lng' => (float) $location2->longitude,
            'accuracy_m' => 10,
            'gps_session_token' => $gps2['token'],
            'camera_token' => $cam2['token'],
            'photo' => UploadedFile::fake()->image('selfie2.jpg', 320, 240),
        ])->assertUnprocessable()
        ->assertJsonValidationErrors('notes');

    $res2 = $this->actingAs($user2)
        ->postJson('/attendance/office/clock-in', [
            'idempotency_key' => (string) Str::uuid(),
            'lat' => (float) $location2->latitude,
            'lng' => (float) $location2->longitude,
            'accuracy_m' => 10,
            'gps_session_token' => $gps2['token'],
            'camera_token' => $cam2['token'],
            'photo' => UploadedFile::fake()->image('selfie2.jpg', 320, 240),
            'notes' => 'Lembur hari libur atas instruksi manajer',
        ])->assertCreated()
        ->assertJsonPath('attendance.clock_in_status', VerificationStatus::PENDING_REVIEW->value);

    expect($res2->json('attendance.clock_in_anomaly_flags'))->toContain('OFF_DAY_ATTENDANCE');

    // 4. Outside radius (R < d <= 200m, ~78m with R=50m) without notes -> 422 on notes
    [$user3, $location3] = setupOfficeUser();
    $gps3 = $tokens->issueGpsSessionToken($user3->id);
    $cam3 = $tokens->issueCameraToken($user3->id);

    $this->actingAs($user3)
        ->postJson('/attendance/office/clock-in', [
            'idempotency_key' => (string) Str::uuid(),
            'lat' => -6.2007000,
            'lng' => (float) $location3->longitude,
            'accuracy_m' => 15,
            'gps_session_token' => $gps3['token'],
            'camera_token' => $cam3['token'],
            'photo' => UploadedFile::fake()->image('selfie3.jpg', 320, 240),
        ])->assertUnprocessable()
        ->assertJsonValidationErrors('notes');

    CarbonImmutable::setTestNow();
});

test('AntiFraudService detects IMPOSSIBLE_TRAVEL across midnight boundary', function () {
    [$user, $location] = setupOfficeUser();

    $clockInUtc = CarbonImmutable::parse('2026-11-23 23:55:00', 'Asia/Jakarta')->utc();
    AttendanceLog::query()->create([
        'user_id' => $user->id,
        'location_id' => $location->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => $clockInUtc,
        'clock_in_lat' => -6.2000000,
        'clock_in_lng' => 106.8166667,
        'clock_in_accuracy_m' => 10.0,
        'clock_in_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    $nextDayUtc = CarbonImmutable::parse('2026-11-24 00:05:00', 'Asia/Jakarta')->utc();
    $result = app(AntiFraudService::class)->evaluate(
        userId: $user->id,
        localDate: '2026-11-24',
        lat: -6.9175000,
        lng: 107.6191000,
        accuracyM: 10.0,
        nowUtc: $nextDayUtc,
        deviceId: '',
        isInsideRadius: false,
        isStaleTimestamp: false,
    );

    expect($result['flags'])->toContain('IMPOSSIBLE_TRAVEL');
});

test('SHARED_DEVICE only flags the same local work date', function () {
    [$user1, $location] = setupOfficeUser();
    $user2 = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $location->id,
    ]);

    AttendanceLog::query()->create([
        'user_id' => $user1->id,
        'location_id' => $location->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-22',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-22 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_device_id' => 'device-shared-01',
        'clock_in_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    $result = app(AntiFraudService::class)->evaluate(
        userId: $user2->id,
        localDate: '2026-11-23',
        lat: -6.2000000,
        lng: 106.8166667,
        accuracyM: 10.0,
        nowUtc: CarbonImmutable::parse('2026-11-23 08:00:00', 'Asia/Jakarta')->utc(),
        deviceId: 'device-shared-01',
        isInsideRadius: true,
        isStaleTimestamp: false,
    );

    $firstUserFlags = AttendanceLog::query()->where('user_id', $user1->id)->first()?->clock_in_anomaly_flags ?? [];

    expect($result['flags'])->not->toContain('SHARED_DEVICE')
        ->and($firstUserFlags)->not->toContain('SHARED_DEVICE');
});

test('clock-in re-resolves schedule changed to day-off after preparation', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 08:05:00', 'Asia/Jakarta'));

    [$user, $location] = setupOfficeUser();
    $tokens = app(TokenGuardService::class);
    $gps = $tokens->issueGpsSessionToken($user->id);
    $cam = $tokens->issueCameraToken($user->id);

    // Simulate HR flipping today's schedule to manual day-off after the
    // controller resolved it but before the transaction locks the user.
    $mutated = false;
    DB::listen(function ($query) use (&$mutated, $user): void {
        if (! $mutated && str_contains($query->sql, 'clock_in_status') && str_contains($query->sql, 'attempt_no')) {
            $mutated = true;
            UserShiftSchedule::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', '2026-11-23')
                ->update([
                    'shift_id' => null,
                    'is_day_off' => true,
                    'source' => ScheduleSource::MANUAL_OVERRIDE,
                    'created_by' => $user->id,
                ]);
        }
    });

    $this->actingAs($user)
        ->postJson('/attendance/office/clock-in', [
            'idempotency_key' => (string) Str::uuid(),
            'lat' => (float) $location->latitude,
            'lng' => (float) $location->longitude,
            'accuracy_m' => 10,
            'gps_session_token' => $gps['token'],
            'camera_token' => $cam['token'],
            'photo' => UploadedFile::fake()->image('race.jpg', 320, 240),
            'notes' => 'Lembur setelah jadwal diubah HR menjadi libur',
        ])
        ->assertCreated();

    $log = AttendanceLog::query()->where('user_id', $user->id)->firstOrFail();

    expect($mutated)->toBeTrue()
        ->and($log->shift_id)->toBeNull()
        ->and($log->late_minutes)->toBe(0)
        ->and($log->clock_in_anomaly_flags)->toContain('OFF_DAY_ATTENDANCE');

    CarbonImmutable::setTestNow();
});

test('office clock-in and clock-out on collective leave weekday succeed as pending review', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 08:05:00', 'Asia/Jakarta'));

    [$user] = setupOfficeUser('Asia/Jakarta', '08:00:00', '16:00:00');
    Holiday::query()->create([
        'holiday_date' => '2026-11-23',
        'description' => 'Cuti Bersama',
        'holiday_type' => HolidayType::COLLECTIVE_LEAVE,
        'location_id' => null,
    ]);

    $tokens = app(TokenGuardService::class);
    $payload = function () use ($tokens, $user): array {
        $gps = $tokens->issueGpsSessionToken($user->id);
        $cam = $tokens->issueCameraToken($user->id);

        return [
            'idempotency_key' => (string) Str::uuid(),
            'lat' => -6.2000000,
            'lng' => 106.8166667,
            'accuracy_m' => 10,
            'gps_session_token' => $gps['token'],
            'camera_token' => $cam['token'],
            'photo' => UploadedFile::fake()->image('selfie.jpg', 320, 240),
            'notes' => 'Masuk pada hari cuti bersama',
        ];
    };

    // Without the >= 10 char reason the holiday clock-in is rejected.
    $noNotes = $payload();
    $noNotes['notes'] = 'singkat';
    $this->actingAs($user)->postJson('/attendance/office/clock-in', $noNotes)->assertUnprocessable();

    $this->actingAs($user)->postJson('/attendance/office/clock-in', $payload())->assertCreated();

    $log = AttendanceLog::query()->where('user_id', $user->id)->firstOrFail();

    expect($log->clock_in_status)->toBe(VerificationStatus::PENDING_REVIEW)
        ->and($log->clock_in_anomaly_flags)->toContain('OFF_DAY_ATTENDANCE');

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 17:00:00', 'Asia/Jakarta'));

    $this->actingAs($user)->postJson('/attendance/office/clock-out', $payload())->assertOk();

    expect($log->fresh()->clock_out_status)->toBe(VerificationStatus::PENDING_REVIEW)
        ->and($log->fresh()->clock_out_anomaly_flags)->toContain('OFF_DAY_ATTENDANCE');

    CarbonImmutable::setTestNow();
});

function rejectedClockOutLog(User $user, Location $location, Shift $shift, array $overrides = []): AttendanceLog
{
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $location->id]);

    return AttendanceLog::query()->create(array_merge([
        'user_id' => $user->id,
        'location_id' => $location->id,
        'shift_id' => $shift->id,
        'schedule_end_time' => '16:00:00',
        'auto_close_hours' => 5,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-23 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::AUTO_APPROVED,
        'clock_out_at' => CarbonImmutable::parse('2026-11-23 15:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::REJECTED,
        'clock_out_anomaly_flags' => ['EARLY_LEAVE'],
        'early_leave_minutes' => 60,
        'clock_out_photo_url' => 'evidence/rejected-out.jpg',
        'clock_out_location_id' => $location->id,
        'clock_out_lat' => -6.2000000,
        'clock_out_lng' => 106.8166667,
        'clock_out_accuracy_m' => 10,
        'clock_out_distance_m' => 5,
        'clock_out_notes' => 'Pulang awal',
        'clock_out_reject_reason' => 'Pulang terlalu awal',
        'clock_out_reviewed_by' => $hr->id,
        'clock_out_reviewed_at' => CarbonImmutable::parse('2026-11-23 15:30:00', 'Asia/Jakarta')->utc(),
    ], $overrides));
}

function clockOutPayload(User $user): array
{
    $tokens = app(TokenGuardService::class);
    $gps = $tokens->issueGpsSessionToken($user->id);
    $cam = $tokens->issueCameraToken($user->id);

    return [
        'idempotency_key' => (string) Str::uuid(),
        'lat' => -6.2000000,
        'lng' => 106.8166667,
        'accuracy_m' => 10,
        'gps_session_token' => $gps['token'],
        'camera_token' => $cam['token'],
        'photo' => UploadedFile::fake()->image('retry-out.jpg', 320, 240),
    ];
}

test('rejected clock-out can be retried before close deadline with audit snapshot', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 16:30:00', 'Asia/Jakarta'));

    [$user, $location, $shift] = setupOfficeUser('Asia/Jakarta', '08:00:00', '16:00:00');
    $log = rejectedClockOutLog($user, $location, $shift);

    $this->actingAs($user)
        ->get('/attendance/office')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('canRetryClockOut', true));

    $this->actingAs($user)
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, (string) Str::uuid())
        ->postJson('/attendance/office/clock-out', clockOutPayload($user))
        ->assertOk();

    $fresh = $log->fresh();
    expect($fresh->clock_out_status)->toBe(VerificationStatus::AUTO_APPROVED)
        ->and($fresh->clock_out_anomaly_flags ?? [])->not->toContain('EARLY_LEAVE')
        ->and($fresh->clock_out_reject_reason)->toBeNull()
        ->and($fresh->clock_out_reviewed_by)->toBeNull()
        ->and($fresh->clock_out_reviewed_at)->toBeNull();

    $audit = AuditLog::query()
        ->where('entity', 'attendance_logs')
        ->where('record_id', $log->id)
        ->where('action', AuditAction::UPDATE->value)
        ->where('reason', 'Clock-Out ulang setelah penolakan HR')
        ->latest('id')
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit?->old_values['clock_out_status'] ?? null)->toBe(VerificationStatus::REJECTED->value)
        ->and($audit?->old_values['clock_out_anomaly_flags'] ?? [])->toContain('EARLY_LEAVE')
        ->and($audit?->old_values['clock_out_reject_reason'] ?? null)->toBe('Pulang terlalu awal')
        ->and($audit?->old_values['clock_out_photo_url'] ?? null)->toBe('evidence/rejected-out.jpg')
        ->and((float) ($audit?->old_values['clock_out_lat'] ?? 0))->toBe(-6.2)
        ->and((float) ($audit?->old_values['clock_out_lng'] ?? 0))->toBe(106.8166667)
        ->and($audit?->new_values['clock_out_status'] ?? null)->toBe(VerificationStatus::AUTO_APPROVED->value);

    // The rejected photo is only referenced by the audit snapshot now; prune must keep it.
    $rejectedPhoto = Storage::disk('local')->path('evidence/rejected-out.jpg');
    $orphanPhoto = Storage::disk('local')->path('evidence/orphan-old.jpg');
    Storage::disk('local')->put('evidence/rejected-out.jpg', 'rejected');
    Storage::disk('local')->put('evidence/orphan-old.jpg', 'orphan');
    touch($rejectedPhoto, now()->subHours(2)->timestamp);
    touch($orphanPhoto, now()->subHours(2)->timestamp);

    $this->artisan('evidence:prune-orphans')->assertSuccessful();

    expect(Storage::disk('local')->exists('evidence/rejected-out.jpg'))->toBeTrue()
        ->and(Storage::disk('local')->exists('evidence/orphan-old.jpg'))->toBeFalse();

    CarbonImmutable::setTestNow();
});

test('rejected clock-out cannot be retried after close deadline', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 21:00:01', 'Asia/Jakarta'));

    [$user, $location, $shift] = setupOfficeUser('Asia/Jakarta', '08:00:00', '16:00:00');
    $log = rejectedClockOutLog($user, $location, $shift);

    $this->actingAs($user)
        ->get('/attendance/office')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('canRetryClockOut', false));

    $this->actingAs($user)
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, (string) Str::uuid())
        ->postJson('/attendance/office/clock-out', clockOutPayload($user))
        ->assertUnprocessable();

    expect($log->fresh()->clock_out_status)->toBe(VerificationStatus::REJECTED);

    CarbonImmutable::setTestNow();
});

test('rejected clock-out retry is blocked for rejected clock-in and missed clock-out logs', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 16:30:00', 'Asia/Jakarta'));

    [$user, $location, $shift] = setupOfficeUser('Asia/Jakarta', '08:00:00', '16:00:00');
    $log = rejectedClockOutLog($user, $location, $shift, [
        'clock_in_status' => VerificationStatus::REJECTED,
    ]);

    $this->actingAs($user)
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, (string) Str::uuid())
        ->postJson('/attendance/office/clock-out', clockOutPayload($user))
        ->assertUnprocessable();

    expect($log->fresh()->clock_out_status)->toBe(VerificationStatus::REJECTED);

    [$user2, $location2, $shift2] = setupOfficeUser('Asia/Jakarta', '08:00:00', '16:00:00');
    $missed = rejectedClockOutLog($user2, $location2, $shift2, [
        'clock_out_anomaly_flags' => ['MISSED_CLOCK_OUT'],
    ]);

    $this->actingAs($user2)
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, (string) Str::uuid())
        ->postJson('/attendance/office/clock-out', clockOutPayload($user2))
        ->assertUnprocessable();

    expect($missed->fresh()->clock_out_status)->toBe(VerificationStatus::REJECTED);

    CarbonImmutable::setTestNow();
});

test('retry clock-out at same far point still triggers IMPOSSIBLE_TRAVEL against clock-in point', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 16:30:00', 'Asia/Jakarta'));

    [$user, $location, $shift] = setupOfficeUser('Asia/Jakarta', '08:00:00', '16:00:00');
    $log = rejectedClockOutLog($user, $location, $shift, [
        'clock_in_lat' => -6.2000000,
        'clock_in_lng' => 106.8166667,
        'clock_in_accuracy_m' => 10,
        'clock_in_at' => CarbonImmutable::parse('2026-11-23 16:20:00', 'Asia/Jakarta')->utc(),
        'clock_out_at' => CarbonImmutable::parse('2026-11-23 16:25:00', 'Asia/Jakarta')->utc(),
        'clock_out_anomaly_flags' => ['OUT_OF_RADIUS'],
        'clock_out_lat' => -6.9175000,
        'clock_out_lng' => 107.6191000,
    ]);

    $payload = array_merge(clockOutPayload($user), [
        'lat' => -6.9175000,
        'lng' => 107.6191000,
        'notes' => 'Retry clock-out di titik jauh yang sama',
    ]);

    $this->actingAs($user)
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, (string) Str::uuid())
        ->postJson('/attendance/office/clock-out', $payload)
        ->assertOk();

    expect($log->fresh()->clock_out_anomaly_flags ?? [])->toContain('IMPOSSIBLE_TRAVEL');

    CarbonImmutable::setTestNow();
});

test('canRetryClockOut follows the log schedule snapshot deadline over the shift end', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 20:00:00', 'Asia/Jakarta'));

    [$user, $location, $shift] = setupOfficeUser('Asia/Jakarta', '08:00:00', '16:00:00');
    rejectedClockOutLog($user, $location, $shift, [
        'schedule_end_time' => '14:00:00',
        'auto_close_hours' => 5,
    ]);

    $this->actingAs($user)
        ->get('/attendance/office')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('canRetryClockOut', false));

    CarbonImmutable::setTestNow();
});

test('retry clock-out is rejected while a sales visit is in progress', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 16:30:00', 'Asia/Jakarta'));

    [$user, $location, $shift] = setupOfficeUser('Asia/Jakarta', '08:00:00', '16:00:00');
    $log = rejectedClockOutLog($user, $location, $shift);

    $outlet = Location::factory()->create(['type' => 'OUTLET']);
    SalesVisit::query()->create([
        'user_id' => $user->id,
        'outlet_location_id' => $outlet->id,
        'visit_date' => '2026-11-23',
        'visit_in_at' => CarbonImmutable::parse('2026-11-23 08:00:00', 'Asia/Jakarta')->utc(),
        'visit_in_photo_url' => 'evidence/sales/visit.jpg',
        'visit_in_lat' => -6.2000000,
        'visit_in_lng' => 106.8166667,
        'visit_in_accuracy_m' => 10,
        'visit_in_distance_m' => 5,
        'visit_in_device_id' => 'device-1',
        'visit_in_ip' => '10.0.0.1',
        'visit_in_user_agent' => 'test-agent',
        'visit_in_idempotency_key' => (string) Str::uuid(),
        'visit_status' => VisitStatus::IN_PROGRESS,
        'verification_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    $this->actingAs($user)
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, (string) Str::uuid())
        ->postJson('/attendance/office/clock-out', clockOutPayload($user))
        ->assertUnprocessable();

    expect($log->fresh()->clock_out_status)->toBe(VerificationStatus::REJECTED);

    CarbonImmutable::setTestNow();
});
