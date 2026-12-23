<?php

use App\Enums\UserRole;
use App\Models\Location;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

test('profile page is displayed', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get(route('profile.edit'));

    $response->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('office/Profil')
        ->where('office.name', $user->officeLocation->name)
        ->where('profilePhotoUrl', null)
    );
});

test('hr profile uses admin-specific page component', function () {
    $office = Location::factory()->create();
    $hr = User::factory()->create([
        'role' => UserRole::HR_ADMIN,
        'office_location_id' => $office->id,
    ]);

    $this->actingAs($hr)
        ->get(route('profile.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/Profil')
        );
});

test('profile information is read-only for every role', function () {
    $user = User::factory()->create([
        'name' => 'Original Name',
        'email' => 'original@example.com',
    ]);
    $originalVerifiedAt = $user->email_verified_at;

    $this->actingAs($user)
        ->patch('/settings/profile', [
            'name' => 'Test User',
            'email' => 'test@example.com',
        ])
        ->assertStatus(405);

    $user->refresh();

    expect($user->name)->toBe('Original Name')
        ->and($user->email)->toBe('original@example.com')
        ->and($user->email_verified_at?->toIso8601String())->toBe($originalVerifiedAt?->toIso8601String());
});

test('profile photo url is shared across authenticated Inertia pages', function () {
    $withoutPhoto = User::factory()->create(['reference_photo_url' => null]);
    $withoutPhotoResponse = $this->actingAs($withoutPhoto)->get('/attendance/office')->assertOk();
    $withoutPhotoProps = $withoutPhotoResponse->original->getData()['page']['props'];

    expect($withoutPhotoProps['profilePhotoUrl'])->toBeNull();

    $withPhoto = User::factory()->create(['reference_photo_url' => 'users/reference-photo.jpg']);
    $withPhotoResponse = $this->actingAs($withPhoto)->get('/attendance/office')->assertOk();
    $withPhotoUrl = $withPhotoResponse->original->getData()['page']['props']['profilePhotoUrl'];

    expect($withPhotoUrl)->toBeString()
        ->and($withPhotoUrl)->toContain('evidence/file')
        ->and($withPhotoUrl)->toContain('signature=');
});

test('settings profile and appearance require password change and consent while forced change page remains accessible', function () {
    $mustChangeUser = User::factory()->create([
        'must_change_password' => true,
        'consent_accepted_at' => null,
    ]);

    $this->actingAs($mustChangeUser)->get(route('profile.edit'))->assertRedirect('/change-password');
    $this->actingAs($mustChangeUser)->get(route('appearance.edit'))->assertRedirect('/change-password');
    $this->actingAs($mustChangeUser)->get('/settings/security')->assertRedirect('/change-password');
    $this->actingAs($mustChangeUser)->get('/change-password')->assertOk();

    $unconsentedUser = User::factory()->create([
        'must_change_password' => false,
        'consent_accepted_at' => null,
    ]);

    $this->actingAs($unconsentedUser)->get(route('profile.edit'))->assertRedirect('/consent');
    $this->actingAs($unconsentedUser)->get(route('appearance.edit'))->assertRedirect('/consent');
    $this->actingAs($unconsentedUser)->get('/settings/security')->assertOk();
});
