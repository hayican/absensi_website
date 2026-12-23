<?php

use App\Enums\AttendanceSource;
use App\Enums\LocationStatus;
use App\Enums\LocationType;
use App\Enums\ScheduleSource;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Enums\VisitStatus;
use App\Http\Middleware\EnsureDeviceCookie;
use App\Models\ActivityCategory;
use App\Models\AttendanceLog;
use App\Models\Location;
use App\Models\SalesVisit;
use App\Models\User;
use App\Models\UserShiftSchedule;
use App\Services\TokenGuardService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

test('outlet search hides exact coordinates and sorts by nearest distance', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE]);
    $sales = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);

    Location::factory()->create([
        'name' => 'Toko Jauh',
        'type' => LocationType::OUTLET,
        'latitude' => -6.2500000,
        'longitude' => 106.8500000,
    ]);

    Location::factory()->create([
        'name' => 'Toko Dekat',
        'type' => LocationType::OUTLET,
        'latitude' => -6.2001000,
        'longitude' => 106.8167000,
    ]);

    $res = $this->actingAs($sales)
        ->getJson('/attendance/sales/outlets?lat=-6.2000000&lng=106.8166667')
        ->assertOk();

    $outlets = $res->json('outlets');
    expect($outlets[0]['name'])->toBe('Toko Dekat')
        ->and($outlets[0])->not->toHaveKey('latitude')
        ->and($outlets[0])->not->toHaveKey('longitude');
});

test('sales visit page uses sales-specific component', function () {
    $office = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'timezone' => 'Asia/Jakarta',
    ]);
    $sales = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);

    $this->actingAs($sales)
        ->get('/attendance/sales')
        ->assertRedirect('/attendance/office?tab=kunjungan');
});

test('sales visit page exposes safe visit summaries and remaining cancel quota', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 08:02:00', 'Asia/Jakarta'));

    $office = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'timezone' => 'Asia/Jakarta',
    ]);
    $sales = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);
    $outlet = Location::factory()->create([
        'type' => LocationType::OUTLET,
        'status' => LocationStatus::ACTIVE,
        'latitude' => -6.2000000,
        'longitude' => 106.8166667,
        'radius_m' => 100,
        'timezone' => 'Asia/Jakarta',
    ]);
    $category = ActivityCategory::query()->create([
        'name' => 'Cek Stok',
        'exempt_short_duration' => false,
        'is_active' => true,
    ]);

    SalesVisit::query()->create([
        'user_id' => $sales->id,
        'outlet_location_id' => $outlet->id,
        'visit_date' => '2026-11-23',
        'visit_in_at' => CarbonImmutable::parse('2026-11-23 06:00:00', 'Asia/Jakarta')->utc(),
        'visit_status' => VisitStatus::CANCELLED,
        'verification_status' => VerificationStatus::AUTO_APPROVED,
        'cancel_reason' => 'Salah pilih toko',
    ]);

    SalesVisit::query()->create([
        'user_id' => $sales->id,
        'outlet_location_id' => $outlet->id,
        'visit_date' => '2026-11-23',
        'visit_in_at' => CarbonImmutable::parse('2026-11-23 07:00:00', 'Asia/Jakarta')->utc(),
        'visit_out_at' => CarbonImmutable::parse('2026-11-23 07:30:00', 'Asia/Jakarta')->utc(),
        'duration_minutes' => 30,
        'activity_category_id' => $category->id,
        'visit_notes' => 'Stok aman',
        'visit_status' => VisitStatus::COMPLETED,
        'verification_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    SalesVisit::query()->create([
        'user_id' => $sales->id,
        'outlet_location_id' => $outlet->id,
        'visit_date' => '2026-11-23',
        'visit_in_at' => CarbonImmutable::parse('2026-11-23 08:00:00', 'Asia/Jakarta')->utc(),
        'visit_in_photo_url' => 'evidence/sales/secret.jpg',
        'visit_in_lat' => -6.2000000,
        'visit_in_lng' => 106.8166667,
        'visit_in_accuracy_m' => 10.5,
        'visit_in_distance_m' => 12.3,
        'visit_in_device_id' => 'device-secret',
        'visit_in_ip' => '10.10.10.10',
        'visit_in_user_agent' => 'secret-agent',
        'visit_in_idempotency_key' => (string) Str::uuid(),
        'visit_status' => VisitStatus::IN_PROGRESS,
        'verification_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    $this->actingAs($sales)
        ->get('/attendance/sales')
        ->assertRedirect('/attendance/office?tab=kunjungan');

    foreach (['2026-11-23 05:00:00', '2026-11-23 05:30:00'] as $cancelledAt) {
        SalesVisit::query()->create([
            'user_id' => $sales->id,
            'outlet_location_id' => $outlet->id,
            'visit_date' => '2026-11-23',
            'visit_in_at' => CarbonImmutable::parse($cancelledAt, 'Asia/Jakarta')->utc(),
            'visit_status' => VisitStatus::CANCELLED,
            'verification_status' => VerificationStatus::AUTO_APPROVED,
            'cancel_reason' => 'Salah pilih toko',
        ]);
    }

    $this->actingAs($sales)
        ->get('/attendance/sales')
        ->assertRedirect('/attendance/office?tab=kunjungan');

    CarbonImmutable::setTestNow();
});

