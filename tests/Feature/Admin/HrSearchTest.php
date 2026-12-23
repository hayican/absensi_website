<?php

use App\Enums\HolidayType;
use App\Enums\LeaveStatus;
use App\Enums\LeaveType;
use App\Enums\LocationStatus;
use App\Enums\LocationType;
use App\Enums\UserRole;
use App\Models\ActivityCategory;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\Location;
use App\Models\Shift;
use App\Models\ShiftPattern;
use App\Models\User;

test('non-HR users cannot access global search', function () {
    $employee = User::factory()->create(['role' => UserRole::EMPLOYEE]);

    $this->actingAs($employee)
        ->getJson('/admin/search?q=budi')
        ->assertForbidden();
});

test('queries shorter than two characters return empty result groups', function () {
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN]);

    $this->actingAs($hr)
        ->getJson('/admin/search?q=a')
        ->assertOk()
        ->assertJsonPath('query', 'a')
        ->assertJsonPath('results.users', [])
        ->assertJsonPath('results.locations', [])
        ->assertJsonPath('results.shifts', [])
        ->assertJsonPath('results.holidays', [])
        ->assertJsonPath('results.categories', [])
        ->assertJsonPath('results.leaves', []);
});

test('HR search finds users, outlets, shifts, patterns, holidays, categories, and leaves', function () {
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN]);
    $target = User::factory()->create([
        'nik' => 'NIK-FIND',
        'name' => 'Nama Find',
        'email' => 'find@example.com',
        'organization' => 'Org Find',
        'job_position' => 'Job Find',
        'office_location_id' => Location::factory()->create()->id,
    ]);

    $outlet = Location::factory()->create([
        'type' => LocationType::OUTLET,
        'code' => 'OUT-FIND',
        'name' => 'Toko Find',
        'address' => 'Jl. Find',
        'status' => LocationStatus::ACTIVE,
    ]);
    $office = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'code' => 'OFF-FIND',
        'name' => 'Kantor Find',
        'status' => LocationStatus::ACTIVE,
    ]);

    Shift::query()->create([
        'code' => 'SHIFT-FIND',
        'name' => 'Shift Find',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
        'grace_period_minutes' => 10,
        'auto_close_hours' => 5,
        'is_active' => true,
    ]);
    ShiftPattern::query()->create([
        'name' => 'Pola Find',
        'is_active' => true,
    ]);

    Holiday::query()->create([
        'holiday_date' => '2026-12-25',
        'description' => 'Libur Find',
        'holiday_type' => HolidayType::NATIONAL,
    ]);
    ActivityCategory::query()->create([
        'name' => 'Kategori Find',
        'exempt_short_duration' => false,
        'is_active' => true,
    ]);
    LeaveRequest::query()->create([
        'user_id' => $target->id,
        'type' => LeaveType::IZIN,
        'start_date' => '2026-12-01',
        'end_date' => '2026-12-01',
        'total_days' => 1,
        'reason' => 'Keperluan Find',
        'status' => LeaveStatus::PENDING,
    ]);

    $response = $this->actingAs($hr)->getJson('/admin/search?q=Find')->assertOk();
    $results = $response->json('results');

    expect(collect($results['users'])->pluck('nik'))->toContain('NIK-FIND')
        ->and(collect($results['locations'])->pluck('code'))->toContain('OUT-FIND')
        ->and(collect($results['locations'])->pluck('code'))->toContain('OFF-FIND')
        ->and(collect($results['shifts'])->pluck('kind'))->toContain('shift')
        ->and(collect($results['shifts'])->pluck('kind'))->toContain('pattern')
        ->and(collect($results['holidays'])->pluck('description'))->toContain('Libur Find')
        ->and(collect($results['categories'])->pluck('name'))->toContain('Kategori Find')
        ->and(collect($results['leaves'])->pluck('user_nik'))->toContain('NIK-FIND')
        ->and($results['users'][0])->not->toHaveKeys(['password', 'remember_token']);

    $outletResult = collect($results['locations'])->firstWhere('code', 'OUT-FIND');
    expect($outletResult['href'])->toBe('/admin/master-data?tab=outlets&q=OUT-FIND');

    $userResult = collect($results['users'])->firstWhere('nik', 'NIK-FIND');
    expect($userResult['href'])->toBe('/admin/employees?search=NIK-FIND');

    $officeResult = collect($results['locations'])->firstWhere('code', 'OFF-FIND');
    expect($officeResult['href'])->toBe('/admin/master-data?tab=offices');
});

test('HR search limits each result group to five', function () {
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN]);
    $office = Location::factory()->create(['type' => LocationType::OFFICE]);
    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
    ]);

    for ($i = 0; $i < 6; $i++) {
        User::factory()->create([
            'nik' => 'LIMITU'.$i,
            'name' => 'BatchFind User '.$i,
            'office_location_id' => $office->id,
        ]);

        Location::factory()->create([
            'type' => LocationType::OUTLET,
            'code' => 'LIMITO'.$i,
            'name' => 'BatchFind Outlet '.$i,
        ]);

        Shift::query()->create([
            'code' => 'LIMITS'.$i,
            'name' => 'BatchFind Shift '.$i,
            'start_time' => '08:00:00',
            'end_time' => '16:00:00',
            'grace_period_minutes' => 10,
            'auto_close_hours' => 5,
            'is_active' => true,
        ]);

        Holiday::query()->create([
            'holiday_date' => '2026-12-0'.($i + 1),
            'description' => 'BatchFind Holiday '.$i,
            'holiday_type' => HolidayType::NATIONAL,
        ]);

        ActivityCategory::query()->create([
            'name' => 'BatchFind Category '.$i,
            'exempt_short_duration' => false,
            'is_active' => true,
        ]);

        LeaveRequest::query()->create([
            'user_id' => $employee->id,
            'type' => LeaveType::IZIN,
            'start_date' => '2026-12-0'.($i + 1),
            'end_date' => '2026-12-0'.($i + 1),
            'total_days' => 1,
            'reason' => 'BatchFind Leave '.$i,
            'status' => LeaveStatus::PENDING,
        ]);
    }

    $results = $this->actingAs($hr)
        ->getJson('/admin/search?q=BatchFind')
        ->assertOk()
        ->json('results');

    foreach (['users', 'locations', 'shifts', 'holidays', 'categories', 'leaves'] as $group) {
        expect($results[$group])->toHaveCount(5);
    }
});

test('LIKE wildcards in the search term do not match every row', function () {
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN]);
    User::factory()->count(3)->create();

    foreach (['%%', '__'] as $term) {
        $results = $this->actingAs($hr)
            ->getJson('/admin/search?q='.urlencode($term))
            ->assertOk()
            ->json('results');

        foreach (['users', 'locations', 'shifts', 'holidays', 'categories', 'leaves'] as $group) {
            expect($results[$group])->toBe([]);
        }
    }
});
