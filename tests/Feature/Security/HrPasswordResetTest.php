<?php

use App\Enums\AuditAction;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Location;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

function hrAdmin(Location $office): User
{
    return User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
}

test('resetting another HR admin with a third HR available is two-step', function () {
    $office = Location::factory()->create();
    [$requester, $target, $approver] = [hrAdmin($office), hrAdmin($office), hrAdmin($office)];
    $oldHash = $target->password;

    // Wrong own password is refused.
    $this->actingAs($requester)->postJson("/admin/users/{$target->id}/reset-password", [
        'new_password' => 'TempPass123', 'actor_password' => 'not-my-password',
    ])->assertUnprocessable();

    // Step 1: accepted but not applied yet.
    $this->actingAs($requester)->postJson("/admin/users/{$target->id}/reset-password", [
        'new_password' => 'TempPass123', 'actor_password' => 'password',
    ])->assertStatus(202)->assertJsonPath('pending', true);
    expect($target->fresh()->password)->toBe($oldHash);

    // The requester and the target cannot approve; a third HR admin can, with their own password.
    $this->actingAs($requester)->postJson("/admin/users/{$target->id}/reset-password/approve", ['actor_password' => 'password'])->assertForbidden();
    $this->actingAs($target)->postJson("/admin/users/{$target->id}/reset-password/approve", ['actor_password' => 'password'])->assertForbidden();
    $this->actingAs($approver)->postJson("/admin/users/{$target->id}/reset-password/approve", ['actor_password' => 'wrong'])->assertUnprocessable();
    expect($target->fresh()->password)->toBe($oldHash);

    $this->actingAs($approver)->postJson("/admin/users/{$target->id}/reset-password/approve", ['actor_password' => 'password'])->assertOk();

    $fresh = $target->fresh();
    expect(Hash::check('TempPass123', $fresh->password))->toBeTrue()
        ->and($fresh->must_change_password)->toBeTrue();

    // Request is single-use.
    $this->actingAs($approver)->postJson("/admin/users/{$target->id}/reset-password/approve", ['actor_password' => 'password'])->assertNotFound();

    expect(AuditLog::query()->where('action', AuditAction::RESET_PASSWORD->value)->where('record_id', $target->id)->count())->toBe(2);
});

test('with no other HR admin available the reset needs only the actor password', function () {
    $office = Location::factory()->create();
    [$requester, $target] = [hrAdmin($office), hrAdmin($office)];

    $this->actingAs($requester)->postJson("/admin/users/{$target->id}/reset-password", ['new_password' => 'TempPass123'])->assertUnprocessable();

    $this->actingAs($requester)->postJson("/admin/users/{$target->id}/reset-password", [
        'new_password' => 'TempPass123', 'actor_password' => 'password',
    ])->assertOk();
    expect(Hash::check('TempPass123', $target->fresh()->password))->toBeTrue();
});

test('approving requires an existing pending request for an HR admin target', function () {
    $office = Location::factory()->create();
    [$hr, $other] = [hrAdmin($office), hrAdmin($office)];
    $employee = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);

    $this->actingAs($hr)->postJson("/admin/users/{$other->id}/reset-password/approve", ['actor_password' => 'password'])->assertNotFound();
    $this->actingAs($hr)->postJson("/admin/users/{$employee->id}/reset-password/approve", ['actor_password' => 'password'])->assertUnprocessable();
});
