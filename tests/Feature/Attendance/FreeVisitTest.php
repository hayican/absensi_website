<?php

use App\Enums\AttendanceSource;
use App\Enums\LocationStatus;
use App\Enums\LocationType;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Enums\VisitStatus;
use App\Models\AttendanceLog;
use App\Models\Location;
use App\Models\SalesVisit;
use App\Models\User;
use App\Services\TokenGuardService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function freeVisitEmployee(): User
{
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);
    AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'clock_in_at' => CarbonImmutable::parse('2026-11-23 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::AUTO_APPROVED,
        'is_active_attempt' => 1,
    ]);

    return $employee;
}

/** @param array<string, mixed> $overrides */
function postFreeVisitIn(User $employee, array $overrides = [])
{
    $tokens = app(TokenGuardService::class);

    return test()->actingAs($employee)->postJson('/attendance/sales/visit-in', array_merge([
        'idempotency_key' => (string) Str::uuid(),
        'place_name' => 'PT Maju Jaya',
        'place_kind' => 'PERUSAHAAN',
        'notes' => 'Presentasi penawaran',
        'lat' => -6.2000000,
        'lng' => 106.8166667,
        'accuracy_m' => 12,
        'gps_session_token' => $tokens->issueGpsSessionToken($employee->id)['token'],
        'camera_token' => $tokens->issueCameraToken($employee->id)['token'],
        'photo' => UploadedFile::fake()->image('v.jpg', 320, 240),
    ], $overrides));
}

test('free visit to an unregistered place is auto approved without creating a location', function () {
    $employee = freeVisitEmployee();
    $locationsBefore = Location::query()->where('code', 'not like', Location::FREE_VISIT_CODE_PREFIX.'%')->count();

    $res = postFreeVisitIn($employee)->assertCreated();

    expect($res->json('visit.verification_status'))->toBe(VerificationStatus::AUTO_APPROVED->value)
        ->and($res->json('visit.place_name'))->toBe('PT Maju Jaya')
        ->and($res->json('visit.anomaly_flags'))->toContain('FREE_PLACE')
        ->and($res->json('visit.anomaly_flags'))->not->toContain('EXACT_CENTER_COORDS');
    expect(Location::query()->where('code', 'not like', Location::FREE_VISIT_CODE_PREFIX.'%')->count())->toBe($locationsBefore)
        ->and(Location::query()->withoutPlaceholders()->where('status', LocationStatus::INACTIVE)->count())->toBe(0);
});

test('free visit-out stays approved at the same spot and is not flagged as exact centre', function () {
    $employee = freeVisitEmployee();
    $visitId = (int) postFreeVisitIn($employee)->assertCreated()->json('visit.id');

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:30:00', 'Asia/Jakarta'));
    $out = $this->actingAs($employee)->postJson("/attendance/sales/{$visitId}/visit-out", [
        'idempotency_key' => (string) Str::uuid(),
        'visit_notes' => 'Selesai presentasi',
        'lat' => -6.2000000,
        'lng' => 106.8166667,
        'accuracy_m' => 5,
        'gps_session_token' => app(TokenGuardService::class)->issueGpsSessionToken($employee->id)['token'],
    ])->assertOk();

    expect($out->json('visit.visit_status'))->toBe(VisitStatus::COMPLETED->value)
        ->and($out->json('visit.verification_status'))->toBe(VerificationStatus::AUTO_APPROVED->value)
        ->and($out->json('visit.anomaly_flags'))->not->toContain('EXACT_CENTER_COORDS');
});

test('free visit requires purpose, valid kind and good gps accuracy', function () {
    $employee = freeVisitEmployee();

    postFreeVisitIn($employee, ['notes' => null])->assertUnprocessable()->assertJsonValidationErrors('notes');
    postFreeVisitIn($employee, ['place_kind' => 'TOKO'])->assertUnprocessable()->assertJsonValidationErrors('place_kind');
    postFreeVisitIn($employee, ['accuracy_m' => 80])->assertUnprocessable()->assertJsonValidationErrors('accuracy_m');
});

