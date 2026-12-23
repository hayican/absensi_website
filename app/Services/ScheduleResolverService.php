<?php

namespace App\Services;

use App\Enums\LeaveDayStatus;
use App\Enums\LeaveType;
use App\Enums\ScheduleSource;
use App\Models\Holiday;
use App\Models\LeaveRequestDay;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserShiftSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;

class ScheduleResolverService
{
    public function findSchedule(User $user, string $workDate): ?UserShiftSchedule
    {
        return UserShiftSchedule::query()
            ->with('shift')
            ->where('user_id', $user->id)
            ->whereDate('work_date', $workDate)
            ->first();
    }

    public function resolveOrCreateSchedule(User $user, string $workDate): ?UserShiftSchedule
    {
        $existing = $this->findSchedule($user, $workDate);

        if ($existing !== null) {
            return $existing;
        }

        if ($user->default_shift_pattern_id === null) {
            return null;
        }

        $pattern = $user->defaultShiftPattern;
        if ($pattern === null) {
            return null;
        }

        $shiftId = $pattern->shiftIdForIsoDay(CarbonImmutable::parse($workDate)->dayOfWeekIso);

        try {
            $created = UserShiftSchedule::query()->create([
                'user_id' => $user->id,
                'work_date' => $workDate,
                'shift_id' => $shiftId,
                'is_day_off' => $shiftId === null,
                'source' => ScheduleSource::PATTERN,
                'created_by' => null,
            ]);

            return $created->load('shift');
        } catch (QueryException $e) {
            if ((string) $e->getCode() !== '23000') {
                throw $e;
            }

            return UserShiftSchedule::query()
                ->with('shift')
                ->where('user_id', $user->id)
                ->whereDate('work_date', $workDate)
                ->first();
        }
    }

    public function isHoliday(string $workDate, int $locationId): bool
    {
        return Holiday::query()
            ->whereDate('holiday_date', $workDate)
            ->where(function ($query) use ($locationId): void {
                $query->whereNull('location_id')
                    ->orWhere('location_id', $locationId);
            })
            ->exists();
    }

    public function hasApprovedTimeOff(int $userId, string $workDate): bool
    {
        return LeaveRequestDay::query()
            ->where('user_id', $userId)
            ->whereDate('leave_date', $workDate)
            ->where('status', LeaveDayStatus::APPROVED)
            ->whereHas('leaveRequest', function ($query): void {
                $query->whereIn('type', [
                    LeaveType::CUTI,
                    LeaveType::IZIN,
                    LeaveType::SAKIT,
                ]);
            })
            ->exists();
    }

    public function effectiveStartTime(string $workDate, string $timezone, ?Shift $shift): ?CarbonImmutable
    {
        return $shift !== null
            ? CarbonImmutable::parse("{$workDate} {$shift->start_time}", $timezone)
            : null;
    }

    public function effectiveEndTime(string $workDate, string $timezone, ?Shift $shift): ?CarbonImmutable
    {
        if ($shift === null) {
            return null;
        }

        $shiftEnd = CarbonImmutable::parse("{$workDate} {$shift->end_time}", $timezone);
        $endOfDay = CarbonImmutable::parse("{$workDate} 23:59:59", $timezone);

        return $shiftEnd->greaterThan($endOfDay) ? $endOfDay : $shiftEnd;
    }
}
