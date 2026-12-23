<?php

use App\Enums\AuditAction;
use App\Enums\LocationStatus;
use App\Enums\LocationType;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Division;
use App\Models\Location;
use App\Models\Shift;
use App\Models\ShiftPattern;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function revisionPattern(string $name): ShiftPattern
{
    $shift = Shift::query()->create([
        'code' => strtoupper(substr($name, 0, 4)),
        'name' => $name,
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
    ]);

    return ShiftPattern::query()->create([
        'name' => $name,
        'mon_shift_id' => $shift->id,
        'tue_shift_id' => $shift->id,
        'wed_shift_id' => $shift->id,
        'thu_shift_id' => $shift->id,
        'fri_shift_id' => $shift->id,
    ]);
}

function revisionStorePayload(Location $office, array $overrides = []): array
{
    return array_merge([
        'nik' => 'REV001',
        'name' => 'Revision Employee',
        'email' => 'revision.emp@example.com',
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
        'join_date' => '2026-01-10',
        'employment_status' => 'TETAP',
        'bank_account_number' => '1234567890',
        'bank_name' => 'BCA',
    ], $overrides);
}

test('user creation resolves shift pattern from office and syncs division name', function () {
    $pattern = revisionPattern('Office Pattern');
    $office = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'status' => LocationStatus::ACTIVE,
        'default_shift_pattern_id' => $pattern->id,
    ]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $division = Division::query()->firstOrCreate(['name' => 'Marketing'], ['is_active' => true]);

    $res = $this->actingAs($hr)->postJson('/admin/users', revisionStorePayload($office, [
        'division_id' => $division->id,
    ]))->assertCreated();

    $created = User::query()->findOrFail($res->json('user.id'));
    expect($created->default_shift_pattern_id)->toBe($pattern->id)
        ->and($created->division_id)->toBe($division->id)
        ->and($created->organization)->toBe('Marketing');
});

test('changing office applies the new office default shift pattern', function () {
    $oldPattern = revisionPattern('Old Office Pattern');
    $newPattern = revisionPattern('New Office Pattern');
    $oldOffice = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'status' => LocationStatus::ACTIVE,
        'default_shift_pattern_id' => $oldPattern->id,
    ]);
    $newOffice = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'status' => LocationStatus::ACTIVE,
        'default_shift_pattern_id' => $newPattern->id,
    ]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $oldOffice->id]);
    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $oldOffice->id,
        'default_shift_pattern_id' => $oldPattern->id,
    ]);

    $this->actingAs($hr)->patchJson("/admin/users/{$employee->id}", [
        'office_location_id' => $newOffice->id,
    ])->assertOk();

    expect($employee->fresh()->default_shift_pattern_id)->toBe($newPattern->id);
});

test('bank name must come from the standard bank list', function () {
    $pattern = revisionPattern('Bank Pattern');
    $office = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'status' => LocationStatus::ACTIVE,
        'default_shift_pattern_id' => $pattern->id,
    ]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    $this->actingAs($hr)->postJson('/admin/users', revisionStorePayload($office, [
        'bank_name' => 'Bank Tidak Ada',
    ]))->assertUnprocessable()->assertJsonValidationErrors('bank_name');
});

