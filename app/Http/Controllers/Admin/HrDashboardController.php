<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AttendanceSource;
use App\Enums\HolidayType;
use App\Enums\LeaveDayStatus;
use App\Enums\LeaveStatus;
use App\Enums\LocationStatus;
use App\Enums\LocationType;
use App\Enums\ScheduleSource;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Enums\VisitStatus;
use App\Http\Controllers\Controller;
use App\Models\ActivityCategory;
use App\Models\AttendanceLog;
use App\Models\Division;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestDay;
use App\Models\Location;
use App\Models\SalesVisit;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserShiftSchedule;
use App\Services\ImageEvidenceService;
use App\Services\LeaveBalanceService;
use App\Services\ScheduleOverrideService;
use App\Services\ScheduleResolverService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class HrDashboardController extends Controller
{
    private const array BULK_EXCLUDED_FLAGS = [
        'MISSED_CLOCK_OUT',
        'MISSED_VISIT_OUT',
        'SHARED_DEVICE',
        'IMPOSSIBLE_TRAVEL',
        'REPEATED_COORDS',
        'CONSTANT_ACCURACY',
        'EXACT_CENTER_COORDS',
        'STALE_TIMESTAMP',
        'UNVERIFIED_OUTLET',
        'OFF_DAY_ATTENDANCE',
    ];

    public function __construct(
        private readonly ImageEvidenceService $imageEvidence,
        private readonly ScheduleResolverService $scheduleResolver,
        private readonly LeaveBalanceService $balanceService,
        private readonly ScheduleOverrideService $overrides,
    ) {}

    public function index(Request $request): Response
    {
        return Inertia::render('admin/Dashboard', $this->dashboardProps($request));
    }

    public function recapIndex(Request $request): Response
    {
        // shortcut: rekap page builds full dashboard payload, only uses three props. Split when latency matters.
        $props = $this->dashboardProps($request, true);

        return Inertia::render('admin/Recap', [
            'selectedDate' => $props['selectedDate'],
            'todayDate' => $props['todayDate'],
            'dailyRecap' => $props['dailyRecap'],
            'dailyVisits' => $this->dailyVisits((string) $props['selectedDate']),
            'watchVisits' => $this->watchVisits(),
            'offices' => Location::query()->where('type', LocationType::OFFICE)->orderBy('name')->get(['id', 'name']),
            'divisions' => Division::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function dashboardProps(Request $request, bool $recapOnly = false): array
    {
        $rawDate = $request->query('date');
        $parsedDate = is_string($rawDate) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $rawDate) : false;
        $selectedDate = ($parsedDate !== false && $parsedDate->format('Y-m-d') === $rawDate)
            ? $rawDate
            : CarbonImmutable::now('Asia/Jakarta')->toDateString();
        $activeHrCount = User::query()
            ->where('role', UserRole::HR_ADMIN)
            ->where('is_active', true)
            ->count();

        $users = User::query()
            ->with(['officeLocation:id,name,timezone,work_days,latitude,longitude,radius_m', 'defaultShiftPattern'])
            ->whereDate('join_date', '<=', $selectedDate)
            ->where(fn ($query) => $query
                ->whereNull('deactivated_at')
                ->orWhereDate('deactivated_at', '>=', $selectedDate))
            ->orderBy('name')
            ->get();

        $userIds = $users->pluck('id');
        $locationIds = $users->pluck('office_location_id')->unique()->values();

        $holidays = Holiday::query()
            ->with('location:id,name')
            ->whereDate('holiday_date', $selectedDate)
            ->where(fn ($query) => $query->whereNull('location_id')->orWhereIn('location_id', $locationIds))
            ->get(['id', 'location_id', 'holiday_type', 'description']);
        $globalHoliday = $holidays->contains(fn (Holiday $holiday): bool => $holiday->location_id === null);
        $holidayLocationIds = $holidays->whereNotNull('location_id')->pluck('location_id')->all();

        $schedulesByUser = UserShiftSchedule::query()
            ->with('shift:id,code,start_time,end_time')
            ->whereIn('user_id', $userIds)
            ->whereDate('work_date', $selectedDate)
            ->get()
            ->keyBy('user_id');

        $dayOfWeekIso = CarbonImmutable::parse($selectedDate)->dayOfWeekIso;
        $patternShiftIds = $users
            ->filter(fn (User $u): bool => ! $schedulesByUser->has($u->id) && $u->defaultShiftPattern !== null)
            ->map(fn (User $u): ?int => $u->defaultShiftPattern->shiftIdForIsoDay($dayOfWeekIso))
            ->filter()
            ->unique()
            ->values();
        $patternShiftsById = $patternShiftIds->isNotEmpty()
            ? Shift::query()->whereIn('id', $patternShiftIds)->get(['id', 'code', 'start_time', 'end_time'])->keyBy('id')
            : collect();

        $leaveDaysByUser = LeaveRequestDay::query()
            ->with('leaveRequest:id,type')
            ->whereIn('user_id', $userIds)
            ->whereDate('leave_date', $selectedDate)
            ->whereIn('status', [LeaveDayStatus::PENDING, LeaveDayStatus::APPROVED])
            ->get()
            ->groupBy('user_id');

        $logsByUser = AttendanceLog::query()
            ->with(['shift:id,code,end_time', 'clockInReviewer:id,name'])
            ->whereIn('user_id', $userIds)
            ->whereDate('work_date', $selectedDate)
            ->get()
            ->groupBy('user_id');

        $dailyRecap = $users->map(function (User $u) use ($selectedDate, $schedulesByUser, $patternShiftsById, $dayOfWeekIso, $leaveDaysByUser, $logsByUser, $globalHoliday, $holidayLocationIds, $holidays): array {
            $tz = $u->officeLocation->timezone;
            $nowLocal = CarbonImmutable::now('UTC')->setTimezone($tz);
            $todayLocal = $nowLocal->toDateString();
            $schedule = $schedulesByUser->get($u->id);
            $hasHoliday = $globalHoliday || in_array($u->office_location_id, $holidayLocationIds, true);
            $isCollectiveLeave = $holidays->contains(
                fn (Holiday $holiday): bool => $holiday->holiday_type === HolidayType::COLLECTIVE_LEAVE
                    && ($holiday->location_id === null || $holiday->location_id === $u->office_location_id)
            );
            $isEffectiveWorkDay = $this->balanceService->isEffectiveWorkDayFrom($u, $selectedDate, $hasHoliday, $schedule);
            $isGantiHari = $schedule !== null
                && $schedule->source === ScheduleSource::MANUAL_OVERRIDE
                && $schedule->is_day_off
                && $schedule->compensation_source_date !== null;
            $dayOffLabel = $isGantiHari ? 'Libur (Ganti Hari)' : 'Libur';
            /** @var Collection<int, LeaveRequestDay> $dayLeaves */
            $dayLeaves = $leaveDaysByUser->get($u->id, collect());
            $approvedLeave = $dayLeaves->first(fn (LeaveRequestDay $day): bool => $day->status === LeaveDayStatus::APPROVED);
            $pendingLeave = $dayLeaves->first(fn (LeaveRequestDay $day): bool => $day->status === LeaveDayStatus::PENDING);
            $dayLogs = $logsByUser->get($u->id, collect());
            $activeLog = $dayLogs->firstWhere('is_active_attempt', 1);
            $lastRejectedLog = $activeLog === null
                ? $dayLogs
                    ->filter(fn (AttendanceLog $log): bool => $log->clock_in_status === VerificationStatus::REJECTED)
                    ->sortByDesc('attempt_no')
                    ->first()
                : null;

            $status = 'Belum Absen';
            if ($approvedLeave !== null && $approvedLeave->leaveRequest !== null) {
                $status = $approvedLeave->leaveRequest->type->label();
            } elseif ($activeLog !== null) {
                $status = $activeLog->late_minutes > 0 ? 'Terlambat' : 'Hadir';
                if ($isCollectiveLeave && (
                    ! in_array($activeLog->clock_in_status, [VerificationStatus::AUTO_APPROVED, VerificationStatus::APPROVED], true)
                    || ! in_array($activeLog->clock_out_status, [VerificationStatus::AUTO_APPROVED, VerificationStatus::APPROVED], true)
                    || $activeLog->clock_out_at === null
                )) {
                    $status = 'Cuti Bersama (Kehadiran Belum Sah)';
                }
            } elseif (! $isEffectiveWorkDay) {
                $status = $isCollectiveLeave ? 'Cuti Bersama' : $dayOffLabel;
            } elseif ($selectedDate < $todayLocal) {
                $status = $lastRejectedLog !== null
                    ? 'Alpa (Ditolak HR)'
                    : ($pendingLeave !== null ? 'Alpa (Ada Pengajuan Pending)' : 'Alpa');
            } else {
                $effectiveShift = $schedule?->shift;
                if ($effectiveShift === null && $schedule === null && $u->defaultShiftPattern !== null) {
                    $patternShiftId = $u->defaultShiftPattern->shiftIdForIsoDay($dayOfWeekIso);
                    $effectiveShift = $patternShiftId !== null ? $patternShiftsById->get($patternShiftId) : null;
                }
                $effectiveEnd = $selectedDate === $todayLocal
                    ? $this->scheduleResolver->effectiveEndTime($selectedDate, $tz, $effectiveShift)
                    : null;

                if ($selectedDate === $todayLocal && $effectiveEnd !== null && $nowLocal->greaterThanOrEqualTo($effectiveEnd)) {
                    if ($pendingLeave !== null) {
                        $status = 'Alpa (Ada Pengajuan Pending)';
                    } elseif ($lastRejectedLog !== null) {
                        $status = 'Alpa (Ditolak HR)';
                    } else {
                        $status = 'Alpa';
                    }
                } elseif ($pendingLeave !== null && $pendingLeave->leaveRequest !== null) {
                    $status = 'Belum Absen (Pending '.$pendingLeave->leaveRequest->type->value.')';
                }
            }

            $rejectedLogId = null;
            $rejectedPhase = null;
            if ($lastRejectedLog !== null) {
                $rejectedLogId = $lastRejectedLog->id;
                $rejectedPhase = 'clock_in';
            } elseif ($activeLog !== null && $activeLog->clock_out_status === VerificationStatus::REJECTED) {
                $rejectedLogId = $activeLog->id;
                $rejectedPhase = 'clock_out';
            }

            return [
                'user_id' => $u->id,
                'nik' => $u->nik,
                'name' => $u->name,
                'role' => $u->role->value,
                'branch' => $u->officeLocation->name,
                'shift' => $activeLog !== null && $activeLog->shift !== null ? $activeLog->shift->code : '-',
                'clock_in' => $activeLog?->clock_in_at?->setTimezone($tz)->format('H:i'),
                'clock_out' => $activeLog?->clock_out_status === VerificationStatus::REJECTED
                    ? null
                    : $activeLog?->clock_out_at?->setTimezone($tz)->format('H:i'),
                'late_minutes' => $activeLog !== null ? $activeLog->late_minutes : 0,
                'visit_count' => 0,
                'attendance_status' => $status,
                'verification_status' => $activeLog?->clock_in_status->value ?? ($lastRejectedLog?->clock_in_status->value ?? '-'),
                'flags' => array_values(array_unique([
                    ...($activeLog === null ? [] : ($activeLog->clock_in_anomaly_flags ?? [])),
                    ...($activeLog === null ? [] : ($activeLog->clock_out_anomaly_flags ?? [])),
                    ...($lastRejectedLog === null ? [] : ($lastRejectedLog->clock_in_anomaly_flags ?? [])),
                ])),
                'source' => $activeLog?->source->value ?? '-',
                'manual_actor' => $activeLog?->source === AttendanceSource::MANUAL_HR
                    ? $activeLog->clockInReviewer?->name
                    : null,
                'manual_reason' => $activeLog?->source === AttendanceSource::MANUAL_HR
                    ? $activeLog->clock_in_notes
                    : null,
                'rejected_log_id' => $rejectedLogId,
                'rejected_phase' => $rejectedPhase,
            ];
        })->values();

        $queuePage = max(1, (int) $request->query('queue_page', 1));
        $queueOffset = ($queuePage - 1) * 100;

        if ($recapOnly) {
            return [
                'selectedDate' => $selectedDate,
                'todayDate' => CarbonImmutable::now('Asia/Jakarta')->toDateString(),
                'dailyRecap' => $dailyRecap,
            ];
        }

        $visitsByUser = SalesVisit::query()
            ->with(['outletLocation:id,name,code,timezone,radius_m', 'reviewer:id,name'])
            ->whereIn('user_id', $userIds)
            ->whereDate('visit_date', $selectedDate)
            ->orderBy('visit_in_at')
            ->get()
            ->groupBy('user_id');

        $pendingAttendanceRecords = AttendanceLog::query()
            ->with([
                'user:id,nik,name,reference_photo_url',
                'location:id,name,latitude,longitude,radius_m,timezone',
                'shift:id,code,start_time,end_time',
            ])
            ->where(function ($q): void {
                $q->where('clock_in_status', VerificationStatus::PENDING_REVIEW)
                    ->orWhere('clock_out_status', VerificationStatus::PENDING_REVIEW);
            })
            ->orderByRaw('CASE WHEN work_date = ? THEN 0 ELSE 1 END', [$selectedDate])
            ->orderByDesc('work_date')
            ->skip($queueOffset)
            ->limit(100)
            ->get();

        $pendingVisitRecords = SalesVisit::query()
            ->with(['user:id,nik,name,reference_photo_url', 'outletLocation:id,name,latitude,longitude,radius_m,timezone'])
            ->where('verification_status', VerificationStatus::PENDING_REVIEW)
            ->orderByRaw('CASE WHEN visit_date = ? THEN 0 ELSE 1 END', [$selectedDate])
            ->orderByDesc('visit_date')
            ->skip($queueOffset)
            ->limit(100)
            ->get();

        $queueHasMore = $pendingAttendanceRecords->count() === 100 || $pendingVisitRecords->count() === 100;

        // toBase(): an empty Eloquent collection keeps its class through map()/concat(),
        // and Eloquent\Collection::unique() calls getKey() on each string.
        $queueDates = $pendingAttendanceRecords
            ->map(fn (AttendanceLog $l): string => $l->work_date->toDateString())
            ->concat($pendingVisitRecords->map(fn (SalesVisit $v): string => $v->visit_date->toDateString()))
            ->toBase()
            ->unique()
            ->values();

        $collectiveLeaveHolidays = $queueDates->isNotEmpty()
            ? Holiday::query()
                ->where('holiday_type', HolidayType::COLLECTIVE_LEAVE)
                ->whereIn('holiday_date', $queueDates)
                ->get(['holiday_date', 'location_id'])
            : collect();

        $isCollectiveLeave = fn (string $date, int $locationId): bool => $collectiveLeaveHolidays->contains(
            fn (Holiday $h): bool => $h->holiday_date->toDateString() === $date
                && ($h->location_id === null || $h->location_id === $locationId)
        );

        $sharedDevicePeers = $this->sharedDevicePeersResolver(
            $this->flaggedDevicePairs($pendingAttendanceRecords, $pendingVisitRecords)
        );

        $pendingAttendance = $pendingAttendanceRecords->flatMap(function (AttendanceLog $log) use ($isCollectiveLeave, $sharedDevicePeers): array {
            $phases = [];
            if ($log->clock_in_status === VerificationStatus::PENDING_REVIEW) {
                $phases[] = 'clock_in';
            }
            if ($log->clock_out_status === VerificationStatus::PENDING_REVIEW) {
                $phases[] = 'clock_out';
            }

            $date = $log->work_date->toDateString();
            $collective = $isCollectiveLeave($date, $log->location_id);

            return array_map(
                fn (string $phase): array => $this->attendanceQueueItem($log, $phase, $collective, $sharedDevicePeers),
                $phases,
            );
        })->values();

        $pendingVisits = $pendingVisitRecords->map(function (SalesVisit $visit) use ($isCollectiveLeave, $sharedDevicePeers): array {
            $date = $visit->visit_date->toDateString();

            return $this->visitQueueItem($visit, $isCollectiveLeave($date, $visit->outlet_location_id), $sharedDevicePeers);
        });

        $pendingLeaveCount = LeaveRequest::query()
            ->where('status', LeaveStatus::PENDING)
            ->count();

        $pendingNooCount = Location::query()
            ->where('status', LocationStatus::PENDING_VERIFICATION)
            ->count();

        $activeHolidays = $holidays->map(function (Holiday $holiday): array {
            $location = $holiday->getRelation('location');

            return [
                'id' => $holiday->id,
                'holiday_type' => $holiday->holiday_type->value,
                'description' => $holiday->description,
                'location_name' => $location instanceof Location ? $location->name : 'Semua Cabang',
            ];
        })->values();

        $visitCategoryNames = $this->activityCategoryNames($visitsByUser->flatten(1));

        $salesVisits = $users
            ->flatMap(function (User $u) use ($visitsByUser, $visitCategoryNames): Collection {

                return $visitsByUser->get($u->id, collect())->map(function (SalesVisit $v) use ($u, $visitCategoryNames): array {
                    $tz = $v->outletLocation->timezone;

                    return [
                        'id' => $v->id,
                        'user_id' => $u->id,
                        'nik' => $u->nik,
                        'name' => $u->name,
                        'outlet_name' => $v->placeLabel(),
                        'outlet_code' => $v->placeCode() ?? 'Toko Baru',
                        'activity_category' => $this->categoryLabel($v, $visitCategoryNames),
                        'activity_categories' => $this->categoryNames($v, $visitCategoryNames),
                        'visit_in' => $v->visit_in_at?->setTimezone($tz)->format('H:i'),
                        'visit_out' => $v->visit_out_at?->setTimezone($tz)->format('H:i'),
                        'duration_minutes' => $v->duration_minutes,
                        'visit_status' => $v->visit_status->value,
                        'verification_status' => $v->verification_status->value,
                        'anomaly_flags' => $v->anomaly_flags ?? [],
                        'notes' => $v->visit_notes ?? $v->visit_in_notes,
                        'is_within_radius' => (float) ($v->visit_in_distance_m ?? 0) <= ($v->outlet_radius_m ?? $v->outletLocation->radius_m),
                        'radius_label' => (float) ($v->visit_in_distance_m ?? 0) <= ($v->outlet_radius_m ?? $v->outletLocation->radius_m) ? 'Di dalam radius' : 'Di luar radius',
                    ];
                });
            })
            ->values();

        $nowUtc = CarbonImmutable::now('UTC');
        $affectedSchedules = UserShiftSchedule::query()
            ->with(['user:id,nik,name,office_location_id', 'user.officeLocation:id,name,timezone,work_days'])
            ->where('needs_reschedule', true)
            ->whereNotNull('compensation_source_date')
            ->orderBy('work_date')
            ->get()
            ->filter(function (UserShiftSchedule $schedule) use ($nowUtc): bool {
                $timezone = $schedule->user->officeLocation !== null ? $schedule->user->officeLocation->timezone : 'Asia/Jakarta';

                return $schedule->work_date->toDateString() >= $nowUtc->setTimezone($timezone)->toDateString();
            })
            ->values();

        $affectedHolidayDates = $affectedSchedules
            ->map(fn (UserShiftSchedule $schedule): string => $schedule->work_date->toDateString())
            ->unique()
            ->values();

        $affectedHolidaysByDate = $affectedHolidayDates->isEmpty()
            ? collect()
            : Holiday::query()
                ->whereBetween('holiday_date', [$affectedHolidayDates->min().' 00:00:00', $affectedHolidayDates->max().' 23:59:59'])
                ->get(['holiday_date', 'location_id', 'description'])
                ->groupBy(fn (Holiday $holiday): string => $holiday->holiday_date->toDateString());

        $extendHolidaysByDate = collect();
        $extendSchedulesByKey = collect();
        if ($affectedSchedules->isNotEmpty()) {
            $extendStart = $nowUtc->subDay()->toDateString();
            $extendMaxDeadline = $affectedSchedules
                ->map(function (UserShiftSchedule $schedule): string {
                    $tz = $schedule->user->officeLocation !== null ? $schedule->user->officeLocation->timezone : 'Asia/Jakarta';

                    return $this->overrides->effectiveDeadline($schedule, $tz);
                })
                ->max();

            if ($extendMaxDeadline !== null && $extendMaxDeadline >= $extendStart) {
                $extendHolidaysByDate = Holiday::query()
                    ->whereDate('holiday_date', '>=', $extendStart)
                    ->whereDate('holiday_date', '<=', $extendMaxDeadline)
                    ->get(['holiday_date', 'location_id'])
                    ->groupBy(fn (Holiday $holiday): string => $holiday->holiday_date->toDateString());

                $extendSchedulesByKey = UserShiftSchedule::query()
                    ->whereIn('user_id', $affectedSchedules->pluck('user_id')->unique()->all())
                    ->whereDate('work_date', '>=', $extendStart)
                    ->whereDate('work_date', '<=', $extendMaxDeadline)
                    ->get(['user_id', 'work_date', 'shift_id', 'is_day_off', 'source'])
                    ->keyBy(fn (UserShiftSchedule $row): string => $row->user_id.'|'.$row->work_date->toDateString());
            }
        }

        $actorId = $request->user()?->id;
        $affectedGantiHari = $affectedSchedules->map(function (UserShiftSchedule $schedule) use ($affectedHolidaysByDate, $extendHolidaysByDate, $extendSchedulesByKey, $actorId): array {
            $user = $schedule->user;
            $timezone = $user->officeLocation !== null ? $user->officeLocation->timezone : 'Asia/Jakarta';
            $holiday = ($affectedHolidaysByDate->get($schedule->work_date->toDateString()) ?? collect())->first(
                fn (Holiday $candidate): bool => $candidate->location_id === null
                    || $candidate->location_id === $user->office_location_id
            );

            return [
                'id' => $schedule->id,
                'user_id' => $user->id,
                'user_name' => $user->name,
                'user_nik' => $user->nik,
                'office_name' => $user->officeLocation !== null ? $user->officeLocation->name : '-',
                'work_date' => $schedule->work_date->toDateString(),
                'compensation_source_date' => $schedule->compensation_source_date?->toDateString(),
                'effective_deadline' => $this->overrides->effectiveDeadline($schedule, $timezone),
                'reschedule_deadline' => $schedule->reschedule_deadline?->toDateString(),
                'can_extend_deadline' => $this->overrides->canExtendDeadline($user, $schedule, $extendHolidaysByDate, $extendSchedulesByKey),
                'holiday_name' => $holiday?->description,
                'is_self' => $user->id === $actorId,
            ];
        })->values();

        return [
            'selectedDate' => $selectedDate,
            'todayDate' => CarbonImmutable::now('Asia/Jakarta')->toDateString(),
            'showSingleHrBanner' => $activeHrCount < 2,
            'affectedGantiHari' => $affectedGantiHari,
            'pendingLeaveCount' => $pendingLeaveCount,
            'pendingNooCount' => $pendingNooCount,
            'activeHolidays' => $activeHolidays,
            'dailyRecap' => $dailyRecap,
            'salesVisits' => $salesVisits,
            'pendingQueue' => $pendingAttendance->values(),
            'queuePage' => $queuePage,
            'queueHasMore' => $queueHasMore,
        ];
    }

    /**
     * Snapshot-aware effective end time: schedule_end_time wins over shift end.
     */
    private function effectiveEndForLog(AttendanceLog $log, string $date, string $timezone): ?CarbonImmutable
    {
        $snapshotEnd = $log->schedule_end_time !== null
            ? CarbonImmutable::parse("{$date} {$log->schedule_end_time}", $timezone)
            : null;

        $effectiveEnd = $snapshotEnd
            ?? $this->scheduleResolver->effectiveEndTime($date, $timezone, $log->shift);

        return $effectiveEnd;
    }

    /**
     * @return array{deadline: string|null, remaining_minutes: int|null}
     */
    private function retryWindowForLog(AttendanceLog $log, string $date): array
    {
        $timezone = $log->location->timezone;
        $now = CarbonImmutable::now('UTC')->setTimezone($timezone);
        $today = $now->toDateString();

        if ($date !== $today) {
            return ['deadline' => null, 'remaining_minutes' => null];
        }

        $flags = array_merge($log->clock_in_anomaly_flags ?? [], $log->clock_out_anomaly_flags ?? []);
        $isOffDay = in_array('OFF_DAY_ATTENDANCE', $flags, true);
        $deadline = $isOffDay
            ? CarbonImmutable::parse($date, $timezone)->endOfDay()
            : $this->effectiveEndForLog($log, $date, $timezone);

        if ($deadline === null) {
            $deadline = CarbonImmutable::parse($date, $timezone)->endOfDay();
        }

        return [
            'deadline' => $deadline->toIso8601String(),
            'remaining_minutes' => max(0, (int) $now->diffInMinutes($deadline, false)),
        ];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function dailyVisits(string $date): Collection
    {
        $visits = SalesVisit::query()
            ->with([
                'user:id,nik,name,office_location_id',
                'user.officeLocation:id,name,timezone',
                'outletLocation:id,name,code,timezone,radius_m',
            ])
            ->whereDate('visit_date', $date)
            ->orderBy('visit_in_at')
            ->orderBy('id')
            ->get();

        $categoryNames = $this->activityCategoryNames($visits);

        return $visits
            ->map(fn (SalesVisit $visit): array => $this->dailyVisitItem($visit, $categoryNames))
            ->values();
    }

    /**
     * Auto-approved visits HR may want to look at: free places and seriously flagged ones, last 14 days.
     *
     * @return array<int, array<string, mixed>>
     */
    private function watchVisits(): array
    {
        $visits = SalesVisit::query()
            ->with([
                'user:id,nik,name,office_location_id',
                'user.officeLocation:id,name,timezone',
                'outletLocation:id,name,code,timezone,radius_m',
            ])
            ->where('verification_status', VerificationStatus::AUTO_APPROVED)
            ->where('visit_status', '!=', VisitStatus::CANCELLED)
            ->whereNull('watch_dismissed_at')
            ->whereDate('visit_date', '>=', CarbonImmutable::now('Asia/Jakarta')->subDays(14)->toDateString())
            ->where(fn ($q) => $q->whereNotNull('place_name')->orWhereNotNull('anomaly_flags'))
            ->orderByDesc('visit_date')
            ->orderByDesc('id')
            ->limit(300)
            ->get()
            ->filter(fn (SalesVisit $v): bool => $v->isWatch())
            ->take(100);

        $categoryNames = $this->activityCategoryNames($visits);

        return $visits
            ->map(fn (SalesVisit $visit): array => $this->dailyVisitItem($visit, $categoryNames))
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, SalesVisit>  $visits
     * @return array<int, string>
     */
    private function activityCategoryNames(Collection $visits): array
    {
        $ids = $visits
            ->flatMap(fn (SalesVisit $visit): array => $this->activityCategoryIds($visit))
            ->unique()
            ->values();

        return $ids->isEmpty()
            ? []
            : ActivityCategory::query()->whereIn('id', $ids)->pluck('name', 'id')->all();
    }

    /**
     * @return list<int>
     */
    private function activityCategoryIds(SalesVisit $visit): array
    {
        $ids = $visit->activity_category_ids;

        if (is_array($ids) && $ids !== []) {
            return array_map('intval', $ids);
        }

        return $visit->activity_category_id !== null ? [(int) $visit->activity_category_id] : [];
    }

    /**
     * @param  array<int, string>  $categoryNames
     * @return list<string>
     */
    private function categoryNames(SalesVisit $visit, array $categoryNames): array
    {
        return array_values(array_filter(array_map(
            fn (int $id): ?string => $categoryNames[$id] ?? null,
            $this->activityCategoryIds($visit),
        )));
    }

    /**
     * @param  array<int, string>  $categoryNames
     */
    private function categoryLabel(SalesVisit $visit, array $categoryNames): string
    {
        $names = $this->categoryNames($visit, $categoryNames);

        return $names !== [] ? implode(', ', $names) : '-';
    }

    /**
     * @param  array<int, string>  $categoryNames
     * @return array<string, mixed>
     */
    private function dailyVisitItem(SalesVisit $visit, array $categoryNames): array
    {
        $timezone = $visit->outletLocation->timezone ?? $visit->user->officeLocation->timezone ?? 'Asia/Jakarta';
        $distance = $visit->visit_in_distance_m !== null ? (int) round((float) $visit->visit_in_distance_m) : null;
        $radius = $visit->outlet_radius_m ?? $visit->outletLocation->radius_m;
        $isWithin = $distance !== null && $distance <= $radius;

        return [
            'id' => $visit->id,
            'user_id' => $visit->user_id,
            'nik' => $visit->user->nik,
            'name' => $visit->user->name,
            'branch' => $visit->user->officeLocation?->name,
            'outlet_name' => $visit->placeLabel(),
            'outlet_code' => $visit->placeCode(),
            'activity_category' => $this->categoryLabel($visit, $categoryNames),
            'activity_categories' => $this->categoryNames($visit, $categoryNames),
            'visit_in' => $visit->visit_in_at?->setTimezone($timezone)->format('H:i'),
            'visit_out' => $visit->visit_out_at?->setTimezone($timezone)->format('H:i'),
            'visit_status' => $visit->visit_status->value,
            'is_within_radius' => $isWithin,
            'radius_label' => $isWithin ? 'Di dalam radius' : 'Di luar radius',
            'distance_m' => $distance,
            'visit_in_notes' => $visit->visit_in_notes,
            'visit_out_notes' => $visit->visit_notes,
            'visit_date' => $visit->visit_date->toDateString(),
            'flags' => $visit->anomaly_flags ?? [],
            'verification_status' => $visit->verification_status->value,
            'is_watch' => $visit->isWatch(),
            'is_free' => $visit->isFreePlace(),
            'default_place_name' => $visit->place_name,
        ];
    }

    public function recapVisitDetail(SalesVisit $salesVisit): JsonResponse
    {
        $salesVisit->load([
            'user:id,nik,name,office_location_id',
            'user.officeLocation:id,name,timezone',
            'outletLocation:id,name,code,address,timezone,radius_m',
        ]);

        $categoryNames = $this->activityCategoryNames(collect([$salesVisit]));

        $distance = $salesVisit->visit_in_distance_m !== null ? (int) round((float) $salesVisit->visit_in_distance_m) : null;
        $radius = $salesVisit->outlet_radius_m ?? $salesVisit->outletLocation->radius_m;

        return response()->json([
            ...$this->dailyVisitItem($salesVisit, $categoryNames),
            'activity_categories' => $this->categoryNames($salesVisit, $categoryNames),
            'visit_date' => $salesVisit->visit_date->toDateString(),
            'visit_in_at' => $salesVisit->visit_in_at?->toIso8601String(),
            'visit_out_at' => $salesVisit->visit_out_at?->toIso8601String(),
            'visit_in_photo_url' => $salesVisit->visit_in_photo_url !== null
                ? $this->imageEvidence->signedUrl($salesVisit->visit_in_photo_url)
                : null,
            'visit_out_photo_url' => null,
            'visit_in_lat' => $salesVisit->visit_in_lat !== null ? (float) $salesVisit->visit_in_lat : null,
            'visit_in_lng' => $salesVisit->visit_in_lng !== null ? (float) $salesVisit->visit_in_lng : null,
            'visit_out_lat' => $salesVisit->visit_out_lat !== null ? (float) $salesVisit->visit_out_lat : null,
            'visit_out_lng' => $salesVisit->visit_out_lng !== null ? (float) $salesVisit->visit_out_lng : null,
            'outlet_address' => $salesVisit->outletLocation->address,
            'outlet_radius_m' => $radius,
            'cancel_reason' => $salesVisit->cancel_reason,
            'cancelled_at' => $salesVisit->visit_status === VisitStatus::CANCELLED
                ? $salesVisit->updated_at?->toIso8601String()
                : null,
        ]);
    }

    public function recapDetail(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);

        $item = $this->recapItem((int) $validated['user_id'], (string) $validated['date']);

        return response()->json(['found' => $item !== null, 'item' => $item]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function recapItem(int $userId, string $date): ?array
    {
        $log = AttendanceLog::query()
            ->with(['user:id,nik,name,reference_photo_url', 'location:id,name,latitude,longitude,radius_m,timezone', 'shift:id,code,start_time,end_time'])
            ->where('user_id', $userId)
            ->whereDate('work_date', $date)
            ->orderByDesc('is_active_attempt')
            ->orderByDesc('attempt_no')
            ->first();

        if ($log !== null) {
            $phase = $log->clock_out_status === VerificationStatus::PENDING_REVIEW
                ? 'clock_out'
                : 'clock_in';

            return $this->attendanceQueueItem(
                $log,
                $phase,
                $this->isCollectiveLeaveDate($date, $log->location_id),
                $this->sharedDevicePeersResolver($this->flaggedDevicePairs(collect([$log]), collect())),
            );
        }

        $visit = SalesVisit::query()
            ->with(['user:id,nik,name,reference_photo_url', 'outletLocation:id,name,latitude,longitude,radius_m,timezone'])
            ->where('user_id', $userId)
            ->whereDate('visit_date', $date)
            ->orderByDesc('id')
            ->first();

        if ($visit === null) {
            return null;
        }

        return $this->visitQueueItem(
            $visit,
            $this->isCollectiveLeaveDate($date, $visit->outlet_location_id),
            $this->sharedDevicePeersResolver($this->flaggedDevicePairs(collect(), collect([$visit]))),
        );
    }

    private function isCollectiveLeaveDate(string $date, int $locationId): bool
    {
        return Holiday::query()
            ->whereDate('holiday_date', $date)
            ->where('holiday_type', HolidayType::COLLECTIVE_LEAVE)
            ->where(fn ($query) => $query->whereNull('location_id')->orWhere('location_id', $locationId))
            ->exists();
    }

    /**
     * @return array<string, mixed>
     */
    private function attendanceQueueItem(AttendanceLog $log, string $phase, bool $collective, \Closure $sharedDevicePeers): array
    {
        $date = $log->work_date->toDateString();
        $flags = $phase === 'clock_in' ? ($log->clock_in_anomaly_flags ?? []) : ($log->clock_out_anomaly_flags ?? []);
        $photoPath = $phase === 'clock_in' ? $log->clock_in_photo_url : $log->clock_out_photo_url;
        $deviceId = $phase === 'clock_in' ? $log->clock_in_device_id : $log->clock_out_device_id;
        $defaultOutTime = null;
        if (in_array('MISSED_CLOCK_OUT', $flags, true)) {
            $defaultOutTime = $this->effectiveEndForLog($log, $date, $log->location->timezone)?->format('H:i');
        }

        $retryWindow = $this->retryWindowForLog($log, $date);

        return [
            'kind' => 'attendance',
            'id' => $log->id,
            'phase' => $phase,
            'user_id' => $log->user_id,
            'nik' => $log->user->nik,
            'name' => $log->user->name,
            'date' => $date,
            'location_name' => $log->location->name,
            'target_lat' => (float) ($log->office_lat ?? $log->location->latitude),
            'target_lng' => (float) ($log->office_lng ?? $log->location->longitude),
            'radius_m' => $log->office_radius_m ?? $log->location->radius_m,
            'user_lat' => $phase === 'clock_in' ? ($log->clock_in_lat !== null ? (float) $log->clock_in_lat : null) : ($log->clock_out_lat !== null ? (float) $log->clock_out_lat : null),
            'user_lng' => $phase === 'clock_in' ? ($log->clock_in_lng !== null ? (float) $log->clock_in_lng : null) : ($log->clock_out_lng !== null ? (float) $log->clock_out_lng : null),
            'accuracy_m' => $phase === 'clock_in' ? ($log->clock_in_accuracy_m !== null ? (float) $log->clock_in_accuracy_m : null) : ($log->clock_out_accuracy_m !== null ? (float) $log->clock_out_accuracy_m : null),
            'flags' => $flags,
            'notes' => $phase === 'clock_in' ? $log->clock_in_notes : $log->clock_out_notes,
            'photo_url' => $photoPath !== null ? $this->imageEvidence->signedUrl($photoPath) : null,
            'reference_photo_url' => $log->user->reference_photo_url !== null ? $this->imageEvidence->signedUrl($log->user->reference_photo_url) : null,
            'bulk_eligible' => array_intersect($flags, self::BULK_EXCLUDED_FLAGS) === [],
            'default_out_time' => $defaultOutTime,
            'retry_deadline' => $retryWindow['deadline'],
            'retry_remaining_minutes' => $retryWindow['remaining_minutes'],
            'is_collective_leave_date' => $collective,
            'shared_device_peers' => $sharedDevicePeers($flags, $deviceId, $date, $log->user_id),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function visitQueueItem(SalesVisit $visit, bool $collective, \Closure $sharedDevicePeers): array
    {
        $flags = $visit->anomaly_flags ?? [];
        $date = $visit->visit_date->toDateString();

        return [
            'kind' => 'visit',
            'id' => $visit->id,
            'phase' => 'visit',
            'user_id' => $visit->user_id,
            'nik' => $visit->user->nik,
            'name' => $visit->user->name,
            'date' => $date,
            'location_name' => $visit->placeLabel(),
            'target_lat' => (float) ($visit->outlet_lat ?? $visit->outletLocation->latitude),
            'target_lng' => (float) ($visit->outlet_lng ?? $visit->outletLocation->longitude),
            'radius_m' => $visit->outlet_radius_m ?? $visit->outletLocation->radius_m,
            'user_lat' => $visit->visit_in_lat !== null ? (float) $visit->visit_in_lat : null,
            'user_lng' => $visit->visit_in_lng !== null ? (float) $visit->visit_in_lng : null,
            'accuracy_m' => $visit->visit_in_accuracy_m !== null ? (float) $visit->visit_in_accuracy_m : null,
            'flags' => $flags,
            'notes' => $visit->visit_in_notes ?? $visit->visit_notes,
            'photo_url' => $visit->visit_in_photo_url !== null ? $this->imageEvidence->signedUrl($visit->visit_in_photo_url) : null,
            'reference_photo_url' => $visit->user->reference_photo_url !== null ? $this->imageEvidence->signedUrl($visit->user->reference_photo_url) : null,
            'bulk_eligible' => array_intersect($flags, self::BULK_EXCLUDED_FLAGS) === []
                && $visit->visit_status !== VisitStatus::IN_PROGRESS,
            'review_locked' => $visit->visit_status === VisitStatus::IN_PROGRESS,
            'visit_status' => $visit->visit_status->value,
            'default_out_time' => null,
            'is_collective_leave_date' => $collective,
            'shared_device_peers' => $sharedDevicePeers($flags, $visit->visit_in_device_id, $date, $visit->user_id),
        ];
    }

    /**
     * Collect (date, device) pairs from queue items actually flagged SHARED_DEVICE.
     *
     * @param  Collection<int, AttendanceLog>  $logs
     * @param  Collection<int, SalesVisit>  $visits
     * @return Collection<int, array{date: string, device: string}>
     */
    private function flaggedDevicePairs(Collection $logs, Collection $visits): Collection
    {
        $pairs = collect();

        foreach ($logs as $log) {
            $date = $log->work_date->toDateString();
            if (in_array('SHARED_DEVICE', $log->clock_in_anomaly_flags ?? [], true)
                && $log->clock_in_device_id !== null && $log->clock_in_device_id !== '') {
                $pairs->push(['date' => $date, 'device' => $log->clock_in_device_id]);
            }
            if (in_array('SHARED_DEVICE', $log->clock_out_anomaly_flags ?? [], true)
                && $log->clock_out_device_id !== null && $log->clock_out_device_id !== '') {
                $pairs->push(['date' => $date, 'device' => $log->clock_out_device_id]);
            }
        }

        foreach ($visits as $visit) {
            if (! in_array('SHARED_DEVICE', $visit->anomaly_flags ?? [], true)) {
                continue;
            }

            $date = $visit->visit_date->toDateString();
            if ($visit->visit_in_device_id !== null && $visit->visit_in_device_id !== '') {
                $pairs->push(['date' => $date, 'device' => $visit->visit_in_device_id]);
            }
            if ($visit->visit_out_device_id !== null && $visit->visit_out_device_id !== '') {
                $pairs->push(['date' => $date, 'device' => $visit->visit_out_device_id]);
            }
        }

        return $pairs;
    }

    /**
     * @param  Collection<int, array{date: string, device: string}>  $flaggedPairs
     */
    private function sharedDevicePeersResolver(Collection $flaggedPairs): \Closure
    {
        $sharedPeerLookup = [];
        $addPeer = function (string $date, ?string $device, int $userId, string $nik, string $name, ?string $time) use (&$sharedPeerLookup): void {
            if ($device === null || $device === '') {
                return;
            }

            $sharedPeerLookup["{$date}|{$device}"][] = ['user_id' => $userId, 'nik' => $nik, 'name' => $name, 'time' => $time];
        };

        $peerDates = $flaggedPairs->pluck('date')->unique()->values();
        $peerDevices = $flaggedPairs->pluck('device')->filter()->unique()->values();

        if ($peerDates->isNotEmpty() && $peerDevices->isNotEmpty()) {
            $peerFrom = $peerDates->min().' 00:00:00';
            $peerTo = $peerDates->max().' 23:59:59';

            foreach (AttendanceLog::query()
                ->with(['user:id,nik,name', 'location:id,timezone'])
                ->whereBetween('work_date', [$peerFrom, $peerTo])
                ->whereIn('work_date', $peerDates)
                ->where(fn ($q) => $q->whereIn('clock_in_device_id', $peerDevices)->orWhereIn('clock_out_device_id', $peerDevices))
                ->get(['user_id', 'work_date', 'clock_in_device_id', 'clock_out_device_id', 'clock_in_at', 'clock_out_at']) as $peer) {
                $peerDate = $peer->work_date->toDateString();
                if (! $peerDates->contains($peerDate)) {
                    continue;
                }

                $addPeer($peerDate, $peer->clock_in_device_id, $peer->user_id, $peer->user->nik, $peer->user->name, $peer->clock_in_at?->setTimezone($peer->location->timezone)->format('H:i'));
                $addPeer($peerDate, $peer->clock_out_device_id, $peer->user_id, $peer->user->nik, $peer->user->name, $peer->clock_out_at?->setTimezone($peer->location->timezone)->format('H:i'));
            }

            foreach (SalesVisit::query()
                ->with(['user:id,nik,name', 'outletLocation:id,timezone'])
                ->whereBetween('visit_date', [$peerFrom, $peerTo])
                ->whereIn('visit_date', $peerDates)
                ->where(fn ($q) => $q->whereIn('visit_in_device_id', $peerDevices)->orWhereIn('visit_out_device_id', $peerDevices))
                ->get(['user_id', 'visit_date', 'visit_in_device_id', 'visit_out_device_id', 'visit_in_at', 'visit_out_at']) as $peer) {
                $peerDate = $peer->visit_date->toDateString();
                if (! $peerDates->contains($peerDate)) {
                    continue;
                }

                $addPeer($peerDate, $peer->visit_in_device_id, $peer->user_id, $peer->user->nik, $peer->user->name, $peer->visit_in_at?->setTimezone($peer->outletLocation->timezone)->format('H:i'));
                $addPeer($peerDate, $peer->visit_out_device_id, $peer->user_id, $peer->user->nik, $peer->user->name, $peer->visit_out_at?->setTimezone($peer->outletLocation->timezone)->format('H:i'));
            }
        }

        return function (array $flags, ?string $deviceId, string $date, int $excludeUserId) use ($sharedPeerLookup): array {
            if (! in_array('SHARED_DEVICE', $flags, true) || $deviceId === null || $deviceId === '') {
                return [];
            }

            return array_values(array_map(
                fn (array $peer): array => ['nik' => $peer['nik'], 'name' => $peer['name'], 'time' => $peer['time']],
                array_filter(
                    $sharedPeerLookup["{$date}|{$deviceId}"] ?? [],
                    fn (array $peer): bool => $peer['user_id'] !== $excludeUserId,
                ),
            ));
        };
    }
}
