<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AuditAction;
use App\Enums\LeaveDayStatus;
use App\Enums\LeaveStatus;
use App\Enums\LeaveType;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Http\Controllers\Controller;
use App\Models\AttendanceLog;
use App\Models\AttendanceRequest;
use App\Models\GantiHariRequest;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestDay;
use App\Models\SalesVisit;
use App\Models\User;
use App\Notifications\StatusChangedNotification;
use App\Services\AuditLogger;
use App\Services\ImageEvidenceService;
use App\Services\LeaveBalanceService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class LeaveApprovalController extends Controller
{
    public function __construct(
        private readonly LeaveBalanceService $balanceService,
        private readonly AuditLogger $audit,
        private readonly ImageEvidenceService $imageEvidence,
    ) {}

    public function index(Request $request): Response
    {
        $with = ['user:id,nik,name,role,office_location_id', 'user.officeLocation:id,name,timezone', 'days', 'reviewer:id,name'];

        $pendingItems = LeaveRequest::query()
            ->with($with)
            ->where('status', LeaveStatus::PENDING)
            ->latest('id')
            ->get();

        $historyItems = LeaveRequest::query()
            ->with($with)
            ->whereIn('status', [LeaveStatus::APPROVED, LeaveStatus::PARTIALLY_CANCELLED])
            ->latest('id')
            ->limit(100)
            ->get();

        $items = $pendingItems->concat($historyItems)->unique('id')->values();

        $hrContext = $this->hrConflictContext($items);
        $rejectedByUserDate = $this->rejectedAttendanceLookup($items);
        $monthlyLimitContext = $this->monthlyLimitContext($items);

        /** @var User $actor */
        $actor = $request->user();
        $timezone = $actor->officeLocation->timezone;

        $requests = $items->map(function (LeaveRequest $item) use ($hrContext, $rejectedByUserDate, $monthlyLimitContext, $timezone): array {
            $arr = $item->toArray();
            $arr['submitted_date'] = $item->created_at?->setTimezone($timezone)->toDateString();
            $paths = (array) ($item->attachment_paths ?? []);
            if ($paths === [] && $item->attachment_path !== null) {
                $paths = [$item->attachment_path];
            }
            $arr['attachment_url'] = $paths !== [] ? $this->imageEvidence->signedUrl($paths[0]) : null;
            $arr['attachment_urls'] = array_map(fn (string $path): string => $this->imageEvidence->signedUrl($path), $paths);
            $arr['hr_conflict_warning'] = $item->user->role === UserRole::HR_ADMIN
                && in_array($item->type, [LeaveType::CUTI, LeaveType::IZIN], true)
                && $this->hasHrConflict($item, $hrContext);
            $arr['monthly_limit_warning'] = $this->checkExceedsMonthlyLimit($item, $monthlyLimitContext);

            $timezone = $item->user->officeLocation->timezone ?? 'Asia/Jakarta';
            $createdLocal = $item->created_at?->setTimezone($timezone)->toDateString()
                ?? CarbonImmutable::now('UTC')->setTimezone($timezone)->toDateString();
            $backdatedDays = $item->days
                ->filter(fn (LeaveRequestDay $day): bool => $day->leave_date->toDateString() < $createdLocal
                    && (float) $day->day_value > 0.0
                    && in_array($day->status, [LeaveDayStatus::PENDING, LeaveDayStatus::APPROVED], true));

            $isBackdate = $item->status === LeaveStatus::PENDING
                && in_array($item->type, [LeaveType::SAKIT, LeaveType::IZIN], true)
                && $backdatedDays->isNotEmpty();

            $arr['is_backdate'] = $isBackdate;
            $arr['backdate_label'] = $isBackdate && $item->type === LeaveType::SAKIT
                ? 'Sakit (Susulan)'
                : ($isBackdate && $item->type === LeaveType::IZIN ? 'Izin (Susulan)' : null);
            $arr['backdate_day_status'] = $isBackdate ? 'ALPA' : null;

            $rejectedDates = $backdatedDays
                ->map(fn (LeaveRequestDay $day): string => $day->leave_date->toDateString())
                ->filter(fn (string $date): bool => isset($rejectedByUserDate[$item->user_id.'|'.$date]))
                ->values()
                ->all();
            $arr['rejected_attendance_dates'] = $rejectedDates;
            $arr['rejected_attendance_warning'] = $item->type === LeaveType::SAKIT && $rejectedDates !== [];

            return $arr;
        });

        $attendancePending = AttendanceRequest::query()
            ->with(['user:id,nik,name,office_location_id', 'user.officeLocation:id,name', 'reviewer:id,name'])
            ->where('status', 'PENDING')
            ->latest('id')
            ->get();

        $attendanceHistory = AttendanceRequest::query()
            ->with(['user:id,nik,name,office_location_id', 'user.officeLocation:id,name', 'reviewer:id,name'])
            ->whereIn('status', ['APPROVED', 'REJECTED', 'CANCELLED'])
            ->latest('id')
            ->limit(100)
            ->get();

        $attendanceRequests = $attendancePending->concat($attendanceHistory)->unique('id')->values()
            ->map(function (AttendanceRequest $item) use ($timezone): array {
                $paths = (array) ($item->attachment_paths ?? []);
                if ($paths === [] && $item->attachment_path !== null) {
                    $paths = [$item->attachment_path];
                }

                return [
                    ...$item->toArray(),
                    'submitted_date' => $item->created_at?->setTimezone($timezone)->toDateString(),
                    'attachment_url' => $paths !== [] ? $this->imageEvidence->signedUrl($paths[0]) : null,
                    'attachment_urls' => array_map(fn (string $path): string => $this->imageEvidence->signedUrl($path), $paths),
                ];
            });

        return Inertia::render('admin/Leaves', [
            'requests' => $requests,
            'attendanceRequests' => $attendanceRequests,
            'gantiHariRequests' => GantiHariRequest::query()
                ->with(['user:id,nik,name,office_location_id', 'user.officeLocation:id,name', 'reviewer:id,name'])
                ->orderByRaw("CASE status WHEN 'PENDING' THEN 0 ELSE 1 END")
                ->latest('id')
                ->limit(60)
                ->get()
                ->map(fn (GantiHariRequest $item): array => [
                    'id' => $item->id,
                    'user_id' => $item->user_id,
                    'user' => [
                        'id' => $item->user->id,
                        'nik' => $item->user->nik,
                        'name' => $item->user->name,
                        'office_location' => $item->user->officeLocation ? ['name' => $item->user->officeLocation->name] : null,
                    ],
                    'source_date' => $item->source_date->toDateString(),
                    'target_date' => $item->target_date->toDateString(),
                    'reason' => $item->reason,
                    'status' => $item->status,
                    'reject_reason' => $item->reject_reason,
                    'reviewer' => $item->reviewer ? ['name' => $item->reviewer->name] : null,
                    'reviewed_at' => $item->reviewed_at?->toIso8601String(),
                    'created_at' => $item->created_at?->toIso8601String(),
                    'submitted_date' => $item->created_at?->setTimezone($timezone)->toDateString(),
                ])->all(),
            'todayDate' => CarbonImmutable::now('UTC')->setTimezone($timezone)->toDateString(),
        ]);
    }

    public function approve(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($leaveRequest->user_id === $actor->id) {
            abort(403, 'Dilarang menyetujui pengajuan milik sendiri.');
        }

        $overrideConfirmed = (bool) $request->boolean('override_monthly_limit');

        $requiresOverride = DB::transaction(function () use ($leaveRequest, $actor, $overrideConfirmed): bool {
            $locked = LeaveRequest::query()
                ->with('user')
                ->whereKey($leaveRequest->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== LeaveStatus::PENDING) {
                throw ValidationException::withMessages([
                    'leave' => ['Pengajuan ini sudah diproses.'],
                ]);
            }

            $exceedsLimit = $this->checkExceedsMonthlyLimit($locked);

            if ($exceedsLimit && ! $overrideConfirmed) {
                return true;
            }

            $pendingDays = $locked->days()
                ->where('status', LeaveDayStatus::PENDING)
                ->lockForUpdate()
                ->get();

            if ($locked->type === LeaveType::CUTI) {
                $leaveUser = $locked->user;
                foreach ($pendingDays->groupBy(fn (LeaveRequestDay $d): int => (int) $d->leave_date->year) as $year => $days) {
                    $sum = (float) $days->sum(fn (LeaveRequestDay $d): float => (float) $d->day_value);
                    if ($sum > 0.0) {
                        $this->balanceService->ensureBalanceForYear($leaveUser, (int) $year);
                        $bal = LeaveBalance::query()
                            ->where('user_id', $leaveUser->id)
                            ->where('year', (int) $year)
                            ->lockForUpdate()
                            ->firstOrFail();
                        $bal->update([
                            'pending_days' => max(0.0, (float) $bal->pending_days - $sum),
                            'used_days' => (float) $bal->used_days + $sum,
                        ]);
                    }
                }
            }

            $locked->days()
                ->where('status', LeaveDayStatus::PENDING)
                ->update(['status' => LeaveDayStatus::APPROVED]);

            $hasCancelledDays = $locked->days()
                ->where('status', LeaveDayStatus::CANCELLED)
                ->exists();
            $actualStatus = $hasCancelledDays ? LeaveStatus::PARTIALLY_CANCELLED : LeaveStatus::APPROVED;

            $locked->update([
                'status' => $actualStatus,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now('UTC'),
            ]);

            if ($exceedsLimit) {
                $this->audit->log(
                    actorId: $actor->id,
                    entity: 'leave_requests',
                    recordId: $locked->id,
                    action: AuditAction::OVERRIDE_LIMIT,
                    oldValues: ['status' => LeaveStatus::PENDING->value],
                    newValues: ['status' => $actualStatus->value],
                    reason: 'Override batas cuti 2 hari/bulan oleh HR',
                );
            }

            return false;
        });

        if ($requiresOverride) {
            return response()->json([
                'requires_override_confirmation' => true,
                'message' => 'Cuti 2 hari/bulan sudah terpakai. Tetap setujui pengajuan ini?',
            ], 409);
        }

        $recipient = $leaveRequest->user;
        $recipient->notify(new StatusChangedNotification(
            title: 'Pengajuan disetujui',
            message: 'Pengajuan '.$leaveRequest->type->value.' Anda telah disetujui HR.',
            url: $recipient->role === UserRole::HR_ADMIN
                ? route('admin.pengajuan-saya', absolute: false)
                : route('leave.index', absolute: false),
        ));

        return response()->json(['leave_request' => $leaveRequest->fresh('days')]);
    }

    public function reject(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($leaveRequest->user_id === $actor->id) {
            abort(403, 'Dilarang menolak pengajuan milik sendiri.');
        }

        $validated = $request->validate([
            'reject_reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $reason = trim((string) $validated['reject_reason']);

        DB::transaction(function () use ($leaveRequest, $actor, $reason): void {
            $locked = LeaveRequest::query()
                ->whereKey($leaveRequest->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== LeaveStatus::PENDING) {
                throw ValidationException::withMessages([
                    'leave' => ['Pengajuan ini sudah diproses.'],
                ]);
            }

            $pendingDays = $locked->days()
                ->where('status', LeaveDayStatus::PENDING)
                ->lockForUpdate()
                ->get();

            if ($locked->type === LeaveType::CUTI) {
                foreach ($pendingDays->groupBy(fn (LeaveRequestDay $d): int => (int) $d->leave_date->year) as $year => $days) {
                    $sum = (float) $days->sum(fn (LeaveRequestDay $d): float => (float) $d->day_value);
                    $bal = LeaveBalance::query()
                        ->where('user_id', $locked->user_id)
                        ->where('year', (int) $year)
                        ->lockForUpdate()
                        ->first();
                    if ($bal !== null && $sum > 0.0) {
                        $bal->update(['pending_days' => max(0.0, (float) $bal->pending_days - $sum)]);
                    }
                }
            }

            $locked->days()
                ->where('status', LeaveDayStatus::PENDING)
                ->update(['status' => LeaveDayStatus::REJECTED]);

            $locked->update([
                'status' => LeaveStatus::REJECTED,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now('UTC'),
                'reject_reason' => $reason,
            ]);

        });

        $this->audit->log(
            actorId: $actor->id,
            entity: 'leave_requests',
            recordId: $leaveRequest->id,
            action: AuditAction::REJECT_LEAVE,
            newValues: ['status' => 'REJECTED'],
            reason: $reason,
        );

        $recipient = $leaveRequest->user;
        $recipient->notify(new StatusChangedNotification(
            title: 'Pengajuan ditolak',
            message: 'Pengajuan '.$leaveRequest->type->value.' Anda ditolak: '.trim((string) $validated['reject_reason']),
            url: $recipient->role === UserRole::HR_ADMIN
                ? route('admin.pengajuan-saya', absolute: false)
                : route('leave.index', absolute: false),
        ));

        return response()->json(['leave_request' => $leaveRequest->fresh('days')]);
    }

    public function partialCancel(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($leaveRequest->user_id === $actor->id) {
            abort(403, 'Dilarang membatalkan pengajuan milik sendiri.');
        }

        $validated = $request->validate([
            'day_ids' => ['required', 'array', 'min:1'],
            'day_ids.*' => ['integer'],
            'cancel_reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        /** @var list<int> $dayIds */
        $dayIds = array_map('intval', $validated['day_ids']);
        $cancelReason = trim((string) $validated['cancel_reason']);

        DB::transaction(function () use ($leaveRequest, $actor, $dayIds, $cancelReason): void {
            $locked = LeaveRequest::query()
                ->with('user.officeLocation')
                ->whereKey($leaveRequest->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($locked->status, [LeaveStatus::APPROVED, LeaveStatus::PARTIALLY_CANCELLED], true)) {
                throw ValidationException::withMessages([
                    'leave' => ['Hanya pengajuan APPROVED/PARTIALLY_CANCELLED yang dapat dibatalkan HR.'],
                ]);
            }

            $timezone = $locked->user->officeLocation->timezone ?? 'Asia/Jakarta';
            $todayLocal = CarbonImmutable::now('UTC')->setTimezone($timezone)->toDateString();

            $days = LeaveRequestDay::query()
                ->where('leave_request_id', $locked->id)
                ->whereIn('id', $dayIds)
                ->where('status', LeaveDayStatus::APPROVED)
                ->lockForUpdate()
                ->get();

            if ($days->isEmpty()) {
                throw ValidationException::withMessages([
                    'day_ids' => ['Tidak ada tanggal APPROVED yang valid untuk dibatalkan.'],
                ]);
            }

            $returnedTotal = 0.0;
            foreach ($days as $day) {
                $dateString = $day->leave_date->toDateString();

                if ($dateString < $todayLocal) {
                    throw ValidationException::withMessages([
                        'day_ids' => ["Tanggal {$dateString} sudah lewat dan terkunci untuk integritas rekap."],
                    ]);
                }

                $day->update([
                    'status' => LeaveDayStatus::CANCELLED,
                    'cancelled_by' => $actor->id,
                    'cancelled_at' => now('UTC'),
                    'cancel_reason' => $cancelReason,
                ]);

                $val = (float) $day->day_value;
                $returnedTotal += $val;

                if ($locked->type === LeaveType::CUTI && $val > 0.0) {
                    $bal = LeaveBalance::query()
                        ->where('user_id', $locked->user_id)
                        ->where('year', (int) $day->leave_date->year)
                        ->lockForUpdate()
                        ->first();
                    if ($bal !== null) {
                        $bal->update(['used_days' => max(0.0, (float) $bal->used_days - $val)]);
                    }
                }
            }

            $remainingApproved = $locked->days()
                ->where('status', LeaveDayStatus::APPROVED)
                ->exists();

            $oldStatus = $locked->status->value;
            $newStatus = $remainingApproved ? LeaveStatus::PARTIALLY_CANCELLED : LeaveStatus::CANCELLED;

            $locked->update([
                'total_days' => max(0.0, (float) $locked->total_days - $returnedTotal),
                'status' => $newStatus,
            ]);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'leave_requests',
                recordId: $locked->id,
                action: AuditAction::CANCEL_LEAVE,
                oldValues: ['status' => $oldStatus],
                newValues: ['status' => $newStatus->value, 'cancelled_day_ids' => $days->pluck('id')->map(fn ($id): int => (int) $id)->all()],
                reason: $cancelReason,
            );
        });

        return response()->json(['leave_request' => $leaveRequest->fresh('days')]);
    }

    /**
     * Dates in the current queue that already have a REJECTED attendance/visit.
     *
     * @param  Collection<int, LeaveRequest>  $items
     * @return array<string, true>
     */
    private function rejectedAttendanceLookup(Collection $items): array
    {
        $lookup = [];
        $wanted = [];
        $todayByUser = [];

        foreach ($items as $item) {
            if (! in_array($item->type, [LeaveType::SAKIT, LeaveType::IZIN], true)) {
                continue;
            }

            $timezone = $item->user->officeLocation->timezone ?? 'Asia/Jakarta';
            $todayByUser[$item->user_id] ??= CarbonImmutable::now('UTC')->setTimezone($timezone)->toDateString();

            $item->days
                ->filter(fn (LeaveRequestDay $day): bool => $day->leave_date->toDateString() < $todayByUser[$item->user_id]
                    && (float) $day->day_value > 0.0)
                ->each(function (LeaveRequestDay $day) use (&$wanted, $item): void {
                    $wanted[$item->user_id.'|'.$day->leave_date->toDateString()] = true;
                });
        }

        if ($wanted === []) {
            return $lookup;
        }

        $userIds = $items->pluck('user_id')->unique()->values()->all();
        $dates = array_map(fn (string $key): string => explode('|', $key)[1], array_keys($wanted));
        $from = min($dates);
        $to = max($dates);

        AttendanceLog::query()
            ->whereIn('user_id', $userIds)
            ->whereDate('work_date', '>=', $from)
            ->whereDate('work_date', '<=', $to)
            ->where(fn ($query) => $query
                ->where('clock_in_status', VerificationStatus::REJECTED)
                ->orWhere('clock_out_status', VerificationStatus::REJECTED))
            ->get(['user_id', 'work_date'])
            ->each(function (AttendanceLog $log) use (&$lookup, $wanted): void {
                $key = $log->user_id.'|'.$log->work_date->toDateString();
                if (isset($wanted[$key])) {
                    $lookup[$key] = true;
                }
            });

        SalesVisit::query()
            ->whereIn('user_id', $userIds)
            ->whereDate('visit_date', '>=', $from)
            ->whereDate('visit_date', '<=', $to)
            ->where('verification_status', VerificationStatus::REJECTED)
            ->get(['user_id', 'visit_date'])
            ->each(function (SalesVisit $visit) use (&$lookup, $wanted): void {
                $key = $visit->user_id.'|'.$visit->visit_date->toDateString();
                if (isset($wanted[$key])) {
                    $lookup[$key] = true;
                }
            });

        return $lookup;
    }

    /**
     * @param  Collection<int, LeaveRequest>  $items
     * @return array<string, float>
     */
    private function monthlyLimitContext(Collection $items): array
    {
        $cutiItems = $items->filter(
            fn (LeaveRequest $item): bool => $item->type === LeaveType::CUTI && $item->days->isNotEmpty()
        );

        if ($cutiItems->isEmpty()) {
            return [];
        }

        $months = $cutiItems
            ->flatMap(fn (LeaveRequest $item): array => $item->days
                ->map(fn (LeaveRequestDay $day): string => $day->leave_date->format('Y-m'))
                ->all())
            ->unique()
            ->sort()
            ->values();

        $start = CarbonImmutable::parse($months->first().'-01')->startOfMonth()->toDateString();
        $end = CarbonImmutable::parse($months->last().'-01')->endOfMonth()->toDateString();

        return LeaveRequestDay::query()
            ->whereIn('user_id', $cutiItems->pluck('user_id')->unique()->values()->all())
            ->whereIn('status', [LeaveDayStatus::PENDING, LeaveDayStatus::APPROVED])
            ->whereDate('leave_date', '>=', $start)
            ->whereDate('leave_date', '<=', $end)
            ->whereHas('leaveRequest', fn ($query) => $query->where('type', LeaveType::CUTI))
            ->get(['user_id', 'leave_date', 'day_value'])
            ->groupBy(fn (LeaveRequestDay $day): string => $day->user_id.'|'.$day->leave_date->format('Y-m'))
            ->map(fn (Collection $days): float => (float) $days->sum(fn (LeaveRequestDay $day): float => (float) $day->day_value))
            ->all();
    }

    /**
     * Two queries for the whole page instead of two per pending HR request.
     *
     * @param  Collection<int, LeaveRequest>  $items
     * @return array{active: int, days: array<string, array<int, int>>}
     */
    private function hrConflictContext(Collection $items): array
    {
        $hrItems = $items->filter(fn (LeaveRequest $item): bool => $item->user->role === UserRole::HR_ADMIN
            && in_array($item->type, [LeaveType::CUTI, LeaveType::IZIN], true)
            && $item->days->contains(fn (LeaveRequestDay $day): bool => $this->isCountedLeaveDay($day)));

        if ($hrItems->isEmpty()) {
            return ['active' => 0, 'days' => []];
        }

        $dates = $hrItems
            ->flatMap(fn (LeaveRequest $item): array => $item->days
                ->filter(fn (LeaveRequestDay $day): bool => $this->isCountedLeaveDay($day))
                ->map(fn (LeaveRequestDay $day): string => $day->leave_date->toDateString())
                ->values()
                ->all())
            ->unique()
            ->values();

        $days = LeaveRequestDay::query()
            ->whereIn('status', [LeaveDayStatus::PENDING, LeaveDayStatus::APPROVED])
            ->where('day_value', '>', 0)
            ->whereDate('leave_date', '>=', $dates->min())
            ->whereDate('leave_date', '<=', $dates->max())
            ->whereHas('user', fn ($query) => $query->where('role', UserRole::HR_ADMIN)->where('is_active', true))
            ->get(['leave_date', 'user_id'])
            ->groupBy(fn (LeaveRequestDay $day): string => $day->leave_date->toDateString())
            ->map(fn (Collection $group): array => $group->pluck('user_id')->unique()->map(fn ($id): int => (int) $id)->values()->all())
            ->all();

        return [
            'active' => User::query()->where('role', UserRole::HR_ADMIN)->where('is_active', true)->count(),
            'days' => $days,
        ];
    }

    private function isCountedLeaveDay(LeaveRequestDay $day): bool
    {
        return in_array($day->status, [LeaveDayStatus::PENDING, LeaveDayStatus::APPROVED], true)
            && (float) $day->day_value > 0.0;
    }

    /**
     * @param  array{active: int, days: array<string, array<int, int>>}  $context
     */
    private function hasHrConflict(LeaveRequest $leaveRequest, array $context): bool
    {
        if ($context['active'] === 0) {
            return false;
        }

        foreach ($leaveRequest->days as $day) {
            if (! $this->isCountedLeaveDay($day)) {
                continue;
            }

            $date = $day->leave_date->toDateString();
            $otherHrOnDate = array_values(array_diff($context['days'][$date] ?? [], [$leaveRequest->user_id]));

            // Active HR minus the requester minus peers off on that same date must stay >= 2.
            if (($context['active'] - 1 - count($otherHrOnDate)) < 2) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, float>|null  $monthlyLimitContext
     */
    private function checkExceedsMonthlyLimit(LeaveRequest $leaveRequest, ?array $monthlyLimitContext = null): bool
    {
        if ($leaveRequest->type !== LeaveType::CUTI) {
            return false;
        }

        $months = $leaveRequest->days
            ->where('status', LeaveDayStatus::PENDING)
            ->where('day_value', '>', 0)
            ->map(fn (LeaveRequestDay $d): string => $d->leave_date->format('Y-m'))
            ->unique();

        foreach ($months as $month) {
            if ($monthlyLimitContext !== null) {
                if (($monthlyLimitContext[$leaveRequest->user_id.'|'.$month] ?? 0.0) > 2.0) {
                    return true;
                }

                continue;
            }

            $monthStart = "{$month}-01";
            $monthEnd = CarbonImmutable::parse($monthStart)->endOfMonth()->toDateString();

            $totalInMonth = (float) LeaveRequestDay::query()
                ->where('user_id', $leaveRequest->user_id)
                ->whereDate('leave_date', '>=', $monthStart)
                ->whereDate('leave_date', '<=', $monthEnd)
                ->whereIn('status', [LeaveDayStatus::PENDING, LeaveDayStatus::APPROVED])
                ->whereHas('leaveRequest', fn ($q) => $q->where('type', LeaveType::CUTI))
                ->sum('day_value');

            if ($totalInMonth > 2.0) {
                return true;
            }
        }

        return false;
    }
}
