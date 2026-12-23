<?php

use App\Enums\AttendanceSource;
use App\Enums\AuditAction;
use App\Enums\LocationType;
use App\Enums\ScheduleSource;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Models\AttendanceLog;
use App\Models\AuditLog;
use App\Models\GantiHariRequest;
use App\Models\Location;
use App\Models\User;
use App\Models\UserShiftSchedule;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia;

function gantiHariSetup(): array
{
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 09:00:00', 'Asia/Jakarta'));

    $office = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'timezone' => 'Asia/Jakarta',
        'work_days' => [1, 2, 3, 4, 5],
    ]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);
    $employee = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $office->id,
        'default_shift_pattern_id' => null,
    ]);

    // Worked on Sunday 22 Nov with both phases approved -> a valid origin.
    AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-22',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-11-22 09:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::APPROVED,
        'clock_in_anomaly_flags' => ['OFF_DAY_ATTENDANCE'],
        'clock_out_at' => CarbonImmutable::parse('2026-11-22 17:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::APPROVED,
    ]);

    return [$office, $hr, $employee];
}

$payload = ['source_date' => '2026-11-22', 'target_date' => '2026-11-25', 'reason' => 'Ganti hari libur 22 November'];

test('employee submits a ganti hari request, HR is notified and the origin is no longer offered', function () use ($payload) {
    [, $hr, $employee] = gantiHariSetup();

    $this->actingAs($employee)->get('/leave')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('gantiHari.eligible_origins.0.source_date', '2026-11-22'));

    $this->actingAs($employee)->postJson('/ganti-hari-requests', $payload)->assertCreated();

    $request = GantiHariRequest::query()->firstOrFail();
    expect($request->status)->toBe('PENDING')
        ->and($hr->notifications()->count())->toBe(1);

    // Nothing is scheduled until HR approves.
    expect(UserShiftSchedule::query()->where('user_id', $employee->id)->whereDate('work_date', '2026-11-25')->where('is_day_off', true)->exists())->toBeFalse();

    // HR sees the pending request in the Pengajuan sidebar badge and the approval list.
    $this->actingAs($hr)->get('/admin/leaves')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('hrSidebarCounts.pending_requests', 1)
        ->where('gantiHariRequests.0.status', 'PENDING'));

    $this->actingAs($employee)->get('/leave')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('gantiHari.eligible_origins', [])
        ->where('gantiHari.requests.0.status', 'PENDING'));

    $this->actingAs($employee)->postJson('/ganti-hari-requests', $payload)->assertUnprocessable()->assertJsonValidationErrors('source_date');

    CarbonImmutable::setTestNow();
});

test('request is rejected up front for invalid origin, past target and HR accounts', function () use ($payload) {
    [, $hr, $employee] = gantiHariSetup();

    $this->actingAs($employee)->postJson('/ganti-hari-requests', [...$payload, 'source_date' => '2026-11-21'])
        ->assertUnprocessable()->assertJsonValidationErrors('replacement_for_date');
    $this->actingAs($employee)->postJson('/ganti-hari-requests', [...$payload, 'target_date' => '2026-11-23'])
        ->assertUnprocessable()->assertJsonValidationErrors('target_date');
    $this->actingAs($employee)->postJson('/ganti-hari-requests', [...$payload, 'reason' => str_repeat('a', 256)])
        ->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->actingAs($hr)->postJson('/ganti-hari-requests', $payload)->assertForbidden();

    expect(GantiHariRequest::query()->count())->toBe(0);

    CarbonImmutable::setTestNow();
});

test('HR approval creates the schedule override and notifies the employee; it cannot be decided twice', function () use ($payload) {
    [, $hr, $employee] = gantiHariSetup();
    $this->actingAs($employee)->postJson('/ganti-hari-requests', $payload)->assertCreated();
    $request = GantiHariRequest::query()->firstOrFail();

    // Employees cannot decide.
    $this->actingAs($employee)->postJson("/admin/ganti-hari-requests/{$request->id}/approve")->assertForbidden();

    $this->actingAs($hr)->postJson("/admin/ganti-hari-requests/{$request->id}/approve")->assertOk();

    $schedule = UserShiftSchedule::query()->where('user_id', $employee->id)->whereDate('work_date', '2026-11-25')->firstOrFail();
    expect($schedule->is_day_off)->toBeTrue()
        ->and($schedule->source)->toBe(ScheduleSource::MANUAL_OVERRIDE)
        ->and($schedule->compensation_source_date?->toDateString())->toBe('2026-11-22')
        ->and($schedule->created_by)->toBe($hr->id)
        ->and($request->fresh()->status)->toBe('APPROVED')
        ->and($request->fresh()->reviewed_by)->toBe($hr->id)
        ->and($employee->notifications()->count())->toBe(1)
        ->and(AuditLog::query()->where('action', AuditAction::REVIEW_DECISION->value)->where('entity', 'ganti_hari_requests')->exists())->toBeTrue();

    $this->actingAs($hr)->postJson("/admin/ganti-hari-requests/{$request->id}/approve")->assertUnprocessable();
    $this->actingAs($hr)->postJson("/admin/ganti-hari-requests/{$request->id}/reject", ['reject_reason' => 'terlambat'])->assertUnprocessable();

    CarbonImmutable::setTestNow();
});

