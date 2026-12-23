<?php

use App\Enums\AttendanceSource;
use App\Enums\HolidayType;
use App\Enums\LocationType;
use App\Enums\ScheduleSource;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Models\AttendanceLog;
use App\Models\AttendanceRequest;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestDay;
use App\Models\Location;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserShiftSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

function attendanceRequestSetup(): array
{
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-08 10:00:00', 'Asia/Jakarta'));
    Storage::fake('local');

    $office = Location::factory()->create(['type' => LocationType::OFFICE, 'timezone' => 'Asia/Jakarta']);
    $employee = User::factory()->create(['role' => UserRole::EMPLOYEE, 'office_location_id' => $office->id]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    return [$employee, $hr, $office];
}

function attendanceRequestPayload(array $overrides = []): array
{
    return array_merge([
        'work_date' => '2026-12-07',
        'request_type' => 'CLOCK_IN',
        'clock_in_time' => '08:00',
        'reason' => 'Lupa melakukan absen masuk',
        'attachment' => UploadedFile::fake()->image('bukti.jpg', 300, 300),
    ], $overrides);
}

test('attendance request CLOCK_IN and BOTH are rejected on a holiday and calendar blocks requests', function () {
    [$employee, , $office] = attendanceRequestSetup();

    Holiday::query()->create([
        'holiday_date' => '2026-12-07',
        'description' => 'Libur Uji',
        'holiday_type' => HolidayType::NATIONAL,
    ]);

    foreach (['CLOCK_IN', 'BOTH'] as $type) {
        $this->actingAs($employee)->postJson('/attendance-requests', attendanceRequestPayload([
            'request_type' => $type,
            'clock_out_time' => '17:00',
        ]))->assertUnprocessable()->assertJsonValidationErrors('work_date');
    }

    $history = $this->actingAs($employee)->get('/attendance/history?month=2026-12')->assertOk();
    $day = collect($history->original->getData()['page']['props']['calendarDays'])->firstWhere('date', '2026-12-07');

    expect($day['can_request_attendance'])->toBeFalse()
        ->and($day['allowed_request_types'])->toBe([]);

    // A manual HR day off is blocked too, same as master holidays and weekends.
    UserShiftSchedule::query()->create([
        'user_id' => $employee->id,
        'work_date' => '2026-12-04',
        'is_day_off' => true,
        'source' => ScheduleSource::MANUAL_OVERRIDE,
        'created_by' => $employee->id,
    ]);

    $this->actingAs($employee)->postJson('/attendance-requests', attendanceRequestPayload([
        'work_date' => '2026-12-04',
    ]))->assertUnprocessable()->assertJsonValidationErrors('work_date');

    // Saturday 2026-12-05 is a non-effective day: blocked as well.
    $this->actingAs($employee)->postJson('/attendance-requests', attendanceRequestPayload([
        'work_date' => '2026-12-05',
    ]))->assertUnprocessable()->assertJsonValidationErrors('work_date');

    $history = $this->actingAs($employee)->get('/attendance/history?month=2026-12')->assertOk();
    $days = collect($history->original->getData()['page']['props']['calendarDays']);

    expect($days->firstWhere('date', '2026-12-04')['can_request_attendance'])->toBeFalse()
        ->and($days->firstWhere('date', '2026-12-05')['can_request_attendance'])->toBeFalse()
        ->and($days->firstWhere('date', '2026-12-04')['allowed_request_types'])->toBe([]);

    CarbonImmutable::setTestNow();
});

test('employee can submit attendance request with private attachment', function () {
    [$employee] = attendanceRequestSetup();

    $res = $this->actingAs($employee)->post('/attendance-requests', attendanceRequestPayload())->assertCreated();

    $request = AttendanceRequest::query()->findOrFail($res->json('attendance_request.id'));
    expect($request->status)->toBe('PENDING')
        ->and($request->attachment_path)->toStartWith('attendance-requests/'.$employee->id)
        ->and($res->json('attachment_url'))->toContain('signature=');
    Storage::disk('local')->assertExists($request->attachment_path);

    CarbonImmutable::setTestNow();
});

test('attendance request validation rejects out of range, time order, leave, and active clock-in', function () {
    [$employee, , $office] = attendanceRequestSetup();

    $this->actingAs($employee)->post('/attendance-requests', attendanceRequestPayload([
        'work_date' => '2026-12-09',
    ]))->assertStatus(302)->assertSessionHasErrors('work_date');

    $this->actingAs($employee)->post('/attendance-requests', attendanceRequestPayload([
        'request_type' => 'BOTH',
        'clock_out_time' => '07:00',
    ]))->assertStatus(302)->assertSessionHasErrors('clock_out_time');

    $leave = LeaveRequest::query()->create([
        'user_id' => $employee->id,
        'type' => 'CUTI',
        'start_date' => '2026-12-07',
        'end_date' => '2026-12-07',
        'total_days' => 1,
        'reason' => 'Cuti',
        'status' => 'APPROVED',
    ]);
    LeaveRequestDay::query()->create([
        'leave_request_id' => $leave->id,
        'user_id' => $employee->id,
        'leave_date' => '2026-12-07',
        'day_value' => 1,
        'status' => 'APPROVED',
    ]);
    $this->actingAs($employee)->post('/attendance-requests', attendanceRequestPayload())
        ->assertStatus(302)->assertSessionHasErrors('work_date');

    CarbonImmutable::setTestNow();
});

test('clock-in request rejects when active attendance exists', function () {
    [$employee, , $office] = attendanceRequestSetup();
    AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-12-07',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-12-07 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::AUTO_APPROVED,
    ]);

    $this->actingAs($employee)->post('/attendance-requests', attendanceRequestPayload())
        ->assertStatus(302)->assertSessionHasErrors('request_type');

    CarbonImmutable::setTestNow();
});

