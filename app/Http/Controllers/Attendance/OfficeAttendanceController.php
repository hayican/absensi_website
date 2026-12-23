<?php

namespace App\Http\Controllers\Attendance;

use App\Enums\AttendanceSource;
use App\Enums\AuditAction;
use App\Enums\LocationStatus;
use App\Enums\LocationType;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Enums\VisitStatus;
use App\Http\Controllers\Controller;
use App\Models\ActivityCategory;
use App\Models\AttendanceLog;
use App\Models\Location;
use App\Models\SalesVisit;
use App\Models\Shift;
use App\Models\User;
use App\Notifications\StatusChangedNotification;
use App\Services\AntiFraudService;
use App\Services\AttendanceHelperService;
use App\Services\AuditLogger;
use App\Services\GeoLocationService;
use App\Services\ImageEvidenceService;
use App\Services\LeaveBalanceService;
use App\Services\ScheduleResolverService;
use App\Services\TokenGuardService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class OfficeAttendanceController extends Controller
{
    public function __construct(
        private readonly GeoLocationService $geo,
        private readonly ScheduleResolverService $scheduleResolver,
        private readonly AntiFraudService $antiFraud,
        private readonly TokenGuardService $tokenGuard,
        private readonly ImageEvidenceService $imageEvidence,
        private readonly AttendanceHelperService $helper,
        private readonly LeaveBalanceService $balanceService,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $component = $user->role === UserRole::HR_ADMIN
            ? 'admin/AbsenSayaMobile'
            : 'office/Absen';

        return $this->renderAttendancePage($request, $user, $component);
    }

    public function adminIndex(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        return $this->renderAttendancePage($request, $user, 'admin/AbsenSaya');
    }

    private function renderAttendancePage(Request $request, User $user, string $component): Response
    {
        $user->load(['officeLocation', 'defaultShiftPattern']);

        /** @var Location $office */
        $office = $user->officeLocation;
        $timezone = $office->timezone;
        $nowUtc = CarbonImmutable::now('UTC');
        $nowLocal = $nowUtc->setTimezone($timezone);
        $workDate = $nowLocal->toDateString();

        $schedule = $this->scheduleResolver->resolveOrCreateSchedule($user, $workDate);
        $shift = $schedule?->shift;
        $isEffectiveWorkDay = $this->balanceService->isEffectiveWorkDay($user, $workDate);
        $isDayOff = ! $isEffectiveWorkDay || $shift === null;
        $hasApprovedTimeOff = $this->scheduleResolver->hasApprovedTimeOff($user->id, $workDate);
        $isHoliday = $this->scheduleResolver->isHoliday($workDate, $user->office_location_id);

        $activeLog = AttendanceLog::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $workDate)
            ->where('is_active_attempt', 1)
            ->first();

        $rejectedLog = null;
        if ($activeLog === null) {
            $rejectedLog = AttendanceLog::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', $workDate)
                ->where('clock_in_status', VerificationStatus::REJECTED)
                ->latest('attempt_no')
                ->first();
        }

        $effectiveStart = $this->scheduleResolver->effectiveStartTime($workDate, $timezone, $shift);
        $effectiveEnd = $this->scheduleResolver->effectiveEndTime($workDate, $timezone, $shift);
        $endOfDay = CarbonImmutable::parse("{$workDate} 23:59:59", $timezone);
        $closeDeadline = $this->resolveCloseDeadline($workDate, $timezone, $isEffectiveWorkDay, $shift, $activeLog);

        $retryDeadline = ! $isEffectiveWorkDay
            ? $endOfDay
            : ($effectiveEnd ?? $endOfDay);

        $canRetryRejected = $rejectedLog !== null
            && $rejectedLog->clock_out_at === null
            && $nowLocal->lessThan($retryDeadline);

        $canRetryClockOut = $activeLog !== null
            && $activeLog->clock_in_status !== VerificationStatus::REJECTED
            && $activeLog->clock_out_status === VerificationStatus::REJECTED
            && ! in_array('MISSED_CLOCK_OUT', $activeLog->clock_out_anomaly_flags ?? [], true)
            && $nowLocal->lessThanOrEqualTo($closeDeadline);

        $recentLogs = AttendanceLog::query()
            ->with('shift:id,code')
            ->where('user_id', $user->id)
            ->whereDate('work_date', '>=', $nowLocal->subDays(6)->toDateString())
            ->whereDate('work_date', '<=', $workDate)
            ->orderByDesc('work_date')
            ->orderByDesc('attempt_no')
            ->get()
            ->map(fn (AttendanceLog $log): array => [
                'id' => $log->id,
                'date' => $log->work_date->toDateString(),
                'attempt_no' => $log->attempt_no,
                'shift' => $log->shift?->code,
                'clock_in_at' => $log->clock_in_at?->setTimezone($timezone)->format('H:i'),
                'clock_out_at' => $log->clock_out_at?->setTimezone($timezone)->format('H:i'),
                'clock_in_status' => $log->clock_in_status->value,
                'clock_out_status' => $log->clock_out_status?->value,
                'clock_in_flags' => $log->clock_in_anomaly_flags ?? [],
                'clock_out_flags' => $log->clock_out_anomaly_flags ?? [],
            ]);

        $activeVisit = SalesVisit::query()
            ->with('outletLocation:id,name,code,address,timezone,radius_m')
            ->where('user_id', $user->id)
            ->whereDate('visit_date', $workDate)
            ->where('visit_status', VisitStatus::IN_PROGRESS)
            ->first();

        $todayVisits = SalesVisit::query()
            ->with('outletLocation:id,name,code,address,timezone,radius_m')
            ->where('user_id', $user->id)
            ->whereDate('visit_date', $workDate)
            ->orderByDesc('visit_in_at')
            ->get()
            ->map(fn (SalesVisit $visit): array => [
                'id' => $visit->id,
                'outlet_name' => $visit->placeLabel(),
                'outlet_code' => $visit->placeCode(),
                'visit_in_at' => $visit->visit_in_at?->setTimezone($visit->outletLocation->timezone)->format('H:i'),
                'visit_out_at' => $visit->visit_out_at?->setTimezone($visit->outletLocation->timezone)->format('H:i'),
                'visit_status' => $visit->visit_status->value,
                'verification_status' => $visit->verification_status->value,
                'is_within_radius' => (float) ($visit->visit_in_distance_m ?? 0) <= ($visit->outlet_radius_m ?? $visit->outletLocation->radius_m),
                'radius_label' => (float) ($visit->visit_in_distance_m ?? 0) <= ($visit->outlet_radius_m ?? $visit->outletLocation->radius_m) ? 'Di dalam radius' : 'Di luar radius',
            ])->values();

        $recentOutlets = SalesVisit::query()
            ->with('outletLocation:id,name,code')
            ->where('user_id', $user->id)
            ->latest('visit_date')
            ->limit(5)
            ->get()
            ->pluck('outletLocation')
            ->filter()
            ->unique('id')
            ->values()
            ->map(fn ($outlet): array => ['id' => $outlet->id, 'name' => $outlet->name, 'code' => $outlet->code]);

        $activityCategories = ActivityCategory::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        $canVisitIn = $activeLog !== null
            && $activeLog->clock_out_at === null
            && $activeLog->clock_out_status === null
            && in_array($activeLog->clock_in_status, [VerificationStatus::AUTO_APPROVED, VerificationStatus::PENDING_REVIEW, VerificationStatus::APPROVED], true);

        $cancelQuotaRemaining = max(0, SalesVisitController::MAX_CANCELS_PER_DAY - SalesVisit::query()
            ->where('user_id', $user->id)
            ->whereDate('visit_date', $workDate)
            ->where('visit_status', VisitStatus::CANCELLED)
            ->count());

        $activeTab = $request->query('tab') === 'kunjungan' ? 'kunjungan' : 'absensi';

        return Inertia::render($component, [
            'office' => [
                'id' => $office->id,
                'name' => $office->name,
                'radius_m' => $office->radius_m,
                'timezone' => $timezone,
                'latitude' => (float) $office->latitude,
                'longitude' => (float) $office->longitude,
            ],
            'serverTimeIso' => $nowUtc->toIso8601String(),
            'workDate' => $workDate,
            'shift' => $shift !== null ? [
                'code' => $shift->code,
                'name' => $shift->name,
                'start_time' => $shift->start_time,
                'end_time' => $shift->end_time,
                'grace_period_minutes' => $shift->grace_period_minutes,
            ] : null,
            'isDayOff' => $isDayOff,
            'hasApprovedTimeOff' => $hasApprovedTimeOff,
            'isHoliday' => $isHoliday,
            'effectiveStartIso' => $effectiveStart?->toIso8601String(),
            'effectiveEndIso' => $effectiveEnd?->toIso8601String(),
            'closeDeadlineIso' => $closeDeadline->toIso8601String(),
            'retryDeadlineIso' => $retryDeadline->toIso8601String(),
            'activeLog' => $activeLog !== null ? $this->summarizeAttendanceLog($activeLog) : null,
            'rejectedLog' => $rejectedLog !== null ? $this->summarizeAttendanceLog($rejectedLog) : null,
            'canRetryRejected' => $canRetryRejected,
            'canRetryClockOut' => $canRetryClockOut,
            'isRetryClockIn' => $canRetryRejected,
            'recentLogs' => $recentLogs,
            'activeTab' => $activeTab,
            'visitData' => [
                'activeVisit' => $activeVisit !== null ? [
                    'id' => $activeVisit->id,
                    'outlet_location_id' => $activeVisit->outlet_location_id,
                    'visit_in_at' => $activeVisit->visit_in_at?->toIso8601String(),
                    'visit_status' => $activeVisit->visit_status->value,
                    'verification_status' => $activeVisit->verification_status->value,
                    'visit_in_notes' => $activeVisit->visit_in_notes,
                    'visit_in_distance_m' => $activeVisit->visit_in_distance_m !== null ? (float) $activeVisit->visit_in_distance_m : null,
                    'outlet_radius_m' => (int) ($activeVisit->outlet_radius_m ?? $activeVisit->outletLocation->radius_m),
                    'outlet_location' => [
                        'id' => $activeVisit->outletLocation->id,
                        'name' => $activeVisit->placeLabel(),
                        'code' => $activeVisit->placeCode(),
                        'address' => $activeVisit->outletLocation->address,
                        'timezone' => $activeVisit->outletLocation->timezone,
                        'radius_m' => $activeVisit->outletLocation->radius_m,
                    ],
                ] : null,
                'todayVisits' => $todayVisits,
                'recentOutlets' => $recentOutlets,
                'activityCategories' => $activityCategories,
                'cancelQuotaRemaining' => $cancelQuotaRemaining,
                'canVisitIn' => $canVisitIn,
                'visitInBlockedReason' => $canVisitIn ? null : 'Clock-In aktif hari ini wajib dilakukan sebelum Visit-In.',
                'hasInProgressVisit' => $activeVisit !== null,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function summarizeAttendanceLog(AttendanceLog $log): array
    {
        return [
            'id' => $log->id,
            'attempt_no' => $log->attempt_no,
            'clock_in_at' => $log->clock_in_at?->toIso8601String(),
            'clock_out_at' => $log->clock_out_at?->toIso8601String(),
            'clock_in_status' => $log->clock_in_status->value,
            'clock_out_status' => $log->clock_out_status?->value,
            'clock_in_anomaly_flags' => $log->clock_in_anomaly_flags ?? [],
            'clock_out_anomaly_flags' => $log->clock_out_anomaly_flags ?? [],
            'clock_in_reject_reason' => $log->clock_in_reject_reason,
            'clock_out_reject_reason' => $log->clock_out_reject_reason,
            'clock_in_notes' => $log->clock_in_notes,
            'clock_out_notes' => $log->clock_out_notes,
            'late_minutes' => $log->late_minutes,
            'early_leave_minutes' => $log->early_leave_minutes,
            'schedule_start_time' => $log->schedule_start_time,
            'schedule_end_time' => $log->schedule_end_time,
            'auto_close_hours' => $log->auto_close_hours,
        ];
    }

    public function clockIn(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->load(['officeLocation', 'defaultShiftPattern']);

        $validated = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'accuracy_m' => ['required', 'numeric', 'min:0'],
            'gps_session_token' => ['required', 'string'],
            'camera_token' => ['required', 'string'],
            'photo' => ['required', 'file', 'max:2048'],
            'notes' => ['nullable', 'string', 'max:500'],
            'is_late_permission' => ['nullable', 'boolean'],
        ]);

        $idempotencyKey = (string) $validated['idempotency_key'];

        // FR-5: Check idempotency BEFORE consuming single-use tokens
        $existingByKey = AttendanceLog::query()
            ->where('clock_in_idempotency_key', $idempotencyKey)
            ->first();

        if ($existingByKey !== null) {
            if ($existingByKey->user_id !== $user->id) {
                return response()->json(['message' => 'Idempotency key sudah digunakan oleh pengguna lain.'], 409);
            }

            return response()->json(['attendance' => $this->employeeAttendancePayload($existingByKey), 'idempotent_replay' => true]);
        }

        /** @var Location $office */
        $office = $user->officeLocation;
        $timezone = $office->timezone;
        $nowUtc = CarbonImmutable::now('UTC');
        $nowLocal = $nowUtc->setTimezone($timezone);
        $workDate = $nowLocal->toDateString();

        if ($this->scheduleResolver->hasApprovedTimeOff($user->id, $workDate)) {
            throw ValidationException::withMessages([
                'attendance' => ['Anda tidak dapat absen karena sedang dalam status Cuti/Izin/Sakit yang telah disetujui hari ini.'],
            ]);
        }

        $activeExists = AttendanceLog::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $workDate)
            ->where('is_active_attempt', 1)
            ->exists();

        if ($activeExists) {
            throw ValidationException::withMessages([
                'attendance' => ['Anda sudah melakukan Clock-In aktif hari ini.'],
            ]);
        }

        $schedule = $this->scheduleResolver->resolveOrCreateSchedule($user, $workDate);
        $shift = $schedule?->shift;
        $isEffectiveWorkDay = $this->balanceService->isEffectiveWorkDay($user, $workDate);
        $isDayOff = ! $isEffectiveWorkDay || $shift === null;

        $effectiveStart = $this->scheduleResolver->effectiveStartTime($workDate, $timezone, $shift);
        $effectiveEnd = $this->scheduleResolver->effectiveEndTime($workDate, $timezone, $shift);
        $endOfDay = CarbonImmutable::parse("{$workDate} 23:59:59", $timezone);
        $retryDeadline = ! $isEffectiveWorkDay
            ? $endOfDay
            : ($effectiveEnd ?? $endOfDay);

        $lastRejected = AttendanceLog::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $workDate)
            ->where('clock_in_status', VerificationStatus::REJECTED)
            ->latest('attempt_no')
            ->first();

        $isRetry = false;

        if ($lastRejected !== null) {
            if ($lastRejected->clock_out_at !== null || $nowLocal->greaterThanOrEqualTo($retryDeadline)) {
                throw ValidationException::withMessages([
                    'attendance' => ['Batas waktu absen ulang sudah berakhir. Hubungi HR Admin untuk koreksi status.'],
                ]);
            }
            $isRetry = true;
        } elseif (! $isDayOff && $effectiveStart !== null && $effectiveEnd !== null) {
            $openAt = $effectiveStart->subHours(2);
            $clampedEffectiveEnd = $effectiveEnd->greaterThan($endOfDay) ? $endOfDay : $effectiveEnd;
            if ($nowLocal->lessThan($openAt) || $nowLocal->greaterThanOrEqualTo($clampedEffectiveEnd)) {
                throw ValidationException::withMessages([
                    'attendance' => ['Clock-In di luar jendela waktu shift yang diizinkan.'],
                ]);
            }
        }

        $lat = (float) $validated['lat'];
        $lng = (float) $validated['lng'];
        $accuracyM = (float) $validated['accuracy_m'];
        $matchedLocation = $this->matchActiveLocation($lat, $lng);
        $insideRadius = $matchedLocation !== null;
        if ($matchedLocation !== null) {
            $office = $matchedLocation;
        }
        $distanceM = $this->geo->haversineMeters($lat, $lng, (float) $office->latitude, (float) $office->longitude);

        $geoFlags = $insideRadius ? [] : ['OUT_OF_RADIUS'];
        if ($accuracyM > 100.0) {
            $geoFlags[] = 'LOW_ACCURACY';
        } elseif ($accuracyM > $office->radius_m) {
            $geoFlags[] = 'UNCERTAIN_ACCURACY';
        }
        // Mock-location tools pin the exact configured centre with a tiny accuracy; real GPS rarely does.
        if ($insideRadius && $distanceM < 1.0 && $accuracyM < 8.0) {
            $geoFlags[] = 'EXACT_CENTER_COORDS';
        }
        $geoEval = [
            'blocked' => false,
            'flags' => $geoFlags,
            'requires_notes' => ! $insideRadius || $accuracyM > $office->radius_m || $accuracyM > 100.0,
        ];

        $notes = trim((string) ($validated['notes'] ?? ''));
        $isRetryAfterEnd = $isRetry && $effectiveEnd !== null && $nowLocal->greaterThanOrEqualTo($effectiveEnd);
        $lateMinutes = 0;

        if (! $isDayOff && $effectiveStart !== null) {
            $grace = $shift->grace_period_minutes;
            $lateCutoff = $effectiveStart->addMinutes($grace);
            if ($nowLocal->greaterThan($lateCutoff)) {
                $lateMinutes = max(1, (int) ceil(($effectiveStart->diffInSeconds($nowLocal) - $grace * 60) / 60));
            }
        }

        $requiresDayOffNotes = $isDayOff;
        $requiresClockInNotes = $geoEval['requires_notes'] || $requiresDayOffNotes || $isRetry;
        if ($requiresClockInNotes && mb_strlen($notes) < 10) {
            throw ValidationException::withMessages([
                'notes' => ['Alasan wajib diisi minimal 10 karakter saat di luar radius kantor, akurasi GPS rendah, hari libur, atau absen ulang.'],
            ]);
        }

        $isLatePermission = (bool) ($validated['is_late_permission'] ?? false);
        if ($isLatePermission) {
            $latePermissionError = 'Izin masuk siang hanya berlaku saat terlambat pada hari kerja efektif.';

            if ($lateMinutes <= 0) {
                throw ValidationException::withMessages(['is_late_permission' => [$latePermissionError]]);
            }

            if (mb_strlen($notes) < 10) {
                throw ValidationException::withMessages([
                    'notes' => ['Alasan izin masuk siang wajib diisi minimal 10 karakter.'],
                ]);
            }
        }

        $gpsTokenResult = $this->tokenGuard->validateGpsSessionToken((string) $validated['gps_session_token'], $user->id);
        $this->tokenGuard->validateCameraToken((string) $validated['camera_token'], $user->id);

        $deviceId = $this->helper->resolveDeviceId($request);
        /** @var UploadedFile $photo */
        $photo = $request->file('photo');
        $photoPath = $this->imageEvidence->storeWatermarkedPhoto(
            file: $photo,
            userId: $user->id,
            nik: $user->nik,
            locationLabel: $office->name,
            lat: $lat,
            lng: $lng,
            accuracyM: $accuracyM,
            serverTime: $nowUtc,
            timezone: $timezone,
            employeeName: $user->name,
            distanceM: $distanceM,
        );

        $idempotentReplay = false;

        try {
            $log = DB::transaction(function () use (
                $user,
                $office,
                $timezone,
                $workDate,
                $nowUtc,
                $nowLocal,
                $retryDeadline,
                $photoPath,
                $lat,
                $lng,
                $accuracyM,
                $distanceM,
                $deviceId,
                $request,
                $notes,
                $idempotencyKey,
                $lateMinutes,
                $geoEval,
                $gpsTokenResult,
                $isLatePermission,
                $isRetryAfterEnd,
                $validated,
                &$idempotentReplay,
            ): AttendanceLog {
                User::query()->whereKey($user->id)->lockForUpdate()->first();

                // Re-resolve after the lock: HR may have changed today's schedule
                // to override/day-off while this request was being prepared.
                $lockedSchedule = $this->scheduleResolver->resolveOrCreateSchedule($user, $workDate);
                $shift = $lockedSchedule?->shift;
                $isDayOff = ! $this->balanceService->isEffectiveWorkDay($user, $workDate) || $shift === null;
                $effectiveStart = $this->scheduleResolver->effectiveStartTime($workDate, $timezone, $shift);
                $effectiveEnd = $this->scheduleResolver->effectiveEndTime($workDate, $timezone, $shift);
                if ($isDayOff) {
                    $lateMinutes = 0;
                }

                $this->tokenGuard->validateGpsSessionToken((string) $validated['gps_session_token'], $user->id);
                $this->tokenGuard->validateCameraToken((string) $validated['camera_token'], $user->id);

                $existingIdempotent = AttendanceLog::query()
                    ->where('user_id', $user->id)
                    ->where('clock_in_idempotency_key', $idempotencyKey)
                    ->first();
                if ($existingIdempotent !== null) {
                    $idempotentReplay = true;

                    return $existingIdempotent;
                }

                if ($this->scheduleResolver->hasApprovedTimeOff($user->id, $workDate)) {
                    throw ValidationException::withMessages([
                        'attendance' => ['Anda tidak dapat absen karena sedang dalam status Cuti/Izin/Sakit yang telah disetujui hari ini.'],
                    ]);
                }

                $activeExists = AttendanceLog::query()
                    ->where('user_id', $user->id)
                    ->whereDate('work_date', $workDate)
                    ->where('is_active_attempt', 1)
                    ->exists();
                if ($activeExists) {
                    throw ValidationException::withMessages([
                        'attendance' => ['Anda sudah melakukan Clock-In aktif hari ini.'],
                    ]);
                }

                $lockedLastRejected = AttendanceLog::query()
                    ->where('user_id', $user->id)
                    ->whereDate('work_date', $workDate)
                    ->where('clock_in_status', VerificationStatus::REJECTED)
                    ->latest('attempt_no')
                    ->first();

                $lockedAttemptNo = 1;
                $lockedIsRetryAfterEnd = $isRetryAfterEnd;
                if ($lockedLastRejected !== null) {
                    if ($lockedLastRejected->clock_out_at !== null || $nowLocal->greaterThanOrEqualTo($retryDeadline)) {
                        throw ValidationException::withMessages([
                            'attendance' => ['Batas waktu absen ulang sudah berakhir. Hubungi HR Admin untuk koreksi status.'],
                        ]);
                    }
                    $lockedAttemptNo = $lockedLastRejected->attempt_no + 1;
                    $lockedIsRetryAfterEnd = $effectiveEnd !== null && $nowLocal->greaterThanOrEqualTo($effectiveEnd);
                    if (mb_strlen($notes) < 10) {
                        throw ValidationException::withMessages([
                            'notes' => ['Alasan wajib diisi minimal 10 karakter saat absen ulang.'],
                        ]);
                    }
                }

                $this->helper->cancelPendingLeaveDayOnPresence($user->id, $workDate);

                $fraud = $this->antiFraud->evaluate(
                    userId: $user->id,
                    localDate: $workDate,
                    lat: $lat,
                    lng: $lng,
                    accuracyM: $accuracyM,
                    nowUtc: $nowUtc,
                    deviceId: $deviceId,
                    isInsideRadius: $distanceM <= $office->radius_m,
                    isStaleTimestamp: $gpsTokenResult['stale'],
                );

                $isOfficeCompliant = ! $isDayOff
                    && $distanceM <= $office->radius_m
                    && $accuracyM <= $office->radius_m
                    && $accuracyM <= 100.0;

                $fraudFlags = $isOfficeCompliant
                    ? array_values(array_diff($fraud['flags'], ['REPEATED_COORDS', 'CONSTANT_ACCURACY']))
                    : $fraud['flags'];

                $flags = [...$geoEval['flags'], ...$fraudFlags];
                if ($isDayOff) {
                    $flags[] = 'OFF_DAY_ATTENDANCE';
                }
                if ($isLatePermission) {
                    $flags[] = 'LATE_PERMISSION';
                }
                $flags = array_values(array_unique($flags));
                $needsReview = $flags !== [] || $isDayOff || $lockedIsRetryAfterEnd;

                $created = AttendanceLog::query()->create([
                    'user_id' => $user->id,
                    'location_id' => $office->id,
                    'shift_id' => $shift?->id,
                    'schedule_start_time' => $effectiveStart?->format('H:i:s'),
                    'schedule_end_time' => $effectiveEnd?->format('H:i:s'),
                    // @phpstan-ignore nullsafe.neverNull (Larastan treats the resolved shift as non-null)
                    'grace_period_minutes' => $shift?->grace_period_minutes ?? 10,
                    'auto_close_hours' => $shift?->auto_close_hours,
                    'office_lat' => $office->latitude,
                    'office_lng' => $office->longitude,
                    'office_radius_m' => $office->radius_m,
                    'source' => AttendanceSource::APP,
                    'work_date' => $workDate,
                    'attempt_no' => $lockedAttemptNo,
                    'is_active_attempt' => 1,
                    'clock_in_at' => $nowUtc,
                    'clock_in_photo_url' => $photoPath,
                    'clock_in_lat' => $lat,
                    'clock_in_lng' => $lng,
                    'clock_in_accuracy_m' => $accuracyM,
                    'clock_in_distance_m' => $distanceM,
                    'clock_in_device_id' => $deviceId !== '' ? $deviceId : null,
                    'clock_in_ip' => $request->ip(),
                    'clock_in_user_agent' => $request->userAgent(),
                    'clock_in_notes' => $notes !== '' ? $notes : null,
                    'clock_in_idempotency_key' => $idempotencyKey,
                    'late_minutes' => $lateMinutes,
                    'clock_in_status' => $needsReview ? VerificationStatus::PENDING_REVIEW : VerificationStatus::AUTO_APPROVED,
                    'clock_in_anomaly_flags' => $flags !== [] ? $flags : null,
                ]);

                $this->tokenGuard->consumeAfterCommit((string) $validated['gps_session_token'], (string) $validated['camera_token'], $user->id);

                return $created;
            });
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                $replayed = AttendanceLog::query()
                    ->where('user_id', $user->id)
                    ->where('clock_in_idempotency_key', $idempotencyKey)
                    ->first();

                if ($replayed !== null) {
                    $this->imageEvidence->delete($photoPath);

                    return response()->json(['attendance' => $this->employeeAttendancePayload($replayed), 'idempotent_replay' => true]);
                }
            }

            $this->imageEvidence->delete($photoPath);

            throw $e;
        } catch (Throwable $e) {
            $this->imageEvidence->delete($photoPath);

            throw $e;
        }

        if ($idempotentReplay) {
            $this->imageEvidence->delete($photoPath);

            return response()->json(['attendance' => $this->employeeAttendancePayload($log), 'idempotent_replay' => true]);
        }

        if ($log->clock_in_status === VerificationStatus::PENDING_REVIEW) {
            StatusChangedNotification::notifyHrAdmins(
                $user->id,
                'Absensi Perlu Tinjauan',
                "{$user->name} melakukan Clock-In yang perlu ditinjau ({$office->name}).",
                '/admin/dashboard',
            );
        }

        return response()->json(['attendance' => $this->employeeAttendancePayload($log)], 201);
    }

    public function clockOut(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'accuracy_m' => ['required', 'numeric', 'min:0'],
            'gps_session_token' => ['required', 'string'],
            'camera_token' => ['required', 'string'],
            'photo' => ['required', 'file', 'max:2048'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $idempotencyKey = (string) $validated['idempotency_key'];

        $existingByKey = AttendanceLog::query()
            ->where('clock_out_idempotency_key', $idempotencyKey)
            ->first();

        if ($existingByKey !== null) {
            if ($existingByKey->user_id !== $user->id) {
                return response()->json(['message' => 'Idempotency key sudah digunakan oleh pengguna lain.'], 409);
            }

            return response()->json(['attendance' => $this->employeeAttendancePayload($existingByKey), 'idempotent_replay' => true]);
        }

        /** @var AttendanceLog|null $log */
        $log = AttendanceLog::query()
            ->with(['location', 'shift'])
            ->where('user_id', $user->id)
            ->where('is_active_attempt', 1)
            ->where('clock_in_status', '!=', VerificationStatus::REJECTED)
            ->where(fn ($query) => $query->whereNull('clock_out_at')
                ->orWhere('clock_out_status', VerificationStatus::REJECTED))
            ->latest('work_date')
            ->first();

        if ($log === null) {
            throw ValidationException::withMessages([
                'attendance' => ['Tidak ada sesi Clock-In aktif yang perlu ditutup.'],
            ]);
        }

        $user->loadMissing('officeLocation');
        /** @var Location $homeOffice */
        $homeOffice = $user->officeLocation;
        $timezone = $homeOffice->timezone;
        /** @var Location $lockedLocation */
        $lockedLocation = $log->location;
        $nowUtc = CarbonImmutable::now('UTC');
        $nowLocal = $nowUtc->setTimezone($timezone);
        $workDate = $log->work_date->toDateString();

        if (SalesVisit::query()
            ->where('user_id', $user->id)
            ->whereDate('visit_date', $workDate)
            ->where('visit_status', VisitStatus::IN_PROGRESS)
            ->exists()) {
            throw ValidationException::withMessages([
                'attendance' => ['Selesaikan Visit-Out terlebih dahulu sebelum Clock-Out.'],
            ]);
        }

        $shift = $log->shift;
        $isHoliday = $this->scheduleResolver->isHoliday($workDate, $homeOffice->id);
        $schedule = $user->shiftSchedules()->whereDate('work_date', $workDate)->first();
        $isEffectiveWorkDay = $this->balanceService->isEffectiveWorkDayFrom($user, $workDate, $isHoliday, $schedule, $homeOffice);
        $isDayOff = ! $isEffectiveWorkDay || $shift === null;
        $officeLat = $log->office_lat !== null ? (float) $log->office_lat : (float) $lockedLocation->latitude;
        $officeLng = $log->office_lng !== null ? (float) $log->office_lng : (float) $lockedLocation->longitude;
        $officeRadius = $log->office_radius_m ?? $lockedLocation->radius_m;

        $effectiveEnd = $log->schedule_end_time !== null
            ? CarbonImmutable::parse("{$workDate} {$log->schedule_end_time}", $timezone)
            : $this->scheduleResolver->effectiveEndTime($workDate, $timezone, $shift);

        $closeCap = $this->resolveCloseDeadline($workDate, $timezone, $isEffectiveWorkDay, $shift, $log);

        if (in_array('MISSED_CLOCK_OUT', $log->clock_out_anomaly_flags ?? [], true)) {
            throw ValidationException::withMessages([
                'attendance' => ['Sesi ini sudah ditutup otomatis (MISSED_CLOCK_OUT). Hubungi HR Admin untuk koreksi.'],
            ]);
        }

        if ($nowLocal->greaterThan($closeCap)) {
            throw ValidationException::withMessages([
                'attendance' => ['Batas waktu Clock-Out sudah terlewati. Hubungi HR Admin untuk input manual.'],
            ]);
        }

        $lat = (float) $validated['lat'];
        $lng = (float) $validated['lng'];
        $accuracyM = (float) $validated['accuracy_m'];
        $matchedOut = $this->matchActiveLocation($lat, $lng);
        if ($matchedOut !== null) {
            $officeLat = (float) $matchedOut->latitude;
            $officeLng = (float) $matchedOut->longitude;
            $officeRadius = $matchedOut->radius_m;
        }
        $distanceM = $this->geo->haversineMeters($lat, $lng, $officeLat, $officeLng);

        $geoFlags = $matchedOut === null ? ['OUT_OF_RADIUS'] : [];
        if ($accuracyM > 100.0) {
            $geoFlags[] = 'LOW_ACCURACY';
        } elseif ($accuracyM > $officeRadius) {
            $geoFlags[] = 'UNCERTAIN_ACCURACY';
        }
        if ($matchedOut !== null && $distanceM < 1.0 && $accuracyM < 8.0) {
            $geoFlags[] = 'EXACT_CENTER_COORDS';
        }
        $geoEval = [
            'blocked' => false,
            'flags' => $geoFlags,
            'requires_notes' => $matchedOut === null || $accuracyM > $officeRadius || $accuracyM > 100.0,
        ];

        $earlyLeaveMinutes = 0;
        $isRetryClockOut = $log->clock_out_status === VerificationStatus::REJECTED;
        $flags = [...($isRetryClockOut ? [] : ($log->clock_out_anomaly_flags ?? [])), ...$geoEval['flags']];

        if ($isDayOff) {
            $flags[] = 'OFF_DAY_ATTENDANCE';
        }
        if (! $isDayOff && $effectiveEnd !== null && $nowLocal->lessThan($effectiveEnd)) {
            $earlyLeaveMinutes = max(1, (int) ceil($nowLocal->diffInSeconds($effectiveEnd) / 60));
            $flags[] = 'EARLY_LEAVE';
        }

        $isRetryAfterEnd = $log->attempt_no > 1
            && $effectiveEnd !== null
            && CarbonImmutable::parse($log->clock_in_at)->setTimezone($timezone)->greaterThanOrEqualTo($effectiveEnd);

        $notes = trim((string) ($validated['notes'] ?? ''));
        $requiresNotes = $geoEval['requires_notes'] || $earlyLeaveMinutes > 0 || $isDayOff || $isRetryAfterEnd;

        if ($requiresNotes && mb_strlen($notes) < 10) {
            throw ValidationException::withMessages([
                'notes' => ['Alasan wajib diisi minimal 10 karakter saat pulang awal, di luar radius, atau akurasi GPS rendah.'],
            ]);
        }

        $gpsTokenResult = $this->tokenGuard->validateGpsSessionToken((string) $validated['gps_session_token'], $user->id);
        $this->tokenGuard->validateCameraToken((string) $validated['camera_token'], $user->id);

        $deviceId = $this->helper->resolveDeviceId($request);
        /** @var UploadedFile $photo */
        $photo = $request->file('photo');
        $photoPath = $this->imageEvidence->storeWatermarkedPhoto(
            file: $photo,
            userId: $user->id,
            nik: $user->nik,
            locationLabel: $lockedLocation->name,
            lat: $lat,
            lng: $lng,
            accuracyM: $accuracyM,
            serverTime: $nowUtc,
            timezone: $timezone,
            employeeName: $user->name,
            distanceM: $distanceM,
        );

        $idempotentReplay = false;

        try {
            $updatedLog = DB::transaction(function () use (
                $log,
                $workDate,
                $officeRadius,
                $isDayOff,
                $isRetryAfterEnd,
                $flags,
                $gpsTokenResult,
                $nowUtc,
                $photoPath,
                $lat,
                $lng,
                $accuracyM,
                $distanceM,
                $deviceId,
                $request,
                $notes,
                $idempotencyKey,
                $earlyLeaveMinutes,
                $validated,
                $user,
                $matchedOut,
                &$idempotentReplay,
            ): AttendanceLog {
                $lockedLog = AttendanceLog::query()
                    ->whereKey($log->id)
                    ->lockForUpdate()
                    ->first();

                if ($lockedLog !== null && $lockedLog->clock_out_idempotency_key === $idempotencyKey) {
                    $idempotentReplay = true;

                    return $lockedLog;
                }

                User::query()->whereKey($user->id)->lockForUpdate()->first();

                $this->tokenGuard->validateGpsSessionToken((string) $validated['gps_session_token'], $user->id);
                $this->tokenGuard->validateCameraToken((string) $validated['camera_token'], $user->id);

                if (SalesVisit::query()
                    ->where('user_id', $user->id)
                    ->whereDate('visit_date', $workDate)
                    ->where('visit_status', VisitStatus::IN_PROGRESS)
                    ->exists()) {
                    throw ValidationException::withMessages([
                        'attendance' => ['Selesaikan Visit-Out terlebih dahulu sebelum Clock-Out.'],
                    ]);
                }

                $isRetryClockOut = $lockedLog !== null
                    && $lockedLog->clock_out_status === VerificationStatus::REJECTED;

                if (
                    $lockedLog === null
                    || $lockedLog->is_active_attempt !== 1
                    || ! ($isRetryClockOut || ($lockedLog->clock_out_at === null && $lockedLog->clock_out_status === null))
                    || $lockedLog->clock_in_status === VerificationStatus::REJECTED
                    || in_array('MISSED_CLOCK_OUT', $lockedLog->clock_out_anomaly_flags ?? [], true)
                ) {
                    throw ValidationException::withMessages([
                        'attendance' => ['Sesi Clock-In sudah ditutup atau tidak lagi aktif.'],
                    ]);
                }

                $fraud = $this->antiFraud->evaluate(
                    userId: $user->id,
                    localDate: $workDate,
                    lat: $lat,
                    lng: $lng,
                    accuracyM: $accuracyM,
                    nowUtc: $nowUtc,
                    deviceId: $deviceId,
                    isInsideRadius: $distanceM <= $officeRadius,
                    isStaleTimestamp: $gpsTokenResult['stale'],
                );

                $isOfficeCompliant = ! $isDayOff
                    && $distanceM <= $officeRadius
                    && $accuracyM <= $officeRadius
                    && $accuracyM <= 100.0;

                $fraudFlags = $isOfficeCompliant
                    ? array_values(array_diff($fraud['flags'], ['REPEATED_COORDS', 'CONSTANT_ACCURACY']))
                    : $fraud['flags'];

                $allFlags = $isRetryClockOut
                    ? array_values(array_unique([...$flags, ...$fraudFlags]))
                    : array_values(array_unique([...($lockedLog->clock_out_anomaly_flags ?? []), ...$flags, ...$fraudFlags]));
                $needsReview = $allFlags !== [] || $isDayOff || $isRetryAfterEnd;

                $oldClockOutValues = $isRetryClockOut ? [
                    'clock_out_at' => $lockedLog->clock_out_at,
                    'clock_out_status' => $lockedLog->clock_out_status->value,
                    'clock_out_reject_reason' => $lockedLog->clock_out_reject_reason,
                    'clock_out_anomaly_flags' => $lockedLog->clock_out_anomaly_flags,
                    'early_leave_minutes' => $lockedLog->early_leave_minutes,
                    'clock_out_reviewed_by' => $lockedLog->clock_out_reviewed_by,
                    'clock_out_reviewed_at' => $lockedLog->clock_out_reviewed_at,
                    'clock_out_photo_url' => $lockedLog->clock_out_photo_url,
                    'clock_out_location_id' => $lockedLog->clock_out_location_id,
                    'clock_out_lat' => $lockedLog->clock_out_lat,
                    'clock_out_lng' => $lockedLog->clock_out_lng,
                    'clock_out_accuracy_m' => $lockedLog->clock_out_accuracy_m,
                    'clock_out_distance_m' => $lockedLog->clock_out_distance_m,
                    'clock_out_notes' => $lockedLog->clock_out_notes,
                ] : null;

                $lockedLog->update([
                    'clock_out_at' => $nowUtc,
                    'clock_out_photo_url' => $photoPath,
                    'clock_out_location_id' => $matchedOut?->id,
                    'clock_out_lat' => $lat,
                    'clock_out_lng' => $lng,
                    'clock_out_accuracy_m' => $accuracyM,
                    'clock_out_distance_m' => $distanceM,
                    'clock_out_device_id' => $deviceId !== '' ? $deviceId : null,
                    'clock_out_ip' => $request->ip(),
                    'clock_out_user_agent' => $request->userAgent(),
                    'clock_out_notes' => $notes !== '' ? $notes : null,
                    'clock_out_idempotency_key' => $idempotencyKey,
                    'early_leave_minutes' => $earlyLeaveMinutes,
                    'clock_out_status' => $needsReview ? VerificationStatus::PENDING_REVIEW : VerificationStatus::AUTO_APPROVED,
                    'clock_out_anomaly_flags' => $allFlags !== [] ? $allFlags : null,
                    ...($isRetryClockOut ? [
                        'clock_out_reviewed_by' => null,
                        'clock_out_reviewed_at' => null,
                        'clock_out_reject_reason' => null,
                    ] : []),
                ]);

                if ($isRetryClockOut) {
                    $this->audit->log(
                        actorId: $user->id,
                        entity: 'attendance_logs',
                        recordId: $lockedLog->id,
                        action: AuditAction::UPDATE,
                        oldValues: $oldClockOutValues,
                        newValues: [
                            'clock_out_at' => $lockedLog->clock_out_at,
                            'clock_out_status' => $lockedLog->clock_out_status->value,
                            'clock_out_photo_url' => $lockedLog->clock_out_photo_url,
                            'clock_out_location_id' => $lockedLog->clock_out_location_id,
                            'clock_out_lat' => $lockedLog->clock_out_lat,
                            'clock_out_lng' => $lockedLog->clock_out_lng,
                            'clock_out_distance_m' => $lockedLog->clock_out_distance_m,
                            'clock_out_anomaly_flags' => $lockedLog->clock_out_anomaly_flags,
                            'early_leave_minutes' => $lockedLog->early_leave_minutes,
                            'clock_out_reject_reason' => null,
                            'clock_out_reviewed_by' => null,
                            'clock_out_reviewed_at' => null,
                        ],
                        reason: 'Clock-Out ulang setelah penolakan HR',
                    );
                }

                $this->tokenGuard->consumeAfterCommit((string) $validated['gps_session_token'], (string) $validated['camera_token'], $user->id);

                return $lockedLog->fresh();
            });
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                $replayed = AttendanceLog::query()
                    ->where('user_id', $user->id)
                    ->where('clock_out_idempotency_key', $idempotencyKey)
                    ->first();

                if ($replayed !== null) {
                    $this->imageEvidence->delete($photoPath);

                    return response()->json(['attendance' => $this->employeeAttendancePayload($replayed), 'idempotent_replay' => true]);
                }
            }

            $this->imageEvidence->delete($photoPath);

            throw $e;
        } catch (Throwable $e) {
            $this->imageEvidence->delete($photoPath);

            throw $e;
        }

        if ($idempotentReplay) {
            $this->imageEvidence->delete($photoPath);

            return response()->json(['attendance' => $this->employeeAttendancePayload($updatedLog), 'idempotent_replay' => true]);
        }

        if ($updatedLog->clock_out_status === VerificationStatus::PENDING_REVIEW) {
            $branchName = $log->location->name;
            StatusChangedNotification::notifyHrAdmins(
                $user->id,
                'Absensi Perlu Tinjauan',
                "{$user->name} melakukan Clock-Out yang perlu ditinjau ({$branchName}).",
                '/admin/dashboard',
            );
        }

        return response()->json(['attendance' => $this->employeeAttendancePayload($updatedLog)]);
    }

    private function resolveCloseDeadline(string $workDate, string $timezone, bool $isEffectiveWorkDay, ?Shift $shift, ?AttendanceLog $log): CarbonImmutable
    {
        $endOfDay = CarbonImmutable::parse("{$workDate} 23:59:59", $timezone);

        if (! $isEffectiveWorkDay) {
            return $endOfDay;
        }

        $effectiveEnd = $log !== null && $log->schedule_end_time !== null
            ? CarbonImmutable::parse("{$workDate} {$log->schedule_end_time}", $timezone)
            : $this->scheduleResolver->effectiveEndTime($workDate, $timezone, $shift);

        if ($effectiveEnd === null) {
            return $endOfDay;
        }

        $autoCloseHours = $log !== null && $log->auto_close_hours !== null
            ? $log->auto_close_hours
            : ($shift !== null ? $shift->auto_close_hours : 5);
        $closeDeadline = $effectiveEnd->addHours($autoCloseHours);

        return $closeDeadline->greaterThan($endOfDay) ? $endOfDay : $closeDeadline;
    }

    private function matchActiveLocation(float $lat, float $lng): ?Location
    {
        $best = null;
        $bestDistance = INF;

        foreach (Location::query()
            ->select(['id', 'name', 'latitude', 'longitude', 'radius_m', 'timezone'])
            ->where('status', LocationStatus::ACTIVE)
            ->whereIn('type', [LocationType::OFFICE, LocationType::OUTLET])
            ->whereBetween('latitude', [$lat - 0.01, $lat + 0.01])
            ->whereBetween('longitude', [$lng - 0.01, $lng + 0.01])
            ->get() as $location) {
            $distance = $this->geo->haversineMeters($lat, $lng, (float) $location->latitude, (float) $location->longitude);

            if ($distance <= $location->radius_m && $distance < $bestDistance) {
                $best = $location;
                $bestDistance = $distance;
            }
        }

        return $best;
    }

    /**
     * Employee-facing attendance payload: IPs, device ids and user agents stay server-side.
     *
     * @return array<string, mixed>
     */
    private function employeeAttendancePayload(AttendanceLog $log): array
    {
        return $log->makeHidden([
            'clock_in_ip', 'clock_in_device_id', 'clock_in_user_agent',
            'clock_out_ip', 'clock_out_device_id', 'clock_out_user_agent',
        ])->toArray();
    }
}
