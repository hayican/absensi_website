<?php

use App\Enums\UserRole;
use App\Http\Middleware\EnsureDeviceCookie;
use App\Models\User;
use App\Services\ImageEvidenceService;
use App\Services\TokenGuardService;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

test('gps_session_token and camera_token are single-use, user-bound, and enforce 120s stale / 600s expiry', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $guard = app(TokenGuardService::class);

    expect(TokenGuardService::TTL_SECONDS)->toBe(600);

    $gps = $guard->issueGpsSessionToken($user->id);

    // Other user cannot consume token
    expect(fn () => $guard->consumeGpsSessionToken($gps['token'], $otherUser->id))
        ->toThrow(ValidationException::class);

    // Re-issue for owner, fresh consume works and is NOT stale
    $gps2 = $guard->issueGpsSessionToken($user->id);
    $result = $guard->consumeGpsSessionToken($gps2['token'], $user->id);
    expect($result['stale'])->toBeFalse();

    // Second use of same token fails (single-use)
    expect(fn () => $guard->consumeGpsSessionToken($gps2['token'], $user->id))
        ->toThrow(ValidationException::class);

    // 150s old camera token is accepted as stale (STALE_TIMESTAMP)
    $cam = $guard->issueCameraToken($user->id);
    Cache::put("camera_token:{$user->id}:{$cam['token']}", [
        'user_id' => $user->id,
        'issued_at' => now()->subSeconds(150)->timestamp,
    ], 300);

    $camResult = $guard->consumeCameraToken($cam['token'], $user->id);
    expect($camResult['stale'])->toBeTrue();

    // 590s old token is still valid (TTL raised to 600s)
    $stillValid = $guard->issueGpsSessionToken($user->id);
    Cache::put("gps_token:{$user->id}:{$stillValid['token']}", [
        'user_id' => $user->id,
        'issued_at' => now()->subSeconds(590)->timestamp,
    ], 300);

    $stillValidResult = $guard->consumeGpsSessionToken($stillValid['token'], $user->id);
    expect($stillValidResult['stale'])->toBeTrue()
        ->and($stillValidResult['age_seconds'])->toBeGreaterThanOrEqual(590);

    // > 600s old token is rejected
    $expired = $guard->issueGpsSessionToken($user->id);
    Cache::put("gps_token:{$user->id}:{$expired['token']}", [
        'user_id' => $user->id,
        'issued_at' => now()->subSeconds(TokenGuardService::TTL_SECONDS + 5)->timestamp,
    ], 300);

    expect(fn () => $guard->consumeGpsSessionToken($expired['token'], $user->id))
        ->toThrow(ValidationException::class);
});

test('token API endpoints require authenticated consented user and issue valid tokens', function () {
    $user = User::factory()->create(['role' => UserRole::EMPLOYEE]);

    $this->postJson('/api/tokens/gps')->assertUnauthorized();

    $this->actingAs($user)
        ->postJson('/api/tokens/gps')
        ->assertOk()
        ->assertJsonStructure(['token', 'issued_at', 'expires_at']);

    $this->actingAs($user)
        ->postJson('/api/tokens/camera')
        ->assertOk()
        ->assertJsonStructure(['token', 'issued_at', 'expires_at']);
});

test('image evidence service rejects fake images, watermarks valid photos, and protects signed URLs by owner or HR', function () {
    Storage::fake('local');

    $owner = User::factory()->create(['nik' => 'OFF500', 'role' => UserRole::EMPLOYEE]);
    $otherEmployee = User::factory()->create(['role' => UserRole::EMPLOYEE]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN]);

    $service = app(ImageEvidenceService::class);

    // Fake file disguised as .jpg must fail magic-bytes validation
    $fakePhoto = UploadedFile::fake()->create('fake.jpg', 20, 'text/plain');
    expect(fn () => $service->storeWatermarkedPhoto(
        file: $fakePhoto,
        userId: $owner->id,
        nik: $owner->nik,
        locationLabel: 'Jakarta',
        lat: -6.2,
        lng: 106.8,
        accuracyM: 12.0,
        serverTime: now(),
        timezone: 'Asia/Jakarta',
        employeeName: $owner->name,
    ))->toThrow(ValidationException::class);

    // Real GD-generated image passes and is stored privately
    $realPhoto = UploadedFile::fake()->image('selfie.jpg', 640, 480);
    $path = $service->storeWatermarkedPhoto(
        file: $realPhoto,
        userId: $owner->id,
        nik: $owner->nik,
        locationLabel: 'Jakarta',
        lat: -6.2,
        lng: 106.8,
        accuracyM: 12.0,
        serverTime: now(),
        timezone: 'Asia/Jakarta',
        employeeName: $owner->name,
        distanceM: 12.0,
    );

    Storage::disk('local')->assertExists($path);

    $signedUrl = $service->signedUrl($path);

    // Unsigned URL is rejected (403)
    $this->actingAs($owner)
        ->get(route('evidence.show', ['path' => $path]))
        ->assertForbidden();

    // Another employee cannot access even with valid signed URL
    $this->actingAs($otherEmployee)
        ->get($signedUrl)
        ->assertForbidden();

    // Owner and HR_ADMIN can access signed URL
    $this->actingAs($owner)->get($signedUrl)->assertOk();
    $this->actingAs($hr)->get($signedUrl)->assertOk();
});

test('device cookie middleware issues httpOnly absensi_device_id cookie', function () {
    $this->get('/login')
        ->assertCookie(EnsureDeviceCookie::COOKIE_NAME);
});