test('hr approval creates attendance log and cancels pending leave day', function () {
    [$employee, $hr, $office] = attendanceRequestSetup();
    $request = AttendanceRequest::query()->create([
        'user_id' => $employee->id,
        'work_date' => '2026-12-07',
        'request_type' => 'CLOCK_IN',
        'clock_in_time' => '08:00',
        'reason' => 'Lupa absen masuk pagi',
        'attachment_path' => 'attendance-requests/'.$employee->id.'/bukti.jpg',
        'status' => 'PENDING',
    ]);
    $leave = LeaveRequest::query()->create([
        'user_id' => $employee->id,
        'type' => 'IZIN',
        'start_date' => '2026-12-07',
        'end_date' => '2026-12-07',
        'total_days' => 1,
        'reason' => 'Keperluan',
        'status' => 'PENDING',
    ]);
    $leaveDay = LeaveRequestDay::query()->create([
        'leave_request_id' => $leave->id,
        'user_id' => $employee->id,
        'leave_date' => '2026-12-07',
        'day_value' => 1,
        'status' => 'PENDING',
    ]);

    $this->actingAs($hr)->postJson("/admin/attendance-requests/{$request->id}/approve")->assertOk();

    $log = AttendanceLog::query()->where('user_id', $employee->id)->whereDate('work_date', '2026-12-07')->firstOrFail();
    expect($log->source)->toBe(AttendanceSource::MANUAL_HR)
        ->and($log->clock_in_status)->toBe(VerificationStatus::APPROVED)
        ->and($request->fresh()->status)->toBe('APPROVED')
        ->and($leaveDay->fresh()->status->value)->toBe('CANCELLED');

    CarbonImmutable::setTestNow();
});