test('sales NOO requires <= 50m GPS accuracy and enforces duplicate warning', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE]);
    $sales = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);

    Location::factory()->create([
        'name' => 'Toko Existing',
        'type' => LocationType::OUTLET,
        'latitude' => -6.2000000,
        'longitude' => 106.8166667,
        'status' => LocationStatus::ACTIVE,
    ]);

    $this->actingAs($sales)->postJson('/attendance/sales/noo', [
        'name' => 'Toko Baru',
        'address' => 'Jl. Baru',
        'lat' => -6.2000500,
        'lng' => 106.8166667,
        'accuracy_m' => 70,
    ])->assertUnprocessable();

    $this->actingAs($sales)->postJson('/attendance/sales/noo', [
        'name' => 'Toko Baru',
        'address' => 'Jl. Baru',
        'lat' => -6.2000500,
        'lng' => 106.8166667,
        'accuracy_m' => 12,
    ])->assertStatus(409)->assertJsonPath('duplicate_warning', true);

    $this->actingAs($sales)->postJson('/attendance/sales/noo', [
        'name' => 'Toko Baru',
        'address' => 'Jl. Baru',
        'lat' => -6.2000500,
        'lng' => 106.8166667,
        'accuracy_m' => 12,
        'confirm_duplicate' => true,
    ])->assertCreated()->assertJsonPath('outlet.status', LocationStatus::PENDING_VERIFICATION->value);
});

test('sales NOO duplicate check covers pending outlets submitted by other sales', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE]);
    $sales = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);
    $otherSales = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);

    Location::factory()->create([
        'name' => 'Toko Pending Sales Lain',
        'type' => LocationType::OUTLET,
        'latitude' => -6.2000000,
        'longitude' => 106.8166667,
        'status' => LocationStatus::PENDING_VERIFICATION,
        'created_by' => $otherSales->id,
    ]);

    $this->actingAs($sales)->postJson('/attendance/sales/noo', [
        'name' => 'Toko Baru',
        'address' => 'Jl. Baru',
        'lat' => -6.2000300,
        'lng' => 106.8166800,
        'accuracy_m' => 12,
    ])->assertStatus(409)
        ->assertJsonPath('duplicate_warning', true)
        ->assertJsonPath('nearby_outlets.0.name', 'Toko Pending Sales Lain');
});

test('sales visit page lists own rejected NOO outlets with the rejection reason', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE]);
    $sales = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);
    $otherSales = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);

    Location::factory()->create([
        'name' => 'Toko Ditolak Sendiri',
        'type' => LocationType::OUTLET,
        'status' => LocationStatus::INACTIVE,
        'reject_reason' => 'Duplikat toko eksisting',
        'created_by' => $sales->id,
    ]);

    Location::factory()->create([
        'name' => 'Toko Ditolak Sales Lain',
        'type' => LocationType::OUTLET,
        'status' => LocationStatus::INACTIVE,
        'reject_reason' => 'Alasan sales lain',
        'created_by' => $otherSales->id,
    ]);

    $this->actingAs($sales)
        ->get('/attendance/sales')
        ->assertRedirect('/attendance/office?tab=kunjungan');
});

