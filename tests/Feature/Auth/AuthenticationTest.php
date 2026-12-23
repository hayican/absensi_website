<?php

use App\Models\User;
use App\Services\LoginThrottleService;

test('login screen can be rendered', function () {
    $response = $this->get(route('login'));

    $response->assertOk();
});

test('users can authenticate using the login screen', function () {
    $user = User::factory()->create();

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('attendance.office', absolute: false));
});

test('users can not authenticate with invalid password', function () {
    $user = User::factory()->create();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $this->assertGuest();
});

test('users can logout', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post(route('logout'));

    $response->assertRedirect(route('home'));

    $this->assertGuest();
});

test('users are rate limited', function () {
    $user = User::factory()->create();
    $throttle = app(LoginThrottleService::class);

    for ($i = 0; $i < 5; $i++) {
        $throttle->recordFailure($user->email, '127.0.0.1', $user->id);
    }

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $response->assertSessionHasErrors('email');
});

test('middleware returns JSON status for API requests instead of redirecting', function () {
    $inactive = User::factory()->create(['is_active' => false]);
    $this->actingAs($inactive)
        ->postJson('/api/tokens/gps')
        ->assertUnauthorized()
        ->assertJsonStructure(['message']);

    $mustChange = User::factory()->create(['must_change_password' => true]);
    $this->actingAs($mustChange)
        ->postJson('/api/tokens/gps')
        ->assertForbidden()
        ->assertJsonStructure(['message']);

    $noConsent = User::factory()->create(['consent_accepted_at' => null]);
    $this->actingAs($noConsent)
        ->postJson('/api/tokens/gps')
        ->assertForbidden()
        ->assertJsonStructure(['message']);
});