test('hr cannot approve own request and rejection requires reason', function () {
    [$employee, $hr] = attendanceRequestSetup();
    $hrRequest = AttendanceRequest::query()->create([
        'user_id' => $hr->id,
        'work_date' => '2026-12-07',
        'request_type' => 'CLOCK_IN',
        'clock_in_time' => '08:00',
        'reason' => 'Lupa absen masuk pagi',
        'attachment_path' => 'attendance-requests/'.$hr->id.'/bukti.jpg',
        'status' => 'PENDING',
    ]);
    $employeeRequest = AttendanceRequest::query()->create([
        'user_id' => $employee->id,
        'work_date' => '2026-12-07',
        'request_type' => 'CLOCK_IN',
        'clock_in_time' => '08:00',
        'reason' => 'Lupa absen masuk pagi',
        'attachment_path' => 'attendance-requests/'.$employee->id.'/bukti.jpg',
        'status' => 'PENDING',
    ]);

    $this->actingAs($hr)->postJson("/admin/attendance-requests/{$hrRequest->id}/approve")->assertForbidden();
    $this->actingAs($hr)->postJson("/admin/attendance-requests/{$employeeRequest->id}/reject", [
        'reject_reason' => 'no',
    ])->assertUnprocessable()->assertJsonValidationErrors('reject_reason');
    $this->actingAs($hr)->postJson("/admin/attendance-requests/{$employeeRequest->id}/reject", [
        'reject_reason' => 'Bukti tidak jelas',
    ])->assertOk();

    expect($employeeRequest->fresh()->status)->toBe('REJECTED');

    CarbonImmutable::setTestNow();
});

test('owner can cancel pending request only', function () {
    [$employee] = attendanceRequestSetup();
    $request = AttendanceRequest::query()->create([
        'user_id' => $employee->id,
        'work_date' => '2026-12-07',
        'request_type' => 'CLOCK_IN',
        'clock_in_time' => '08:00',
        'reason' => 'Lupa absen masuk pagi',
        'attachment_path' => 'attendance-requests/'.$employee->id.'/bukti.jpg',
        'status' => 'PENDING',
    ]);

    $this->actingAs($employee)->postJson("/attendance-requests/{$request->id}/cancel")->assertOk();
    expect($request->fresh()->status)->toBe('CANCELLED');
    $this->actingAs($employee)->postJson("/attendance-requests/{$request->id}/cancel")->assertUnprocessable();

    CarbonImmutable::setTestNow();
});

test('calendar and request props are exposed on history and leave pages', function () {
    [$employee, $hr, $office] = attendanceRequestSetup();
    AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-12-07',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-12-07 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::AUTO_APPROVED,
        'clock_out_at' => CarbonImmutable::parse('2026-12-07 17:00:00', 'Asia/Jakarta')->utc(),
        'clock_out_status' => VerificationStatus::AUTO_APPROVED,
    ]);
    AttendanceRequest::query()->create([
        'user_id' => $employee->id,
        'work_date' => '2026-12-08',
        'request_type' => 'CLOCK_IN',
        'clock_in_time' => '08:00',
        'reason' => 'Lupa absen masuk pagi',
        'attachment_path' => 'attendance-requests/'.$employee->id.'/bukti.jpg',
        'status' => 'PENDING',
    ]);

    $history = $this->actingAs($employee)->get('/attendance/history?month=2026-12')->assertOk();
    $days = collect($history->original->getData()['page']['props']['calendarDays']);
    expect($days->firstWhere('date', '2026-12-07')['tone'])->toBe('green')
        ->and($days->firstWhere('date', '2026-12-08')['tone'])->toBe('yellow')
        ->and($days->firstWhere('date', '2026-12-08')['pending_request_id'])->not->toBeNull();

    $leave = $this->actingAs($employee)->get('/leave')->assertOk();
    expect($leave->original->getData()['page']['props'])->toHaveKeys(['attendanceCalendarDays', 'attendanceRequests']);

    $hrLeaves = $this->actingAs($hr)->get('/admin/leaves')->assertOk();
    expect($hrLeaves->original->getData()['page']['props']['attendanceRequests'])->toHaveCount(1);

    CarbonImmutable::setTestNow();
});