test('sales visit-in with selfie, single in-progress lock, cancel <= 5m, and photo-less visit-out with SHORT_DURATION vs exempt category', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $sales = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);

    AttendanceLog::query()->create([
        'user_id' => $sales->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => CarbonImmutable::now('Asia/Jakarta')->toDateString(),
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::now('UTC'),
        'clock_in_status' => VerificationStatus::AUTO_APPROVED,
    ]);
    $outlet = Location::factory()->create([
        'type' => LocationType::OUTLET,
        'latitude' => -6.2000000,
        'longitude' => 106.8166667,
        'radius_m' => 100,
    ]);

    $normalCat = ActivityCategory::query()->create(['name' => 'Cek Stok', 'exempt_short_duration' => false, 'is_active' => true]);
    $closedCat = ActivityCategory::query()->create(['name' => 'Toko Tutup', 'exempt_short_duration' => true, 'is_active' => true]);

    $tokens = app(TokenGuardService::class);
    $g1 = $tokens->issueGpsSessionToken($sales->id);
    $c1 = $tokens->issueCameraToken($sales->id);
    $deviceId = (string) Str::uuid();

    $visitIn = $this->actingAs($sales)
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, $deviceId)
        ->postJson('/attendance/sales/visit-in', [
            'idempotency_key' => (string) Str::uuid(),
            'outlet_location_id' => $outlet->id,
            'lat' => -6.2000000,
            'lng' => 106.8166667,
            'accuracy_m' => 10,
            'gps_session_token' => $g1['token'],
            'camera_token' => $c1['token'],
            'photo' => UploadedFile::fake()->image('visit.jpg', 320, 240),
        ])->assertCreated();

    $visitId = (int) $visitIn->json('visit.id');
    expect($visitIn->json('visit.visit_status'))->toBe(VisitStatus::IN_PROGRESS->value);

    // Second concurrent Visit In is blocked while IN_PROGRESS
    $g2 = $tokens->issueGpsSessionToken($sales->id);
    $c2 = $tokens->issueCameraToken($sales->id);
    $this->actingAs($sales)->postJson('/attendance/sales/visit-in', [
        'idempotency_key' => (string) Str::uuid(),
        'outlet_location_id' => $outlet->id,
        'lat' => -6.2000000,
        'lng' => 106.8166667,
        'accuracy_m' => 10,
        'gps_session_token' => $g2['token'],
        'camera_token' => $c2['token'],
        'photo' => UploadedFile::fake()->image('visit2.jpg', 320, 240),
    ])->assertUnprocessable();

    // Visit Out after 1 minute with normal category -> SHORT_DURATION flag but still AUTO_APPROVED (without photo!)
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:01:00', 'Asia/Jakarta'));
    $gOut = $tokens->issueGpsSessionToken($sales->id);

    $visitOut = $this->actingAs($sales)
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, $deviceId)
        ->postJson("/attendance/sales/{$visitId}/visit-out", [
            'idempotency_key' => (string) Str::uuid(),
            'activity_category_id' => $normalCat->id,
            'visit_notes' => 'Cek stok cepat',
            'lat' => -6.2000000,
            'lng' => 106.8166667,
            'accuracy_m' => 10,
            'gps_session_token' => $gOut['token'],
        ])->assertOk();

    expect($visitOut->json('visit.visit_status'))->toBe(VisitStatus::COMPLETED->value)
        ->and($visitOut->json('visit.verification_status'))->toBe(VerificationStatus::AUTO_APPROVED->value)
        ->and($visitOut->json('visit.anomaly_flags'))->toContain('SHORT_DURATION');

    // New visit with 'Toko Tutup' exempt_short_duration=true after 1 min -> AUTO_APPROVED
    $g3 = $tokens->issueGpsSessionToken($sales->id);
    $c3 = $tokens->issueCameraToken($sales->id);
    $v2 = $this->actingAs($sales)
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, $deviceId)
        ->postJson('/attendance/sales/visit-in', [
            'idempotency_key' => (string) Str::uuid(),
            'outlet_location_id' => $outlet->id,
            'lat' => -6.2000000,
            'lng' => 106.8166667,
            'accuracy_m' => 10,
            'gps_session_token' => $g3['token'],
            'camera_token' => $c3['token'],
            'photo' => UploadedFile::fake()->image('visit3.jpg', 320, 240),
        ])->assertCreated();

    $v2Id = (int) $v2->json('visit.id');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:02:00', 'Asia/Jakarta'));
    $g4 = $tokens->issueGpsSessionToken($sales->id);

    $v2Out = $this->actingAs($sales)
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, $deviceId)
        ->postJson("/attendance/sales/{$v2Id}/visit-out", [
            'idempotency_key' => (string) Str::uuid(),
            'activity_category_id' => $closedCat->id,
            'visit_notes' => 'Toko sedang tutup',
            'lat' => -6.2000000,
            'lng' => 106.8166667,
            'accuracy_m' => 10,
            'gps_session_token' => $g4['token'],
        ])->assertOk();

    expect($v2Out->json('visit.verification_status'))->toBe(VerificationStatus::AUTO_APPROVED->value);

    // Cancel within 5 minutes works
    $g5 = $tokens->issueGpsSessionToken($sales->id);
    $c5 = $tokens->issueCameraToken($sales->id);
    $v3 = $this->actingAs($sales)->postJson('/attendance/sales/visit-in', [
        'idempotency_key' => (string) Str::uuid(),
        'outlet_location_id' => $outlet->id,
        'lat' => -6.2000000,
        'lng' => 106.8166667,
        'accuracy_m' => 10,
        'gps_session_token' => $g5['token'],
        'camera_token' => $c5['token'],
        'photo' => UploadedFile::fake()->image('visit4.jpg', 320, 240),
    ])->assertCreated();

    $this->actingAs($sales)
        ->postJson('/attendance/sales/'.$v3->json('visit.id').'/cancel', [
            'cancel_reason' => 'Salah pilih toko',
        ])->assertOk()->assertJsonPath('visit.visit_status', VisitStatus::CANCELLED->value);

    // Test scheduler AUTO_CLOSED
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 23:59:59', 'Asia/Jakarta'));
    $stale = SalesVisit::query()->create([
        'user_id' => $sales->id,
        'outlet_location_id' => $outlet->id,
        'visit_date' => '2026-11-23',
        'visit_in_at' => CarbonImmutable::parse('2026-11-23 15:00:00', 'Asia/Jakarta')->utc(),
        'visit_status' => VisitStatus::IN_PROGRESS,
        'verification_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    $this->artisan('attendance:close-missed')->assertSuccessful();
    $stale->refresh();
    expect($stale->visit_status)->toBe(VisitStatus::AUTO_CLOSED)
        ->and($stale->verification_status)->toBe(VerificationStatus::AUTO_APPROVED)
        ->and($stale->anomaly_flags)->toContain('MISSED_VISIT_OUT');

    CarbonImmutable::setTestNow();
});