test('approval re-validates the rules at decision time', function () use ($payload) {
    [, $hr, $employee] = gantiHariSetup();
    $this->actingAs($employee)->postJson('/ganti-hari-requests', $payload)->assertCreated();
    $request = GantiHariRequest::query()->firstOrFail();

    // HR used the same origin directly in the meantime.
    $this->actingAs($hr)->postJson("/admin/users/{$employee->id}/schedule-override", [
        'work_date' => '2026-11-24', 'is_day_off' => true, 'replacement_for_date' => '2026-11-22', 'notes' => 'langsung oleh HR',
    ])->assertOk();

    $this->actingAs($hr)->postJson("/admin/ganti-hari-requests/{$request->id}/approve")
        ->assertUnprocessable()->assertJsonValidationErrors('replacement_for_date');
    expect($request->fresh()->status)->toBe('PENDING');

    CarbonImmutable::setTestNow();
});

test('HR cancelling an approved ganti hari schedule cancels the request, notifies the employee and frees the origin', function () use ($payload) {
    [, $hr, $employee] = gantiHariSetup();
    $this->actingAs($employee)->postJson('/ganti-hari-requests', $payload)->assertCreated();
    $request = GantiHariRequest::query()->firstOrFail();
    $this->actingAs($hr)->postJson("/admin/ganti-hari-requests/{$request->id}/approve")->assertOk();
    expect($request->fresh()->status)->toBe('APPROVED');

    $this->actingAs($hr)
        ->postJson("/admin/users/{$employee->id}/schedule-override/cancel", ['work_date' => '2026-11-25'])
        ->assertOk();

    $latest = $employee->notifications()->latest()->get()->first(fn ($notification): bool => $notification->data['title'] === 'Jadwal Ganti Hari Dibatalkan');

    expect($request->fresh()->status)->toBe('CANCELLED')
        ->and($latest)->not->toBeNull()
        ->and($latest->data['message'])->toContain('2026-11-25')->toContain('2026-11-22')
        ->and($latest->data['url'])->toBe('/leave');

    $this->actingAs($employee)->get('/leave')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('gantiHari.eligible_origins.0.source_date', '2026-11-22'));

    CarbonImmutable::setTestNow();
});

test('ganti hari rejection messages are Indonesian', function () use ($payload) {
    [, $hr, $employee] = gantiHariSetup();
    $this->actingAs($employee)->postJson('/ganti-hari-requests', $payload)->assertCreated();
    $request = GantiHariRequest::query()->firstOrFail();

    $this->actingAs($hr)->postJson("/admin/ganti-hari-requests/{$request->id}/reject", [])
        ->assertUnprocessable()
        ->assertJsonPath('errors.reject_reason.0', 'Alasan penolakan wajib diisi.');

    $this->actingAs($hr)->postJson("/admin/ganti-hari-requests/{$request->id}/reject", ['reject_reason' => 'ab'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.reject_reason.0', 'Alasan penolakan minimal 3 karakter.');

    CarbonImmutable::setTestNow();
});

test('HR rejection needs a reason and frees the origin; employee can cancel only their own pending request', function () use ($payload) {
    [$office, $hr, $employee] = gantiHariSetup();
    $other = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);

    $this->actingAs($employee)->postJson('/ganti-hari-requests', $payload)->assertCreated();
    $request = GantiHariRequest::query()->firstOrFail();

    $this->actingAs($hr)->postJson("/admin/ganti-hari-requests/{$request->id}/reject", [])->assertUnprocessable()->assertJsonValidationErrors('reject_reason');
    $this->actingAs($other)->postJson("/ganti-hari-requests/{$request->id}/cancel")->assertForbidden();

    $this->actingAs($hr)->postJson("/admin/ganti-hari-requests/{$request->id}/reject", ['reject_reason' => 'Jadwal padat'])->assertOk();
    expect($request->fresh()->status)->toBe('REJECTED')
        ->and($request->fresh()->reject_reason)->toBe('Jadwal padat');

    $this->actingAs($employee)->postJson("/ganti-hari-requests/{$request->id}/cancel")->assertUnprocessable();

    // Origin is available again, a new request can be cancelled by its owner.
    $this->actingAs($employee)->postJson('/ganti-hari-requests', $payload)->assertCreated();
    $second = GantiHariRequest::query()->where('status', 'PENDING')->firstOrFail();
    $this->actingAs($employee)->postJson("/ganti-hari-requests/{$second->id}/cancel")->assertOk();
    expect($second->fresh()->status)->toBe('CANCELLED');

    CarbonImmutable::setTestNow();
});