test('division crud guards active users, audits, and filters employee directory', function () {
    $pattern = revisionPattern('Division Pattern');
    $office = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'status' => LocationStatus::ACTIVE,
        'default_shift_pattern_id' => $pattern->id,
    ]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    $created = $this->actingAs($hr)->postJson('/admin/divisions', ['name' => 'QA Divisi'])->assertCreated();
    $divisionId = $created->json('division.id');

    $this->actingAs($hr)->patchJson("/admin/divisions/{$divisionId}", ['name' => 'QA Divisi Baru'])->assertOk();

    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'division_id' => $divisionId,
    ]);

    $this->actingAs($hr)->postJson("/admin/divisions/{$divisionId}/deactivate")
        ->assertUnprocessable()->assertJsonValidationErrors('division');

    $res = $this->actingAs($hr)->get('/admin/employees?division_id='.$divisionId)->assertOk();
    $users = $res->original->getData()['page']['props']['users'];
    expect($users)->toHaveCount(1)
        ->and($users[0]['id'])->toBe($employee->id)
        ->and($res->original->getData()['page']['props']['divisions'])->not->toBeEmpty();

    $employee->update(['is_active' => false]);
    $this->actingAs($hr)->postJson("/admin/divisions/{$divisionId}/deactivate")->assertOk();

    expect(AuditLog::query()->where('entity', 'divisions')->where('action', AuditAction::CREATE)->exists())->toBeTrue()
        ->and(Division::query()->find($divisionId)->is_active)->toBeFalse();
});

test('division patch guards active users and rename syncs organization', function () {
    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'status' => LocationStatus::ACTIVE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $division = Division::query()->create(['name' => 'Divisi Lama', 'is_active' => true]);
    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'division_id' => $division->id,
        'organization' => 'Divisi Lama',
    ]);

    $this->actingAs($hr)->patchJson("/admin/divisions/{$division->id}", ['is_active' => false])
        ->assertUnprocessable();

    $this->actingAs($hr)->patchJson("/admin/divisions/{$division->id}", ['name' => 'Divisi Baru'])
        ->assertOk();

    expect($employee->fresh()->organization)->toBe('Divisi Baru');
});

test('granting HR_ADMIN on create or promotion requires the acting HR password', function () {
    $pattern = revisionPattern('Step Pattern');
    $office = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'status' => LocationStatus::ACTIVE,
        'default_shift_pattern_id' => $pattern->id,
    ]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id, 'default_shift_pattern_id' => $pattern->id]);
    $payload = revisionStorePayload($office, ['role' => UserRole::HR_ADMIN->value]);

    $this->actingAs($hr)->postJson('/admin/users', $payload)->assertUnprocessable()->assertJsonValidationErrors('actor_password');
    $this->actingAs($hr)->postJson('/admin/users', [...$payload, 'actor_password' => 'wrong'])->assertUnprocessable()->assertJsonValidationErrors('actor_password');
    $this->actingAs($hr)->postJson('/admin/users', [...$payload, 'actor_password' => 'password'])->assertCreated();

    $this->actingAs($hr)->patchJson("/admin/users/{$employee->id}", ['role' => UserRole::HR_ADMIN->value])->assertUnprocessable();
    expect($employee->fresh()->role)->toBe(UserRole::EMPLOYEE);

    $this->actingAs($hr)->patchJson("/admin/users/{$employee->id}", ['role' => UserRole::HR_ADMIN->value, 'actor_password' => 'password'])->assertOk();
    expect($employee->fresh()->role)->toBe(UserRole::HR_ADMIN);
});

test('PII columns are encrypted at rest and nik_ktp uniqueness uses the blind index', function () {
    $user = User::factory()->create(['nik_ktp' => '3171000000009999', 'bank_account_number' => '1234567890', 'ktp_address' => 'Jl. Rahasia']);
    $raw = DB::table('users')->where('id', $user->id)->first();

    expect($raw->nik_ktp)->not->toBe('3171000000009999')
        ->and($raw->bank_account_number)->not->toBe('1234567890')
        ->and($raw->ktp_address)->not->toBe('Jl. Rahasia')
        ->and($raw->nik_ktp_hash)->toBe(User::nikKtpHash('3171000000009999'))
        ->and($user->fresh()->nik_ktp)->toBe('3171000000009999');

    $pattern = revisionPattern('Pii Pattern');
    $office = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'status' => LocationStatus::ACTIVE,
        'default_shift_pattern_id' => $pattern->id,
    ]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    $this->actingAs($hr)->postJson('/admin/users', revisionStorePayload($office, ['nik_ktp' => '3171000000009999']))
        ->assertUnprocessable()->assertJsonValidationErrors('nik_ktp');
});