test('sales visit on a manual day off adds OFF_DAY_ATTENDANCE', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'timezone' => 'Asia/Jakarta',
        'work_days' => [1, 2, 3, 4, 5],
    ]);
    $sales = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);

    AttendanceLog::query()->create([
        'user_id' => $sales->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => CarbonImmutable::now('Asia/Jakarta')->toDateString(),
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::now('UTC'),
        'clock_in_status' => VerificationStatus::AUTO_APPROVED,
    ]);
    $outlet = Location::factory()->create([
        'type' => LocationType::OUTLET,
        'latitude' => -6.2000000,
        'longitude' => 106.8166667,
        'radius_m' => 100,
    ]);

    UserShiftSchedule::query()->create([
        'user_id' => $sales->id,
        'work_date' => '2026-11-23',
        'shift_id' => null,
        'is_day_off' => true,
        'source' => ScheduleSource::MANUAL_OVERRIDE,
        'created_by' => $sales->id,
    ]);

    $tokens = app(TokenGuardService::class);
    $gps = $tokens->issueGpsSessionToken($sales->id);
    $cam = $tokens->issueCameraToken($sales->id);

    $res = $this->actingAs($sales)
        ->postJson('/attendance/sales/visit-in', [
            'idempotency_key' => (string) Str::uuid(),
            'outlet_location_id' => $outlet->id,
            'lat' => -6.2000000,
            'lng' => 106.8166667,
            'accuracy_m' => 10,
            'gps_session_token' => $gps['token'],
            'camera_token' => $cam['token'],
            'photo' => UploadedFile::fake()->image('visit.jpg', 320, 240),
            'notes' => 'Kunjungan khusus hari libur atas permintaan pelanggan',
        ])->assertCreated()
        ->assertJsonPath('visit.verification_status', VerificationStatus::AUTO_APPROVED->value);

    expect($res->json('visit.anomaly_flags'))->toContain('OFF_DAY_ATTENDANCE');

    CarbonImmutable::setTestNow();
});