test('failed token consume attempt by another user does not destroy the owner token', function () {
    $owner = User::factory()->create();
    $attacker = User::factory()->create();
    $guard = app(TokenGuardService::class);

    $gps = $guard->issueGpsSessionToken($owner->id);
    $cam = $guard->issueCameraToken($owner->id);

    expect(fn () => $guard->consumeGpsSessionToken($gps['token'], $attacker->id))
        ->toThrow(ValidationException::class);
    expect(fn () => $guard->consumeCameraToken($cam['token'], $attacker->id))
        ->toThrow(ValidationException::class);

    // Owner's tokens must still be intact and consumable
    $gpsResult = $guard->consumeGpsSessionToken($gps['token'], $owner->id);
    $camResult = $guard->consumeCameraToken($cam['token'], $owner->id);

    expect($gpsResult['stale'])->toBeFalse()
        ->and($camResult['stale'])->toBeFalse();
});

test('image evidence service rejects decompression-bomb images exceeding 6000px or 25MP', function () {
    Storage::fake('local');

    $owner = User::factory()->create(['nik' => 'OFF501', 'role' => UserRole::EMPLOYEE]);
    $service = app(ImageEvidenceService::class);

    $makePngHeader = static function (int $width, int $height): string {
        $ihdrData = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);
        $ihdr = pack('N', 13).'IHDR'.$ihdrData.pack('N', crc32('IHDR'.$ihdrData));
        $iend = pack('N', 0).'IEND'.pack('N', crc32('IEND'));

        return "\x89PNG\r\n\x1a\n".$ihdr.$iend;
    };

    foreach ([[6001, 100], [5500, 5500]] as [$w, $h]) {
        $tmpPath = tempnam(sys_get_temp_dir(), 'bomb_');
        expect($tmpPath)->not->toBeFalse();
        file_put_contents((string) $tmpPath, $makePngHeader($w, $h));

        try {
            $bomb = new UploadedFile((string) $tmpPath, "bomb_{$w}x{$h}.png", 'image/png', null, true);

            expect(fn () => $service->storeWatermarkedPhoto(
                file: $bomb,
                userId: $owner->id,
                nik: $owner->nik,
                locationLabel: 'Jakarta',
                lat: -6.2,
                lng: 106.8,
                accuracyM: 12.0,
                serverTime: now(),
                timezone: 'Asia/Jakarta',
                employeeName: $owner->name,
            ))->toThrow(ValidationException::class);
        } finally {
            @unlink((string) $tmpPath);
        }
    }
});

test('device cookie is encrypted and flagged httpOnly', function () {
    $response = $this->get('/login');

    $cookie = collect($response->headers->getCookies())
        ->first(fn ($cookie): bool => $cookie->getName() === EnsureDeviceCookie::COOKIE_NAME);

    expect($cookie)->not->toBeNull()
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and(Str::isUuid((string) $cookie->getValue()))->toBeFalse()
        ->and(strlen((string) $cookie->getValue()))->toBeGreaterThan(60);
});

test('device cookie survives logout without being cleared', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->withCookie(EnsureDeviceCookie::COOKIE_NAME, (string) Str::uuid())
        ->post(route('logout'));

    $cookies = collect($response->headers->getCookies())
        ->filter(fn ($cookie): bool => $cookie->getName() === EnsureDeviceCookie::COOKIE_NAME)
        ->values();

    expect($cookies)->toHaveCount(0);
});

test('evidence PDF is served as a non-cacheable attachment', function () {
    Storage::fake('local');

    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN]);
    $path = "evidence/{$hr->id}/surat-keterangan-ñ.pdf";
    Storage::disk('local')->put($path, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\n%%EOF");

    $url = app(ImageEvidenceService::class)->signedUrl($path);

    $response = $this->actingAs($hr)->get($url);

    $response->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    $cacheControl = (string) $response->headers->get('Cache-Control');

    $disposition = (string) $response->headers->get('Content-Disposition');

    expect($cacheControl)->toContain('private')
        ->and($cacheControl)->toContain('no-store')
        ->and($cacheControl)->toContain('max-age=0')
        ->and($disposition)->toContain('attachment')
        ->and($disposition)->toContain("filename*=utf-8''");
});

test('cache lock timeout during token consume becomes a 422 validation error', function () {
    $user = User::factory()->create();

    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->once()->andThrow(new LockTimeoutException);
    Cache::shouldReceive('lock')->once()->andReturn($lock);

    Route::post('/__test/consume-gps-token', function (Request $request) {
        app(TokenGuardService::class)->consumeGpsSessionToken(
            (string) $request->input('token'),
            (int) $request->input('user_id'),
        );

        return response()->noContent();
    });

    $this->postJson('/__test/consume-gps-token', ['token' => 'missing', 'user_id' => $user->id])
        ->assertUnprocessable();
});

test('consumeAfterCommit forgets tokens so reuse is rejected', function () {
    $user = User::factory()->create();
    $guard = app(TokenGuardService::class);

    $gps = $guard->issueGpsSessionToken($user->id);
    $camera = $guard->issueCameraToken($user->id);

    $guard->validateGpsSessionToken($gps['token'], $user->id);
    $guard->consumeAfterCommit($gps['token'], $camera['token'], $user->id);

    expect(fn () => $guard->validateGpsSessionToken($gps['token'], $user->id))
        ->toThrow(ValidationException::class)
        ->and(fn () => $guard->validateCameraToken($camera['token'], $user->id))
        ->toThrow(ValidationException::class);

    // Forgetting again must not throw.
    $guard->consumeAfterCommit($gps['token'], $camera['token'], $user->id);
});