test('free visits are capped at three per day', function () {
    $employee = freeVisitEmployee();

    foreach (range(1, 3) as $i) {
        $visitId = (int) postFreeVisitIn($employee, ['place_name' => "Tempat {$i}"])->assertCreated()->json('visit.id');
        SalesVisit::query()->whereKey($visitId)->update(['visit_status' => VisitStatus::COMPLETED, 'visit_out_at' => now()]);
    }

    postFreeVisitIn($employee, ['place_name' => 'Tempat 4'])->assertUnprocessable()->assertJsonValidationErrors('visit');
});

test('free visit near a registered outlet asks for confirmation first', function () {
    $employee = freeVisitEmployee();
    Location::factory()->create([
        'type' => LocationType::OUTLET,
        'status' => LocationStatus::ACTIVE,
        'name' => 'Toko Sebelah',
        'latitude' => -6.2000500,
        'longitude' => 106.8166700,
    ]);

    $res = postFreeVisitIn($employee)->assertStatus(409);
    expect($res->json('free_visit_nearby'))->toBeTrue()
        ->and($res->json('nearby_outlets.0.name'))->toBe('Toko Sebelah');

    postFreeVisitIn($employee, ['confirm_duplicate' => true])->assertCreated();
});

test('HR can retract an auto approved visit with a reason but not approve it twice', function () {
    $employee = freeVisitEmployee();
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN]);
    $visitId = (int) postFreeVisitIn($employee)->assertCreated()->json('visit.id');
    SalesVisit::query()->whereKey($visitId)->update(['visit_status' => VisitStatus::COMPLETED, 'visit_out_at' => now()]);

    $this->actingAs($hr)->postJson("/admin/visits/{$visitId}/review", ['decision' => 'REJECTED'])
        ->assertUnprocessable()->assertJsonValidationErrors('reject_reason');

    $this->actingAs($hr)->postJson("/admin/visits/{$visitId}/review", ['decision' => 'REJECTED', 'reject_reason' => 'Foto tidak sesuai'])->assertOk();
    expect(SalesVisit::query()->findOrFail($visitId)->verification_status)->toBe(VerificationStatus::REJECTED);

    $this->actingAs($hr)->postJson("/admin/visits/{$visitId}/review", ['decision' => 'APPROVED'])->assertUnprocessable();
});

test('HR promotes a free place to a registered outlet that employees can then pick', function () {
    $employee = freeVisitEmployee();
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN]);
    $visitId = (int) postFreeVisitIn($employee)->assertCreated()->json('visit.id');

    $this->actingAs($employee)->postJson("/admin/visits/{$visitId}/promote-place", ['name' => 'X', 'address' => 'Y', 'radius_m' => 100])->assertForbidden();

    $this->actingAs($hr)->postJson("/admin/visits/{$visitId}/promote-place", [
        'name' => 'PT Maju Jaya',
        'address' => 'Jl. Sudirman 1',
        'radius_m' => 100,
    ])->assertCreated();

    $visit = SalesVisit::query()->findOrFail($visitId);
    expect($visit->place_name)->toBeNull()
        ->and($visit->outletLocation->name)->toBe('PT Maju Jaya')
        ->and($visit->outletLocation->status)->toBe(LocationStatus::ACTIVE)
        ->and($visit->anomaly_flags ?? [])->not->toContain('FREE_PLACE');

    $this->actingAs($hr)->postJson("/admin/visits/{$visitId}/promote-place", ['name' => 'PT Maju Jaya', 'address' => 'Jl. Sudirman 1', 'radius_m' => 100])
        ->assertUnprocessable();
});

test('HR dismisses flagged visits in bulk: they leave the watch list but stay approved', function () {
    $employee = freeVisitEmployee();
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN]);
    $ids = [];
    foreach (['A', 'B'] as $name) {
        $ids[] = (int) postFreeVisitIn($employee, ['place_name' => "Tempat {$name}"])->assertCreated()->json('visit.id');
        SalesVisit::query()->whereKey(end($ids))->update(['visit_status' => VisitStatus::COMPLETED, 'visit_out_at' => now()]);
    }

    $watch = fn () => collect($this->actingAs($hr)->get('/admin/rekap-harian')->assertOk()->viewData('page')['props']['watchVisits'] ?? [])->pluck('id')->all();
    expect($watch())->toEqualCanonicalizing($ids);

    $this->actingAs($employee)->postJson('/admin/visits/dismiss-watch', ['ids' => $ids])->assertForbidden();
    $this->actingAs($hr)->postJson('/admin/visits/dismiss-watch', ['ids' => [$ids[0]]])->assertOk()->assertJsonPath('dismissed', 1);

    expect($watch())->toBe([$ids[1]])
        ->and(SalesVisit::query()->findOrFail($ids[0])->verification_status)->toBe(VerificationStatus::AUTO_APPROVED);
});

