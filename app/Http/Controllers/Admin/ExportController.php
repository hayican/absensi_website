<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AuditAction;
use App\Enums\HolidayType;
use App\Enums\LeaveDayStatus;
use App\Enums\LeaveStatus;
use App\Enums\LeaveType;
use App\Enums\ScheduleSource;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Enums\VisitStatus;
use App\Exports\MultiSheetReportExport;
use App\Exports\TabularReportExport;
use App\Http\Controllers\Controller;
use App\Models\ActivityCategory;
use App\Models\AttendanceLog;
use App\Models\ExportMapping;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestDay;
use App\Models\SalesVisit;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserShiftSchedule;
use App\Services\AuditLogger;
use App\Services\CsvSanitizer;
use App\Services\LeaveBalanceService;
use App\Services\ScheduleResolverService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ExportController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly CsvSanitizer $sanitizer,
        private readonly LeaveBalanceService $balanceService,
        private readonly ScheduleResolverService $scheduleResolver,
    ) {}

    public function officeAttendance(Request $request): BinaryFileResponse|JsonResponse
    {
        [$start, $end, $actor, $format, $filters] = $this->validateExportRange($request);

        $mappings = ExportMapping::query()->pluck('mapping_value', 'mapping_key');
        $mappingDescriptions = ExportMapping::query()->pluck('description', 'mapping_key');
        $mappingCode = static fn (string $key): string => (string) ($mappings[$key] ?? ExportMapping::defaultValue($key));
        $presentCode = $mappingCode('attendance_present');
        $lateCode = $mappingCode('attendance_late');
        $absentCode = $mappingCode('attendance_absent');
        $offdayCode = $mappingCode('attendance_offday');
        $gantiHariCode = $mappingCode('attendance_ganti_hari');
        $overtimeOffdayCode = $mappingCode('attendance_overtime_offday');
        $notCheckedInCode = $mappingCode('attendance_not_checked_in');
        $exportOffdayOvertime = (bool) filter_var($mappingCode('export_offday_overtime_to_export'), FILTER_VALIDATE_BOOLEAN);

        /** @var Collection<string, Collection<int, Holiday>> $holidaysByDate */
        $holidaysByDate = Holiday::query()
            ->whereDate('holiday_date', '>=', $start->toDateString())
            ->whereDate('holiday_date', '<=', $end->toDateString())
            ->get(['holiday_date', 'location_id', 'holiday_type'])
            ->groupBy(fn (Holiday $holiday): string => $holiday->holiday_date->toDateString());

        $officeUsers = User::query()
            ->with(['officeLocation', 'defaultShiftPattern', 'division'])
            ->whereIn('role', [UserRole::EMPLOYEE, UserRole::HR_ADMIN])
            ->when($filters['office_location_id'] !== null, fn ($query) => $query->where('office_location_id', $filters['office_location_id']))
            ->when($filters['division_id'] !== null, fn ($query) => $query->where('division_id', $filters['division_id']))
            ->whereDate('join_date', '<=', $end->toDateString())
            ->where(function ($query) use ($start): void {
                $query->whereNull('deactivated_at')
                    ->orWhereDate('deactivated_at', '>=', $start->toDateString());
            })
            ->orderBy('nik')
            ->get();

        $patternShiftIds = $officeUsers
            ->pluck('defaultShiftPattern')
            ->filter()
            ->flatMap(fn ($pattern): array => [
                $pattern->mon_shift_id,
                $pattern->tue_shift_id,
                $pattern->wed_shift_id,
                $pattern->thu_shift_id,
                $pattern->fri_shift_id,
                $pattern->sat_shift_id,
                $pattern->sun_shift_id,
            ])
            ->filter()
            ->unique()
            ->values();

        $patternShiftsById = $patternShiftIds->isEmpty()
            ? Collection::empty()
            : Shift::query()->whereIn('id', $patternShiftIds)->get()->keyBy('id');

        $officeUserIds = $officeUsers->pluck('id');
        $startDate = $start->toDateString();
        $endDate = $end->toDateString();

        $schedulesByUserDate = UserShiftSchedule::query()
            ->with('shift')
            ->whereIn('user_id', $officeUserIds)
            ->whereDate('work_date', '>=', $startDate)
            ->whereDate('work_date', '<=', $endDate)
            ->get()
            ->keyBy(fn (UserShiftSchedule $schedule): string => $schedule->user_id.'|'.$schedule->work_date->toDateString());

        $leaveDaysByUserDate = LeaveRequestDay::query()
            ->with('leaveRequest:id,type,reason,reject_reason')
            ->whereIn('user_id', $officeUserIds)
            ->whereDate('leave_date', '>=', $startDate)
            ->whereDate('leave_date', '<=', $endDate)
            ->where('status', LeaveDayStatus::APPROVED)
            ->get()
            ->keyBy(fn (LeaveRequestDay $day): string => $day->user_id.'|'.$day->leave_date->toDateString());

        $logsByUserDate = AttendanceLog::query()
            ->with(['shift:id,code,start_time,end_time', 'clockInReviewer:id,nik,name', 'clockOutReviewer:id,nik,name'])
            ->whereIn('user_id', $officeUserIds)
            ->whereDate('work_date', '>=', $startDate)
            ->whereDate('work_date', '<=', $endDate)
            ->get()
            ->groupBy(fn (AttendanceLog $log): string => $log->user_id.'|'.$log->work_date->toDateString());

        $usedReplacementOrigins = UserShiftSchedule::query()
            ->whereIn('user_id', $officeUserIds)
            ->whereNotNull('compensation_source_date')
            ->get(['user_id', 'compensation_source_date'])
            ->mapWithKeys(fn (UserShiftSchedule $schedule): array => [
                $schedule->user_id.'|'.$schedule->compensation_source_date->toDateString() => true,
            ]);

        $todayWindowOpen = false;

        foreach ($officeUsers as $user) {
            $tz = $user->officeLocation->timezone;
            $nowLocal = CarbonImmutable::now('UTC')->setTimezone($tz);
            $todayLocal = $nowLocal->toDateString();

            if ($todayLocal < $startDate || $todayLocal > $endDate) {
                continue;
            }

            if ($todayLocal < $user->join_date->toDateString()
                || ($user->deactivated_at !== null && $todayLocal > $user->deactivated_at->toDateString())) {
                continue;
            }

            $schedule = $schedulesByUserDate->get($user->id.'|'.$todayLocal);
            $shift = $schedule?->shift;

            if ($shift === null && $user->defaultShiftPattern !== null) {
                $patternShiftId = match (CarbonImmutable::parse($todayLocal)->dayOfWeekIso) {
                    1 => $user->defaultShiftPattern->mon_shift_id,
                    2 => $user->defaultShiftPattern->tue_shift_id,
                    3 => $user->defaultShiftPattern->wed_shift_id,
                    4 => $user->defaultShiftPattern->thu_shift_id,
                    5 => $user->defaultShiftPattern->fri_shift_id,
                    6 => $user->defaultShiftPattern->sat_shift_id,
                    7 => $user->defaultShiftPattern->sun_shift_id,
                    default => null,
                };
                $shift = $patternShiftId !== null ? $patternShiftsById->get($patternShiftId) : null;
            }

            $todayLeave = $leaveDaysByUserDate->get($user->id.'|'.$todayLocal);

            $todayHolidays = $holidaysByDate->get($todayLocal, Collection::empty())
                ->filter(fn (Holiday $holiday): bool => $holiday->location_id === null
                    || $holiday->location_id === $user->office_location_id);
            $isEffectiveWorkDay = $this->balanceService->isEffectiveWorkDayFrom(
                $user,
                $todayLocal,
                $todayHolidays->isNotEmpty(),
                $schedule,
            );

            if (! $isEffectiveWorkDay) {
                continue;
            }

            if ($schedule === null && $shift === null) {
                continue;
            }

            $effectiveEnd = $this->scheduleResolver->effectiveEndTime($todayLocal, $tz, $shift);

            if ($effectiveEnd !== null && $nowLocal->lessThan($effectiveEnd)) {
                $todayWindowOpen = true;

                break;
            }
        }

        $preview = $request->boolean('preview');
        $warning = null;

        if (! $request->boolean('confirm_pending')) {
            $pendingCount = LeaveRequest::query()
                ->where('status', LeaveStatus::PENDING)
                ->whereIn('user_id', $officeUserIds)
                ->whereDate('start_date', '<=', $endDate)
                ->whereDate('end_date', '>=', $startDate)
                ->count();

            $pendingAttendanceCount = AttendanceLog::query()
                ->whereIn('user_id', $officeUserIds)
                ->whereDate('work_date', '>=', $startDate)
                ->whereDate('work_date', '<=', $endDate)
                ->where(function ($query): void {
                    $query->where('clock_in_status', VerificationStatus::PENDING_REVIEW)
                        ->orWhere('clock_out_status', VerificationStatus::PENDING_REVIEW);
                })
                ->count();

            if ($pendingCount > 0 || $pendingAttendanceCount > 0 || $todayWindowOpen) {
                $parts = [];
                if ($pendingCount > 0) {
                    $parts[] = "{$pendingCount} pengajuan Cuti/Izin/Sakit menunggu persetujuan";
                }
                if ($pendingAttendanceCount > 0) {
                    $parts[] = "{$pendingAttendanceCount} absensi menunggu tinjauan HR";
                }

                $message = $parts === [] ? '' : 'Masih ada '.implode(' dan ', $parts).' di periode ini.';

                if ($todayWindowOpen) {
                    $message .= ($message !== '' ? ' ' : '').'Rentang tanggal mencakup hari ini yang jam kerjanya belum selesai.';
                }

                $message .= ' Data terkait akan diekspor sesuai status saat ini.';

                if ($preview) {
                    $warning = $message;
                } else {
                    return response()->json([
                        'requires_pending_confirmation' => true,
                        'pending_count' => $pendingCount,
                        'pending_attendance_count' => $pendingAttendanceCount,
                        'today_window_open' => $todayWindowOpen,
                        'message' => $message.' Tetap ekspor?',
                    ], 409);
                }
            }
        }

        $headers = [
            'Tanggal', 'ID', 'Nama', 'Role', 'Divisi', 'Cabang', 'Zona Waktu', 'Shift',
            'Jadwal Shift', 'Sumber Data', 'Jam Masuk', 'Jam Pulang', 'Masuk Hari Libur', 'Pulang Hari Libur',
            'Telat (menit)', 'Pulang Awal (menit)', 'Total Durasi Kerja (menit)', 'Status Kehadiran',
            'Status Verifikasi', 'Diverifikasi Oleh', 'Waktu Verifikasi', 'Flag Anomali',
            'Alasan/Catatan', 'Alasan Reject',
        ];

        $rows = [];
        $rowSortKeys = [];
        foreach ($officeUsers as $user) {
            $tz = $user->officeLocation->timezone;
            $todayLocal = CarbonImmutable::now('UTC')->setTimezone($tz)->toDateString();
            $cursor = $start;

            while ($cursor->lessThanOrEqualTo($end)) {
                $dateStr = $cursor->toDateString();

                // PRD v8: employment window decides coverage, not the current is_active flag.
                if ($dateStr < $user->join_date->toDateString()
                    || ($user->deactivated_at !== null && $dateStr > $user->deactivated_at->toDateString())) {
                    $cursor = $cursor->addDay();

                    continue;
                }

                $key = $user->id.'|'.$dateStr;
                $schedule = $schedulesByUserDate->get($key);
                $shift = $schedule?->shift;
                if ($schedule === null && $user->defaultShiftPattern !== null) {
                    $patternShiftId = match ($cursor->dayOfWeekIso) {
                        1 => $user->defaultShiftPattern->mon_shift_id,
                        2 => $user->defaultShiftPattern->tue_shift_id,
                        3 => $user->defaultShiftPattern->wed_shift_id,
                        4 => $user->defaultShiftPattern->thu_shift_id,
                        5 => $user->defaultShiftPattern->fri_shift_id,
                        6 => $user->defaultShiftPattern->sat_shift_id,
                        7 => $user->defaultShiftPattern->sun_shift_id,
                        default => null,
                    };
                    $shift = $patternShiftId !== null ? $patternShiftsById->get($patternShiftId) : null;
                }
                $dayHolidays = $holidaysByDate->get($dateStr, Collection::empty())
                    ->filter(fn (Holiday $holiday): bool => $holiday->location_id === null || $holiday->location_id === $user->office_location_id);
                $isHoliday = $dayHolidays->isNotEmpty();
                $isBaseWorkDay = match (true) {
                    $schedule !== null && $schedule->compensation_source_date === null => ! $schedule->is_day_off,
                    $user->defaultShiftPattern !== null => match ($cursor->dayOfWeekIso) {
                        1 => $user->defaultShiftPattern->mon_shift_id,
                        2 => $user->defaultShiftPattern->tue_shift_id,
                        3 => $user->defaultShiftPattern->wed_shift_id,
                        4 => $user->defaultShiftPattern->thu_shift_id,
                        5 => $user->defaultShiftPattern->fri_shift_id,
                        6 => $user->defaultShiftPattern->sat_shift_id,
                        7 => $user->defaultShiftPattern->sun_shift_id,
                        default => null,
                    } !== null,
                    default => in_array($cursor->dayOfWeekIso, $user->officeLocation->work_days ?? [1, 2, 3, 4, 5], true),
                };

                $isCollectiveLeave = $dayHolidays->contains(
                    fn (Holiday $holiday): bool => $holiday->holiday_type === HolidayType::COLLECTIVE_LEAVE
                ) && $isBaseWorkDay;
                $isDayOff = ! $this->balanceService->isEffectiveWorkDayFrom($user, $dateStr, $isHoliday, $schedule) || $shift === null;

                $approvedLeave = $leaveDaysByUserDate->get($key);

                $dayLogs = $logsByUserDate->get($key, Collection::empty());
                $log = $dayLogs->firstWhere('is_active_attempt', 1) ?? $dayLogs->sortByDesc('attempt_no')->first();

                $logShift = $log?->shift;
                $hasValidAttendance = $log !== null
                    && $log->clock_in_status === VerificationStatus::APPROVED
                    && $log->clock_out_status === VerificationStatus::APPROVED
                    && $log->clock_out_at !== null;
                $isCollectivePresent = $isDayOff && $isCollectiveLeave && $hasValidAttendance;

                if ($isCollectivePresent) {
                    $shiftCode = $logShift !== null ? $logShift->code : 'dayoff';
                    $schedIn = substr((string) ($log->schedule_start_time ?? ($logShift !== null ? $logShift->start_time : '00:00')), 0, 5);
                    $schedOut = substr((string) ($log->schedule_end_time ?? ($logShift !== null ? $logShift->end_time : '00:00')), 0, 5);
                } else {
                    $shiftCode = $isDayOff ? 'dayoff' : ($logShift !== null ? $logShift->code : $shift->code);
                    $schedIn = '00:00';
                    $schedOut = '00:00';

                    if (! $isDayOff) {
                        $fallbackStart = $logShift !== null ? $logShift->start_time : $shift->start_time;
                        $fallbackEnd = $logShift !== null ? $logShift->end_time : $shift->end_time;
                        $schedIn = substr((string) ($log !== null ? ($log->schedule_start_time ?? $fallbackStart) : $fallbackStart), 0, 5);
                        $schedOut = substr((string) ($log !== null ? ($log->schedule_end_time ?? $fallbackEnd) : $fallbackEnd), 0, 5);
                    }
                }

                $attCode = '';
                $checkIn = '';
                $checkOut = '';
                $overtimeIn = '';
                $overtimeOut = '';
                $timeOffCode = '';

                if ($approvedLeave !== null && $approvedLeave->leaveRequest !== null) {
                    $timeOffCode = match ($approvedLeave->leaveRequest->type) {
                        LeaveType::CUTI => $mappingCode('timeoff_annual'),
                        LeaveType::IZIN => $mappingCode('timeoff_izin'),
                        LeaveType::SAKIT => $mappingCode('timeoff_sakit'),
                    };
                } elseif ($isDayOff) {
                    if ($isCollectiveLeave) {
                        if ($hasValidAttendance) {
                            $attCode = $presentCode;
                            $checkIn = $log->clock_in_at?->setTimezone($tz)->format('H:i') ?? '';
                            $checkOut = $log->clock_out_at->setTimezone($tz)->format('H:i');
                        } else {
                            $timeOffCode = $this->balanceService->isEligibleForAnnualLeave($user, $cursor)
                                ? $mappingCode('timeoff_collective')
                                : $mappingCode('timeoff_collective_unpaid');
                        }
                    } elseif ($exportOffdayOvertime
                        && ! $usedReplacementOrigins->has($key)
                        && $log !== null
                        && in_array($log->clock_in_status, [VerificationStatus::AUTO_APPROVED, VerificationStatus::APPROVED], true)) {
                        $overtimeIn = $log->clock_in_at?->setTimezone($tz)->format('H:i') ?? '';
                        $overtimeOut = in_array($log->clock_out_status, [VerificationStatus::AUTO_APPROVED, VerificationStatus::APPROVED], true)
                            ? ($log->clock_out_at?->setTimezone($tz)->format('H:i') ?? '')
                            : '';
                    }
                } elseif ($log !== null
                    && in_array($log->clock_in_status, [VerificationStatus::AUTO_APPROVED, VerificationStatus::APPROVED], true)) {
                    $attCode = $presentCode;
                    $checkIn = $log->clock_in_at?->setTimezone($tz)->format('H:i') ?? '';
                    $checkOut = $log->clock_out_status === VerificationStatus::REJECTED
                        ? ''
                        : ($log->clock_out_at?->setTimezone($tz)->format('H:i') ?? '');
                } else {
                    $effectiveEnd = $this->scheduleResolver->effectiveEndTime($dateStr, $tz, $shift);
                    $todayWindowClosed = $dateStr === $todayLocal
                        && $effectiveEnd !== null
                        && CarbonImmutable::now('UTC')->setTimezone($tz)->greaterThanOrEqualTo($effectiveEnd);

                    if ($dateStr < $todayLocal || $todayWindowClosed) {
                        $attCode = $absentCode;
                    }
                }

                $leave = $approvedLeave?->leaveRequest;
                $isGantiHari = $schedule !== null
                    && $schedule->source === ScheduleSource::MANUAL_OVERRIDE
                    && $schedule->is_day_off
                    && $schedule->compensation_source_date !== null;

                $jamMasuk = $checkIn !== '' ? $checkIn.':00' : '-';
                $jamPulang = $checkOut !== '' ? $checkOut.':00' : '-';
                $lemburMasuk = $overtimeIn !== '' ? $overtimeIn.':00' : '-';
                $lemburPulang = $overtimeOut !== '' ? $overtimeOut.':00' : '-';
                $jadwalShift = $isDayOff && ! $isCollectivePresent ? '-' : $schedIn.'-'.$schedOut;
                $shiftLabel = $logShift !== null ? $logShift->code : ($shift !== null ? $shift->code : '-');

                $statusKehadiran = match (true) {
                    $timeOffCode !== '' => $timeOffCode,
                    ! $isDayOff && $log !== null && $log->clock_in_status === VerificationStatus::REJECTED => $absentCode,
                    $isCollectivePresent => ($log->late_minutes > 0 ? $lateCode : $presentCode),
                    $overtimeIn !== '' => $overtimeOffdayCode,
                    $attCode === $presentCode => ($log !== null && $log->late_minutes > 0 ? $lateCode : $presentCode),
                    $attCode !== '' => $attCode,
                    $isDayOff => $isGantiHari ? $gantiHariCode : $offdayCode,
                    default => $notCheckedInCode,
                };

                $reviewer = $log !== null ? ($log->clockInReviewer ?? $log->clockOutReviewer) : null;
                $reviewedAt = $log !== null ? ($log->clock_in_reviewed_at ?? $log->clock_out_reviewed_at) : null;
                $flags = $log !== null
                    ? array_values(array_unique([...($log->clock_in_anomaly_flags ?? []), ...($log->clock_out_anomaly_flags ?? [])]))
                    : [];
                $duration = $log !== null && $log->clock_in_at !== null && $log->clock_out_at !== null
                    ? (string) max(0, (int) $log->clock_in_at->diffInMinutes($log->clock_out_at))
                    : '';

                $divisionLabel = $user->division !== null ? $user->division->name : ($user->organization ?? '-');

                $rows[] = $this->sanitizeRow([
                    $dateStr,
                    $user->nik,
                    $user->name,
                    $user->role->value,
                    $divisionLabel,
                    $user->officeLocation->name,
                    $tz,
                    $shiftLabel,
                    $jadwalShift,
                    $log?->source->value ?? '-',
                    $jamMasuk,
                    $jamPulang,
                    $lemburMasuk,
                    $lemburPulang,
                    $log !== null ? (string) (int) $log->late_minutes : '-',
                    $log !== null ? (string) (int) $log->early_leave_minutes : '-',
                    $duration,
                    $statusKehadiran,
                    $log !== null
                        ? ($log->clock_out_status !== null
                            ? $log->clock_in_status->value.' / '.$log->clock_out_status->value
                            : $log->clock_in_status->value)
                        : '-',
                    $reviewer !== null ? $reviewer->nik.' - '.$reviewer->name : '-',
                    $reviewedAt?->setTimezone($tz)->format('Y-m-d H:i:s') ?? '-',
                    implode('|', $flags),
                    $log !== null
                        ? trim(($log->clock_in_notes ?? '').' | '.($log->clock_out_notes ?? ''), " \t\n\r\0\x0B|")
                        : ($leave !== null ? (string) $leave->reason : ''),
                    $log !== null
                        ? trim(($log->clock_in_reject_reason ?? '').' | '.($log->clock_out_reject_reason ?? ''), " \t\n\r\0\x0B|")
                        : ($leave !== null ? (string) ($leave->reject_reason ?? '') : ''),
                ]);
                $rowSortKeys[] = ['date' => $dateStr, 'nik' => $user->nik, 'branch' => $user->officeLocation->name, 'division' => $divisionLabel];

                foreach ($dayLogs as $attempt) {
                    if ($log !== null && $attempt->id === $log->id) {
                        continue;
                    }

                    if ($attempt->clock_in_status !== VerificationStatus::REJECTED
                        && $attempt->clock_out_status !== VerificationStatus::REJECTED) {
                        continue;
                    }

                    $attemptReviewer = $attempt->clock_out_status === VerificationStatus::REJECTED
                        ? ($attempt->clockOutReviewer ?? $attempt->clockInReviewer)
                        : ($attempt->clockInReviewer ?? $attempt->clockOutReviewer);
                    $attemptReviewedAt = $attempt->clock_out_status === VerificationStatus::REJECTED
                        ? ($attempt->clock_out_reviewed_at ?? $attempt->clock_in_reviewed_at)
                        : ($attempt->clock_in_reviewed_at ?? $attempt->clock_out_reviewed_at);

                    $rows[] = $this->sanitizeRow([
                        $dateStr,
                        $user->nik,
                        $user->name,
                        $user->role->value,
                        $divisionLabel,
                        $user->officeLocation->name,
                        $tz,
                        $attempt->shift !== null ? $attempt->shift->code : '-',
                        '-',
                        $attempt->source->value,
                        $attempt->clock_in_at?->setTimezone($tz)->format('H:i:s') ?? '-',
                        $attempt->clock_out_at?->setTimezone($tz)->format('H:i:s') ?? '-',
                        '-',
                        '-',
                        (string) (int) $attempt->late_minutes,
                        (string) (int) $attempt->early_leave_minutes,
                        '',
                        $absentCode,
                        $attempt->clock_out_status !== null
                            ? $attempt->clock_in_status->value.' / '.$attempt->clock_out_status->value
                            : $attempt->clock_in_status->value,
                        $attemptReviewer !== null ? $attemptReviewer->nik.' - '.$attemptReviewer->name : '-',
                        $attemptReviewedAt?->setTimezone($tz)->format('Y-m-d H:i:s') ?? '-',
                        implode('|', array_values(array_unique([...($attempt->clock_in_anomaly_flags ?? []), ...($attempt->clock_out_anomaly_flags ?? [])]))),
                        trim(($attempt->clock_in_notes ?? '').' | '.($attempt->clock_out_notes ?? ''), " \t\n\r\0\x0B|"),
                        trim(($attempt->clock_in_reject_reason ?? '').' | '.($attempt->clock_out_reject_reason ?? ''), " \t\n\r\0\x0B|"),
                    ]);
                    $rowSortKeys[] = ['date' => $dateStr, 'nik' => $user->nik, 'branch' => $user->officeLocation->name, 'division' => $divisionLabel];
                }

                $cursor = $cursor->addDay();
            }
        }
        $rows = $this->sortRowsByMode($rows, $rowSortKeys, $filters['sort_by']);

        if ($preview) {
            return response()->json([
                'headers' => $headers,
                'rows' => array_slice($rows, 0, 20),
                'total_rows' => count($rows),
                'truncated' => count($rows) > 20,
                'warning' => $warning,
            ]);
        }

        $this->audit->log(
            actorId: $actor->id,
            entity: 'attendance_logs',
            recordId: 0,
            action: AuditAction::EXPORT_ATTENDANCE,
            newValues: ['file' => 'absensi', 'start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'format' => $format, 'office_location_id' => $filters['office_location_id'], 'division_id' => $filters['division_id'], 'sort_by' => $filters['sort_by'], 'confirm_pending' => $request->boolean('confirm_pending'), 'total_rows' => count($rows)],
        );

        $legendSheet = null;
        if ($format === 'xlsx') {
            $legendRows = [];
            foreach (ExportMapping::DEFAULT_MAPPINGS as $default) {
                if (in_array($default['mapping_key'], ExportMapping::BOOLEAN_KEYS, true)) {
                    continue;
                }

                $legendRows[] = $this->sanitizeRow([
                    $mappingCode($default['mapping_key']),
                    $mappingDescriptions[$default['mapping_key']] ?? $default['description'],
                ]);
            }

            $legendSheet = new TabularReportExport('Keterangan Kode', ['Kode', 'Keterangan'], $legendRows, ['A' => 14, 'B' => 60]);
        }

        return $this->downloadReport('absensi-'.$start->toDateString(), 'Absensi Karyawan', $headers, $rows, $legendSheet);
    }

    public function salesVisits(Request $request): BinaryFileResponse|JsonResponse
    {
        [$start, $end, $actor, $format, $filters] = $this->validateExportRange($request);
        $includeUnverified = $request->boolean('include_unverified');
        $startDate = $start->toDateString();
        $endDate = $end->toDateString();

        $headers = [
            'Date', 'Check Time', 'Type', 'Employee ID', 'Full Name', 'Job Position',
            'Face recognition', 'Liveness validation', 'Shift Name', 'Shift Code', 'Shift Label',
            'Location Setting Name', 'Location GPS Name', 'Location Address', 'Location Coordinate',
            'Description', 'Mobile Flag', 'Status',
        ];

        $salesUsers = User::query()
            ->with(['officeLocation:id,name,address,timezone,work_days'])
            ->whereIn('role', [UserRole::EMPLOYEE, UserRole::HR_ADMIN])
            ->when($filters['office_location_id'] !== null, fn ($query) => $query->where('office_location_id', $filters['office_location_id']))
            ->when($filters['division_id'] !== null, fn ($query) => $query->where('division_id', $filters['division_id']))
            ->whereDate('join_date', '<=', $endDate)
            ->where(function ($query) use ($startDate): void {
                $query->whereNull('deactivated_at')
                    ->orWhereDate('deactivated_at', '>=', $startDate);
            })
            ->orderBy('nik')
            ->get();

        $salesUserIds = $salesUsers->pluck('id');

        $rangeVisits = SalesVisit::query()
            ->with(['user:id,nik,name,job_position,office_location_id,division_id,organization', 'user.officeLocation:id,name', 'user.division:id,name', 'outletLocation'])
            ->whereIn('user_id', $salesUserIds)
            ->whereDate('visit_date', '>=', $startDate)
            ->whereDate('visit_date', '<=', $endDate)
            ->orderBy('visit_date')
            ->orderBy('visit_in_at')
            ->get();

        $visitCategoryNames = $this->visitCategoryNames($rangeVisits);

        $exportedVisits = $rangeVisits
            ->reject(fn (SalesVisit $visit): bool => $visit->visit_status === VisitStatus::CANCELLED)
            ->filter(fn (SalesVisit $visit): bool => $includeUnverified
                || in_array($visit->verification_status, [VerificationStatus::AUTO_APPROVED, VerificationStatus::APPROVED], true));

        $exportedByDate = $exportedVisits->groupBy(
            fn (SalesVisit $visit): string => $visit->visit_date->toDateString()
        );

        $preview = $request->boolean('preview');
        $warning = null;

        if (! $request->boolean('confirm_pending')) {
            $pendingLeaveCount = LeaveRequest::query()
                ->where('status', LeaveStatus::PENDING)
                ->whereIn('user_id', $salesUserIds)
                ->whereDate('start_date', '<=', $endDate)
                ->whereDate('end_date', '>=', $startDate)
                ->count();

            $pendingReviewCount = 0;
            $pendingInProgressCount = 0;

            if (! $includeUnverified) {
                $pending = $rangeVisits
                    ->reject(fn (SalesVisit $visit): bool => $visit->visit_status === VisitStatus::CANCELLED)
                    ->filter(fn (SalesVisit $visit): bool => $visit->verification_status === VerificationStatus::PENDING_REVIEW
                        || $visit->visit_status === VisitStatus::IN_PROGRESS);

                $pendingReviewCount = $pending
                    ->filter(fn (SalesVisit $visit): bool => $visit->visit_status !== VisitStatus::IN_PROGRESS
                        && $visit->verification_status === VerificationStatus::PENDING_REVIEW)
                    ->count();
                $pendingInProgressCount = $pending
                    ->filter(fn (SalesVisit $visit): bool => $visit->visit_status === VisitStatus::IN_PROGRESS)
                    ->count();
            }

            if ($pendingLeaveCount > 0 || $pendingReviewCount > 0 || $pendingInProgressCount > 0) {
                $parts = [];
                if ($pendingLeaveCount > 0) {
                    $parts[] = "{$pendingLeaveCount} pengajuan Cuti/Izin/Sakit menunggu persetujuan";
                }
                if ($pendingReviewCount > 0) {
                    $parts[] = "{$pendingReviewCount} kunjungan sales menunggu tinjauan HR";
                }
                if ($pendingInProgressCount > 0) {
                    $parts[] = "{$pendingInProgressCount} kunjungan sales IN_PROGRESS";
                }

                $message = 'Masih ada '.implode(' dan ', $parts).' di periode ini. Tanggal terkait dilewati dari baris payroll sampai data ditinjau.';

                if ($preview) {
                    $warning = $message;
                } else {
                    return response()->json([
                        'requires_pending_confirmation' => true,
                        'pending_count' => $pendingLeaveCount,
                        'pending_leave_count' => $pendingLeaveCount,
                        'pending_sales_visit_count' => $pendingReviewCount,
                        'pending_sales_in_progress_count' => $pendingInProgressCount,
                        'pending_items' => [
                            'leave' => $pendingLeaveCount,
                            'visit_pending_review' => $pendingReviewCount,
                            'visit_in_progress' => $pendingInProgressCount,
                        ],
                        'message' => $message.' Tetap ekspor?',
                    ], 409);
                }
            }
        }

        $rows = [];
        $rowSortKeys = [];
        $cursor = $start;

        while ($cursor->lessThanOrEqualTo($end)) {
            $dateStr = $cursor->toDateString();

            /** @var Collection<int, SalesVisit> $dayExportRows */
            $dayExportRows = $exportedByDate->get($dateStr, Collection::empty());

            foreach ($dayExportRows as $visit) {
                $tz = $visit->outletLocation->timezone;
                $coord = ($visit->visit_in_lat !== null && $visit->visit_in_lng !== null)
                    ? "{$visit->visit_in_lat},{$visit->visit_in_lng}"
                    : '';
                $flag = $visit->source->value === 'MANUAL_HR' ? 'Manual HR' : 'Mobile App';
                $inDistance = (float) ($visit->visit_in_distance_m ?? 0);
                $inRadius = (float) ($visit->outlet_radius_m ?? $visit->outletLocation->radius_m);
                $inLabel = $inDistance <= $inRadius ? 'Di dalam radius' : 'Di luar radius';
                $outDistance = (float) ($visit->visit_out_distance_m ?? 0);
                $outLabel = $outDistance <= $inRadius ? 'Di dalam radius' : 'Di luar radius';
                $statusLabel = match ($visit->verification_status) {
                    VerificationStatus::AUTO_APPROVED, VerificationStatus::APPROVED => 'Approved',
                    VerificationStatus::PENDING_REVIEW => 'Pending',
                    VerificationStatus::REJECTED => 'Rejected',
                };
                $visitSortKey = [
                    'date' => $visit->visit_date->toDateString(),
                    'nik' => $visit->user->nik,
                    'branch' => $visit->user->officeLocation !== null ? $visit->user->officeLocation->name : '-',
                    'division' => $visit->user->division !== null ? $visit->user->division->name : ($visit->user->organization ?? '-'),
                ];

                if ($visit->visit_in_at !== null) {
                    $localIn = $visit->visit_in_at->setTimezone($tz);
                    $rows[] = $this->sanitizeRow([
                        $visit->visit_date->toDateString(), $localIn->format('H:i:s'), 'Clock In',
                        $visit->user->nik, $visit->user->name, $visit->user->job_position ?? '',
                        '', '', 'MKT', 'MKT', 'MKT',
                        $visit->placeLabel(), $visit->placeLabel(), $visit->outletLocation->address,
                        $coord, $this->withVisitCategory($visit->placeLabel().' - '.$inLabel, $visit, $visitCategoryNames), $flag, $statusLabel,
                    ]);
                    $rowSortKeys[] = $visitSortKey;
                }

                if ($visit->visit_out_at !== null) {
                    $localOut = $visit->visit_out_at->setTimezone($tz);
                    $outCoord = ($visit->visit_out_lat !== null && $visit->visit_out_lng !== null)
                        ? "{$visit->visit_out_lat},{$visit->visit_out_lng}"
                        : '';
                    $rows[] = $this->sanitizeRow([
                        $visit->visit_date->toDateString(), $localOut->format('H:i:s'), 'Clock Out',
                        $visit->user->nik, $visit->user->name, $visit->user->job_position ?? '',
                        '', '', 'MKT', 'MKT', 'MKT',
                        $visit->placeLabel(), $visit->placeLabel(), $visit->outletLocation->address,
                        $outCoord, $this->withVisitCategory(trim($visit->placeLabel().' - '.$outLabel.' - '.($visit->visit_notes ?? '')), $visit, $visitCategoryNames), $flag, $statusLabel,
                    ]);
                    $rowSortKeys[] = $visitSortKey;
                }
            }

            $cursor = $cursor->addDay();
        }

        $rows = $this->sortRowsByMode($rows, $rowSortKeys, $filters['sort_by']);

        if ($preview) {
            return response()->json([
                'headers' => $headers,
                'rows' => array_slice($rows, 0, 20),
                'total_rows' => count($rows),
                'truncated' => count($rows) > 20,
                'warning' => $warning,
            ]);
        }

        $this->audit->log(
            actorId: $actor->id,
            entity: 'sales_visits',
            recordId: 0,
            action: AuditAction::EXPORT_ATTENDANCE,
            newValues: ['file' => 'sales_visits', 'start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'format' => $format, 'office_location_id' => $filters['office_location_id'], 'division_id' => $filters['division_id'], 'sort_by' => $filters['sort_by'], 'confirm_pending' => $request->boolean('confirm_pending'), 'total_rows' => count($rows)],
        );

        return $this->downloadReport('sales-visits-'.$start->toDateString(), 'Worksheet', $headers, $rows);
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: User, 3: string, 4: array{office_location_id: int|null, division_id: int|null, sort_by: string}}
     */
    private function validateExportRange(Request $request): array
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'format' => ['nullable', 'in:xlsx'],
            'office_location_id' => ['nullable', 'integer', 'exists:locations,id'],
            'division_id' => ['nullable', 'integer', 'exists:divisions,id'],
            'sort_by' => ['nullable', 'string', Rule::in(['date', 'employee', 'branch', 'division'])],
        ], [
            'format.in' => 'Format ekspor hanya mendukung Excel (.xlsx).',
        ]);

        $start = CarbonImmutable::parse((string) $validated['start_date'])->startOfDay();
        $end = CarbonImmutable::parse((string) $validated['end_date'])->startOfDay();

        if ($start->diffInDays($end) > 93) {
            throw ValidationException::withMessages([
                'end_date' => ['Rentang ekspor maksimal 93 hari (3 bulan) per unduhan.'],
            ]);
        }

        return [$start, $end, $actor, (string) ($validated['format'] ?? 'xlsx'), [
            'office_location_id' => isset($validated['office_location_id']) ? (int) $validated['office_location_id'] : null,
            'division_id' => isset($validated['division_id']) ? (int) $validated['division_id'] : null,
            'sort_by' => (string) ($validated['sort_by'] ?? 'date'),
        ]];
    }

    /**
     * @param  Collection<int, SalesVisit>  $visits
     * @return array<int, string>
     */
    private function visitCategoryNames(Collection $visits): array
    {
        $ids = $visits
            ->flatMap(fn (SalesVisit $visit): array => is_array($visit->activity_category_ids) && $visit->activity_category_ids !== []
                ? array_map('intval', $visit->activity_category_ids)
                : ($visit->activity_category_id !== null ? [(int) $visit->activity_category_id] : []))
            ->unique()
            ->values();

        return $ids->isEmpty()
            ? []
            : ActivityCategory::query()->whereIn('id', $ids)->pluck('name', 'id')->all();
    }

    /**
     * @param  array<int, string>  $categoryNames
     */
    private function withVisitCategory(string $text, SalesVisit $visit, array $categoryNames): string
    {
        $ids = is_array($visit->activity_category_ids) && $visit->activity_category_ids !== []
            ? array_map('intval', $visit->activity_category_ids)
            : ($visit->activity_category_id !== null ? [(int) $visit->activity_category_id] : []);
        $label = implode(', ', array_values(array_filter(array_map(
            fn (int $id): ?string => $categoryNames[$id] ?? null,
            $ids,
        ))));

        return $label !== ''
            ? trim($text.' | Kategori: '.$label, " \t\n\r\0\x0B|")
            : $text;
    }

    /**
     * Stable-sort report rows by the requested mode using parallel sort keys
     * collected while rows were built (rows sharing the same keys keep their
     * original relative order).
     *
     * @param  list<list<string>>  $rows
     * @param  list<array{date: string, nik: string, branch: string, division: string}>  $rowSortKeys
     * @return list<list<string>>
     */
    private function sortRowsByMode(array $rows, array $rowSortKeys, string $sortBy): array
    {
        if ($rows === []) {
            return $rows;
        }

        $keyOrder = match ($sortBy) {
            'employee' => ['nik', 'date'],
            'branch' => ['branch', 'date', 'nik'],
            'division' => ['division', 'date', 'nik'],
            default => ['date', 'nik'],
        };

        $indexes = range(0, count($rows) - 1);

        usort($indexes, function (int $a, int $b) use ($rowSortKeys, $keyOrder): int {
            foreach ($keyOrder as $key) {
                $comparison = strcasecmp($rowSortKeys[$a][$key], $rowSortKeys[$b][$key]);

                if ($comparison !== 0) {
                    return $comparison;
                }
            }

            return 0;
        });

        return array_map(fn (int $index): array => $rows[$index], $indexes);
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<string>>  $rows
     */
    private function downloadReport(string $baseFilename, string $sheetTitle, array $headers, array $rows, ?TabularReportExport $extraSheet = null): BinaryFileResponse
    {
        $dataSheet = new TabularReportExport($sheetTitle, $headers, $rows);

        return Excel::download(
            $extraSheet === null ? $dataSheet : new MultiSheetReportExport([$dataSheet, $extraSheet]),
            "{$baseFilename}.xlsx",
            ExcelFormat::XLSX,
        );
    }

    /**
     * @param  list<string>  $row
     * @return list<string>
     */
    private function sanitizeRow(array $row): array
    {
        return array_map(fn (string $cell): string => $this->sanitizer->sanitizeCell($cell), $row);
    }
}
