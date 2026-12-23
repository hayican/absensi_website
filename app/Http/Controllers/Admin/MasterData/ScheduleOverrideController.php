<?php

namespace App\Http\Controllers\Admin\MasterData;

use App\Enums\AuditAction;
use App\Enums\ScheduleSource;
use App\Http\Controllers\Controller;
use App\Models\GantiHariRequest;
use App\Models\ShiftPattern;
use App\Models\User;
use App\Models\UserShiftSchedule;
use App\Notifications\StatusChangedNotification;
use App\Services\AuditLogger;
use App\Services\LeaveBalanceService;
use App\Services\ScheduleOverrideService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ScheduleOverrideController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly LeaveBalanceService $balanceService,
        private readonly ScheduleOverrideService $overrides,
    ) {}

    public function overrideSchedule(Request $request, User $user): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($user->id === $actor->id) {
            abort(403, 'Dilarang mengubah jadwal milik sendiri.');
        }

        $validated = $request->validate([
            'work_date' => ['required', 'date'],
            'shift_id' => ['nullable', 'integer', Rule::exists('shifts', 'id')->where('is_active', true)],
            'is_day_off' => ['required', 'boolean'],
            'replacement_for_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        return response()->json(['schedule' => $this->overrides->override($user, $actor, $validated)]);
    }

    public function cancelScheduleOverride(Request $request, User $user): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($user->id === $actor->id) {
            abort(403, 'Dilarang membatalkan jadwal milik sendiri.');
        }

        $validated = $request->validate([
            'work_date' => ['required', 'date'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $timezone = $user->officeLocation->timezone ?? 'Asia/Jakarta';
        $todayLocal = CarbonImmutable::now('UTC')->setTimezone($timezone)->toDateString();
        $targetDate = (string) $validated['work_date'];
        $reason = trim((string) ($validated['reason'] ?? ''));

        if ($targetDate < $todayLocal) {
            throw ValidationException::withMessages([
                'work_date' => ['Pembatalan override hanya diperbolehkan untuk tanggal >= hari ini.'],
            ]);
        }

        $cancelledSourceDate = DB::transaction(function () use ($user, $actor, $targetDate, $timezone, $reason): ?string {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($this->overrides->hasActiveAttendanceOrVisit($user->id, $targetDate)) {
                throw ValidationException::withMessages([
                    'work_date' => ['Tidak dapat membatalkan jadwal karena karyawan sudah memiliki absensi atau kunjungan aktif pada tanggal tersebut.'],
                ]);
            }

            $existing = UserShiftSchedule::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', $targetDate)
                ->where('source', ScheduleSource::MANUAL_OVERRIDE)
                ->lockForUpdate()
                ->first();
            if ($existing === null) {
                throw ValidationException::withMessages([
                    'work_date' => ['Jadwal override manual pada tanggal tersebut tidak ditemukan.'],
                ]);
            }

            $snapshotKeys = ['shift_id', 'is_day_off', 'source', 'notes', 'compensation_source_type', 'compensation_source_id', 'compensation_source_date'];
            $old = $existing->only($snapshotKeys);
            $recordId = $existing->id;
            $sourceDate = $existing->compensation_source_date?->toDateString();

            if ($sourceDate !== null) {
                // Keep the employee's request in step with the cancelled schedule so the source date is eligible again.
                GantiHariRequest::query()
                    ->where('user_id', $user->id)
                    ->whereDate('source_date', $sourceDate)
                    ->whereDate('target_date', $targetDate)
                    ->where('status', 'APPROVED')
                    ->lockForUpdate()
                    ->update(['status' => 'CANCELLED']);
            }

            $pattern = $user->default_shift_pattern_id !== null
                ? ShiftPattern::query()->find($user->default_shift_pattern_id)
                : null;

            if ($pattern !== null) {
                $patternShiftId = $pattern->shiftIdForIsoDay(CarbonImmutable::parse($targetDate, $timezone)->dayOfWeekIso);

                $existing->update([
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
                $newValues = $existing->refresh()->only($snapshotKeys);
            } else {
                $existing->delete();
                $newValues = null;
            }

            $this->balanceService->recalculateLeaveRequestDays($targetDate, $user->id);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'user_shift_schedules',
                recordId: $recordId,
                action: AuditAction::UPDATE,
                oldValues: $old,
                newValues: $newValues,
                reason: $reason !== '' ? $reason : 'Pembatalan override / ganti hari jadwal',
            );

            return $sourceDate;
        });

        if ($cancelledSourceDate !== null) {
            $user->notify(new StatusChangedNotification(
                title: 'Jadwal Ganti Hari Dibatalkan',
                message: "HR membatalkan jadwal Ganti Hari tanggal {$targetDate}. Tanggal asal {$cancelledSourceDate} dapat dijadwalkan ulang bila masih berlaku.",
                url: route('leave.index', absolute: false),
            ));
        }

        return response()->json(['cancelled' => true]);
    }

    /**
     * One-time extension of the 25th-of-month ganti hari deadline by one month,
     * only while no effective work day remains before that original deadline.
     */
    public function extendDeadline(Request $request, User $user): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($user->id === $actor->id) {
            abort(403, 'Dilarang memperpanjang jadwal milik sendiri.');
        }

        $validated = $request->validate([
            'work_date' => ['required', 'date'],
        ]);

        $timezone = $user->officeLocation->timezone ?? 'Asia/Jakarta';
        $targetDate = (string) $validated['work_date'];

        $newDeadline = DB::transaction(function () use ($user, $actor, $targetDate, $timezone): string {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $schedule = UserShiftSchedule::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', $targetDate)
                ->whereNotNull('compensation_source_date')
                ->lockForUpdate()
                ->first();

            if ($schedule === null) {
                throw ValidationException::withMessages([
                    'work_date' => ['Baris ganti hari pada tanggal tersebut tidak ditemukan.'],
                ]);
            }

            if (! $schedule->needs_reschedule) {
                throw ValidationException::withMessages([
                    'work_date' => ['Ganti hari ini tidak membutuhkan penjadwalan ulang.'],
                ]);
            }

            if ($schedule->reschedule_deadline !== null) {
                throw ValidationException::withMessages([
                    'work_date' => ['Perpanjangan batas ganti hari sudah pernah dilakukan.'],
                ]);
            }

            if (! $this->overrides->canExtendDeadline($user, $schedule)) {
                throw ValidationException::withMessages([
                    'work_date' => ['Masih terdapat hari kerja efektif sebelum batas tanggal 25; jadwal ulang dapat dilakukan tanpa perpanjangan.'],
                ]);
            }

            $originalDeadline = $this->overrides->gantiHariDeadline(
                $schedule->compensation_source_date->toDateString(),
                $timezone
            );
            $newDeadline = $this->overrides->nextDeadline($originalDeadline, $timezone);

            $schedule->update(['reschedule_deadline' => $newDeadline]);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'user_shift_schedules',
                recordId: $schedule->id,
                action: AuditAction::UPDATE,
                oldValues: ['reschedule_deadline' => null],
                newValues: ['reschedule_deadline' => $newDeadline],
                reason: 'Perpanjangan batas ganti hari',
            );

            return $newDeadline;
        });

        return response()->json([
            'reschedule_deadline' => $newDeadline,
            'effective_deadline' => $newDeadline,
        ]);
    }
}
