<?php

use App\Enums\UserRole;
use App\Models\User;
use App\Services\ImageEvidenceService;
use Illuminate\Support\Facades\Storage;

test('security headers are present on the login page', function () {
    $response = $this->call('GET', 'http://localhost/login')->assertOk();

    $response->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('Permissions-Policy', 'camera=(self), geolocation=(self), microphone=()');

    $csp = (string) $response->headers->get('Content-Security-Policy');

    expect($csp)->toContain("default-src 'self'")
        ->and($csp)->toContain("script-src 'self'")
        ->and($csp)->toContain("style-src 'self' 'unsafe-inline'")
        ->and($csp)->toContain("img-src 'self' data: blob: https://*.tile.openstreetmap.org")
        ->and($csp)->toContain("font-src 'self' data:")
        ->and($csp)->toContain("connect-src 'self'")
        ->and($csp)->toContain("frame-ancestors 'none'")
        ->and($csp)->toContain("base-uri 'self'")
        ->and($csp)->toContain("form-action 'self'");

    // Plain HTTP outside production must not send HSTS.
    expect($response->headers->has('Strict-Transport-Security'))->toBeFalse();
});

test('HSTS header is sent over HTTPS', function () {
    $response = $this->call('GET', 'https://localhost/login')->assertOk();

    $response->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
});

test('evidence responses keep their specific headers and gain the global ones', function () {
    Storage::fake('local');

    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN]);
    $path = "evidence/{$hr->id}/lampiran.pdf";
    Storage::disk('local')->put($path, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\n%%EOF");

    $url = app(ImageEvidenceService::class)->signedUrl($path);

    $response = $this->actingAs($hr)->get($url)->assertOk();

    // Specific EvidenceController headers are preserved, not overwritten.
    $response->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox")
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect((string) $response->headers->get('Cache-Control'))
        ->toContain('private')
        ->and((string) $response->headers->get('Content-Disposition'))->toContain('attachment');

    // Global headers still apply around the specific ones.
    $response->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Permissions-Policy', 'camera=(self), geolocation=(self), microphone=()');
});
