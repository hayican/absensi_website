<?php

use App\Enums\AttendanceSource;
use App\Enums\VerificationStatus;
use App\Enums\VisitStatus;
use App\Models\Location;
use App\Models\SalesVisit;
use App\Models\User;
use App\Services\AntiFraudService;

test('shared device flags sales visit without changing verification status', function () {
    $office = Location::factory()->create();
    $outlet = Location::factory()->create();
    $first = User::factory()->create(['office_location_id' => $office->id]);
    $second = User::factory()->create(['office_location_id' => $office->id]);
    $deviceId = (string) Str::uuid();

    $visit = SalesVisit::query()->create([
        'user_id' => $second->id,
        'outlet_location_id' => $outlet->id,
        'source' => AttendanceSource::APP,
        'visit_date' => '2026-12-08',
        'visit_in_at' => now('UTC'),
        'visit_in_device_id' => $deviceId,
        'visit_status' => VisitStatus::COMPLETED,
        'verification_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    $found = app(AntiFraudService::class)->detectAndMarkSharedDevice($first->id, $deviceId, '2026-12-08');

    $fresh = $visit->fresh();
    expect($found)->toBeTrue()
        ->and($fresh->anomaly_flags)->toContain('SHARED_DEVICE')
        ->and($fresh->verification_status)->toBe(VerificationStatus::AUTO_APPROVED);
});
