<?php

use App\Enums\AuditAction;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

test('audit logs are hash-chained and append-only', function () {
    $actor = User::factory()->create();
    $logger = app(AuditLogger::class);

    $first = $logger->log(
        actorId: $actor->id,
        entity: 'users',
        recordId: $actor->id,
        action: AuditAction::CREATE,
        newValues: ['name' => 'First'],
    );
    $second = $logger->log(
        actorId: $actor->id,
        entity: 'users',
        recordId: $actor->id,
        action: AuditAction::UPDATE,
        oldValues: ['name' => 'First'],
        newValues: ['name' => 'Second'],
    );

    expect($first->row_hash)->toMatch('/^[a-f0-9]{64}$/')
        ->and($second->prev_hash)->toBe($first->row_hash)
        ->and($second->row_hash)->toMatch('/^[a-f0-9]{64}$/')
        ->and($logger->verifyHash($first))->toBeTrue()
        ->and($logger->verifyHash($second))->toBeTrue()
        ->and(fn () => $first->update(['reason' => 'tampered']))
        ->toThrow(RuntimeException::class)
        ->and(fn () => $first->delete())
        ->toThrow(RuntimeException::class);
});

test('verifyHash accepts legacy non-canonicalized audit hashes', function () {
    $actor = User::factory()->create();
    $logger = app(AuditLogger::class);
    $createdAt = '2026-11-20 10:00:00';
    $oldValues = ['zeta' => 'old-z', 'alpha' => 'old-a'];
    $newValues = ['beta' => 'new-b', 'alpha' => 'new-a'];

    $legacyHash = hash('sha256', json_encode([
        'actor_id' => $actor->id,
        'entity' => 'users',
        'record_id' => $actor->id,
        'action' => AuditAction::UPDATE->value,
        'old_values' => $oldValues,
        'new_values' => $newValues,
        'reason' => 'Legacy row',
        'created_at' => $createdAt,
        'prev_hash' => null,
    ], JSON_THROW_ON_ERROR));

    $log = AuditLog::query()->create([
        'actor_id' => $actor->id,
        'entity' => 'users',
        'record_id' => $actor->id,
        'action' => AuditAction::UPDATE,
        'old_values' => $oldValues,
        'new_values' => $newValues,
        'reason' => 'Legacy row',
        'prev_hash' => null,
        'row_hash' => $legacyHash,
        'created_at' => $createdAt,
    ]);

    config(['app.audit_legacy_max_id' => $log->id]);

    expect($logger->verifyHash($log))->toBeTrue();
});

test('verifyHash rejects plain SHA-256 hashes when AUDIT_LEGACY_MAX_ID is not set', function () {
    $actor = User::factory()->create();
    $logger = app(AuditLogger::class);
    $createdAt = '2026-11-20 10:00:00';
    $oldValues = ['alpha' => 'old-a', 'zeta' => 'old-z'];
    $newValues = ['alpha' => 'new-a', 'beta' => 'new-b'];

    $plainHash = hash('sha256', json_encode([
        'actor_id' => $actor->id,
        'entity' => 'users',
        'record_id' => $actor->id,
        'action' => AuditAction::UPDATE->value,
        'old_values' => $oldValues,
        'new_values' => $newValues,
        'reason' => 'Forged row',
        'created_at' => $createdAt,
        'prev_hash' => null,
    ], JSON_THROW_ON_ERROR));

    $log = AuditLog::query()->create([
        'actor_id' => $actor->id,
        'entity' => 'users',
        'record_id' => $actor->id,
        'action' => AuditAction::UPDATE,
        'old_values' => $oldValues,
        'new_values' => $newValues,
        'reason' => 'Forged row',
        'prev_hash' => null,
        'row_hash' => $plainHash,
        'created_at' => $createdAt,
    ]);

    expect($logger->verifyHash($log))->toBeFalse();
});

test('audit logs are readable by HR admins and flagged users only', function () {
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN]);
    $viewer = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'can_view_audit_logs' => true,
    ]);
    $plain = User::factory()->create(['role' => UserRole::EMPLOYEE]);

    $this->actingAs($hr)->get('/admin/audit-logs')->assertOk();
    $this->actingAs($viewer)->get('/admin/audit-logs')->assertOk();
    $this->actingAs($plain)->get('/admin/audit-logs')->assertForbidden();
});

test('audit log page exposes verified diff data', function () {
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN]);

    app(AuditLogger::class)->log(
        actorId: $hr->id,
        entity: 'users',
        recordId: $hr->id,
        action: AuditAction::UPDATE,
        oldValues: ['name' => 'Old'],
        newValues: ['name' => 'New'],
        reason: 'Uji audit',
    );

    $this->actingAs($hr)
        ->get('/admin/audit-logs')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/AuditLogs')
            ->has('logs', 1)
            ->where('logs.0.action', AuditAction::UPDATE->value)
            ->where('logs.0.actor.nik', $hr->nik)
            ->where('logs.0.old_values.name', 'Old')
            ->where('logs.0.new_values.name', 'New')
            ->where('logs.0.reason', 'Uji audit')
            ->where('logs.0.has_hash', true)
            ->where('logs.0.hash_valid', true)
            ->where('logs.0.chain_valid', true)
        );
});

test('audit page marks pre-hash logs as legacy', function () {
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN]);

    DB::table('audit_logs')->insert([
        'actor_id' => $hr->id,
        'entity' => 'users',
        'record_id' => $hr->id,
        'action' => AuditAction::CREATE->value,
        'old_values' => null,
        'new_values' => null,
        'reason' => null,
        'prev_hash' => null,
        'row_hash' => null,
        'created_at' => now('UTC'),
    ]);

    $this->actingAs($hr)
        ->get('/admin/audit-logs')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/AuditLogs')
            ->has('logs', 1)
            ->where('logs.0.has_hash', false)
            ->where('logs.0.hash_valid', false)
            ->where('logs.0.chain_valid', true)
        );
});

