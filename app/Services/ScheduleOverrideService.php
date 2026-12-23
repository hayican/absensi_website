<?php

namespace App\Services;

use App\Enums\AuditAction;
use App\Enums\HolidayType;
use App\Enums\LeaveDayStatus;
use App\Enums\LeaveStatus;
use App\Enums\ScheduleSource;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Enums\VisitStatus;
use App\Models\AttendanceLog;
use App\Models\Holiday;
use App\Models\LeaveRequestDay;
use App\Models\SalesVisit;
use App\Models\ShiftPattern;
use App\Models\User;
use App\Models\UserShiftSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Manual schedule overrides, including "ganti hari" (swap of a worked day off for another day off).
 * Shared by HR's direct override and the approval of an employee's ganti hari request.
 */
class ScheduleOverrideService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly LeaveBalanceService $balanceService,
    ) {}

    /**
     * @param  array{work_date: string, is_day_off: bool|int|string, shift_id?: int|string|null, replacement_for_date?: string|null, notes?: string|null}  $validated
     * @param  bool  $dryRun  validate every rule but write nothing (returns null)
     */
    public function override(User $user, User $actor, array $validated, bool $dryRun = false): ?UserShiftSchedule
    {
        $timezone = $user->officeLocation->timezone ?? 'Asia/Jakarta';
        $todayLocal = CarbonImmutable::now('UTC')->setTimezone($timezone)->toDateString();
        $targetDate = (string) $validated['work_date'];
        $replacementDate = isset($validated['replacement_for_date'])
            ? (string) $validated['replacement_for_date']
            : null;
        $notes = trim((string) ($validated['notes'] ?? ''));

        if ($targetDate < $todayLocal) {
            throw ValidationException::withMessages([
                'work_date' => ['Override jadwal hanya diperbolehkan untuk tanggal >= hari ini.'],
            ]);
        }

        if (! (bool) $validated['is_day_off'] && empty($validated['shift_id'])) {
            throw ValidationException::withMessages([
                'shift_id' => ['Shift wajib dipilih saat menetapkan hari kerja.'],
            ]);
        }

        return DB::transaction(function () use ($user, $actor, $targetDate, $validated, $todayLocal, $timezone, $replacementDate, $notes, $dryRun): ?UserShiftSchedule {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($targetDate === $todayLocal && $this->hasActiveAttendanceOrVisit($user->id, $targetDate)) {
                throw ValidationException::withMessages([
                    'work_date' => ['Tidak dapat override jadwal hari ini karena karyawan sudah memiliki absensi atau kunjungan aktif.'],
                ]);
            }

            $existing = UserShiftSchedule::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', $targetDate)
                ->lockForUpdate()
                ->first();

            $origin = null;
            $rescheduledFromRow = null;
            if ($replacementDate !== null) {
                if (! (bool) $validated['is_day_off']) {
                    throw ValidationException::withMessages([
                        'replacement_for_date' => ['Ganti hari wajib menetapkan tanggal pengganti sebagai hari libur.'],
                    ]);
                }

                if (! in_array($user->role, [UserRole::EMPLOYEE], true)) {
                    throw ValidationException::withMessages([
                        'replacement_for_date' => ['Ganti hari hanya berlaku untuk karyawan.'],
                    ]);
                }

                if ($replacementDate >= $targetDate || $replacementDate > $todayLocal) {
                    throw ValidationException::withMessages([
                        'replacement_for_date' => ['Tanggal asal ganti hari harus sebelum tanggal pengganti dan tidak melewati hari ini.'],
                    ]);
                }

                $existingOriginRow = UserShiftSchedule::query()
                    ->where('user_id', $user->id)
                    ->whereDate('compensation_source_date', $replacementDate)
                    ->lockForUpdate()
                    ->first();

                $deadline25 = $this->gantiHariDeadline($replacementDate, $timezone);
                if ($existingOriginRow !== null && $existingOriginRow->reschedule_deadline !== null) {
                    $deadline25 = $existingOriginRow->reschedule_deadline->toDateString();
                } elseif ($existing !== null && $existing->reschedule_deadline !== null
                    && $existing->compensation_source_date?->toDateString() === $replacementDate) {
                    $deadline25 = $existing->reschedule_deadline->toDateString();
                }
                if ($targetDate > $deadline25 || $todayLocal > $deadline25) {
                    throw ValidationException::withMessages([
                        'replacement_for_date' => ["Hak ganti hari untuk tanggal {$replacementDate} melewati batas tanggal 25 ({$deadline25})."],
                    ]);
                }

                $isCollectiveLeave = Holiday::query()
                    ->whereDate('holiday_date', $replacementDate)
                    ->where('holiday_type', HolidayType::COLLECTIVE_LEAVE)
                    ->where(fn ($query) => $query->whereNull('location_id')->orWhere('location_id', $user->office_location_id))
                    ->exists();
                if ($isCollectiveLeave) {
                    throw ValidationException::withMessages([
                        'replacement_for_date' => ['Tanggal cuti bersama tidak dapat dijadikan asal ganti hari.'],
                    ]);
                }

                $leaveOnTarget = LeaveRequestDay::query()
                    ->where('user_id', $user->id)
                    ->whereDate('leave_date', $targetDate)
                    ->whereHas('leaveRequest', fn ($query) => $query->whereIn('status', [LeaveStatus::PENDING, LeaveStatus::APPROVED]))
                    ->exists();

                if ($leaveOnTarget) {
                    throw ValidationException::withMessages([
                        'work_date' => ['Tanggal pengganti bertabrakan dengan pengajuan cuti/izin yang masih menunggu atau disetujui.'],
                    ]);
                }

                if (! $this->balanceService->isEffectiveWorkDay($user, $targetDate)) {
                    throw ValidationException::withMessages([
                        'work_date' => ['Tanggal pengganti harus hari kerja efektif saat ini.'],
                    ]);
                }

                if ($notes === '') {
                    throw ValidationException::withMessages([
                        'notes' => ['Catatan/alasan ganti hari wajib diisi.'],
                    ]);
                }

                if ($existingOriginRow !== null && ($existing === null || $existingOriginRow->id !== $existing->id)) {
                    if ($existingOriginRow->needs_reschedule) {
                        $rescheduledFromRow = $existingOriginRow;
                    } else {
                        throw ValidationException::withMessages([
                            'replacement_for_date' => ['Tanggal asal tersebut sudah pernah ditukar menjadi ganti hari.'],
                        ]);
                    }
                }

                $origin = AttendanceLog::query()
                    ->where('user_id', $user->id)
                    ->whereDate('work_date', $replacementDate)
                    ->where('clock_in_status', VerificationStatus::APPROVED)
                    ->where('clock_out_status', VerificationStatus::APPROVED)
                    ->whereNotNull('clock_out_at')
                    ->where('is_active_attempt', 1)
                    ->get()
                    ->first(fn (AttendanceLog $log): bool => in_array('OFF_DAY_ATTENDANCE', $log->clock_in_anomaly_flags ?? [], true));
                if ($origin === null) {
                    throw ValidationException::withMessages([
                        'replacement_for_date' => ['Tanggal asal tidak memiliki kehadiran libur 2 fase yang sah dan berstatus APPROVED.'],
                    ]);
                }
            }

            if ($dryRun) {
                return null;
            }
            // Atomically release the affected ganti hari row before writing the new date so the unique origin constraint holds.
            if ($rescheduledFromRow !== null) {
                $this->releaseRescheduledRow($rescheduledFromRow, $user, $actor, $timezone);
            }
            // Validation may have materialised the pattern row for this date; reuse it instead of inserting a duplicate.
            $existing ??= UserShiftSchedule::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', $targetDate)
                ->lockForUpdate()
                ->first();

            $snapshotKeys = ['shift_id', 'is_day_off', 'source', 'notes', 'compensation_source_type', 'compensation_source_id', 'compensation_source_date'];
            $old = $existing?->only($snapshotKeys);

            $attributes = [
                'shift_id' => (bool) $validated['is_day_off'] ? null : ($validated['shift_id'] ?? null),
                'is_day_off' => (bool) $validated['is_day_off'],
                'source' => ScheduleSource::MANUAL_OVERRIDE,
                'notes' => $notes !== '' ? $notes : null,
                'compensation_source_type' => $replacementDate !== null ? 'ATTENDANCE_LOG' : null,
                'compensation_source_id' => $origin?->id,
                'compensation_source_date' => $replacementDate,
                'needs_reschedule' => false,
                'reschedule_deadline' => null,
                'created_by' => $actor->id,
            ];

            if ($existing !== null) {
                $existing->update($attributes);
                $saved = $existing->refresh();
            } else {
                $saved = UserShiftSchedule::query()->create(array_merge(
                    ['user_id' => $user->id, 'work_date' => $targetDate],
                    $attributes
                ));
            }

            $this->balanceService->recalculateLeaveRequestDays($targetDate, $user->id);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'user_shift_schedules',
                recordId: $saved->id,
                action: $existing !== null ? AuditAction::UPDATE : AuditAction::CREATE,
                oldValues: $old,
                newValues: $saved->only($snapshotKeys),
            );

            return $saved;
        });
    }

    private function releaseRescheduledRow(UserShiftSchedule $row, User $user, User $actor, string $timezone): void
    {
        $snapshotKeys = ['shift_id', 'is_day_off', 'source', 'notes', 'compensation_source_type', 'compensation_source_id', 'compensation_source_date', 'needs_reschedule', 'reschedule_deadline'];
        $old = $row->only($snapshotKeys);
        $recordId = $row->id;
        $oldDate = $row->work_date->toDateString();

        $pattern = $user->default_shift_pattern_id !== null
            ? ShiftPattern::query()->find($user->default_shift_pattern_id)
            : null;

        if ($pattern !== null) {
            $patternShiftId = $pattern->shiftIdForIsoDay(CarbonImmutable::parse($oldDate, $timezone)->dayOfWeekIso);
            $row->update([
                'shift_id' => $patternShiftId,
                'is_day_off' => $patternShiftId === null,
                'source' => ScheduleSource::PATTERN,
                'compensation_source_type' => null,
                'compensation_source_id' => null,
                'compensation_source_date' => null,
                'notes' => null,
                'needs_reschedule' => false,
                'reschedule_deadline' => null,
                'created_by' => null,
            ]);
            $newValues = $row->refresh()->only($snapshotKeys);
        } else {
            $row->delete();
            $newValues = null;
        }

        $this->balanceService->recalculateLeaveRequestDays($oldDate, $user->id);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'user_shift_schedules',
            recordId: $recordId,
            action: AuditAction::UPDATE,
            oldValues: $old,
            newValues: $newValues,
            reason: 'Pelepasan otomatis ganti hari terdampak saat dijadwal ulang',
        );
    }

    /**
     * Worked days off the employee can still swap: approved 2-phase off-day attendance, not yet used,
     * not collective leave, and still within the 25th-of-month deadline.
     *
     * @return list<array{source_date: string, deadline_date: string}>
     */
    public function eligibleOrigins(User $user): array
    {
        $timezone = $user->officeLocation->timezone ?? 'Asia/Jakarta';
        $todayLocal = CarbonImmutable::now('UTC')->setTimezone($timezone);
        $windowStart = $todayLocal->subDays(35)->toDateString();

        $collective = Holiday::query()
            ->where('holiday_type', HolidayType::COLLECTIVE_LEAVE)
            ->where(fn ($query) => $query->whereNull('location_id')->orWhere('location_id', $user->office_location_id))
            ->whereDate('holiday_date', '>=', $windowStart)
            ->get(['holiday_date'])
            ->map(fn (Holiday $h): string => $h->holiday_date->toDateString())
            ->all();

        $used = UserShiftSchedule::query()
            ->where('user_id', $user->id)
            ->whereNotNull('compensation_source_date')
            ->get(['compensation_source_date'])
            ->map(fn (UserShiftSchedule $s): string => (string) $s->compensation_source_date?->toDateString())
            ->all();

        $pending = $user->gantiHariRequests()
            ->where('status', 'PENDING')
            ->get(['source_date'])
            ->map(fn ($r): string => $r->source_date->toDateString())
            ->all();

        $origins = [];
        $logs = AttendanceLog::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', '>=', $windowStart)
            ->where('clock_in_status', VerificationStatus::APPROVED)
            ->where('clock_out_status', VerificationStatus::APPROVED)
            ->whereNotNull('clock_out_at')
            ->where('is_active_attempt', 1)
            ->orderByDesc('work_date')
            ->get(['work_date', 'clock_in_anomaly_flags']);

        foreach ($logs as $log) {
            $date = $log->work_date->toDateString();
            $deadline = $this->gantiHariDeadline($date, $timezone);
            if (! in_array('OFF_DAY_ATTENDANCE', $log->clock_in_anomaly_flags ?? [], true)
                || in_array($date, [...$collective, ...$used, ...$pending], true)
                || $date > $todayLocal->toDateString()
                || $deadline < $todayLocal->toDateString()) {
                continue;
            }

            $origins[$date] = ['source_date' => $date, 'deadline_date' => $deadline];
        }

        return array_values($origins);
    }

    /**
     * Dates between tomorrow and the latest eligible deadline that are effective
     * work days and free from pending/approved leave or pending ganti hari requests.
     *
     * @param  list<array{source_date: string, deadline_date: string}>  $origins
     * @return list<string>
     */
    public function eligibleTargetDates(User $user, array $origins): array
    {
        if ($origins === []) {
            return [];
        }

        $user->loadMissing('officeLocation');
        $timezone = $user->officeLocation->timezone ?? 'Asia/Jakarta';
        $tomorrow = CarbonImmutable::now('UTC')->setTimezone($timezone)->startOfDay()->addDay();
        $maxDeadlineStr = max(array_column($origins, 'deadline_date'));
        $maxDeadline = CarbonImmutable::parse($maxDeadlineStr, $timezone)->startOfDay();

        if ($tomorrow->greaterThan($maxDeadline)) {
            return [];
        }

        $startStr = $tomorrow->toDateString();
        $endStr = $maxDeadline->toDateString();

        $holidaysByDate = Holiday::query()
            ->whereDate('holiday_date', '>=', $startStr)
            ->whereDate('holiday_date', '<=', $endStr)
            ->get(['holiday_date', 'location_id'])
            ->groupBy(fn (Holiday $holiday): string => $holiday->holiday_date->toDateString());

        $schedulesByKey = UserShiftSchedule::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', '>=', $startStr)
            ->whereDate('work_date', '<=', $endStr)
            ->get(['user_id', 'work_date', 'shift_id', 'is_day_off', 'source'])
            ->keyBy(fn (UserShiftSchedule $row): string => $row->user_id.'|'.$row->work_date->toDateString());

        $blockedLeaveDates = LeaveRequestDay::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [LeaveDayStatus::PENDING, LeaveDayStatus::APPROVED])
            ->whereDate('leave_date', '>=', $startStr)
            ->whereDate('leave_date', '<=', $endStr)
            ->get(['leave_date'])
            ->map(fn (LeaveRequestDay $day): string => $day->leave_date->toDateString())
            ->all();

        $blockedPendingTargets = $user->gantiHariRequests()
            ->where('status', 'PENDING')
            ->whereDate('target_date', '>=', $startStr)
            ->whereDate('target_date', '<=', $endStr)
            ->get(['target_date'])
            ->map(fn ($req): string => $req->target_date->toDateString())
            ->all();

        $blocked = array_flip([...$blockedLeaveDates, ...$blockedPendingTargets]);
        $dates = [];

        for ($day = $tomorrow; $day->lessThanOrEqualTo($maxDeadline); $day = $day->addDay()) {
            $dateStr = $day->toDateString();
            if (isset($blocked[$dateStr])) {
                continue;
            }

            $isHoliday = ($holidaysByDate->get($dateStr) ?? collect())->contains(
                fn (Holiday $holiday): bool => $holiday->location_id === null
                    || $holiday->location_id === $user->office_location_id
            );
            $daySchedule = $schedulesByKey->get($user->id.'|'.$dateStr);

            if ($this->balanceService->isEffectiveWorkDayFrom($user, $dateStr, $isHoliday, $daySchedule)) {
                $dates[] = $dateStr;
            }
        }

        return $dates;
    }

    public function hasActiveAttendanceOrVisit(int $userId, string $date): bool
    {
        $hasActiveAttendance = AttendanceLog::query()
            ->where('user_id', $userId)
            ->whereDate('work_date', $date)
            ->where('is_active_attempt', 1)
            ->exists();

        if ($hasActiveAttendance) {
            return true;
        }

        return SalesVisit::query()
            ->where('user_id', $userId)
            ->whereDate('visit_date', $date)
            ->where('visit_status', '!=', VisitStatus::CANCELLED)
            ->where('verification_status', '!=', VerificationStatus::REJECTED)
            ->exists();
    }

    /**
     * Effective 25th-of-month deadline: the one-time extension when present,
     * otherwise the original deadline derived from the compensation source date.
     */
    public function effectiveDeadline(UserShiftSchedule $schedule, string $timezone): string
    {
        if ($schedule->reschedule_deadline !== null) {
            return $schedule->reschedule_deadline->toDateString();
        }

        $sourceDate = $schedule->compensation_source_date?->toDateString() ?? $schedule->work_date->toDateString();

        return $this->gantiHariDeadline($sourceDate, $timezone);
    }

    public function nextDeadline(string $deadlineDate, string $timezone): string
    {
        return CarbonImmutable::parse($deadlineDate, $timezone)->addMonthNoOverflow()->setDay(25)->toDateString();
    }

    /**
     * One-time extension is available only while the ganti hari still needs
     * rescheduling, was never extended, today has not passed the original 25th
     * deadline, and no effective work day remains between today and the deadline.
     *
     * @param  Collection<string, Collection<int, Holiday>>|null  $holidaysByDate
     * @param  Collection<string, UserShiftSchedule>|null  $schedulesByKey
     */
    public function canExtendDeadline(
        User $user,
        UserShiftSchedule $schedule,
        ?Collection $holidaysByDate = null,
        ?Collection $schedulesByKey = null,
    ): bool {
        if (! $schedule->needs_reschedule || $schedule->reschedule_deadline !== null
            || $schedule->compensation_source_date === null) {
            return false;
        }

        $timezone = $user->officeLocation->timezone ?? 'Asia/Jakarta';
        $today = CarbonImmutable::now('UTC')->setTimezone($timezone)->startOfDay();
        $deadline = CarbonImmutable::parse(
            $this->gantiHariDeadline($schedule->compensation_source_date->toDateString(), $timezone)
        )->startOfDay();

        if ($today->greaterThan($deadline)) {
            return false;
        }

        $startStr = $today->toDateString();
        $endStr = $deadline->toDateString();

        $holidaysByDate ??= Holiday::query()
            ->whereDate('holiday_date', '>=', $startStr)
            ->whereDate('holiday_date', '<=', $endStr)
            ->get(['holiday_date', 'location_id'])
            ->groupBy(fn (Holiday $holiday): string => $holiday->holiday_date->toDateString());

        $schedulesByKey ??= UserShiftSchedule::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', '>=', $startStr)
            ->whereDate('work_date', '<=', $endStr)
            ->get(['user_id', 'work_date', 'shift_id', 'is_day_off', 'source'])
            ->keyBy(fn (UserShiftSchedule $row): string => $row->user_id.'|'.$row->work_date->toDateString());

        for ($day = $today; $day->lessThanOrEqualTo($deadline); $day = $day->addDay()) {
            $dateStr = $day->toDateString();
            $isHoliday = ($holidaysByDate->get($dateStr) ?? collect())->contains(
                fn (Holiday $holiday): bool => $holiday->location_id === null
                    || $holiday->location_id === $user->office_location_id
            );
            $daySchedule = $schedulesByKey->get($user->id.'|'.$dateStr);

            if ($this->balanceService->isEffectiveWorkDayFrom($user, $dateStr, $isHoliday, $daySchedule)) {
                return false;
            }
        }

        return true;
    }

    public function gantiHariDeadline(string $sourceDate, string $timezone): string
    {
        $date = CarbonImmutable::parse($sourceDate, $timezone);

        return $date->day <= 24
            ? $date->setDay(25)->toDateString()
            : $date->addMonthNoOverflow()->setDay(25)->toDateString();
    }
}