test('hr approval of clock-out completes log and clears missed flag', function () {
    [$employee, $hr, $office] = attendanceRequestSetup();
    $log = AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-12-07',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-12-07 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::APPROVED,
        'clock_out_anomaly_flags' => ['MISSED_CLOCK_OUT'],
    ]);
    $request = AttendanceRequest::query()->create([
        'user_id' => $employee->id,
        'work_date' => '2026-12-07',
        'request_type' => 'CLOCK_OUT',
        'clock_out_time' => '17:00',
        'reason' => 'Lupa absen pulang kemarin',
        'attachment_path' => 'attendance-requests/'.$employee->id.'/bukti.jpg',
        'status' => 'PENDING',
        'attendance_log_id' => $log->id,
    ]);

    $this->actingAs($hr)->postJson("/admin/attendance-requests/{$request->id}/approve")->assertOk();

    $fresh = $log->fresh();
    expect($fresh->clock_out_status)->toBe(VerificationStatus::APPROVED)
        ->and($fresh->clock_out_at)->not->toBeNull()
        ->and($fresh->clock_out_anomaly_flags ?? [])->not->toContain('MISSED_CLOCK_OUT');

    CarbonImmutable::setTestNow();
});

test('attendance request accepts empty reason with multiple attachments', function () {
    [$employee] = attendanceRequestSetup();

    $res = $this->actingAs($employee)->post('/attendance-requests', attendanceRequestPayload([
        'reason' => '',
        'attachments' => [
            UploadedFile::fake()->image('satu.jpg', 300, 300),
            UploadedFile::fake()->image('dua.png', 300, 300),
        ],
        'attachment' => null,
    ]))->assertCreated();

    $request = AttendanceRequest::query()->findOrFail($res->json('attendance_request.id'));
    expect($request->reason)->toBe('')
        ->and($request->attachment_paths)->toHaveCount(2)
        ->and($res->json('attachment_urls'))->toHaveCount(2);

    CarbonImmutable::setTestNow();
});

test('attendance request rejects more than ten attachments', function () {
    [$employee] = attendanceRequestSetup();
    $files = array_map(fn (int $i): UploadedFile => UploadedFile::fake()->image("f{$i}.jpg", 100, 100), range(1, 11));

    $this->actingAs($employee)->post('/attendance-requests', attendanceRequestPayload([
        'attachments' => $files,
        'attachment' => null,
    ]))->assertStatus(302)->assertSessionHasErrors([
        'attachments' => 'Maksimal 10 lampiran per pengajuan.',
    ]);

    CarbonImmutable::setTestNow();
});

test('attendance request attachment validation returns Indonesian messages', function () {
    [$employee] = attendanceRequestSetup();

    $this->actingAs($employee)->post('/attendance-requests', attendanceRequestPayload([
        'attachment' => null,
        'attachments' => [UploadedFile::fake()->image('besar.jpg', 300, 300)->size(3000)],
    ]))->assertStatus(302)->assertSessionHasErrors([
        'attachments.0' => 'Ukuran tiap lampiran maksimal 2 MB.',
    ]);

    $this->actingAs($employee)->post('/attendance-requests', attendanceRequestPayload([
        'attachment' => null,
        'attachments' => [UploadedFile::fake()->create('catatan.txt', 10, 'text/plain')],
    ]))->assertStatus(302)->assertSessionHasErrors([
        'attachments.0' => 'Lampiran harus berupa file JPG, JPEG, PNG, atau PDF.',
    ]);

    CarbonImmutable::setTestNow();
});

test('attendance request rejects work date before join date and calendar marks neutral', function () {
    [$employee] = attendanceRequestSetup();
    $employee->update(['join_date' => '2026-12-06']);

    $this->actingAs($employee)->post('/attendance-requests', attendanceRequestPayload([
        'work_date' => '2026-12-05',
    ]))->assertStatus(302)->assertSessionHasErrors('work_date');

    $history = $this->actingAs($employee)->get('/attendance/history?month=2026-12')->assertOk();
    $day = collect($history->original->getData()['page']['props']['calendarDays'])->firstWhere('date', '2026-12-05');

    expect($day['tone'])->toBe('neutral')
        ->and($day['can_request_attendance'])->toBeFalse();

    CarbonImmutable::setTestNow();
});

