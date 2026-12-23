<?php

use App\Enums\LocationStatus;
use App\Enums\LocationType;
use App\Enums\UserRole;
use App\Models\Location;
use App\Models\SalesVisit;
use App\Models\User;
use Carbon\CarbonImmutable;

test('master data users expose only masked identity and bank values', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'status' => LocationStatus::ACTIVE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'nik_ktp' => '1234567890123456',
        'bank_account_number' => '1234567890',
        'ktp_address' => 'Jl. Rahasia No. 1',
    ]);

    $res = $this->actingAs($hr)->get('/admin/master-data')->assertOk();
    $users = $res->original->getData()['page']['props']['users'];
    $row = collect($users)->firstWhere('id', $employee->id);

    expect($row)->not->toHaveKey('nik_ktp')
        ->and($row)->not->toHaveKey('bank_account_number')
        ->and($row)->not->toHaveKey('ktp_address')
        ->and($row['nik_ktp_masked'])->toBe('************3456')
        ->and($row['bank_account_number_masked'])->toBe('******7890');

    $serialized = $employee->fresh()->toArray();

    expect($serialized)->not->toHaveKey('nik_ktp')
        ->and($serialized)->not->toHaveKey('bank_account_number')
        ->and($serialized)->not->toHaveKey('ktp_address')
        ->and($employee->fresh()->nik_ktp)->toBe('1234567890123456');
});

test('office attendance visit data hides exact outlet coordinates', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'status' => LocationStatus::ACTIVE]);
    $outlet = Location::factory()->create([
        'type' => LocationType::OUTLET,
        'status' => LocationStatus::ACTIVE,
        'latitude' => -6.2,
        'longitude' => 106.8,
        'radius_m' => 100,
    ]);
    $employee = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);
    SalesVisit::query()->create([
        'user_id' => $employee->id,
        'outlet_location_id' => $outlet->id,
        'source' => 'APP',
        'visit_date' => CarbonImmutable::now('Asia/Jakarta')->toDateString(),
        'visit_in_at' => now('UTC'),
        'visit_status' => 'IN_PROGRESS',
        'verification_status' => 'AUTO_APPROVED',
    ]);

    $this->actingAs($employee)->get('/attendance/office?tab=kunjungan')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('visitData.activeVisit')
            ->missing('visitData.activeVisit.outlet_location.latitude')
            ->missing('visitData.activeVisit.outlet_location.longitude')
        );
});

test('update user rejects a null shift pattern even on partial updates', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'status' => LocationStatus::ACTIVE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);

    $this->actingAs($hr)->patchJson("/admin/users/{$employee->id}", [
        'default_shift_pattern_id' => null,
    ])->assertUnprocessable()->assertJsonValidationErrors('default_shift_pattern_id');
});

test('office visit cancel quota uses the shared daily limit', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'status' => LocationStatus::ACTIVE]);
    $outlet = Location::factory()->create(['type' => LocationType::OUTLET, 'status' => LocationStatus::ACTIVE]);
    $employee = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);

    foreach ([1, 2] as $i) {
        SalesVisit::query()->create([
            'user_id' => $employee->id,
            'outlet_location_id' => $outlet->id,
            'source' => 'APP',
            'visit_date' => CarbonImmutable::now('Asia/Jakarta')->toDateString(),
            'visit_in_at' => now('UTC')->addMinutes($i),
            'visit_status' => 'CANCELLED',
            'verification_status' => 'AUTO_APPROVED',
        ]);
    }

    $res = $this->actingAs($employee)->get('/attendance/office')->assertOk();
    expect($res->original->getData()['page']['props']['visitData']['cancelQuotaRemaining'])->toBe(1);
});

test('employee directory escapes like wildcards in search', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'status' => LocationStatus::ACTIVE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    User::factory()->create(['name' => 'Literal Percent % User', 'office_location_id' => $office->id]);

    $res = $this->actingAs($hr)->get('/admin/employees?search=%25')->assertOk();
    expect($res->original->getData()['page']['props']['users'])->toHaveCount(1);
});
