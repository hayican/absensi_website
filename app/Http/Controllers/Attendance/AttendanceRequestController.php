<?php

namespace App\Http\Controllers\Attendance;

use App\Concerns\AttachmentValidationMessages;
use App\Enums\AttendanceSource;
use App\Enums\AuditAction;
use App\Enums\HolidayType;
use App\Enums\LeaveDayStatus;
use App\Enums\LeaveType;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Http\Controllers\Controller;
use App\Models\AttendanceLog;
use App\Models\AttendanceRequest;
use App\Models\Holiday;
use App\Models\LeaveRequestDay;
use App\Models\SalesVisit;
use App\Models\Shift;
use App\Models\User;
use App\Notifications\StatusChangedNotification;
use App\Services\AttendanceHelperService;
use App\Services\AuditLogger;
use App\Services\ImageEvidenceService;
use App\Services\LeaveBalanceService;
use App\Services\ScheduleResolverService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class AttendanceRequestController extends Controller
{
    use AttachmentValidationMessages;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ImageEvidenceService $imageEvidence,
        private readonly ScheduleResolverService $scheduleResolver,
        private readonly LeaveBalanceService $balanceService,
        private readonly AttendanceHelperService $helper,
    ) {}

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->loadMissing('officeLocation');
        $timezone = $user->officeLocation->timezone;
        $today = CarbonImmutable::now('UTC')->setTimezone($timezone)->startOfDay();

        $validated = $request->validate([
            'work_date' => ['required', 'date_format:Y-m-d'],
            'request_type' => ['required', Rule::in(['CLOCK_IN', 'CLOCK_OUT', 'BOTH'])],
            'clock_in_time' => ['nullable', 'date_format:H:i'],
            'clock_out_time' => ['nullable', 'date_format:H:i'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'attachments' => ['nullable', 'array', 'max:10'],
            'attachments.*' => ['file', 'mimes:jpg,jpeg,png,pdf', 'max:2048'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:2048'],
        ], $this->attachmentValidationMessages());

        $files = array_values(array_filter([
            ...($request->file('attachments') ?? []),
            $request->file('attachment'),
        ]));

        if ($files === []) {
            throw ValidationException::withMessages(['attachments' => ['Minimal 1 lampiran wajib diunggah.']]);
        }

        if (count($files) > 10) {
            throw ValidationException::withMessages(['attachments' => ['Maksimal 10 lampiran per pengajuan.']]);
        }

        $workDate = CarbonImmutable::parse((string) $validated['work_date'], $timezone)->startOfDay();

        if ($workDate->lt($today->subDays(7)) || $workDate->gt($today)) {
            throw ValidationException::withMessages([
                'work_date' => ['Tanggal pengajuan harus dalam 7 hari terakhir sampai hari ini.'],
            ]);
        }

        $dateStr = $workDate->toDateString();

        if ($dateStr < $user->join_date->toDateString()) {
            throw ValidationException::withMessages([
                'work_date' => ['Tanggal pengajuan tidak boleh sebelum tanggal masuk kerja.'],
            ]);
        }

        $type = (string) $validated['request_type'];
        $this->assertTimes($type, $validated);

        $this->assertNoConflicts($user, $dateStr, $type);

        $activeLog = $this->activeLog($user->id, $dateStr);

        if ($type === 'CLOCK_OUT') {
            if ($activeLog === null || $activeLog->clock_in_at === null) {
                throw ValidationException::withMessages(['request_type' => ['Belum ada Clock-In aktif untuk tanggal ini.']]);
            }

            if (in_array($activeLog->clock_out_status, [VerificationStatus::AUTO_APPROVED, VerificationStatus::APPROVED], true)) {
                throw ValidationException::withMessages(['request_type' => ['Clock-Out sudah sah dan tidak dapat diajukan ulang.']]);
            }

            $clockInLocal = $activeLog->clock_in_at->setTimezone($timezone);
            $requestedOut = CarbonImmutable::parse($dateStr.' '.(string) $validated['clock_out_time'], $timezone);

            if ($requestedOut->lte($clockInLocal)) {
                throw ValidationException::withMessages(['clock_out_time' => ['Jam Clock-Out harus setelah Clock-In.']]);
            }
        }

        $schedule = $this->scheduleResolver->resolveOrCreateSchedule($user, $dateStr);
        $shift = ($schedule !== null && ! $schedule->is_day_off) ? $schedule->shift : null;

        if ($shift !== null) {
            $shiftStart = substr((string) $shift->start_time, 0, 5);
            $shiftEnd = substr((string) $shift->end_time, 0, 5);

            if (isset($validated['clock_in_time']) && ((string) $validated['clock_in_time'] < $shiftStart || (string) $validated['clock_in_time'] > $shiftEnd)) {
                throw ValidationException::withMessages([
                    'clock_in_time' => ["Jam Clock-In harus dalam rentang shift {$shiftStart}–{$shiftEnd}."],
                ]);
            }

            if (isset($validated['clock_out_time']) && ((string) $validated['clock_out_time'] < $shiftStart || (string) $validated['clock_out_time'] > $shiftEnd)) {
                throw ValidationException::withMessages([
                    'clock_out_time' => ["Jam Clock-Out harus dalam rentang shift {$shiftStart}–{$shiftEnd}."],
                ]);
            }
        }

        $paths = [];

        try {
            $created = DB::transaction(function () use ($user, $dateStr, $type, $validated, $activeLog, $files, &$paths): AttendanceRequest {
                User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

                $hasPending = AttendanceRequest::query()
                    ->where('user_id', $user->id)
                    ->whereDate('work_date', $dateStr)
                    ->where('status', 'PENDING')
                    ->lockForUpdate()
                    ->exists();

                if ($hasPending) {
                    throw ValidationException::withMessages(['work_date' => ['Sudah ada pengajuan absensi PENDING di tanggal ini.']]);
                }

                foreach ($files as $file) {
                    $paths[] = $this->imageEvidence->storePrivateAttachment($file, 'attendance-requests', $user->id);
                }

                return AttendanceRequest::query()->create([
                    'user_id' => $user->id,
                    'work_date' => $dateStr,
                    'request_type' => $type,
                    'clock_in_time' => $validated['clock_in_time'] ?? null,
                    'clock_out_time' => $validated['clock_out_time'] ?? null,
                    'reason' => trim((string) ($validated['reason'] ?? '')),
                    'attachment_path' => $paths[0],
                    'attachment_paths' => $paths,
                    'status' => 'PENDING',
                    'attendance_log_id' => $type === 'CLOCK_OUT' ? $activeLog?->id : null,
                ]);
            });
        } catch (Throwable $e) {
            foreach ($paths as $path) {
                $this->imageEvidence->delete($path);
            }

            throw $e;
        }

        StatusChangedNotification::notifyHrAdmins(
            $user->id,
            'Pengajuan Absensi Baru',
            "{$user->name} mengajukan koreksi absensi untuk {$dateStr}.",
            '/admin/leaves?tab=absensi',
        );

        return response()->json([
            'attendance_request' => $this->serialize($created),
            'attachment_url' => $this->imageEvidence->signedUrl($paths[0]),
            'attachment_urls' => array_map(fn (string $path): string => $this->imageEvidence->signedUrl($path), $paths),
        ], 201);
    }

    public function cancel(Request $request, AttendanceRequest $attendanceRequest): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($attendanceRequest->user_id !== $user->id) {
            abort(403);
        }

        DB::transaction(function () use ($attendanceRequest): void {
            $locked = AttendanceRequest::query()->whereKey($attendanceRequest->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'PENDING') {
                throw ValidationException::withMessages(['status' => ['Hanya pengajuan PENDING yang dapat dibatalkan.']]);
            }

            $paths = is_array($locked->attachment_paths) ? $locked->attachment_paths : [$locked->attachment_path];
            $paths = array_values(array_filter($paths));

            $locked->update([
                'status' => 'CANCELLED',
                'attachment_path' => null,
                'attachment_paths' => null,
            ]);

            $deleteFiles = function () use ($paths): void {
                foreach ($paths as $path) {
                    $this->imageEvidence->delete($path);
                }
            };

            // RefreshDatabase never commits its wrapping transaction, so afterCommit would never run in tests.
            if (app()->runningUnitTests()) {
                $deleteFiles();
            } else {
                DB::afterCommit($deleteFiles);
            }
        });

        return response()->json(['attendance_request' => $this->serialize($attendanceRequest->fresh())]);
    }

    public function approve(Request $request, AttendanceRequest $attendanceRequest): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($attendanceRequest->user_id === $actor->id) {
            abort(403, 'Dilarang menyetujui pengajuan milik sendiri.');
        }

        $updated = DB::transaction(function () use ($attendanceRequest, $actor): AttendanceRequest {
            $locked = AttendanceRequest::query()->whereKey($attendanceRequest->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'PENDING') {
                throw ValidationException::withMessages(['status' => ['Pengajuan sudah diproses.']]);
            }

            $user = User::query()->with('officeLocation')->whereKey($locked->user_id)->lockForUpdate()->firstOrFail();
            $timezone = $user->officeLocation->timezone;
            $dateStr = $locked->work_date->toDateString();

            $this->assertNoConflicts($user, $dateStr, $locked->request_type, $locked->id);
            $log = $this->applyAttendance($user, $locked, $timezone);

            $this->helper->cancelPendingLeaveDayOnPresence($user->id, $dateStr);

            $isCollective = Holiday::query()
                ->whereDate('holiday_date', $dateStr)
                ->where('holiday_type', HolidayType::COLLECTIVE_LEAVE)
                ->where(fn ($query) => $query->whereNull('location_id')->orWhere('location_id', $user->office_location_id))
                ->exists();

            if ($isCollective) {
                $this->balanceService->syncCollectiveLeaveForYear((int) $locked->work_date->year, $user);
            }

            $locked->update([
                'status' => 'APPROVED',
                'reviewed_by' => $actor->id,
                'reviewed_at' => now('UTC'),
                'attendance_log_id' => $log->id,
            ]);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'attendance_requests',
                recordId: $locked->id,
                action: AuditAction::CORRECT_STATUS,
                oldValues: ['status' => 'PENDING'],
                newValues: ['status' => 'APPROVED', 'attendance_log_id' => $log->id],
                reason: $locked->reason,
            );

            $user->notify(new StatusChangedNotification(
                title: 'Pengajuan absensi disetujui',
                message: 'Pengajuan absensi Anda untuk '.$dateStr.' telah disetujui HR.',
                url: $user->role === UserRole::HR_ADMIN
                    ? route('admin.pengajuan-saya', absolute: false)
                    : route('leave.index', absolute: false),
            ));

            return $locked->fresh(['user', 'reviewer', 'attendanceLog']);
        });

        return response()->json(['attendance_request' => $this->serialize($updated)]);
    }

    public function reject(Request $request, AttendanceRequest $attendanceRequest): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($attendanceRequest->user_id === $actor->id) {
            abort(403, 'Dilarang menolak pengajuan milik sendiri.');
        }

        $validated = $request->validate([
            'reject_reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        DB::transaction(function () use ($attendanceRequest, $actor, $validated): void {
            $locked = AttendanceRequest::query()->whereKey($attendanceRequest->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'PENDING') {
                throw ValidationException::withMessages(['status' => ['Pengajuan sudah diproses.']]);
            }

            $locked->update([
                'status' => 'REJECTED',
                'reject_reason' => trim((string) $validated['reject_reason']),
                'reviewed_by' => $actor->id,
                'reviewed_at' => now('UTC'),
            ]);
        });

        $this->audit->log(
            actorId: $actor->id,
            entity: 'attendance_requests',
            recordId: $attendanceRequest->id,
            action: AuditAction::UPDATE,
            oldValues: ['status' => 'PENDING'],
            newValues: ['status' => 'REJECTED', 'reject_reason' => $validated['reject_reason']],
        );

        $recipient = $attendanceRequest->user;
        $recipient->notify(new StatusChangedNotification(
            title: 'Pengajuan absensi ditolak',
            message: 'Pengajuan absensi Anda ditolak: '.trim((string) $validated['reject_reason']),
            url: $recipient->role === UserRole::HR_ADMIN
                ? route('admin.pengajuan-saya', absolute: false)
                : route('leave.index', absolute: false),
        ));

        return response()->json(['attendance_request' => $this->serialize($attendanceRequest->fresh(['user', 'reviewer']))]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function assertTimes(string $type, array $validated): void
    {
        if (in_array($type, ['CLOCK_IN', 'BOTH'], true) && empty($validated['clock_in_time'])) {
            throw ValidationException::withMessages(['clock_in_time' => ['Jam Clock-In wajib diisi.']]);
        }

        if (in_array($type, ['CLOCK_OUT', 'BOTH'], true) && empty($validated['clock_out_time'])) {
            throw ValidationException::withMessages(['clock_out_time' => ['Jam Clock-Out wajib diisi.']]);
        }

        if ($type === 'BOTH' && (string) $validated['clock_out_time'] <= (string) $validated['clock_in_time']) {
            throw ValidationException::withMessages(['clock_out_time' => ['Jam Clock-Out harus setelah Clock-In.']]);
        }
    }

    private function assertNoConflicts(User $user, string $date, string $type, ?int $ignoreRequestId = null): void
    {
        $hasLeave = LeaveRequestDay::query()
            ->where('user_id', $user->id)
            ->whereDate('leave_date', $date)
            ->where('status', LeaveDayStatus::APPROVED)
            ->whereHas('leaveRequest', fn ($query) => $query->whereIn('type', [LeaveType::CUTI, LeaveType::IZIN, LeaveType::SAKIT]))
            ->exists();

        if ($hasLeave) {
            throw ValidationException::withMessages(['work_date' => ['Tanggal ini sudah memiliki Cuti/Izin/Sakit yang disetujui.']]);
        }

        $hasPending = AttendanceRequest::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $date)
            ->where('status', 'PENDING')
            ->when($ignoreRequestId !== null, fn ($query) => $query->whereKeyNot($ignoreRequestId))
            ->exists();

        if ($hasPending) {
            throw ValidationException::withMessages(['work_date' => ['Sudah ada pengajuan absensi PENDING di tanggal ini.']]);
        }

        if (in_array($type, ['CLOCK_IN', 'BOTH'], true)
            && ! $this->balanceService->isEffectiveWorkDay($user, $date)) {
            throw ValidationException::withMessages(['work_date' => ['Pengajuan absensi tidak tersedia pada hari libur.']]);
        }

        $activeLog = $this->activeLog($user->id, $date);

        if (in_array($type, ['CLOCK_IN', 'BOTH'], true) && $activeLog !== null) {
            throw ValidationException::withMessages(['request_type' => ['Sudah ada absensi aktif di tanggal ini.']]);
        }
    }

    private function activeLog(int $userId, string $date): ?AttendanceLog
    {
        return AttendanceLog::query()
            ->where('user_id', $userId)
            ->whereDate('work_date', $date)
            ->where('is_active_attempt', 1)
            ->latest('attempt_no')
            ->first();
    }

    private function applyAttendance(User $user, AttendanceRequest $request, string $timezone): AttendanceLog
    {
        $date = $request->work_date->toDateString();
        $schedule = $user->shiftSchedules()->with('shift')->whereDate('work_date', $date)->first();
        $isHoliday = $this->scheduleResolver->isHoliday($date, $user->office_location_id);
        $isDayOff = ! $this->balanceService->isEffectiveWorkDayFrom($user, $date, $isHoliday, $schedule);
        $shift = $isDayOff ? null : ($schedule->shift ?? $this->resolveShift($user, $date));
        $effectiveStart = $this->scheduleResolver->effectiveStartTime($date, $timezone, $shift);
        $effectiveEnd = $this->scheduleResolver->effectiveEndTime($date, $timezone, $shift);

        if ($request->request_type === 'CLOCK_OUT') {
            $log = AttendanceLog::query()->whereKey($request->attendance_log_id)->lockForUpdate()->first();

            if ($log === null
                || $log->is_active_attempt !== 1
                || $log->clock_in_status === VerificationStatus::REJECTED
                || $log->clock_in_at === null) {
                throw ValidationException::withMessages(['request_type' => ['Clock-In aktif dan sah tidak ditemukan.']]);
            }

            if (SalesVisit::query()
                ->where('user_id', $user->id)
                ->whereDate('visit_date', $date)
                ->where('visit_status', 'IN_PROGRESS')
                ->exists()) {
                throw ValidationException::withMessages(['request_type' => ['Selesaikan Visit-Out terlebih dahulu sebelum Clock-Out.']]);
            }
        } else {
            $log = null;
        }

        if ($log === null) {
            $clockIn = CarbonImmutable::parse($date.' '.(string) $request->clock_in_time, $timezone);
            $lateMinutes = 0;
            if (! $isDayOff && $effectiveStart !== null) {
                $cutoff = $effectiveStart->addMinutes($shift->grace_period_minutes);
                if ($clockIn->greaterThan($cutoff)) {
                    $lateMinutes = max(1, (int) ceil($cutoff->diffInMinutes($clockIn)));
                }
            }

            $office = $user->officeLocation;
            $log = AttendanceLog::query()->create([
                'user_id' => $user->id,
                'location_id' => $user->office_location_id,
                'shift_id' => $shift?->id,
                'source' => AttendanceSource::MANUAL_HR,
                'work_date' => $date,
                'attempt_no' => (int) AttendanceLog::query()->where('user_id', $user->id)->whereDate('work_date', $date)->max('attempt_no') + 1,
                'is_active_attempt' => 1,
                'clock_in_at' => $clockIn->utc(),
                'clock_in_status' => VerificationStatus::APPROVED,
                'clock_in_notes' => $request->reason,
                'schedule_start_time' => $effectiveStart?->format('H:i:s'),
                'schedule_end_time' => $effectiveEnd?->format('H:i:s'),
                'late_minutes' => $lateMinutes,
                'grace_period_minutes' => $shift?->grace_period_minutes,
                'auto_close_hours' => $shift?->auto_close_hours,
                'office_lat' => $office?->latitude,
                'office_lng' => $office?->longitude,
                'office_radius_m' => $office?->radius_m,
                'clock_in_anomaly_flags' => $isDayOff ? ['OFF_DAY_ATTENDANCE'] : null,
            ]);
        }

        if (in_array($request->request_type, ['CLOCK_OUT', 'BOTH'], true)) {
            $clockOut = CarbonImmutable::parse($date.' '.(string) $request->clock_out_time, $timezone);
            $earlyLeave = 0;
            if (! $isDayOff && $effectiveEnd !== null && $clockOut->lessThan($effectiveEnd)) {
                $earlyLeave = max(1, (int) ceil($clockOut->diffInMinutes($effectiveEnd)));
            }

            $flags = array_values(array_filter(
                $log->clock_out_anomaly_flags ?? [],
                fn (string $flag): bool => $flag !== 'MISSED_CLOCK_OUT',
            ));
            if ($isDayOff && ! in_array('OFF_DAY_ATTENDANCE', $flags, true)) {
                $flags[] = 'OFF_DAY_ATTENDANCE';
            }

            $log->update([
                'clock_out_at' => $clockOut->utc(),
                'clock_out_status' => VerificationStatus::APPROVED,
                'clock_out_notes' => $request->reason,
                'early_leave_minutes' => $earlyLeave,
                'clock_out_anomaly_flags' => $flags !== [] ? $flags : null,
            ]);
        }

        return $log->fresh();
    }

    private function resolveShift(User $user, string $date): ?Shift
    {
        $schedule = $user->shiftSchedules()->with('shift')->whereDate('work_date', $date)->first();

        if ($schedule?->shift !== null) {
            return $schedule->shift;
        }

        $pattern = $user->defaultShiftPattern;
        $isoDay = CarbonImmutable::parse($date)->dayOfWeekIso;
        $shiftId = $pattern?->shiftIdForIsoDay($isoDay);

        return $shiftId !== null ? Shift::query()->find($shiftId) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(AttendanceRequest $request): array
    {
        $arr = $request->toArray();
        $paths = is_array($request->attachment_paths) ? $request->attachment_paths : ($request->attachment_path !== null ? [$request->attachment_path] : []);
        $arr['attachment_url'] = $paths !== [] ? $this->imageEvidence->signedUrl($paths[0]) : null;
        $arr['attachment_urls'] = array_map(fn (string $path): string => $this->imageEvidence->signedUrl($path), $paths);

        return $arr;
    }
}
