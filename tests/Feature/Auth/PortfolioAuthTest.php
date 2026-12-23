<?php

use App\Enums\UserRole;
use App\Http\Middleware\EnsureSingleSession;
use App\Models\User;
use App\Services\LoginThrottleService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Inertia\Testing\AssertableInertia;

test('users can login using NIK or email and are redirected by role', function () {
    $office = User::factory()->create([
        'nik' => 'OFF100',
        'email' => 'off100@example.com',
        'role' => UserRole::EMPLOYEE,
    ]);

    $this->post('/login', [
        'email' => 'OFF100',
        'password' => 'password',
    ])->assertRedirect('/attendance/office');

    $this->assertAuthenticatedAs($office);
    $this->post('/logout');

    $sales = User::factory()->create([
        'nik' => 'SLS100',
        'email' => 'sls100@example.com',
        'role' => UserRole::EMPLOYEE,
    ]);

    $this->post('/login', [
        'email' => 'sls100@example.com',
        'password' => 'password',
    ])->assertRedirect('/attendance/office');

    $this->assertAuthenticatedAs($sales);
    $this->post('/logout');

    $hr = User::factory()->create([
        'nik' => 'HR100',
        'email' => 'hr100@example.com',
        'role' => UserRole::HR_ADMIN,
    ]);

    $this->post('/login', [
        'email' => 'HR100',
        'password' => 'password',
    ])->assertRedirect('/admin/dashboard');

    $this->assertAuthenticatedAs($hr);
});

test('5 failed logins lock only that NIK+IP combination and unlockUser clears the lock', function () {
    $user = User::factory()->create(['nik' => 'OFF200']);

    for ($i = 0; $i < 5; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
            ->post('/login', [
                'email' => 'OFF200',
                'password' => 'wrong-password',
            ])->assertSessionHasErrors('email');
    }

    // Locked on 10.0.0.1 even with correct password
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
        ->post('/login', [
            'email' => 'OFF200',
            'password' => 'password',
        ])->assertSessionHasErrors('email');

    $this->assertGuest();

    // Another IP is NOT locked
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])
        ->post('/login', [
            'email' => 'OFF200',
            'password' => 'password',
        ])->assertRedirect('/attendance/office');

    $this->post('/logout');

    // HR unlocks account via version increment -> 10.0.0.1 can login again
    app(LoginThrottleService::class)->unlockUser($user->id);

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
        ->post('/login', [
            'email' => 'OFF200',
            'password' => 'password',
        ])->assertRedirect('/attendance/office');
});

test('fifth failed login immediately shows dynamic lockout message', function () {
    $user = User::factory()->create(['nik' => 'OFF201']);
    $invalid = 'Kredensial yang dimasukkan tidak cocok dengan catatan kami.';

    for ($i = 0; $i < 4; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])
            ->post('/login', [
                'email' => 'OFF201',
                'password' => 'wrong-password',
            ])->assertSessionHasErrors(['email' => $invalid]);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])
        ->post('/login', [
            'email' => 'OFF201',
            'password' => 'wrong-password',
        ])->assertSessionHasErrors(['email' => 'Akun terkunci sementara karena terlalu banyak percobaan login gagal. Coba lagi dalam 15 menit atau hubungi HR Admin untuk buka kunci.']);

    $this->assertGuest();

    $remaining = app(LoginThrottleService::class)->remainingLockSeconds('OFF201', '10.0.0.9', $user->id);
    expect($remaining)->toBeGreaterThan(840)->toBeLessThanOrEqual(900);
});

test('inactive user cannot login and is logged out on active request', function () {
    $user = User::factory()->create([
        'nik' => 'OFF300',
        'is_active' => false,
    ]);

    $this->post('/login', [
        'email' => 'OFF300',
        'password' => 'password',
    ])->assertSessionHasErrors([
        'email' => 'Akun Anda sudah dinonaktifkan. Hubungi HR.',
    ]);

    $this->assertGuest();

    $this->post('/login', [
        'email' => 'OFF300',
        'password' => 'wrong-password',
    ])->assertSessionHasErrors([
        'email' => 'Kredensial yang dimasukkan tidak cocok dengan catatan kami.',
    ]);

    $this->assertGuest();

    // Simulate already-logged-in user deactivated by HR
    $this->actingAs($user)
        ->get('/attendance/office')
        ->assertRedirect('/login');

    $this->assertGuest();
});

test('user with must_change_password is forced to security page', function () {
    $user = User::factory()->create([
        'must_change_password' => true,
        'role' => UserRole::EMPLOYEE,
    ]);

    $this->actingAs($user)
        ->get('/attendance/office')
        ->assertRedirect('/change-password');

    $this->actingAs($user)
        ->get('/settings/security')
        ->assertRedirect('/change-password');

    $this->actingAs($user)
        ->get('/change-password')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/ForcePasswordChange')
            ->has('passwordRules'));

    $notForced = User::factory()->create([
        'must_change_password' => false,
        'role' => UserRole::EMPLOYEE,
        'consent_accepted_at' => now(),
    ]);

    $this->actingAs($notForced)
        ->get('/change-password')
        ->assertRedirect('/dashboard');
});

