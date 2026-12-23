<?php

use App\Enums\AttendanceSource;
use App\Enums\LocationType;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Enums\VisitStatus;
use App\Models\ActivityCategory;
use App\Models\AttendanceLog;
use App\Models\Location;
use App\Models\SalesVisit;
use App\Models\User;
use App\Services\TokenGuardService;
use Carbon\CarbonImmutable;

/**
 * @return array{0: User, 1: Location, 2: SalesVisit, 3: ActivityCategory, 4: ActivityCategory, 5: User}
 */
function multiCategoryVisitFixture(bool $outside = false): array
{
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $sales = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);
    $outlet = Location::factory()->create([
        'type' => LocationType::OUTLET,
        'latitude' => -6.2,
        'longitude' => 106.8,
        'radius_m' => 100,
    ]);
    AttendanceLog::query()->create([
        'user_id' => $sales->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-12-01',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-12-01 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::AUTO_APPROVED,
    ]);
    $cat1 = ActivityCategory::query()->create(['name' => 'Cek Stok', 'exempt_short_duration' => false, 'is_active' => true]);
    $cat2 = ActivityCategory::query()->create(['name' => 'Order Barang', 'exempt_short_duration' => false, 'is_active' => true]);
    $visit = SalesVisit::query()->create([
        'user_id' => $sales->id,
        'outlet_location_id' => $outlet->id,
        'source' => AttendanceSource::APP,
        'visit_date' => '2026-12-01',
        'visit_in_at' => CarbonImmutable::parse('2026-12-01 09:00:00', 'Asia/Jakarta')->utc(),
        'visit_status' => VisitStatus::IN_PROGRESS,
        'verification_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    return [$sales, $outlet, $visit, $cat1, $cat2, $hr];
}

test('visit out accepts multiple categories without notes', function () {
    [$sales, $outlet, $visit, $cat1, $cat2] = multiCategoryVisitFixture();
    $token = app(TokenGuardService::class)->issueGpsSessionToken($sales->id);

    $this->actingAs($sales)->postJson("/attendance/sales/{$visit->id}/visit-out", [
        'idempotency_key' => (string) Str::uuid(),
        'activity_category_ids' => [$cat1->id, $cat2->id],
        'lat' => -6.2,
        'lng' => 106.8,
        'accuracy_m' => 10,
        'gps_session_token' => $token['token'],
    ])->assertOk();

    $fresh = $visit->fresh();
    expect($fresh->activity_category_ids)->toBe([$cat1->id, $cat2->id])
        ->and($fresh->activity_category_id)->toBe($cat1->id)
        ->and($fresh->visit_notes)->toBeNull();

    CarbonImmutable::setTestNow();
});

test('visit out accepts notes without category', function () {
    [$sales, $outlet, $visit] = multiCategoryVisitFixture();
    $token = app(TokenGuardService::class)->issueGpsSessionToken($sales->id);

    $this->actingAs($sales)->postJson("/attendance/sales/{$visit->id}/visit-out", [
        'idempotency_key' => (string) Str::uuid(),
        'visit_notes' => 'Toko sedang ramai, tidak ada stok',
        'lat' => -6.2,
        'lng' => 106.8,
        'accuracy_m' => 10,
        'gps_session_token' => $token['token'],
    ])->assertOk();

    $fresh = $visit->fresh();
    expect($fresh->activity_category_ids)->toBeNull()
        ->and($fresh->activity_category_id)->toBeNull()
        ->and($fresh->visit_notes)->toBe('Toko sedang ramai, tidak ada stok');

    CarbonImmutable::setTestNow();
});

test('visit out rejects empty category and notes', function () {
    [$sales, $outlet, $visit] = multiCategoryVisitFixture();
    $token = app(TokenGuardService::class)->issueGpsSessionToken($sales->id);

    $this->actingAs($sales)->postJson("/attendance/sales/{$visit->id}/visit-out", [
        'idempotency_key' => (string) Str::uuid(),
        'lat' => -6.2,
        'lng' => 106.8,
        'accuracy_m' => 10,
        'gps_session_token' => $token['token'],
    ])->assertUnprocessable()->assertJsonValidationErrors('activity_category_ids');

    CarbonImmutable::setTestNow();
});

test('visit out outside radius still requires notes of at least 10 chars', function () {
    [$sales, $outlet, $visit, $cat1] = multiCategoryVisitFixture();
    $token = app(TokenGuardService::class)->issueGpsSessionToken($sales->id);

    $this->actingAs($sales)->postJson("/attendance/sales/{$visit->id}/visit-out", [
        'idempotency_key' => (string) Str::uuid(),
        'activity_category_ids' => [$cat1->id],
        'visit_notes' => 'pendek',
        'lat' => -6.3,
        'lng' => 106.9,
        'accuracy_m' => 10,
        'gps_session_token' => $token['token'],
    ])->assertUnprocessable()->assertJsonValidationErrors('visit_notes');

    CarbonImmutable::setTestNow();
});

test('recap shows combined activity category names', function () {
    [$sales, $outlet, $visit, $cat1, $cat2, $hr] = multiCategoryVisitFixture();
    $visit->update([
        'activity_category_ids' => [$cat1->id, $cat2->id],
        'activity_category_id' => $cat1->id,
    ]);

    $res = $this->actingAs($hr)->get('/admin/rekap-harian?date=2026-12-01')->assertOk();
    $visits = $res->original->getData()['page']['props']['dailyVisits'];
    $row = collect($visits)->firstWhere('id', $visit->id);
    expect($row['activity_category'])->toBe('Cek Stok, Order Barang');

    expect($row['activity_categories'])->toBe(['Cek Stok', 'Order Barang']);

    $detail = $this->actingAs($hr)->getJson("/admin/recap/visit-detail/{$visit->id}")->assertOk();
    expect($detail->json('activity_categories'))->toBe(['Cek Stok', 'Order Barang']);

    $history = $this->actingAs($sales)->get('/attendance/history?month=2026-12')->assertOk();
    $historyRow = collect($history->original->getData()['page']['props']['salesVisits'])->firstWhere('id', $visit->id);
    expect($historyRow['activity_categories'])->toBe(['Cek Stok', 'Order Barang']);

    CarbonImmutable::setTestNow();
});

test('visit out rejects more than twenty category ids', function () {
    [$sales, $outlet, $visit] = multiCategoryVisitFixture();
    $token = app(TokenGuardService::class)->issueGpsSessionToken($sales->id);
    $ids = [];
    for ($i = 0; $i < 21; $i++) {
        $ids[] = ActivityCategory::query()->create([
            'name' => 'Cat '.$i,
            'exempt_short_duration' => false,
            'is_active' => true,
        ])->id;
    }

    $this->actingAs($sales)->postJson("/attendance/sales/{$visit->id}/visit-out", [
        'idempotency_key' => (string) Str::uuid(),
        'activity_category_ids' => $ids,
        'lat' => -6.2,
        'lng' => 106.8,
        'accuracy_m' => 10,
        'gps_session_token' => $token['token'],
    ])->assertUnprocessable()->assertJsonValidationErrors('activity_category_ids');

    CarbonImmutable::setTestNow();
});