test('deactivating and reactivating a user stamps and clears deactivated_at', function () {
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN]);
    $employee = User::factory()->create(['role' => UserRole::EMPLOYEE]);

    $this->actingAs($hr)
        ->patchJson("/admin/users/{$employee->id}", ['is_active' => false])
        ->assertOk();
    expect($employee->fresh()->deactivated_at)->not->toBeNull();

    $this->actingAs($hr)
        ->patchJson("/admin/users/{$employee->id}", ['is_active' => true])
        ->assertOk();
    expect($employee->fresh()->deactivated_at)->toBeNull();
});

test('retention removes reference photos for long-deactivated users only', function () {
    Storage::fake('local');

    $oldPath = 'evidence/90/reference/old.jpg';
    $activePath = 'evidence/91/reference/active.jpg';
    Storage::disk('local')->put($oldPath, 'old-photo');
    Storage::disk('local')->put($activePath, 'active-photo');

    $inactive = User::factory()->create([
        'is_active' => false,
        'deactivated_at' => now()->subMonths(13),
        'reference_photo_url' => $oldPath,
    ]);
    $active = User::factory()->create([
        'is_active' => true,
        'reference_photo_url' => $activePath,
    ]);

    $this->artisan('attendance:prune-retention')->assertSuccessful();

    expect(Storage::disk('local')->exists($oldPath))->toBeFalse()
        ->and($inactive->fresh()->reference_photo_url)->toBeNull()
        ->and(Storage::disk('local')->exists($activePath))->toBeTrue()
        ->and($active->fresh()->reference_photo_url)->toBe($activePath);
});

test('audit logger chains multiple writes inside one transaction', function () {
    $actor = User::factory()->create();
    $logger = app(AuditLogger::class);

    /** @var array{0: AuditLog, 1: AuditLog} $logs */
    $logs = DB::transaction(function () use ($logger, $actor): array {
        return [
            $logger->log(
                actorId: $actor->id,
                entity: 'users',
                recordId: $actor->id,
                action: AuditAction::CREATE,
                newValues: ['name' => 'First'],
            ),
            $logger->log(
                actorId: $actor->id,
                entity: 'users',
                recordId: $actor->id,
                action: AuditAction::UPDATE,
                oldValues: ['name' => 'First'],
                newValues: ['name' => 'Second'],
            ),
        ];
    });

    [$first, $second] = $logs;

    expect($second->prev_hash)->toBe($first->row_hash)
        ->and($second->row_hash)->not->toBe($first->row_hash);
});

test('audit chain pointer rolls back with the business transaction', function () {
    $logger = app(AuditLogger::class);

    $first = $logger->log(
        actorId: null,
        entity: 'users',
        recordId: 1,
        action: AuditAction::CREATE,
        newValues: ['name' => 'A'],
    );

    try {
        DB::transaction(function () use ($logger): void {
            $logger->log(
                actorId: null,
                entity: 'users',
                recordId: 1,
                action: AuditAction::UPDATE,
                newValues: ['name' => 'B'],
            );

            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
        // expected
    }

    $third = $logger->log(
        actorId: null,
        entity: 'users',
        recordId: 1,
        action: AuditAction::UPDATE,
        newValues: ['name' => 'C'],
    );

    expect($third->prev_hash)->toBe($first->row_hash);
});

test('audit hashes are canonical and sensitive keys never persist', function () {
    $logger = app(AuditLogger::class);

    $log = $logger->log(
        actorId: null,
        entity: 'users',
        recordId: 1,
        action: AuditAction::CREATE,
        newValues: [
            'z_field' => 'last',
            'nested' => ['z' => 2, 'a' => 1],
            'must_change_password' => true,
            'Password' => 'secret',
            'XSRF-TOKEN' => 'token',
            'nested_auth' => ['Authorization' => 'Bearer abc', 'safe' => 'kept'],
        ],
    );

    expect($log->new_values)->not->toHaveKey('Password')
        ->and($log->new_values)->not->toHaveKey('XSRF-TOKEN')
        ->and($log->new_values['nested_auth'])->not->toHaveKey('Authorization')
        ->and($log->new_values['nested_auth']['safe'])->toBe('kept')
        ->and($log->new_values['must_change_password'])->toBeTrue()
        ->and($logger->verifyHash($log))->toBeTrue();

    DB::table('audit_chain_state')->delete();

    $next = $logger->log(
        actorId: null,
        entity: 'users',
        recordId: 1,
        action: AuditAction::UPDATE,
        newValues: ['name' => 'After state reset'],
    );

    expect($next->prev_hash)->toBe($log->row_hash);
});

test('audit log is not written when the business transaction rolls back', function () {
    $actor = User::factory()->create();
    $logger = app(AuditLogger::class);

    expect(function () use ($logger, $actor): void {
        DB::transaction(function () use ($logger, $actor): void {
            $logger->log(
                actorId: $actor->id,
                entity: 'users',
                recordId: $actor->id,
                action: AuditAction::CREATE,
                newValues: ['name' => 'Rolled back'],
            );

            throw new RuntimeException('force rollback');
        });
    })->toThrow(RuntimeException::class);

    expect(AuditLog::query()->count())->toBe(0);

    $log = $logger->log(
        actorId: $actor->id,
        entity: 'users',
        recordId: $actor->id,
        action: AuditAction::CREATE,
        newValues: ['name' => 'After rollback'],
    );

    expect($log)->not->toBeNull()
        ->and($log->prev_hash)->toBeNull()
        ->and($logger->verifyHash($log))->toBeTrue();
});
