<?php

namespace App\Services;

use App\Enums\LeaveDayStatus;
use App\Enums\VerificationStatus;
use App\Models\AttendanceLog;
use App\Models\AttendanceRequest;
use App\Models\Holiday;
use App\Models\LeaveRequestDay;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserShiftSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class AttendanceCalendarService
{
    public function __construct(private readonly LeaveBalanceService $balanceService) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function forRange(User $user, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $user->loadMissing(['officeLocation', 'defaultShiftPattern']);
        $timezone = $user->officeLocation->timezone ?? 'Asia/Jakarta';
        $today = CarbonImmutable::now('UTC')->setTimezone($timezone)->startOfDay();
        $start = $start->setTimezone($timezone)->startOfDay();
        $end = $end->setTimezone($timezone)->startOfDay();
        $startDate = $start->toDateString();
        $endDate = $end->toDateString();

        $logsByDate = AttendanceLog::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', '>=', $startDate)
            ->whereDate('work_date', '<=', $endDate)
            ->orderByDesc('is_active_attempt')
            ->orderByDesc('attempt_no')
            ->get()
            ->groupBy(fn (AttendanceLog $log): string => $log->work_date->toDateString());

        $leaveDays = LeaveRequestDay::query()
            ->with('leaveRequest:id,type,status')
            ->where('user_id', $user->id)
            ->whereDate('leave_date', '>=', $startDate)
            ->whereDate('leave_date', '<=', $endDate)
            ->where('status', LeaveDayStatus::APPROVED)
            ->get()
            ->keyBy(fn (LeaveRequestDay $day): string => $day->leave_date->toDateString());

        $holidays = Holiday::query()
            ->whereDate('holiday_date', '>=', $startDate)
            ->whereDate('holiday_date', '<=', $endDate)
            ->where(fn ($query) => $query->whereNull('location_id')->orWhere('location_id', $user->office_location_id))
            ->get()
            ->groupBy(fn (Holiday $holiday): string => $holiday->holiday_date->toDateString());

        $schedules = UserShiftSchedule::query()
            ->with('shift:id,code,start_time,end_time')
            ->where('user_id', $user->id)
            ->whereDate('work_date', '>=', $startDate)
            ->whereDate('work_date', '<=', $endDate)
            ->get()
            ->keyBy(fn (UserShiftSchedule $schedule): string => $schedule->work_date->toDateString());

        $patternShiftIds = collect([1, 2, 3, 4, 5, 6, 7])
            ->map(fn (int $isoDay): ?int => $user->defaultShiftPattern?->shiftIdForIsoDay($isoDay))
            ->filter()
            ->unique()
            ->values();
        /** @var Collection<int, Shift> $patternShifts */
        $patternShifts = $patternShiftIds->isNotEmpty()
            ? Shift::query()->whereIn('id', $patternShiftIds)->get(['id', 'code', 'start_time', 'end_time'])->keyBy('id')
            : Collection::empty();

        $pendingRequests = AttendanceRequest::query()
            ->where('user_id', $user->id)
            ->where('status', 'PENDING')
            ->whereDate('work_date', '>=', $startDate)
            ->whereDate('work_date', '<=', $endDate)
            ->get()
            ->keyBy(fn (AttendanceRequest $request): string => $request->work_date->toDateString());

        $items = [];
        $cursor = $start;

        while ($cursor->lessThanOrEqualTo($end)) {
            $date = $cursor->toDateString();
            $items[] = $this->item(
                $user,
                $cursor,
                $today,
                $logsByDate->get($date),
                $leaveDays->get($date),
                $holidays->get($date, Collection::empty()),
                $schedules->get($date),
                $pendingRequests->get($date),
                $patternShifts,
            );
            $cursor = $cursor->addDay();
        }

        return $items;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function forMonth(User $user, CarbonImmutable $month): array
    {
        $start = $month->startOfMonth();
        $end = $month->endOfMonth();

        return $this->forRange($user, $start, $end);
    }

    /**
     * @param  Collection<int, AttendanceLog>|null  $logs
     * @param  Collection<int, Holiday>  $holidays
     * @param  Collection<int, Shift>  $patternShifts
     * @return array<string, mixed>
     */
    private function item(
        User $user,
        CarbonImmutable $date,
        CarbonImmutable $today,
        ?Collection $logs,
        ?LeaveRequestDay $leaveDay,
        Collection $holidays,
        ?UserShiftSchedule $schedule,
        ?AttendanceRequest $pendingRequest,
        Collection $patternShifts,
    ): array {
        $dateStr = $date->toDateString();
        $log = $logs?->firstWhere('is_active_attempt', 1) ?? $logs?->first();
        $hasHoliday = $holidays->isNotEmpty();
        $isEffective = $this->balanceService->isEffectiveWorkDayFrom($user, $dateStr, $hasHoliday, $schedule);
        $leaveApproved = $leaveDay !== null && $leaveDay->leaveRequest !== null;

        [$tone, $label] = $this->tone(
            $user,
            $date,
            $today,
            $isEffective,
            $leaveDay,
            $leaveApproved,
            $log,
            $pendingRequest,
        );

        // Worked on a day off: show the attendance status colour, only the label notes it was a day off.
        if (! $isEffective && $log !== null && in_array($tone, ['green', 'yellow', 'red'], true)) {
            $label .= ' (Libur)';
        }

        $allowed = [];
        $suggested = null;

        if ($date->betweenIncluded($today->subDays(7), $today)
            && ! ($dateStr < $user->join_date->toDateString())
            && ! $leaveApproved
            && $pendingRequest === null) {
            if ($log === null) {
                if ($isEffective) {
                    $allowed = ['CLOCK_IN'];
                    $suggested = 'CLOCK_IN';
                }
            } elseif ($log->clock_in_at !== null
                && ! in_array($log->clock_out_status, [VerificationStatus::AUTO_APPROVED, VerificationStatus::APPROVED], true)) {
                $allowed = ['CLOCK_OUT'];
                $suggested = 'CLOCK_OUT';
            }
        }

        $shift = null;
        if ($schedule !== null) {
            if (! $schedule->is_day_off) {
                $shift = $schedule->shift;
            }
        } elseif ($user->defaultShiftPattern !== null) {
            $patternShiftId = $user->defaultShiftPattern->shiftIdForIsoDay($date->dayOfWeekIso);
            $shift = $patternShiftId !== null ? $patternShifts->get($patternShiftId) : null;
        }

        return [
            'date' => $dateStr,
            'tone' => $tone,
            'label' => $label,
            'can_request_attendance' => $allowed !== [],
            'suggested_request_type' => $suggested,
            'allowed_request_types' => $allowed,
            'pending_request_id' => $pendingRequest?->id,
            'shift_code' => $shift?->code,
            'shift_start' => $shift !== null ? substr((string) $shift->start_time, 0, 5) : null,
            'shift_end' => $shift !== null ? substr((string) $shift->end_time, 0, 5) : null,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function tone(
        User $user,
        CarbonImmutable $date,
        CarbonImmutable $today,
        bool $isEffective,
        ?LeaveRequestDay $leaveDay,
        bool $leaveApproved,
        ?AttendanceLog $log,
        ?AttendanceRequest $pendingRequest,
    ): array {
        if ($date->toDateString() < $user->join_date->toDateString()) {
            return ['neutral', 'Akan Datang'];
        }

        if ($leaveApproved && $leaveDay?->leaveRequest !== null) {
            return ['leave', $leaveDay->leaveRequest->type->label()];
        }

        if (! $isEffective && $log === null) {
            return ['holiday', 'Libur'];
        }

        if ($date->gt($today)) {
            return ['neutral', 'Akan Datang'];
        }

        if ($log !== null) {
            if ($log->clock_in_status === VerificationStatus::REJECTED) {
                return ['yellow', 'Clock-In Ditolak'];
            }

            $validIn = in_array($log->clock_in_status, [VerificationStatus::AUTO_APPROVED, VerificationStatus::APPROVED], true);
            $validOut = in_array($log->clock_out_status, [VerificationStatus::AUTO_APPROVED, VerificationStatus::APPROVED], true);

            if ($validIn && $validOut && $log->clock_out_at !== null) {
                return ['green', 'Lengkap'];
            }

            if ($log->clock_in_status === VerificationStatus::PENDING_REVIEW
                || $log->clock_out_status === VerificationStatus::PENDING_REVIEW) {
                return ['yellow', 'Menunggu Review'];
            }

            return ['yellow', 'Belum Lengkap'];
        }

        if ($pendingRequest !== null) {
            return ['yellow', 'Menunggu Review'];
        }

        return $date->lte($today) ? ['red', 'Belum Absen'] : ['neutral', 'Akan Datang'];
    }
}