test('user without consent is redirected to UU PDP consent page and decline logs out', function () {
    $user = User::factory()->create([
        'consent_accepted_at' => null,
        'role' => UserRole::EMPLOYEE,
    ]);

    $this->actingAs($user)
        ->get('/attendance/office')
        ->assertRedirect('/consent');

    $this->actingAs($user)
        ->post('/consent/decline')
        ->assertRedirect('/login')
        ->assertSessionHasErrors('email');

    $this->assertGuest();

    $this->actingAs($user)
        ->post('/consent/accept')
        ->assertRedirect('/attendance/office');

    expect($user->fresh()?->consent_accepted_at)->not->toBeNull();

    $this->actingAs($user->fresh())
        ->get('/consent')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/Consent')
            ->where('readOnly', true)
            ->where('consentedAt', $user->fresh()?->consent_accepted_at?->toIso8601String())
        );
});

test('role middleware allows unified employees on attendance routes and blocks admin', function () {
    $employee = User::factory()->create(['role' => UserRole::EMPLOYEE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN]);

    $this->actingAs($employee)->get('/attendance/office')->assertOk();
    $this->actingAs($employee)->get('/attendance/sales')->assertRedirect('/attendance/office?tab=kunjungan');
    $this->actingAs($employee)->get('/admin/dashboard')->assertForbidden();

    $this->actingAs($hr)->get('/admin/dashboard')->assertOk();
    $this->actingAs($hr)->get('/attendance/office')->assertOk();
    $this->actingAs($hr)->get('/attendance/sales')->assertRedirect('/attendance/office?tab=kunjungan');
});

test('first-time login enforces password change before UU PDP consent and office access', function () {
    $user = User::factory()->create([
        'nik' => 'OFF901',
        'role' => UserRole::EMPLOYEE,
        'must_change_password' => true,
        'consent_accepted_at' => null,
    ]);

    $this->post('/login', [
        'email' => 'OFF901',
        'password' => 'password',
    ])->assertRedirect('/attendance/office');

    Cache::forget(EnsureSingleSession::key($user->id));

    $this->actingAs($user)
        ->get('/attendance/office')
        ->assertRedirect('/change-password');

    $this->actingAs($user)
        ->get('/settings/security')
        ->assertRedirect('/change-password');

    $this->actingAs($user)
        ->get('/change-password')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/ForcePasswordChange')
            ->has('passwordRules')
        );

    $this->actingAs($user)
        ->put('/settings/password', [
            'current_password' => 'password',
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ])->assertRedirect('/dashboard');

    Cache::forget(EnsureSingleSession::key($user->id));

    $user = $user->fresh();
    expect($user?->must_change_password)->toBeFalse();

    $this->actingAs($user)
        ->get('/dashboard')
        ->assertRedirect('/consent');

    $this->actingAs($user)
        ->get('/consent')
        ->assertOk();

    $this->actingAs($user)
        ->post('/consent/accept')
        ->assertRedirect('/attendance/office');

    $user = $user->fresh();
    expect($user?->consent_accepted_at)->not->toBeNull();

    $this->actingAs($user)
        ->get('/attendance/office')
        ->assertOk();
});

test('public registration and self-service password reset routes return 404', function () {
    $this->get('/register')->assertNotFound();
    $this->post('/register', [])->assertNotFound();
    $this->get('/forgot-password')->assertNotFound();
    $this->post('/forgot-password', ['email' => 'user@example.com'])->assertNotFound();
    $this->get('/reset-password/fake-token')->assertNotFound();
    $this->post('/reset-password', [])->assertNotFound();
});

test('EnsureSingleSession returns JSON 401 on API endpoints when session is replaced or revoked', function () {
    $user = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
    ]);

    Cache::put(EnsureSingleSession::key($user->id), 'other-session-id', now()->addMinutes(30));

    $this->actingAs($user)
        ->postJson('/api/tokens/gps')
        ->assertUnauthorized()
        ->assertJsonStructure(['message']);
});

test('password validation messages are Indonesian', function () {
    app()->setLocale('id');

    $rule = Password::min(12)
        ->mixedCase()
        ->letters()
        ->numbers()
        ->symbols();

    $messagesFor = fn (string $value): array => Validator::make(
        ['password' => $value],
        ['password' => $rule],
    )->errors()->get('password');

    expect(implode(' ', $messagesFor('abc')))->toContain('minimal 12 karakter')
        ->toContain('huruf besar dan satu huruf kecil')
        ->toContain('minimal satu angka')
        ->toContain('minimal satu simbol')
        ->not->toContain('must contain')
        ->and($messagesFor('ABCDEFGHIJKL'))->toContain('Kata sandi harus mengandung minimal satu huruf besar dan satu huruf kecil.')
        ->and($messagesFor('Abcdefghijkl'))->toContain('Kata sandi harus mengandung minimal satu angka.')
        ->and($messagesFor('Abcdefghijk1'))->toContain('Kata sandi harus mengandung minimal satu simbol.')
        ->and(__('validation.password.uncompromised', ['attribute' => 'Kata sandi']))->toContain('kebocoran data')
        ->and(__('validation.required', ['attribute' => 'Kata sandi']))->toBe('Kata sandi wajib diisi.');
});