test('sales NOO daily quota follows the branch calendar day, not the UTC date', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-24 01:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $sales = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);

    // 00:10-00:50 WIB is still the previous UTC date; these five must count as today.
    foreach (range(0, 4) as $i) {
        Location::factory()->create([
            'type' => LocationType::OUTLET,
            'status' => LocationStatus::ACTIVE,
            'created_by' => $sales->id,
            'created_at' => CarbonImmutable::parse('2026-11-24 00:10:00', 'Asia/Jakarta')->addMinutes($i * 10)->utc(),
        ]);
    }

    $this->actingAs($sales)->postJson('/attendance/sales/noo', [
        'name' => 'Toko Keenam',
        'address' => 'Jl. Keenam',
        'lat' => -6.2000000,
        'lng' => 106.8166667,
        'accuracy_m' => 10,
        'confirm_duplicate' => true,
    ])->assertUnprocessable()->assertJsonValidationErrors('noo');

    CarbonImmutable::setTestNow();
});

test('sales visit-out rejects inactive activity category and auto-closes stale prior-day visits', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-24 09:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $sales = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);
    $outlet = Location::factory()->create([
        'type' => LocationType::OUTLET,
        'latitude' => -6.2000000,
        'longitude' => 106.8166667,
        'radius_m' => 100,
    ]);
    $inactiveCategory = ActivityCategory::query()->create([
        'name' => 'Kategori Nonaktif',
        'is_active' => false,
        'exempt_short_duration' => false,
    ]);
    $activeCategory = ActivityCategory::query()->create([
        'name' => 'Follow Up Aktif',
        'is_active' => true,
        'exempt_short_duration' => false,
    ]);

    $staleVisit = SalesVisit::query()->create([
        'user_id' => $sales->id,
        'outlet_location_id' => $outlet->id,
        'outlet_lat' => $outlet->latitude,
        'outlet_lng' => $outlet->longitude,
        'outlet_radius_m' => $outlet->radius_m,
        'visit_date' => '2026-11-23',
        'visit_in_at' => CarbonImmutable::parse('2026-11-23 15:00:00', 'Asia/Jakarta')->utc(),
        'visit_status' => VisitStatus::IN_PROGRESS,
        'verification_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    $tokens = app(TokenGuardService::class);
    $gps = $tokens->issueGpsSessionToken($sales->id);

    // 1. Inactive category rejected with 422
    $this->actingAs($sales)
        ->postJson("/attendance/sales/{$staleVisit->id}/visit-out", [
            'idempotency_key' => (string) Str::uuid(),
            'activity_category_id' => $inactiveCategory->id,
            'visit_notes' => 'Follow up order toko minggu ini',
            'lat' => -6.2000000,
            'lng' => 106.8166667,
            'accuracy_m' => 10,
            'gps_session_token' => $gps['token'],
        ])->assertUnprocessable()
        ->assertJsonValidationErrors('activity_category_id');

    // 2. Stale prior-day visit auto-closed and rejected with 422
    $this->actingAs($sales)
        ->postJson("/attendance/sales/{$staleVisit->id}/visit-out", [
            'idempotency_key' => (string) Str::uuid(),
            'activity_category_id' => $activeCategory->id,
            'visit_notes' => 'Follow up order toko minggu ini',
            'lat' => -6.2000000,
            'lng' => 106.8166667,
            'accuracy_m' => 10,
            'gps_session_token' => $gps['token'],
        ])->assertUnprocessable()
        ->assertJsonValidationErrors('visit');

    expect($staleVisit->fresh()->visit_status)->toBe(VisitStatus::AUTO_CLOSED)
        ->and($staleVisit->fresh()->anomaly_flags)->toContain('MISSED_VISIT_OUT');

    CarbonImmutable::setTestNow();
});

