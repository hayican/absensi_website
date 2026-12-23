<?php

use App\Enums\AuditAction;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;

test('password can be updated', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from(route('security.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('security.edit'));

    expect(Hash::check('new-password', $user->refresh()->password))->toBeTrue();
});

test('correct password must be provided to update password', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from(route('security.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'wrong-password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ]);

    $response
        ->assertSessionHasErrors('current_password')
        ->assertRedirect(route('security.edit'));
});

test('new password cannot reuse current password and forced flag remains', function () {
    $user = User::factory()->create(['must_change_password' => true]);

    $this->actingAs($user)
        ->putJson(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['password' => 'Password baru harus berbeda dari password saat ini.']);

    expect($user->refresh()->must_change_password)->toBeTrue();
});

test('password update is throttled after six attempts', function () {
    $user = User::factory()->create();

    for ($attempt = 0; $attempt < 6; $attempt++) {
        $this->actingAs($user)
            ->putJson(route('user-password.update'), [
                'current_password' => 'wrong-password',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ])
            ->assertUnprocessable();
    }

    $this->actingAs($user)
        ->putJson(route('user-password.update'), [
            'current_password' => 'wrong-password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])
        ->assertTooManyRequests();
});

test('forced user can log out from change password page', function () {
    $user = User::factory()->create(['must_change_password' => true]);

    $this->actingAs($user)
        ->post('/logout')
        ->assertRedirect('/');

    $this->assertGuest();
});

test('HR admin with must_change_password is forced to change password page', function () {
    $user = User::factory()->create([
        'must_change_password' => true,
        'role' => UserRole::HR_ADMIN,
    ]);

    $this->actingAs($user)->get('/admin/dashboard')->assertRedirect('/change-password');
    $this->actingAs($user)->get('/change-password')->assertOk();
});

test('password change is audit logged without password values and rotates remember token', function () {
    $user = User::factory()->create(['must_change_password' => true]);
    $oldRememberToken = $user->remember_token;

    $this->actingAs($user)
        ->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ])
        ->assertRedirect('/dashboard');

    $user->refresh();
    expect($user->must_change_password)->toBeFalse()
        ->and($user->remember_token)->not->toBe($oldRememberToken);

    $log = AuditLog::query()
        ->where('action', AuditAction::UPDATE->value)
        ->where('entity', 'User')
        ->where('record_id', $user->id)
        ->latest('id')
        ->firstOrFail();

    expect($log->old_values)->toBe(['must_change_password' => true])
        ->and($log->new_values)->toBe(['must_change_password' => false])
        ->and(json_encode([$log->old_values, $log->new_values, $log->reason]))->not->toContain('NewPassword123!')
        ->and($log->reason)->toContain('Ganti password wajib');
});

test('shared props are emptied while password change is forced', function () {
    $user = User::factory()->create([
        'must_change_password' => true,
        'role' => UserRole::HR_ADMIN,
        'reference_photo_url' => 'profile/selfie.jpg',
    ]);

    $this->actingAs($user)
        ->get('/change-password')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('profilePhotoUrl', null)
            ->where('hrSidebarCounts', null)
            ->where('notifications', [])
            ->where('unreadNotifications', 0)
        );
});

test('database sessions of other devices are deleted on password change', function () {
    if (! Schema::hasTable('sessions')) {
        Schema::create('sessions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('user_id')->nullable()->index();
            $table->mediumText('payload');
            $table->integer('last_activity')->index();
        });
    }

    config(['session.driver' => 'database']);

    $user = User::factory()->create(['must_change_password' => true]);
    $otherUser = User::factory()->create();

    foreach (['stale-session-1', 'stale-session-2'] as $sessionId) {
        DB::table('sessions')->insert([
            'id' => $sessionId,
            'user_id' => $user->id,
            'payload' => 'payload',
            'last_activity' => now()->timestamp,
        ]);
    }

    DB::table('sessions')->insert([
        'id' => 'other-user-session',
        'user_id' => $otherUser->id,
        'payload' => 'payload',
        'last_activity' => now()->timestamp,
    ]);

    $this->actingAs($user)
        ->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ])
        ->assertRedirect('/dashboard');

    expect(DB::table('sessions')->where('id', 'stale-session-1')->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('id', 'stale-session-2')->exists())->toBeFalse()
        // Only the current (regenerated) session row remains for this user.
        ->and(DB::table('sessions')->where('user_id', $user->id)->count())->toBe(1)
        ->and(DB::table('sessions')->where('user_id', $otherUser->id)->count())->toBe(1);
});
