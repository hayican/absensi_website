<?php

use App\Enums\AuditAction;
use App\Models\AuditLog;
use App\Models\User;

function contactUser(array $attributes = []): User
{
    return User::factory()->create(['email' => 'lama@example.com', 'phone' => '081234567890', ...$attributes]);
}

test('user can change phone without the password', function () {
    $user = contactUser();

    $this->actingAs($user)->patchJson('/settings/contact', ['email' => 'lama@example.com', 'phone' => '+62 812-9999-0000'])
        ->assertOk();

    expect($user->fresh()->phone)->toBe('081299990000')
        ->and($user->fresh()->email)->toBe('lama@example.com');
});

test('changing the email needs the current password, is lowercased, keeps verification and is audit logged', function () {
    $user = contactUser();
    $verifiedAt = $user->email_verified_at;

    $payload = ['email' => 'Baru@Example.com', 'phone' => '081234567890'];

    $this->actingAs($user)->patchJson('/settings/contact', $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('current_password');
    $this->actingAs($user)->patchJson('/settings/contact', [...$payload, 'current_password' => 'wrong'])
        ->assertUnprocessable()->assertJsonValidationErrors('current_password');
    expect($user->fresh()->email)->toBe('lama@example.com');

    $this->actingAs($user)->patchJson('/settings/contact', [...$payload, 'current_password' => 'password'])->assertOk();

    $fresh = $user->fresh();
    expect($fresh->email)->toBe('baru@example.com')
        ->and($fresh->email_verified_at?->toIso8601String())->toBe($verifiedAt?->toIso8601String());

    $log = AuditLog::query()->where('action', AuditAction::UPDATE->value)->where('record_id', $user->id)->latest('id')->firstOrFail();
    expect($log->actor_id)->toBe($user->id)
        ->and($log->old_values['email'])->toBe('lama@example.com')
        ->and($log->new_values['email'])->toBe('baru@example.com');
});

test('contact validation rejects duplicate email, bad phone and empty values', function () {
    $user = contactUser();
    User::factory()->create(['email' => 'dipakai@example.com']);

    $this->actingAs($user)->patchJson('/settings/contact', ['email' => 'DIPAKAI@example.com', 'phone' => '081234567890', 'current_password' => 'password'])
        ->assertUnprocessable()->assertJsonValidationErrors('email');
    $this->actingAs($user)->patchJson('/settings/contact', ['email' => 'lama@example.com', 'phone' => '12345'])
        ->assertUnprocessable()->assertJsonValidationErrors('phone');
    $this->actingAs($user)->patchJson('/settings/contact', ['email' => '', 'phone' => ''])
        ->assertUnprocessable()->assertJsonValidationErrors(['email', 'phone']);

    expect($user->fresh()->phone)->toBe('081234567890');
});

test('guests cannot use the contact endpoint and it only edits the signed-in account', function () {
    $this->patchJson('/settings/contact', ['email' => 'x@example.com', 'phone' => '081234567890'])->assertUnauthorized();

    $user = contactUser();
    $other = User::factory()->create(['email' => 'lain@example.com', 'phone' => '081111111111']);

    $this->actingAs($user)->patchJson('/settings/contact', ['id' => $other->id, 'user_id' => $other->id, 'email' => 'lama@example.com', 'phone' => '082222222222'])->assertOk();

    expect($other->fresh()->phone)->toBe('081111111111')
        ->and($user->fresh()->phone)->toBe('082222222222');
});