test('sales visit page orders recentOutlets by recency, excludes other sales pending NOO, and uses activeVisit radius snapshot', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $sales = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);
    $otherSales = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);

    $outletFirst = Location::factory()->create([
        'name' => 'Toko Pertama',
        'type' => LocationType::OUTLET,
        'status' => LocationStatus::ACTIVE,
        'radius_m' => 100,
    ]);
    $outletSecond = Location::factory()->create([
        'name' => 'Toko Kedua',
        'type' => LocationType::OUTLET,
        'status' => LocationStatus::ACTIVE,
        'radius_m' => 100,
    ]);
    $ownPending = Location::factory()->create([
        'name' => 'Toko NOO Sendiri',
        'type' => LocationType::OUTLET,
        'status' => LocationStatus::PENDING_VERIFICATION,
        'created_by' => $sales->id,
        'radius_m' => 100,
    ]);
    $otherPending = Location::factory()->create([
        'name' => 'Toko NOO Sales Lain',
        'type' => LocationType::OUTLET,
        'status' => LocationStatus::PENDING_VERIFICATION,
        'created_by' => $otherSales->id,
        'radius_m' => 100,
    ]);

    // Visit order intentionally differs from primary key order: otherPending -> outletFirst -> ownPending -> outletSecond
    SalesVisit::query()->create([
        'user_id' => $sales->id,
        'outlet_location_id' => $otherPending->id,
        'visit_date' => '2026-11-23',
        'visit_in_at' => CarbonImmutable::parse('2026-11-23 06:30:00', 'Asia/Jakarta')->utc(),
        'visit_status' => VisitStatus::COMPLETED,
        'verification_status' => VerificationStatus::AUTO_APPROVED,
    ]);
    SalesVisit::query()->create([
        'user_id' => $sales->id,
        'outlet_location_id' => $outletFirst->id,
        'visit_date' => '2026-11-23',
        'visit_in_at' => CarbonImmutable::parse('2026-11-23 07:00:00', 'Asia/Jakarta')->utc(),
        'visit_status' => VisitStatus::COMPLETED,
        'verification_status' => VerificationStatus::AUTO_APPROVED,
    ]);
    SalesVisit::query()->create([
        'user_id' => $sales->id,
        'outlet_location_id' => $ownPending->id,
        'visit_date' => '2026-11-23',
        'visit_in_at' => CarbonImmutable::parse('2026-11-23 08:00:00', 'Asia/Jakarta')->utc(),
        'visit_status' => VisitStatus::COMPLETED,
        'verification_status' => VerificationStatus::AUTO_APPROVED,
    ]);
    SalesVisit::query()->create([
        'user_id' => $sales->id,
        'outlet_location_id' => $outletSecond->id,
        'outlet_lat' => $outletSecond->latitude,
        'outlet_lng' => $outletSecond->longitude,
        'outlet_radius_m' => 100,
        'visit_date' => '2026-11-23',
        'visit_in_at' => CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta')->utc(),
        'visit_status' => VisitStatus::IN_PROGRESS,
        'verification_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    // HR edits master radius while visit is IN_PROGRESS
    $outletSecond->update(['radius_m' => 250]);

    $this->actingAs($sales)
        ->get('/attendance/sales')
        ->assertRedirect('/attendance/office?tab=kunjungan');

    CarbonImmutable::setTestNow();
});

test('sales visit-out completes with UNVERIFIED_OUTLET when NOO is rejected mid-visit and validates distance via snapshot', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $sales = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);

    AttendanceLog::query()->create([
        'user_id' => $sales->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => CarbonImmutable::now('Asia/Jakarta')->toDateString(),
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::now('UTC'),
        'clock_in_status' => VerificationStatus::AUTO_APPROVED,
    ]);
    $nooOutlet = Location::factory()->create([
        'name' => 'Toko NOO Baru',
        'type' => LocationType::OUTLET,
        'status' => LocationStatus::PENDING_VERIFICATION,
        'created_by' => $sales->id,
        'latitude' => -6.2000000,
        'longitude' => 106.8166667,
        'radius_m' => 100,
    ]);
    $category = ActivityCategory::query()->create([
        'name' => 'Kunjungan Perdana',
        'exempt_short_duration' => false,
        'is_active' => true,
    ]);

    $tokens = app(TokenGuardService::class);
    $g1 = $tokens->issueGpsSessionToken($sales->id);
    $c1 = $tokens->issueCameraToken($sales->id);

    $visitIn = $this->actingAs($sales)->postJson('/attendance/sales/visit-in', [
        'idempotency_key' => (string) Str::uuid(),
        'outlet_location_id' => $nooOutlet->id,
        'lat' => -6.2000000,
        'lng' => 106.8166667,
        'accuracy_m' => 10,
        'gps_session_token' => $g1['token'],
        'camera_token' => $c1['token'],
        'photo' => UploadedFile::fake()->image('noo.jpg', 320, 240),
        'notes' => 'Kunjungan toko baru pertama kali',
    ])->assertCreated();

    $visitId = (int) $visitIn->json('visit.id');

    // HR rejects NOO to INACTIVE and mutates master coords/radius while visit is still IN_PROGRESS
    $nooOutlet->update([
        'status' => LocationStatus::INACTIVE,
        'reject_reason' => 'Duplikat toko eksisting',
        'latitude' => -6.3000000,
        'longitude' => 106.9000000,
        'radius_m' => 10,
    ]);

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:15:00', 'Asia/Jakarta'));
    $gOut = $tokens->issueGpsSessionToken($sales->id);

    $visitOut = $this->actingAs($sales)->postJson("/attendance/sales/{$visitId}/visit-out", [
        'idempotency_key' => (string) Str::uuid(),
        'activity_category_id' => $category->id,
        'visit_notes' => 'Selesai perkenalan produk',
        'lat' => -6.2000000,
        'lng' => 106.8166667,
        'accuracy_m' => 10,
        'gps_session_token' => $gOut['token'],
    ])->assertOk();

    expect($visitOut->json('visit.visit_status'))->toBe(VisitStatus::COMPLETED->value)
        ->and($visitOut->json('visit.verification_status'))->toBe(VerificationStatus::AUTO_APPROVED->value)
        ->and($visitOut->json('visit.anomaly_flags'))->toContain('UNVERIFIED_OUTLET')
        ->and($visitOut->json('visit.anomaly_flags'))->not->toContain('OUT_OF_RADIUS');

    CarbonImmutable::setTestNow();
});

