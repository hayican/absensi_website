<?php

use App\Enums\LocationType;
use App\Enums\UserRole;
use App\Models\Location;
use App\Models\User;

function loginHrUser(): User
{
    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);

    return User::factory()->create([
        'role' => UserRole::HR_ADMIN,
        'office_location_id' => $office->id,
        'password' => 'password',
        'must_change_password' => false,
        'is_active' => true,
    ]);
}

test('HR login on mobile device lands on absen saya', function () {
    $hr = loginHrUser();

    $this->withHeader('User-Agent', 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Mobile')
        ->post('/login', ['email' => $hr->email, 'password' => 'password'])
        ->assertRedirect('/admin/absen-saya');
});

test('HR login on desktop device lands on admin dashboard', function () {
    $hr = loginHrUser();

    $this->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120')
        ->post('/login', ['email' => $hr->email, 'password' => 'password'])
        ->assertRedirect('/admin/dashboard');
});
