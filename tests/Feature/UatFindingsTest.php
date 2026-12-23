<?php

use App\Enums\AttendanceSource;
use App\Enums\AuditAction;
use App\Enums\LeaveType;
use App\Enums\LocationStatus;
use App\Enums\LocationType;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Models\AttendanceLog;
use App\Models\AuditLog;
use App\Models\Location;
use App\Models\Shift;
use App\Models\ShiftPattern;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\TokenGuardService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;

function uatSetupOfficeUser(): array
{
    $location = Location::factory()->create([
        'latitude' => -6.2000000,
        'longitude' => 106.8166667,
        'radius_m' => 50,
        'timezone' => 'Asia/Jakarta',
    ]);

    $shift = Shift::query()->create([
        'code' => 'UAT-'.Str::random(4),
        'name' => 'UAT Shift',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
        'grace_period_minutes' => 10,
        'auto_close_hours' => 5,
        'is_active' => true,
    ]);

    $pattern = ShiftPattern::query()->create([
        'name' => 'UAT Pattern '.Str::random(4),
        'mon_shift_id' => $shift->id,
        'tue_shift_id' => $shift->id,
        'wed_shift_id' => $shift->id,
        'thu_shift_id' => $shift->id,
        'fri_shift_id' => $shift->id,
        'sat_shift_id' => $shift->id,
        'sun_shift_id' => $shift->id,
        'is_active' => true,
    ]);

    $user = User::factory()->create([
        'role' => UserRole::EMPLOYEE,
        'office_location_id' => $location->id,
        'default_shift_pattern_id' => $pattern->id,
    ]);

    return [$user, $location, $shift];
}

test('email verification is disabled and unverified users are not blocked', function () {
    expect(Route::has('verification.notice'))->toBeFalse()
        ->and(Route::has('verification.verify'))->toBeFalse()
        ->and(Route::has('verification.send'))->toBeFalse();

    [$user] = uatSetupOfficeUser();
    $user->update(['email_verified_at' => null]);

    $this->actingAs($user)
        ->get('/attendance/office')
        ->assertOk();

    $forcedUser = User::factory()->unverified()->create(['must_change_password' => true]);

    $this->actingAs($forcedUser)
        ->get('/change-password')
        ->assertOk();
});

test('retry clock-in page exposes server retry flag within window', function () {
    Storage::fake('local');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'));

    [$user, $location, $shift] = uatSetupOfficeUser();

    AttendanceLog::query()->create([
        'user_id' => $user->id,
        'location_id' => $location->id,
        'shift_id' => $shift->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-11-23',
        'attempt_no' => 1,
        'is_active_attempt' => 0,
        'clock_in_at' => CarbonImmutable::parse('2026-11-23 08:05:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::REJECTED,
        'clock_in_reject_reason' => 'Foto buram',
    ]);

    $this->actingAs($user)
        ->get('/attendance/office')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('canRetryRejected', true)
            ->where('isRetryClockIn', true)
        );

    CarbonImmutable::setTestNow();
});

test('GPS token aged 121-300 seconds is stale-flagged but still accepted', function () {
    $user = User::factory()->create();
    $guard = app(TokenGuardService::class);
    $issued = $guard->issueGpsSessionToken($user->id);

    $this->travel(121)->seconds();
    $result = $guard->validateGpsSessionToken($issued['token'], $user->id);

    expect($result['stale'])->toBeTrue()
        ->and($result['age_seconds'])->toBeGreaterThanOrEqual(121);

    $this->travel(179)->seconds();
    $result = $guard->validateGpsSessionToken($issued['token'], $user->id);

    expect($result['stale'])->toBeTrue()
        ->and($result['age_seconds'])->toBeGreaterThanOrEqual(300);

    $this->travelBack();
});

test('GPS token past TTL is rejected and consumed token cannot be reused', function () {
    $user = User::factory()->create();
    $guard = app(TokenGuardService::class);
    $issued = $guard->issueGpsSessionToken($user->id);

    $this->travel(601)->seconds();

    expect(fn () => $guard->validateGpsSessionToken($issued['token'], $user->id))
        ->toThrow(ValidationException::class);

    $this->travelBack();

    $second = $guard->issueGpsSessionToken($user->id);
    $guard->consumeGpsSessionToken($second['token'], $user->id);

    expect(fn () => $guard->validateGpsSessionToken($second['token'], $user->id))
        ->toThrow(ValidationException::class);
});

test('validating a GPS token does not consume it', function () {
    $user = User::factory()->create();
    $guard = app(TokenGuardService::class);
    $issued = $guard->issueGpsSessionToken($user->id);

    $first = $guard->validateGpsSessionToken($issued['token'], $user->id);
    $second = $guard->validateGpsSessionToken($issued['token'], $user->id);

    expect($first['stale'])->toBeFalse()
        ->and($second['stale'])->toBeFalse();
});