test('attendance request rejects duplicate pending and cancel removes stored files', function () {
    [$employee] = attendanceRequestSetup();

    $first = $this->actingAs($employee)->post('/attendance-requests', attendanceRequestPayload())->assertCreated();
    $request = AttendanceRequest::query()->findOrFail($first->json('attendance_request.id'));

    $this->actingAs($employee)->post('/attendance-requests', attendanceRequestPayload([
        'request_type' => 'BOTH',
        'clock_out_time' => '17:00',
    ]))->assertStatus(302)->assertSessionHasErrors('work_date');

    $cancelRes = $this->actingAs($employee)->postJson("/attendance-requests/{$request->id}/cancel")->assertOk();
    Storage::disk('local')->assertMissing($request->attachment_path);
    $request->refresh();
    expect($request->attachment_path)->toBeNull()
        ->and($request->attachment_paths)->toBeNull()
        ->and($cancelRes->json('attendance_request.attachment_url'))->toBeNull()
        ->and($cancelRes->json('attendance_request.attachment_urls'))->toBe([]);

    CarbonImmutable::setTestNow();
});

test('attendance request rejects spoofed image extension via magic bytes', function () {
    [$employee] = attendanceRequestSetup();
    $file = UploadedFile::fake()->createWithContent('fake.jpg', 'this is not an image');

    $this->actingAs($employee)->post('/attendance-requests', attendanceRequestPayload([
        'attachment' => $file,
    ]))->assertStatus(302)->assertSessionHasErrors('attachments');

    CarbonImmutable::setTestNow();
});

test('leave queue returns all pending attendance requests beyond history limit', function () {
    [$employee, $hr] = attendanceRequestSetup();

    for ($i = 0; $i < 101; $i++) {
        AttendanceRequest::query()->create([
            'user_id' => $employee->id,
            'work_date' => CarbonImmutable::parse('2026-12-07')->subDays($i % 7)->toDateString(),
            'request_type' => 'CLOCK_IN',
            'clock_in_time' => '08:00',
            'reason' => 'Lupa absen '.$i,
            'attachment_path' => 'attendance-requests/'.$employee->id.'/f'.$i.'.jpg',
            'status' => 'PENDING',
        ]);
    }

    $queue = $this->actingAs($hr)->get('/admin/leaves')->assertOk();
    expect($queue->original->getData()['page']['props']['attendanceRequests'])->toHaveCount(101);

    CarbonImmutable::setTestNow();
});

test('attendance request on manual day-off is blocked at submission and approval', function () {
    [$employee, $hr] = attendanceRequestSetup();
    $workDate = '2026-12-06';

    UserShiftSchedule::query()->create([
        'user_id' => $employee->id,
        'work_date' => $workDate,
        'shift_id' => null,
        'is_day_off' => true,
        'source' => ScheduleSource::MANUAL_OVERRIDE,
        'created_by' => $hr->id,
    ]);

    // Self-service submission on a day off is now blocked...
    $this->actingAs($employee)->post('/attendance-requests', attendanceRequestPayload([
        'work_date' => $workDate,
        'request_type' => 'BOTH',
        'clock_in_time' => '10:00',
        'clock_out_time' => '14:00',
        'reason' => 'Masuk lembur saat hari off.',
    ]))->assertStatus(302)->assertSessionHasErrors('work_date');

    // HR approval shares the same conflict guard, so it is blocked too.
    $requestId = AttendanceRequest::query()->create([
        'user_id' => $employee->id,
        'work_date' => $workDate,
        'request_type' => 'BOTH',
        'clock_in_time' => '10:00',
        'clock_out_time' => '14:00',
        'reason' => 'Masuk lembur saat hari off.',
        'attachment_path' => 'attendance-requests/'.$employee->id.'/bukti.jpg',
        'status' => 'PENDING',
    ])->id;

    $this->actingAs($hr)->postJson("/admin/attendance-requests/{$requestId}/approve")
        ->assertUnprocessable()
        ->assertJsonPath('errors.work_date.0', 'Pengajuan absensi tidak tersedia pada hari libur.');

    expect(AttendanceLog::query()
        ->where('user_id', $employee->id)
        ->whereDate('work_date', $workDate)
        ->exists())->toBeFalse();

    CarbonImmutable::setTestNow();
});