test('HR bulk closes and bulk retracts watch visits from recap', function () {
    $employee = freeVisitEmployee();
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN]);

    $ids = [];
    foreach (range(1, 3) as $visitRow) {
        $visitId = (int) postFreeVisitIn($employee, ['place_name' => "Tempat Bulk {$visitRow}"])->assertCreated()->json('visit.id');
        SalesVisit::query()->whereKey($visitId)->update(['visit_status' => VisitStatus::COMPLETED, 'visit_out_at' => now()]);
        $ids[] = $visitId;
    }

    $this->actingAs($employee)->postJson('/admin/visits/bulk-watch', ['ids' => $ids, 'action' => 'dismiss'])->assertForbidden();

    $this->actingAs($hr)->postJson('/admin/visits/bulk-watch', ['ids' => [$ids[0], $ids[1]], 'action' => 'dismiss'])
        ->assertOk()->assertJsonPath('affected', 2);
    expect(SalesVisit::query()->findOrFail($ids[0])->isWatch())->toBeFalse()
        ->and(SalesVisit::query()->findOrFail($ids[2])->isWatch())->toBeTrue();

    $this->actingAs($hr)->postJson('/admin/visits/bulk-watch', ['ids' => [$ids[2]], 'action' => 'retract'])
        ->assertUnprocessable()->assertJsonValidationErrors('reject_reason');

    $this->actingAs($hr)->postJson('/admin/visits/bulk-watch', ['ids' => [$ids[2]], 'action' => 'retract', 'reject_reason' => 'Tidak sesuai bukti'])
        ->assertOk()->assertJsonPath('affected', 1);
    expect(SalesVisit::query()->findOrFail($ids[2])->verification_status)->toBe(VerificationStatus::REJECTED);
});

test('dismissWatch skips own and cancelled visits', function () {
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN]);
    $employee = User::factory()->create(['role' => UserRole::EMPLOYEE]);

    $outlet = Location::factory()->create(['type' => LocationType::OUTLET, 'timezone' => 'Asia/Jakarta']);

    $makeVisit = function (User $owner, string $status) use ($outlet) {
        return SalesVisit::query()->create([
            'user_id' => $owner->id,
            'outlet_location_id' => $outlet->id,
            'source' => 'APP',
            'visit_date' => CarbonImmutable::now('Asia/Jakarta')->toDateString(),
            'visit_in_at' => now('UTC'),
            'visit_status' => $status,
            'verification_status' => VerificationStatus::AUTO_APPROVED,
            'anomaly_flags' => ['FREE_PLACE'],
        ]);
    };

    $own = $makeVisit($hr, 'COMPLETED');
    $cancelled = $makeVisit($employee, 'CANCELLED');
    $normal = $makeVisit($employee, 'COMPLETED');

    $this->actingAs($hr)
        ->postJson('/admin/visits/dismiss-watch', ['ids' => [$own->id, $cancelled->id, $normal->id]])
        ->assertOk()
        ->assertJsonPath('dismissed', 1);

    expect(SalesVisit::query()->findOrFail($own->id)->watch_dismissed_at)->toBeNull()
        ->and(SalesVisit::query()->findOrFail($cancelled->id)->watch_dismissed_at)->toBeNull()
        ->and(SalesVisit::query()->findOrFail($normal->id)->watch_dismissed_at)->not->toBeNull();

    $this->actingAs($hr)
        ->postJson('/admin/visits/dismiss-watch', ['ids' => [$own->id]])
        ->assertOk()
        ->assertJsonPath('dismissed', 0);
});