test('singular attachment validation uses Indonesian messages', function () {
    Storage::fake('local');

    $employee = User::factory()->create();

    $this->actingAs($employee)
        ->post('/leave', [
            'type' => LeaveType::SAKIT->value,
            'start_date' => now('Asia/Jakarta')->toDateString(),
            'end_date' => now('Asia/Jakarta')->toDateString(),
            'reason' => 'Demam tinggi',
            'attachment' => UploadedFile::fake()->create('catatan.txt', 10, 'text/plain'),
        ])
        ->assertSessionHasErrors([
            'attachment' => 'Lampiran harus berupa file JPG, JPEG, PNG, atau PDF.',
        ]);
});

test('updating an active outlet cannot clear its code', function () {
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN]);
    $outlet = Location::factory()->create([
        'type' => LocationType::OUTLET,
        'status' => LocationStatus::ACTIVE,
        'code' => 'OUT-KEEP1',
    ]);
    $codeless = Location::factory()->create([
        'type' => LocationType::OUTLET,
        'status' => LocationStatus::ACTIVE,
        'code' => null,
    ]);

    $this->actingAs($hr)
        ->patchJson(route('admin.locations.update', $outlet), ['code' => null])
        ->assertOk()
        ->assertJsonPath('location.code', 'OUT-KEEP1');

    $this->actingAs($hr)
        ->patchJson(route('admin.locations.update', $codeless), ['name' => 'Outlet Tanpa Kode'])
        ->assertOk();

    expect($codeless->fresh()->code)->not->toBeNull()
        ->and($codeless->fresh()->code)->not->toBe('');
});

test('audit reanchor migration repairs legacy rows reordered by MySQL JSON storage', function () {
    $actor = User::factory()->create();
    $logger = app(AuditLogger::class);
    $createdAt = '2026-11-20 10:00:00';
    $oldValues = ['gamma' => 'old-g', 'beta' => 'old-b', 'alpha' => 'old-a'];
    $newValues = ['gamma' => 'new-g', 'beta' => 'new-b', 'alpha' => 'new-a'];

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

    $legacy = AuditLog::query()->create([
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

    // Simulate MySQL JSON key normalization (keys sorted by length, then bytes).
    $mysqlOrder = function (array $values): array {
        $keys = array_keys($values);
        usort($keys, fn (string $a, string $b): int => (strlen($a) <=> strlen($b)) ?: strcmp($a, $b));
        $ordered = [];
        foreach ($keys as $key) {
            $ordered[$key] = $values[$key];
        }

        return $ordered;
    };

    // MySQL's append-only trigger blocks this simulated legacy rewrite; the migration under test recreates it.
    if (DB::getDriverName() === 'mysql') {
        DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_prevent_update');
    }

    DB::table('audit_logs')->where('id', $legacy->id)->update([
        'old_values' => json_encode($mysqlOrder($oldValues)),
        'new_values' => json_encode($mysqlOrder($newValues)),
    ]);

    $followUp = $logger->log(
        actorId: $actor->id,
        entity: 'users',
        recordId: $actor->id,
        action: AuditAction::UPDATE,
        newValues: ['name' => 'Baru'],
    );

    expect($logger->verifyHash($legacy->fresh()))->toBeFalse();

    $migration = require database_path('migrations/2026_12_14_000004_reanchor_legacy_audit_hashes.php');
    $migration->up();

    $legacy->refresh();
    $followUp->refresh();

    expect($logger->verifyHash($legacy))->toBeTrue()
        ->and($logger->verifyHash($followUp))->toBeTrue()
        ->and($followUp->prev_hash)->toBe($legacy->row_hash);
});

test('audit logger normalizes enum and Carbon values before hashing', function () {
    $logger = app(AuditLogger::class);

    $log = $logger->log(
        actorId: null,
        entity: 'locations',
        recordId: 9,
        action: AuditAction::UPDATE,
        newValues: [
            'status' => LocationStatus::ACTIVE,
            'seen_at' => CarbonImmutable::parse('2026-11-23 10:00:00', 'Asia/Jakarta'),
        ],
    );

    expect($log)->not->toBeNull()
        ->and($logger->verifyHash($log->fresh()))->toBeTrue();
});
test('audit reanchor migration is idempotent and keeps chain state consistent', function () {
    $logger = app(AuditLogger::class);

    $first = $logger->log(
        actorId: null,
        entity: 'users',
        recordId: 1,
        action: AuditAction::CREATE,
        newValues: ['zeta' => 'z', 'alpha' => 'a'],
    );
    $second = $logger->log(
        actorId: null,
        entity: 'users',
        recordId: 1,
        action: AuditAction::UPDATE,
        oldValues: ['alpha' => 'a'],
        newValues: ['alpha' => 'b'],
    );

    $migration = require database_path('migrations/2026_12_14_000004_reanchor_legacy_audit_hashes.php');
    $migration->up();
    $hashesAfterFirstRun = AuditLog::query()->orderBy('id')->pluck('row_hash')->all();

    $migration->up();

    expect(AuditLog::query()->orderBy('id')->pluck('row_hash')->all())->toBe($hashesAfterFirstRun)
        ->and($logger->verifyHash($first->fresh()))->toBeTrue()
        ->and($logger->verifyHash($second->fresh()))->toBeTrue()
        ->and(DB::table('audit_chain_state')->where('id', 1)->value('last_hash'))
        ->toBe($second->fresh()->row_hash);
});
