<?php

use App\Enums\AttendanceSource;
use App\Enums\AuditAction;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Http\Middleware\EnsureDeviceCookie;
use App\Models\AttendanceLog;
use App\Models\AuditLog;
use App\Models\Location;
use App\Models\Shift;
use App\Models\ShiftPattern;
use App\Models\User;
use App\Services\LoginThrottleService;
use App\Services\TokenGuardService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function spoofSetupUser(): array
{
    $location = Location::factory()->create([
        'latitude' => -6.2000000,
        'longitude' => 106.8166667,
        'radius_m' => 50,
        'timezone' => 'Asia/Jakarta',
    ]);
    $shift = Shift::query()->create([
        'code' => 'SPF-'.Str::random(4), 'name' => 'Spoof Shift', 'start_time' => '08:00:00', 'end_time' => '16:00:00',
        'grace_period_minutes' => 10, 'auto_close_hours' => 5, 'is_active' => true,
    ]);
    $pattern = ShiftPattern::query()->create([
        'name' => 'Pattern '.Str::random(4),
        'mon_shift_id' => $shift->id, 'tue_shift_id' => $shift->id, 'wed_shift_id' => $shift->id, 'thu_shift_id' => $shift->id,
        'fri_shift_id' => $shift->id, 'sat_shift_id' => $shift->id, 'sun_shift_id' => $shift->id, 'is_active' => true,
    ]);

    return [User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $location->id,
        'default_shift_pattern_id' => $pattern->id,
    ]), $location];
}

test('clock-in pinned exactly on the office centre with tiny accuracy needs HR review and hides device data', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 08:05:00', 'Asia/Jakarta'));
    [$user, $office] = spoofSetupUser();
    $tokens = app(TokenGuardService::class);

    $response = $this->actingAs($user)
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, (string) Str::uuid())
        ->postJson('/attendance/office/clock-in', [
            'idempotency_key' => (string) Str::uuid(),
            'lat' => (float) $office->latitude,
            'lng' => (float) $office->longitude,
            'accuracy_m' => 5,
            'gps_session_token' => $tokens->issueGpsSessionToken($user->id)['token'],
            'camera_token' => $tokens->issueCameraToken($user->id)['token'],
            'photo' => UploadedFile::fake()->image('selfie.jpg', 320, 240),
        ])->assertCreated()
        ->assertJsonPath('attendance.clock_in_status', VerificationStatus::PENDING_REVIEW->value)
        ->assertJsonMissingPath('attendance.clock_in_ip')
        ->assertJsonMissingPath('attendance.clock_in_device_id')
        ->assertJsonMissingPath('attendance.clock_in_user_agent');

    expect($response->json('attendance.clock_in_anomaly_flags'))->toContain('EXACT_CENTER_COORDS');

    CarbonImmutable::setTestNow();
});

test('realistic accuracy right at the centre is still auto-approved', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 08:05:00', 'Asia/Jakarta'));
    [$user, $office] = spoofSetupUser();
    $tokens = app(TokenGuardService::class);

    $this->actingAs($user)
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, (string) Str::uuid())
        ->postJson('/attendance/office/clock-in', [
            'idempotency_key' => (string) Str::uuid(),
            'lat' => (float) $office->latitude,
            'lng' => (float) $office->longitude,
            'accuracy_m' => 12,
            'gps_session_token' => $tokens->issueGpsSessionToken($user->id)['token'],
            'camera_token' => $tokens->issueCameraToken($user->id)['token'],
            'photo' => UploadedFile::fake()->image('selfie.jpg', 320, 240),
        ])->assertCreated()
        ->assertJsonPath('attendance.clock_in_status', VerificationStatus::AUTO_APPROVED->value);

    CarbonImmutable::setTestNow();
});

test('login failures are capped per account across different IPs', function () {
    $user = User::factory()->create(['nik' => 'OFF300']);

    for ($i = 1; $i <= LoginThrottleService::MAX_ACCOUNT_GLOBAL_ATTEMPTS; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => "10.1.0.{$i}"])
            ->post('/login', ['email' => 'OFF300', 'password' => 'wrong-password'])
            ->assertSessionHasErrors('email');
    }

    // A never-used IP with the correct password is still refused.
    $this->withServerVariables(['REMOTE_ADDR' => '10.2.0.1'])
        ->post('/login', ['email' => 'OFF300', 'password' => 'password'])
        ->assertSessionHasErrors('email');
    $this->assertGuest();

    app(LoginThrottleService::class)->unlockUser($user->id);

    $this->withServerVariables(['REMOTE_ADDR' => '10.2.0.1'])
        ->post('/login', ['email' => 'OFF300', 'password' => 'password'])
        ->assertRedirect('/attendance/office');
});

test('HR review decisions and employee PII reads are audit logged', function () {
    $office = Location::factory()->create(['timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);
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
        ->postJson("/admin/attendance/{$log->id}/review", ['phase' => 'clock_in', 'decision' => 'APPROVED'])
        ->assertOk();
    $this->actingAs($hr)->getJson("/admin/employees/{$employee->id}")->assertOk();

    expect(AuditLog::query()->where('action', AuditAction::REVIEW_DECISION->value)->where('record_id', $log->id)->exists())->toBeTrue()
        ->and(AuditLog::query()->where('action', AuditAction::VIEW_EMPLOYEE_PII->value)->where('record_id', $employee->id)->exists())->toBeTrue();
});

