<?php

use App\Enums\AuditAction;
use App\Enums\LocationStatus;
use App\Enums\LocationType;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Location;
use App\Models\Shift;
use App\Models\ShiftPattern;
use App\Models\User;
use App\Services\AuditLogger;
use Inertia\Testing\AssertableInertia as Assert;

function profileWizardPayload(Location $office, ShiftPattern $pattern, array $overrides = []): array
{
    return array_merge([
        'nik' => 'EMPW001',
        'name' => 'Wizard Employee',
        'email' => 'wizard.emp@example.com',
        'phone' => '081234567890',
        'nik_ktp' => '1234567890123456',
        'birth_date' => '2000-01-01',
        'marital_status' => 'BELUM_MENIKAH',
        'religion' => 'ISLAM',
        'ktp_address' => 'Jl. KTP No. 1',
        'current_address' => 'Jl. Domisili No. 2',
        'password' => 'TempPass123!',
        'password_confirmation' => 'TempPass123!',
        'role' => UserRole::EMPLOYEE->value,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => $pattern->id,
        'join_date' => '2026-01-10',
        'employment_status' => 'KONTRAK',
        'contract_end_date' => '2026-12-31',
        'bank_account_number' => '1234567890',
        'bank_name' => 'BCA',
    ], $overrides);
}

test('employee wizard resolves missing shift pattern from office or active fallback', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'status' => LocationStatus::ACTIVE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $shift = Shift::query()->create(['code' => 'WS', 'name' => 'Wizard Shift', 'start_time' => '08:00:00', 'end_time' => '16:00:00']);
    $pattern = ShiftPattern::query()->create([
        'name' => 'Wizard Pattern', 'mon_shift_id' => $shift->id, 'tue_shift_id' => $shift->id,
        'wed_shift_id' => $shift->id, 'thu_shift_id' => $shift->id, 'fri_shift_id' => $shift->id,
    ]);

    $res = $this->actingAs($hr)->postJson('/admin/users', profileWizardPayload($office, $pattern, [
        'default_shift_pattern_id' => null,
    ]))->assertCreated();

    expect(User::query()->findOrFail($res->json('user.id'))->default_shift_pattern_id)->toBe($pattern->id);
});

test('employee wizard creates full profile, masks personal data, and exposes detail', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'status' => LocationStatus::ACTIVE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $shift = Shift::query()->create(['code' => 'WS2', 'name' => 'Wizard Shift 2', 'start_time' => '08:00:00', 'end_time' => '16:00:00']);
    $pattern = ShiftPattern::query()->create([
        'name' => 'Wizard Pattern 2', 'mon_shift_id' => $shift->id, 'tue_shift_id' => $shift->id,
        'wed_shift_id' => $shift->id, 'thu_shift_id' => $shift->id, 'fri_shift_id' => $shift->id,
    ]);

    $res = $this->actingAs($hr)->postJson('/admin/users', profileWizardPayload($office, $pattern))->assertCreated();
    $created = User::query()->findOrFail($res->json('user.id'));

    expect($created->phone)->toBe('081234567890')
        ->and($created->nik_ktp)->toBe('1234567890123456')
        ->and($created->contract_end_date->toDateString())->toBe('2026-12-31')
        ->and($created->must_change_password)->toBeTrue();

    $indexRes = $this->actingAs($hr)->get('/admin/employees')->assertOk();
    $indexUsers = $indexRes->original->getData()['page']['props']['users'];
    $row = collect($indexUsers)->firstWhere('nik', 'EMPW001');

    expect($row['nik_ktp_masked'])->toBe('************3456')
        ->and($row['bank_account_number_masked'])->toBe('******7890');

    $this->actingAs($hr)->getJson("/admin/employees/{$created->id}")
        ->assertOk()
        ->assertJsonPath('nik_ktp', '1234567890123456')
        ->assertJsonPath('bank_account_number', '1234567890')
        ->assertJsonPath('birth_date', '2000-01-01');
});

test('employee directory defaults to active and supports inactive and all filters', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'status' => LocationStatus::ACTIVE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $active = User::factory()->create(['name' => 'Karyawan Aktif', 'office_location_id' => $office->id, 'is_active' => true]);
    $inactive = User::factory()->create(['name' => 'Karyawan Resign', 'office_location_id' => $office->id, 'is_active' => false]);

    $default = $this->actingAs($hr)->get('/admin/employees')->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/EmployeeProfiles')
            ->where('filters.is_active', '1'));
    $defaultNames = collect($default->original->getData()['page']['props']['users'])->pluck('name');

    expect($defaultNames)->toContain($active->name)->not->toContain($inactive->name);

    $inactiveResponse = $this->actingAs($hr)->get('/admin/employees?is_active=0')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('filters.is_active', '0'));
    $inactiveNames = collect($inactiveResponse->original->getData()['page']['props']['users'])->pluck('name');

    expect($inactiveNames)->toContain($inactive->name)->not->toContain($active->name);

    $allResponse = $this->actingAs($hr)->get('/admin/employees?is_active=all')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('filters.is_active', 'all'));
    $allNames = collect($allResponse->original->getData()['page']['props']['users'])->pluck('name');

    expect($allNames)->toContain($active->name)->toContain($inactive->name);
});

test('audit trail redacts nik ktp and bank account number', function () {
    $user = User::factory()->create();
    app(AuditLogger::class)->log(
        actorId: $user->id,
        entity: 'users',
        recordId: $user->id,
        action: AuditAction::UPDATE,
        newValues: ['nik_ktp' => '1234567890123456', 'bank_account_number' => '1234567890', 'phone' => '08123'],
    );

    $log = AuditLog::query()->latest('id')->firstOrFail();
    expect($log->new_values)->not->toHaveKey('nik_ktp')
        ->and($log->new_values)->not->toHaveKey('bank_account_number')
        ->and($log->new_values['phone'])->toBe('08123');
});

test('personal profile is read-only and includes employment data', function () {
    $employee = User::factory()->create([
        'nik_ktp' => '9999888877776666',
        'bank_account_number' => '5555666677',
        'employment_status' => 'KONTRAK',
        'contract_end_date' => '2026-06-30',
    ]);

    $this->actingAs($employee)->get('/settings/profile')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('employeeProfile.nik_ktp', '9999888877776666')
            ->where('employeeProfile.bank_account_number', '5555666677')
            ->where('employeeProfile.employment_status', 'KONTRAK')
        );

    $this->actingAs($employee)->patch('/settings/profile', ['name' => 'Nope'])->assertStatus(405);
});
