<?php

namespace App\Services;

use App\Enums\AuditAction;
use App\Enums\HolidayType;
use App\Enums\LeaveDayStatus;
use App\Enums\LeaveStatus;
use App\Enums\LeaveType;
use App\Enums\VerificationStatus;
use App\Enums\VisitStatus;
use App\Models\AttendanceLog;
use App\Models\Holiday;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestDay;
use App\Models\Location;
use App\Models\SalesVisit;
use App\Models\User;
use App\Models\UserShiftSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class LeaveBalanceService
{
    /** @var list<array{request_id: int, warning: string}> */
    public array $recalculationWarnings = [];

    public function __construct(
        private readonly ScheduleResolverService $scheduleResolver,
        private readonly AuditLogger $audit,
    ) {}

    public function anniversaryDate(CarbonImmutable $joinDate, int $targetYear): CarbonImmutable
    {
        if ($joinDate->month === 2 && $joinDate->day === 29 && ! CarbonImmutable::create($targetYear, 1, 1)->isLeapYear()) {
            return CarbonImmutable::create($targetYear, 2, 28);
        }

        return CarbonImmutable::create($targetYear, $joinDate->month, $joinDate->day);
    }

    public function oneYearAnniversary(CarbonImmutable $joinDate): CarbonImmutable
    {
        return $this->anniversaryDate($joinDate, $joinDate->year + 1);
    }

    public function isEligibleForAnnualLeave(User $user, CarbonImmutable $asOf): bool
    {
        $joinDate = CarbonImmutable::parse($user->join_date->toDateString());
        $oneYearDate = $this->oneYearAnniversary($joinDate);

        return $asOf->toDateString() >= $oneYearDate->toDateString();
    }

    /**
     * @return array{base_quota: float, prorated_deduction: float}
     */
    public function calculateAnnualQuotaAndProration(User $user, int $year, ?CarbonImmutable $asOf = null): array
    {
        $joinDate = CarbonImmutable::parse($user->join_date->toDateString());
        $oneYearDate = $this->oneYearAnniversary($joinDate);
        $referenceDate = $asOf ?? CarbonImmutable::create($year, 12, 31);

        if ($referenceDate->toDateString() < $oneYearDate->toDateString()) {
            return ['base_quota' => 0.0, 'prorated_deduction' => 0.0];
        }

        if ($oneYearDate->year < $year) {
            return ['base_quota' => 12.0, 'prorated_deduction' => 0.0];
        }

        // Anniversary falls in $year
        $deduction = $oneYearDate->day <= 15
            ? (float) ($oneYearDate->month - 1)
            : (float) $oneYearDate->month;

        return [
            'base_quota' => 12.0,
            'prorated_deduction' => min(12.0, max(0.0, $deduction)),
        ];
    }

    /**
     * @param  Collection<int, Holiday>|null  $collectiveHolidays
     * @param  list<string>|null  $preloadedWorkedDates
     */
    public function ensureBalanceForYear(
        User $user,
        int $year,
        ?CarbonImmutable $asOf = null,
        ?Collection $collectiveHolidays = null,
        ?array $preloadedWorkedDates = null,
    ): LeaveBalance {
        $existing = LeaveBalance::query()
            ->where('user_id', $user->id)
            ->where('year', $year)
            ->first();

        $quota = $this->calculateAnnualQuotaAndProration($user, $year, $asOf);
        $collectiveDeduction = $quota['base_quota'] > 0.0
            ? $this->countCollectiveLeaveForUser($user, $year, $collectiveHolidays, $preloadedWorkedDates)
            : 0.0;

        if ($existing !== null) {
            $existing->update([
                'base_quota' => $quota['base_quota'],
                'prorated_deduction' => $quota['prorated_deduction'],
                'collective_leave_deduction' => $collectiveDeduction,
            ]);

            return $existing;
        }

        try {
            return LeaveBalance::query()->create([
                'user_id' => $user->id,
                'year' => $year,
                'base_quota' => $quota['base_quota'],
                'prorated_deduction' => $quota['prorated_deduction'],
                'collective_leave_deduction' => $collectiveDeduction,
                'used_days' => 0.0,
                'pending_days' => 0.0,
                'adjustment_days' => 0.0,
            ]);
        } catch (QueryException $e) {
            if ((string) $e->getCode() !== '23000') {
                throw $e;
            }

            $balance = LeaveBalance::query()
                ->where('user_id', $user->id)
                ->where('year', $year)
                ->firstOrFail();

            $balance->update([
                'base_quota' => $quota['base_quota'],
                'prorated_deduction' => $quota['prorated_deduction'],
                'collective_leave_deduction' => $collectiveDeduction,
            ]);

            return $balance;
        }
    }

    /**
     * @param  Collection<int, Holiday>|null  $collectiveHolidays
     * @param  list<string>|null  $preloadedWorkedDates
     */
    public function countCollectiveLeaveForUser(User $user, int $year, ?Collection $collectiveHolidays = null, ?array $preloadedWorkedDates = null): float
    {
        $joinDate = CarbonImmutable::parse($user->join_date->toDateString());
        $oneYearDate = $this->oneYearAnniversary($joinDate);

        $holidays = $collectiveHolidays ?? Holiday::query()
            ->where('holiday_type', HolidayType::COLLECTIVE_LEAVE)
            ->whereYear('holiday_date', $year)
            ->get();

        $dates = [];
        foreach ($holidays as $holiday) {
            if ($holiday->location_id !== null && $holiday->location_id !== $user->office_location_id) {
                continue;
            }

            $hDate = CarbonImmutable::parse($holiday->holiday_date->toDateString());
            if ($hDate->greaterThanOrEqualTo($oneYearDate)
                && $this->isBaseWorkDay($user, $hDate->toDateString())) {
                $dates[] = $holiday->holiday_date->toDateString();
            }
        }

        $dates = array_values(array_unique($dates));
        $count = (float) count($dates);

        if ($count > 0.0 && $dates !== [] && $preloadedWorkedDates !== null) {
            $count = max(0.0, $count - (float) count(array_intersect($dates, $preloadedWorkedDates)));
        } elseif ($count > 0.0 && $dates !== []) {
            // PRD: collective-leave dates the employee actually worked are not deducted.
            $worked = AttendanceLog::query()
                ->where('user_id', $user->id)
                ->where(function ($query) use ($dates): void {
                    foreach ($dates as $date) {
                        $query->orWhereDate('work_date', $date);
                    }
                })
                ->where('is_active_attempt', 1)
                ->where('clock_in_status', VerificationStatus::APPROVED)
                ->where('clock_out_status', VerificationStatus::APPROVED)
                ->whereNotNull('clock_out_at')
                ->get(['work_date'])
                ->map(fn (AttendanceLog $log): string => $log->work_date->toDateString())
                ->merge(
                    SalesVisit::query()
                        ->where('user_id', $user->id)
                        ->where(function ($query) use ($dates): void {
                            foreach ($dates as $date) {
                                $query->orWhereDate('visit_date', $date);
                            }
                        })
                        ->where('verification_status', VerificationStatus::APPROVED->value)
                        ->whereIn('visit_status', [VisitStatus::COMPLETED->value, VisitStatus::AUTO_CLOSED->value])
                        ->get(['visit_date'])
                        ->map(fn (SalesVisit $visit): string => $visit->visit_date->toDateString())
                )
                ->filter(fn (string $date): bool => in_array($date, $dates, true))
                ->unique()
                ->count();

            $count = max(0.0, $count - (float) $worked);
        }

        return $count;
    }

    /**
     * @return list<array{balance: LeaveBalance, old: float, new: float}>
     */
    public function syncCollectiveLeaveForYear(int $year, ?User $only = null): array
    {
        $today = CarbonImmutable::now('Asia/Jakarta');
        $asOf = $year <= $today->year ? $today : null;
        $users = $only !== null
            ? User::query()->whereKey($only->id)->get()
            : User::query()->where('is_active', true)->get();

        $collectiveHolidays = Holiday::query()
            ->where('holiday_type', HolidayType::COLLECTIVE_LEAVE)
            ->whereYear('holiday_date', $year)
            ->get();

        $balancesByUser = LeaveBalance::query()
            ->where('year', $year)
            ->whereIn('user_id', $users->pluck('id'))
            ->get()
            ->keyBy('user_id');

        $collectiveDates = $collectiveHolidays
            ->map(fn (Holiday $holiday): string => $holiday->holiday_date->toDateString())
            ->unique()
            ->values()
            ->all();

        $workedDatesByUser = [];
        if ($collectiveDates !== []) {
            $dateMin = min($collectiveDates).' 00:00:00';
            $dateMax = max($collectiveDates).' 23:59:59';

            foreach (AttendanceLog::query()
                ->whereIn('user_id', $users->pluck('id'))
                ->whereBetween('work_date', [$dateMin, $dateMax])
                ->where('is_active_attempt', 1)
                ->where('clock_in_status', VerificationStatus::APPROVED)
                ->where('clock_out_status', VerificationStatus::APPROVED)
                ->whereNotNull('clock_out_at')
                ->get(['user_id', 'work_date']) as $log) {
                $workedDatesByUser[$log->user_id][] = $log->work_date->toDateString();
            }

            foreach (SalesVisit::query()
                ->whereIn('user_id', $users->pluck('id'))
                ->whereBetween('visit_date', [$dateMin, $dateMax])
                ->where('verification_status', VerificationStatus::APPROVED->value)
                ->whereIn('visit_status', [VisitStatus::COMPLETED->value, VisitStatus::AUTO_CLOSED->value])
                ->get(['user_id', 'visit_date']) as $visit) {
                $workedDatesByUser[$visit->user_id][] = $visit->visit_date->toDateString();
            }
        }

        $changes = [];

        foreach ($users as $user) {
            /** @var LeaveBalance|null $balance */
            $balance = $balancesByUser->get($user->id);

            if ($balance === null) {
                $created = $this->ensureBalanceForYear($user, $year, $asOf, $collectiveHolidays);
                if ((float) $created->collective_leave_deduction > 0.0) {
                    $changes[] = [
                        'balance' => $created,
                        'old' => 0.0,
                        'new' => (float) $created->collective_leave_deduction,
                    ];
                }

                continue;
            }

            $oldDeduction = (float) $balance->collective_leave_deduction;
            $newDeduction = ($asOf === null || $this->isEligibleForAnnualLeave($user, $asOf))
                ? $this->countCollectiveLeaveForUser($user, $year, $collectiveHolidays, $workedDatesByUser[$user->id] ?? [])
                : 0.0;

            if ($oldDeduction !== $newDeduction) {
                $balance->update([
                    'collective_leave_deduction' => $newDeduction,
                ]);
                $changes[] = [
                    'balance' => $balance,
                    'old' => $oldDeduction,
                    'new' => $newDeduction,
                ];
            }
        }

        return $changes;
    }

    public function isEffectiveWorkDay(User $user, string $date): bool
    {
        $isHoliday = $this->scheduleResolver->isHoliday($date, $user->office_location_id);
        $schedule = $this->scheduleResolver->resolveOrCreateSchedule($user, $date);

        return $this->isEffectiveWorkDayFrom($user, $date, $isHoliday, $schedule);
    }

    /**
     * Read-only variant for validation paths. Never materialises a schedule row.
     */
    public function isBaseWorkDay(User $user, string $date): bool
    {
        $user->loadMissing(['officeLocation', 'defaultShiftPattern']);
        $schedule = $this->scheduleResolver->findSchedule($user, $date);

        if ($schedule !== null && $schedule->compensation_source_date === null) {
            return ! $schedule->is_day_off;
        }

        $dayIso = CarbonImmutable::parse($date)->dayOfWeekIso;
        if ($user->defaultShiftPattern !== null) {
            return $user->defaultShiftPattern->shiftIdForIsoDay($dayIso) !== null;
        }

        $workDays = $user->officeLocation->work_days ?? [1, 2, 3, 4, 5];

        return in_array($dayIso, $workDays, true);
    }

    public function isEffectiveWorkDayReadOnly(User $user, string $date): bool
    {
        $isHoliday = $this->scheduleResolver->isHoliday($date, $user->office_location_id);
        $schedule = $this->scheduleResolver->findSchedule($user, $date);
        $timezone = $user->officeLocation->timezone ?? 'Asia/Jakarta';
        $today = CarbonImmutable::now('UTC')->setTimezone($timezone)->startOfDay();

        if ($schedule === null
            && $user->defaultShiftPattern !== null
            && CarbonImmutable::parse($date)->gt($today->addDays(90))) {
            $shiftId = $user->defaultShiftPattern->shiftIdForIsoDay(
                CarbonImmutable::parse($date)->dayOfWeekIso
            );

            return ! $isHoliday && $shiftId !== null;
        }

        return $this->isEffectiveWorkDayFrom($user, $date, $isHoliday, $schedule);
    }

    public function isEffectiveWorkDayFrom(
        User $user,
        string $date,
        bool $isHoliday,
        ?UserShiftSchedule $schedule,
        ?Location $location = null,
    ): bool {
        if ($isHoliday) {
            return false;
        }

        $dayIso = CarbonImmutable::parse($date)->dayOfWeekIso;
        $workDays = ($location ?? $user->officeLocation)->work_days;

        return $schedule !== null
            ? ! $schedule->is_day_off
            : in_array($dayIso, $workDays, true);
    }

    /**
     * Recalculate effective day values and leave balances for PENDING/APPROVED requests from $fromDate onward.
     *
     * @return list<int> IDs of requests whose total_days changed
     */
    public function recalculateLeaveRequestDays(string $fromDate, ?int $onlyUserId = null): array
    {
        $this->recalculationWarnings = [];

        $requestIds = LeaveRequest::query()
            ->whereIn('status', [LeaveStatus::PENDING, LeaveStatus::APPROVED, LeaveStatus::PARTIALLY_CANCELLED])
            ->whereDate('end_date', '>=', $fromDate)
            ->when($onlyUserId !== null, fn ($q) => $q->where('user_id', $onlyUserId))
            ->pluck('id');

        $changedIds = [];

        foreach ($requestIds as $requestId) {
            $didChange = DB::transaction(function () use ($requestId, $fromDate): bool {
                $leaveRequest = LeaveRequest::query()
                    ->with('user.officeLocation')
                    ->whereKey($requestId)
                    ->lockForUpdate()
                    ->first();

                if ($leaveRequest === null || ! in_array($leaveRequest->status, [LeaveStatus::PENDING, LeaveStatus::APPROVED, LeaveStatus::PARTIALLY_CANCELLED], true)) {
                    return false;
                }

                $user = $leaveRequest->user;
                $days = $leaveRequest->days()->lockForUpdate()->get();
                $changed = false;

                foreach ($days as $day) {
                    if (! in_array($day->status, [LeaveDayStatus::PENDING, LeaveDayStatus::APPROVED], true)) {
                        continue;
                    }

                    $dateStr = $day->leave_date->toDateString();
                    if ($dateStr < $fromDate) {
                        continue;
                    }

                    $newVal = $this->isEffectiveWorkDay($user, $dateStr) ? 1.0 : 0.0;
                    $oldVal = (float) $day->day_value;

                    if ($newVal !== $oldVal) {
                        $delta = $newVal - $oldVal;
                        $day->update(['day_value' => $newVal]);
                        $changed = true;

                        if ($leaveRequest->type === LeaveType::CUTI) {
                            $year = (int) $day->leave_date->year;
                            $balance = LeaveBalance::query()
                                ->where('user_id', $user->id)
                                ->where('year', $year)
                                ->lockForUpdate()
                                ->first();

                            if ($balance === null) {
                                $this->ensureBalanceForYear($user, $year);
                                $balance = LeaveBalance::query()
                                    ->where('user_id', $user->id)
                                    ->where('year', $year)
                                    ->lockForUpdate()
                                    ->firstOrFail();
                            }

                            if ($day->status === LeaveDayStatus::PENDING) {
                                $balance->update(['pending_days' => max(0.0, (float) $balance->pending_days + $delta)]);
                            } else {
                                $balance->update(['used_days' => max(0.0, (float) $balance->used_days + $delta)]);
                            }
                        }
                    }
                }

                if ($changed) {
                    $newTotal = (float) $leaveRequest->days()
                        ->whereIn('status', [LeaveDayStatus::PENDING, LeaveDayStatus::APPROVED])
                        ->sum('day_value');

                    $updates = ['total_days' => $newTotal];
                    if ($newTotal <= 0.0) {
                        $updates['status'] = LeaveStatus::CANCELLED;
                        $leaveRequest->days()
                            ->whereIn('status', [LeaveDayStatus::PENDING, LeaveDayStatus::APPROVED])
                            ->update(['status' => LeaveDayStatus::CANCELLED]);
                    }

                    $leaveRequest->update($updates);

                    foreach ($this->detectRecalculationWarnings($leaveRequest) as $warning) {
                        $this->recalculationWarnings[] = [
                            'request_id' => (int) $leaveRequest->id,
                            'warning' => $warning,
                        ];
                        $this->audit->log(
                            actorId: null,
                            entity: 'leave_requests',
                            recordId: $leaveRequest->id,
                            action: AuditAction::UPDATE,
                            newValues: ['recalculation_warning' => $warning],
                            reason: 'Rekalkulasi otomatis hari cuti',
                        );
                    }
                }

                return $changed;
            });

            if ($didChange) {
                $changedIds[] = (int) $requestId;
            }
        }

        return $changedIds;
    }

    /**
     * @return list<string>
     */
    private function detectRecalculationWarnings(LeaveRequest $leaveRequest): array
    {
        $warnings = [];

        if ($leaveRequest->type === LeaveType::CUTI) {
            $years = $leaveRequest->days()->pluck('leave_date')
                ->map(fn ($date): int => (int) CarbonImmutable::parse((string) $date)->year)
                ->unique();

            foreach ($years as $year) {
                $balance = LeaveBalance::query()
                    ->where('user_id', $leaveRequest->user_id)
                    ->where('year', $year)
                    ->first();

                if ($balance !== null && $balance->availableBalance() < 0.0) {
                    $warnings[] = "Saldo cuti tahun {$year} menjadi negatif ({$balance->availableBalance()} hari).";
                }
            }
        }

        if ($leaveRequest->type === LeaveType::IZIN) {
            $months = $leaveRequest->days()
                ->pluck('leave_date')
                ->map(fn ($date): string => CarbonImmutable::parse((string) $date)->format('Y-m'))
                ->unique()
                ->values();

            if ($months->isNotEmpty()) {
                $perMonth = LeaveRequestDay::query()
                    ->where('user_id', $leaveRequest->user_id)
                    ->whereIn('status', [LeaveDayStatus::PENDING, LeaveDayStatus::APPROVED])
                    ->where(function ($query) use ($months): void {
                        foreach ($months as $month) {
                            $monthStart = CarbonImmutable::parse("{$month}-01")->startOfMonth()->toDateString();
                            $monthEnd = CarbonImmutable::parse("{$month}-01")->endOfMonth()->toDateString();
                            $query->orWhere(function ($query) use ($monthStart, $monthEnd): void {
                                $query->whereDate('leave_date', '>=', $monthStart)
                                    ->whereDate('leave_date', '<=', $monthEnd);
                            });
                        }
                    })
                    ->whereHas('leaveRequest', fn ($query) => $query->where('type', LeaveType::IZIN))
                    ->get(['leave_date', 'day_value'])
                    ->groupBy(fn (LeaveRequestDay $day): string => $day->leave_date->format('Y-m'));

                foreach ($perMonth as $month => $days) {
                    $total = (float) $days->sum(fn (LeaveRequestDay $day): float => (float) $day->day_value);
                    if ($total > 2.0) {
                        $warnings[] = "Akumulasi Izin bulan {$month} melampaui 2 hari ({$total} hari).";
                    }
                }
            }
        }

        return $warnings;
    }
}