test('attendance request allows work date equal to join date in Asia/Jakarta and calendar exposes CLOCK_IN', function () {
    [$employee] = attendanceRequestSetup();
    $employee->update(['join_date' => '2026-12-07']);

    $history = $this->actingAs($employee)->get('/attendance/history?month=2026-12')->assertOk();
    $day = collect($history->original->getData()['page']['props']['calendarDays'])->firstWhere('date', '2026-12-07');

    expect($day['can_request_attendance'])->toBeTrue()
        ->and($day['allowed_request_types'])->toBe(['CLOCK_IN']);

    $this->actingAs($employee)->post('/attendance-requests', attendanceRequestPayload([
        'work_date' => '2026-12-07',
    ]))->assertCreated();

    CarbonImmutable::setTestNow();
});

test('calendar marks PARTIALLY_CANCELLED leave day as leave tone and blocks CLOCK_IN', function () {
    [$employee] = attendanceRequestSetup();

    $leave = LeaveRequest::query()->create([
        'user_id' => $employee->id,
        'type' => 'CUTI',
        'start_date' => '2026-12-06',
        'end_date' => '2026-12-07',
        'total_days' => 1,
        'reason' => 'Cuti sebagian dibatalkan',
        'status' => 'PARTIALLY_CANCELLED',
    ]);
    LeaveRequestDay::query()->create([
        'leave_request_id' => $leave->id,
        'user_id' => $employee->id,
        'leave_date' => '2026-12-07',
        'day_value' => 1,
        'status' => 'APPROVED',
    ]);

    $history = $this->actingAs($employee)->get('/attendance/history?month=2026-12')->assertOk();
    $day = collect($history->original->getData()['page']['props']['calendarDays'])->firstWhere('date', '2026-12-07');

    expect($day['tone'])->toBe('leave')
        ->and($day['label'])->toBe('Cuti')
        ->and($day['can_request_attendance'])->toBeFalse();

    CarbonImmutable::setTestNow();
});

test('approved clock-in attendance request stores actual late minutes beyond grace period', function () {
    [$employee, $hr] = attendanceRequestSetup();

    $shift = Shift::query()->create([
        'code' => 'LATE1',
        'name' => 'Late Shift',
        'start_time' => '08:00:00',
        'end_time' => '17:00:00',
        'grace_period_minutes' => 5,
        'auto_close_hours' => 12,
    ]);

    UserShiftSchedule::query()->create([
        'user_id' => $employee->id,
        'work_date' => '2026-12-07',
        'shift_id' => $shift->id,
        'is_day_off' => false,
        'source' => ScheduleSource::MANUAL_OVERRIDE,
        'created_by' => $hr->id,
    ]);

    $created = $this->actingAs($employee)->post('/attendance-requests', attendanceRequestPayload([
        'clock_in_time' => '08:40',
    ]))->assertCreated();

    $this->actingAs($hr)->postJson("/admin/attendance-requests/{$created->json('attendance_request.id')}/approve")->assertOk();

    $log = AttendanceLog::query()
        ->where('user_id', $employee->id)
        ->whereDate('work_date', '2026-12-07')
        ->firstOrFail();

    expect($log->late_minutes)->toBe(35);

    CarbonImmutable::setTestNow();
});

test('attendance request CLOCK_OUT on holiday with active clock-in still succeeds', function () {
    [$employee, , $office] = attendanceRequestSetup();

    Holiday::query()->create([
        'holiday_date' => '2026-12-07',
        'description' => 'Libur Uji',
        'holiday_type' => HolidayType::LOCAL,
        'location_id' => $office->id,
    ]);

    AttendanceLog::query()->create([
        'user_id' => $employee->id,
        'location_id' => $office->id,
        'source' => AttendanceSource::APP,
        'work_date' => '2026-12-07',
        'attempt_no' => 1,
        'is_active_attempt' => 1,
        'clock_in_at' => CarbonImmutable::parse('2026-12-07 08:00:00', 'Asia/Jakarta')->utc(),
        'clock_in_status' => VerificationStatus::APPROVED,
    ]);

    $this->actingAs($employee)->post('/attendance-requests', attendanceRequestPayload([
        'request_type' => 'CLOCK_OUT',
        'clock_in_time' => null,
        'clock_out_time' => '17:00',
    ]))->assertCreated();

    CarbonImmutable::setTestNow();
});