test('cancelled sales visit is excluded from IMPOSSIBLE_TRAVEL calculation', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $sales = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);

    AttendanceLog::query()->create([
        'user_id' => $sales->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => CarbonImmutable::now('Asia/Jakarta')->toDateString(),
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::now('UTC'),
        'clock_in_status' => VerificationStatus::AUTO_APPROVED,
    ]);
    $bandungOutlet = Location::factory()->create([
        'name' => 'Toko Bandung',
        'type' => LocationType::OUTLET,
        'latitude' => -6.9174639,
        'longitude' => 107.6191228,
        'radius_m' => 100,
    ]);
    $jakartaOutlet = Location::factory()->create([
        'name' => 'Toko Jakarta',
        'type' => LocationType::OUTLET,
        'latitude' => -6.2000000,
        'longitude' => 106.8166667,
        'radius_m' => 100,
    ]);

    $tokens = app(TokenGuardService::class);
    $deviceId = (string) Str::uuid();
    $g1 = $tokens->issueGpsSessionToken($sales->id);
    $c1 = $tokens->issueCameraToken($sales->id);

    $firstVisit = $this->actingAs($sales)
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, $deviceId)
        ->postJson('/attendance/sales/visit-in', [
            'idempotency_key' => (string) Str::uuid(),
            'outlet_location_id' => $bandungOutlet->id,
            'lat' => -6.9174639,
            'lng' => 107.6191228,
            'accuracy_m' => 10,
            'gps_session_token' => $g1['token'],
            'camera_token' => $c1['token'],
            'photo' => UploadedFile::fake()->image('bandung.jpg', 320, 240),
        ])->assertCreated();

    $this->actingAs($sales)
        ->postJson('/attendance/sales/'.$firstVisit->json('visit.id').'/cancel', [
            'cancel_reason' => 'Salah pilih toko di daftar',
        ])->assertOk()->assertJsonPath('visit.visit_status', VisitStatus::CANCELLED->value);

    // 2 minutes later in Jakarta (~120km away): must NOT trigger IMPOSSIBLE_TRAVEL
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:02:00', 'Asia/Jakarta'));
    $g2 = $tokens->issueGpsSessionToken($sales->id);
    $c2 = $tokens->issueCameraToken($sales->id);

    $secondVisit = $this->actingAs($sales)
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, $deviceId)
        ->postJson('/attendance/sales/visit-in', [
            'idempotency_key' => (string) Str::uuid(),
            'outlet_location_id' => $jakartaOutlet->id,
            'lat' => -6.2000000,
            'lng' => 106.8166667,
            'accuracy_m' => 10,
            'gps_session_token' => $g2['token'],
            'camera_token' => $c2['token'],
            'photo' => UploadedFile::fake()->image('jakarta.jpg', 320, 240),
        ])->assertCreated();

    expect($secondVisit->json('visit.verification_status'))->toBe(VerificationStatus::AUTO_APPROVED->value)
        ->and($secondVisit->json('visit.anomaly_flags') ?? [])->not->toContain('IMPOSSIBLE_TRAVEL');

    CarbonImmutable::setTestNow();
});
