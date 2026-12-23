<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AuditAction;
use App\Enums\LocationStatus;
use App\Enums\LocationType;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Enums\VisitStatus;
use App\Http\Controllers\Controller;
use App\Mail\AttendanceRejectedMail;
use App\Models\AttendanceLog;
use App\Models\Location;
use App\Models\SalesVisit;
use App\Models\Shift;
use App\Models\User;
use App\Notifications\StatusChangedNotification;
use App\Services\AttendanceHelperService;
use App\Services\AuditLogger;
use App\Services\LeaveBalanceService;
use App\Services\ScheduleResolverService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class HrReviewController extends Controller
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
        private readonly AuditLogger $audit,
        private readonly ScheduleResolverService $scheduleResolver,
        private readonly AttendanceHelperService $helper,
        private readonly LeaveBalanceService $balanceService,
    ) {}

    public function reviewAttendance(Request $request, AttendanceLog $attendanceLog): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($attendanceLog->user_id === $actor->id) {
            abort(403, 'Dilarang memverifikasi absensi milik sendiri.');
        }

        $validated = $request->validate([
            'phase' => ['required', 'in:clock_in,clock_out'],
            'decision' => ['required', 'in:APPROVED,REJECTED'],
            'reject_reason' => ['nullable', 'string', 'max:500'],
            'clock_out_at' => ['nullable', 'date'],
        ]);

        $phase = (string) $validated['phase'];
        $decision = VerificationStatus::from((string) $validated['decision']);
        $rejectReason = trim((string) ($validated['reject_reason'] ?? ''));

        if ($decision === VerificationStatus::REJECTED && $rejectReason === '') {
            throw ValidationException::withMessages([
                'reject_reason' => ['Alasan penolakan wajib diisi.'],
            ]);
        }

        $updatedLog = DB::transaction(function () use ($attendanceLog, $actor, $phase, $decision, $rejectReason, $validated): AttendanceLog {
            $locked = AttendanceLog::query()
                ->with(['location', 'shift', 'user'])
                ->whereKey($attendanceLog->id)
                ->lockForUpdate()
                ->firstOrFail();

            $nowUtc = now('UTC');

            if ($phase === 'clock_in') {
                if ($locked->clock_in_status !== VerificationStatus::PENDING_REVIEW) {
                    throw ValidationException::withMessages([
                        'attendance' => ['Status clock-in tidak lagi PENDING_REVIEW.'],
                    ]);
                }

                $updates = [
                    'clock_in_status' => $decision,
                    'clock_in_reviewed_by' => $actor->id,
                    'clock_in_reviewed_at' => $nowUtc,
                    'clock_in_reject_reason' => $decision === VerificationStatus::REJECTED ? $rejectReason : null,
                ];

                if ($decision === VerificationStatus::REJECTED) {
                    $updates['is_active_attempt'] = null;
                    if ($locked->clock_out_status !== null || $locked->clock_out_at !== null) {
                        $updates['clock_out_status'] = VerificationStatus::REJECTED;
                        $updates['clock_out_reviewed_by'] = $actor->id;
                        $updates['clock_out_reviewed_at'] = $nowUtc;
                        $updates['clock_out_reject_reason'] = $rejectReason;
                    }
                }
            } else {
                if ($locked->clock_out_status !== VerificationStatus::PENDING_REVIEW) {
                    throw ValidationException::withMessages([
                        'attendance' => ['Status clock-out tidak lagi PENDING_REVIEW.'],
                    ]);
                }

                $updates = [
                    'clock_out_status' => $decision,
                    'clock_out_reviewed_by' => $actor->id,
                    'clock_out_reviewed_at' => $nowUtc,
                    'clock_out_reject_reason' => $decision === VerificationStatus::REJECTED ? $rejectReason : null,
                ];

                if ($decision === VerificationStatus::APPROVED && $locked->clock_out_at === null) {
                    $tz = $locked->location->timezone;
                    $outAt = null;
                    $manualOut = false;

                    if (! empty($validated['clock_out_at'])) {
                        $outAt = CarbonImmutable::parse((string) $validated['clock_out_at'], $locked->location->timezone)->utc();
                        $manualOut = true;
                    } else {
                        // PRD: snapshot schedule_end_time wins.
                        $effectiveEnd = $this->effectiveEndForLog(
                            $locked,
                            $locked->work_date->toDateString(),
                            $tz,
                        );

                        if ($effectiveEnd !== null) {
                            $outAt = $effectiveEnd->utc();
                        }
                    }

                    if ($outAt === null) {
                        throw ValidationException::withMessages([
                            'clock_out_at' => ['Jam pulang wajib diisi untuk menyetujui absensi tanpa jam pulang.'],
                        ]);
                    }

                    if ($locked->clock_in_at !== null && $outAt->lessThanOrEqualTo($locked->clock_in_at)) {
                        throw ValidationException::withMessages([
                            'clock_out_at' => ['Jam pulang harus setelah jam masuk.'],
                        ]);
                    }
                    $updates['clock_out_at'] = $outAt;

                    if ($manualOut) {
                        $updates['early_leave_minutes'] = $this->earlyLeaveMinutesFor($locked, $outAt, $tz);
                    }
                }
            }

            $locked->update($updates);
            $this->syncCollectiveLeaveFor($locked->user, $locked->work_date->toDateString());

            return $locked->fresh();
        });

        $this->audit->log(
            actorId: $actor->id,
            entity: 'attendance_logs',
            recordId: $attendanceLog->id,
            action: AuditAction::REVIEW_DECISION,
            newValues: ['phase' => $phase, 'decision' => $decision->value],
            reason: $decision === VerificationStatus::REJECTED ? $rejectReason : null,
        );

        $owner = $attendanceLog->user;
        $phaseLabel = $phase === 'clock_in' ? 'Clock-In' : 'Clock-Out';
        $dateLabel = $attendanceLog->work_date->toDateString();

        if ($decision === VerificationStatus::REJECTED) {
            Mail::to($owner->email)->queue(new AttendanceRejectedMail(
                employeeName: $owner->name,
                dateLabel: $dateLabel,
                phaseLabel: $phaseLabel,
                rejectReason: $rejectReason,
            ));
        }

        $url = ($owner->role === UserRole::HR_ADMIN && $decision === VerificationStatus::REJECTED)
            ? '/admin/absen-saya'
            : '/attendance/history';
        $title = $decision === VerificationStatus::APPROVED ? 'Absensi Disetujui' : 'Absensi Ditolak';
        $message = $decision === VerificationStatus::APPROVED
            ? "{$phaseLabel} tanggal {$dateLabel} disetujui HR."
            : "{$phaseLabel} tanggal {$dateLabel} ditolak HR: {$rejectReason}";

        $owner->notify(new StatusChangedNotification($title, $message, $url));

        return response()->json(['attendance' => $updatedLog]);
    }

    public function correctAttendanceStatus(Request $request, AttendanceLog $attendanceLog): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($attendanceLog->user_id === $actor->id) {
            abort(403, 'Dilarang mengoreksi status absensi milik sendiri.');
        }

        $validated = $request->validate([
            'phase' => ['required', 'in:clock_in,clock_out'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'clock_in_time' => ['nullable', 'date_format:H:i'],
            'clock_out_time' => ['nullable', 'date_format:H:i'],
        ]);

        $phase = (string) $validated['phase'];
        $reason = trim((string) $validated['reason']);

        $result = DB::transaction(function () use ($attendanceLog, $actor, $phase, $reason, $validated): array {
            User::query()->whereKey($attendanceLog->user_id)->lockForUpdate()->firstOrFail();

            $locked = AttendanceLog::query()
                ->with(['location', 'shift', 'user'])
                ->whereKey($attendanceLog->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($phase === 'clock_out'
                && ((int) $locked->is_active_attempt !== 1 || $locked->clock_in_status === VerificationStatus::REJECTED)) {
                throw ValidationException::withMessages([
                    'attendance' => ['Koreksi Clock-Out ditolak: baris absensi tidak aktif atau Clock-In sudah REJECTED.'],
                ]);
            }

            $currentStatus = $phase === 'clock_in' ? $locked->clock_in_status : $locked->clock_out_status;
            if ($currentStatus !== VerificationStatus::REJECTED) {
                throw ValidationException::withMessages([
                    'attendance' => ['Hanya status REJECTED yang dapat dikoreksi.'],
                ]);
            }

            $workDate = $locked->work_date->toDateString();
            $tz = $locked->location->timezone;

            $newClockInAt = ! empty($validated['clock_in_time'])
                ? CarbonImmutable::parse("{$workDate} {$validated['clock_in_time']}:00", $tz)->utc()
                : $locked->clock_in_at;
            $newClockOutAt = ! empty($validated['clock_out_time'])
                ? CarbonImmutable::parse("{$workDate} {$validated['clock_out_time']}:00", $tz)->utc()
                : ($locked->clock_out_at !== null ? $locked->clock_out_at->toImmutable() : null);

            if ($newClockInAt !== null && $newClockOutAt !== null && $newClockOutAt->lessThanOrEqualTo($newClockInAt)) {
                throw ValidationException::withMessages([
                    'clock_out_time' => ['Jam pulang harus setelah jam masuk.'],
                ]);
            }

            $timeUpdates = [];
            $oldValues = [$phase => VerificationStatus::REJECTED->value];
            $newValues = [$phase => VerificationStatus::APPROVED->value];

            if (! empty($validated['clock_in_time']) && $newClockInAt !== null) {
                $oldValues['clock_in_at'] = $locked->clock_in_at?->toIso8601String();
                $newValues['clock_in_at'] = $newClockInAt->toIso8601String();
                $timeUpdates['clock_in_at'] = $newClockInAt;

                $isNonEffective = in_array('OFF_DAY_ATTENDANCE', $locked->clock_in_anomaly_flags ?? [], true);
                $effectiveStart = $locked->schedule_start_time !== null
                    ? CarbonImmutable::parse("{$workDate} {$locked->schedule_start_time}", $tz)
                    : $this->scheduleResolver->effectiveStartTime($workDate, $tz, $locked->shift);

                if ($isNonEffective) {
                    $timeUpdates['late_minutes'] = 0;
                    $oldValues['late_minutes'] = $locked->late_minutes;
                    $newValues['late_minutes'] = 0;
                } elseif ($effectiveStart !== null) {
                    $shift = $locked->getRelationValue('shift');
                    $grace = $locked->grace_period_minutes ?? ($shift instanceof Shift ? $shift->grace_period_minutes : 10);
                    $localIn = $newClockInAt->setTimezone($tz);
                    $lateLimit = $effectiveStart->addMinutes($grace);
                    $timeUpdates['late_minutes'] = $localIn->greaterThan($lateLimit)
                        ? max(1, (int) ceil(($effectiveStart->diffInSeconds($localIn) - (int) $grace * 60) / 60))
                        : 0;
                    $oldValues['late_minutes'] = $locked->late_minutes;
                    $newValues['late_minutes'] = $timeUpdates['late_minutes'];
                }
            }

            if (! empty($validated['clock_out_time']) && $newClockOutAt !== null) {
                $oldValues['clock_out_at'] = $locked->clock_out_at?->toIso8601String();
                $newValues['clock_out_at'] = $newClockOutAt->toIso8601String();
                $timeUpdates['clock_out_at'] = $newClockOutAt;

                $timeUpdates['early_leave_minutes'] = $this->earlyLeaveMinutesFor($locked, $newClockOutAt, $tz);
                $oldValues['early_leave_minutes'] = $locked->early_leave_minutes;
                $newValues['early_leave_minutes'] = $timeUpdates['early_leave_minutes'];
            }

            if ($phase === 'clock_in') {
                $newerExists = AttendanceLog::query()
                    ->where('user_id', $locked->user_id)
                    ->whereDate('work_date', $workDate)
                    ->where('attempt_no', '>', $locked->attempt_no)
                    ->lockForUpdate()
                    ->exists();

                $activeOtherExists = AttendanceLog::query()
                    ->where('user_id', $locked->user_id)
                    ->whereDate('work_date', $workDate)
                    ->where('is_active_attempt', 1)
                    ->where('id', '!=', $locked->id)
                    ->lockForUpdate()
                    ->exists();

                if ($newerExists || $activeOtherExists || $this->scheduleResolver->hasApprovedTimeOff($locked->user_id, $workDate)) {
                    return ['conflict' => true, 'attendance' => null];
                }

                $this->helper->cancelPendingLeaveDayOnPresence($locked->user_id, $workDate);
                $locked->update(array_merge([
                    'clock_in_status' => VerificationStatus::APPROVED,
                    'clock_in_reject_reason' => null,
                    'is_active_attempt' => 1,
                    'clock_in_reviewed_by' => $actor->id,
                    'clock_in_reviewed_at' => now('UTC'),
                ], $timeUpdates));
            } else {
                $locked->update(array_merge([
                    'clock_out_status' => VerificationStatus::APPROVED,
                    'clock_out_reject_reason' => null,
                    'clock_out_reviewed_by' => $actor->id,
                    'clock_out_reviewed_at' => now('UTC'),
                ], $timeUpdates));
            }

            $this->syncCollectiveLeaveFor($locked->user, $workDate);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'attendance_logs',
                recordId: $locked->id,
                action: AuditAction::CORRECT_STATUS,
                oldValues: $oldValues,
                newValues: $newValues,
                reason: $reason,
            );

            return ['conflict' => false, 'attendance' => $locked->fresh()];
        });

        if ($result['conflict']) {
            return response()->json([
                'message' => 'Koreksi ditolak karena sudah ada percobaan lebih baru, baris aktif lain, atau cuti/izin/sakit APPROVED.',
            ], 409);
        }

        $owner = $attendanceLog->user;
        $phaseLabel = $phase === 'clock_in' ? 'Clock-In' : 'Clock-Out';
        $dateLabel = $attendanceLog->work_date->toDateString();
        $owner->notify(new StatusChangedNotification(
            'Status Absensi Dikoreksi',
            "{$phaseLabel} tanggal {$dateLabel} dikoreksi menjadi Disetujui oleh HR.",
            '/attendance/history',
        ));

        return response()->json(['attendance' => $result['attendance']]);
    }

    public function correctVisitStatus(Request $request, SalesVisit $salesVisit): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($salesVisit->user_id === $actor->id) {
            abort(403, 'Dilarang mengoreksi status kunjungan milik sendiri.');
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $reason = trim((string) $validated['reason']);

        $result = DB::transaction(function () use ($salesVisit, $actor, $reason): array {
            $locked = SalesVisit::query()
                ->with('user')
                ->whereKey($salesVisit->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->verification_status !== VerificationStatus::REJECTED) {
                throw ValidationException::withMessages([
                    'visit' => ['Hanya kunjungan berstatus REJECTED yang dapat dikoreksi.'],
                ]);
            }

            $visitDate = $locked->visit_date->toDateString();
            if ($this->scheduleResolver->hasApprovedTimeOff($locked->user_id, $visitDate)) {
                return ['conflict' => true, 'visit' => null];
            }

            $locked->update([
                'verification_status' => VerificationStatus::APPROVED,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now('UTC'),
                'reject_reason' => null,
            ]);

            $this->helper->cancelPendingLeaveDayOnPresence($locked->user_id, $visitDate);
            $this->syncCollectiveLeaveFor($locked->user, $visitDate);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'sales_visits',
                recordId: $locked->id,
                action: AuditAction::CORRECT_STATUS,
                oldValues: ['verification_status' => VerificationStatus::REJECTED->value],
                newValues: ['verification_status' => VerificationStatus::APPROVED->value],
                reason: $reason,
            );

            return ['conflict' => false, 'visit' => $locked->fresh()];
        });

        if ($result['conflict']) {
            return response()->json([
                'message' => 'Koreksi ditolak karena terdapat Cuti/Izin/Sakit APPROVED pada tanggal tersebut.',
            ], 409);
        }

        return response()->json(['visit' => $result['visit']]);
    }

    /**
     * Turns a free (unregistered) visit's place into a registered active outlet for repeat visits.
     */
    public function promoteVisitPlace(Request $request, SalesVisit $salesVisit): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:150'],
            'address' => ['required', 'string', 'min:3', 'max:500'],
            'radius_m' => ['required', 'integer', 'between:30,500'],
        ]);

        $outlet = DB::transaction(function () use ($salesVisit, $actor, $validated): Location {
            $locked = SalesVisit::query()->with('outletLocation')->whereKey($salesVisit->id)->lockForUpdate()->firstOrFail();
            if (! $locked->isFreePlace() || $locked->visit_in_lat === null) {
                throw ValidationException::withMessages(['visit' => ['Kunjungan ini bukan kunjungan bebas.']]);
            }

            do {
                $code = 'VST-'.strtoupper(Str::random(6));
            } while (Location::query()->where('code', $code)->exists());

            $created = Location::query()->create([
                'code' => $code,
                'name' => trim((string) $validated['name']),
                'type' => LocationType::OUTLET,
                'address' => trim((string) $validated['address']),
                'latitude' => $locked->visit_in_lat,
                'longitude' => $locked->visit_in_lng,
                'radius_m' => (int) $validated['radius_m'],
                'timezone' => $locked->outletLocation->timezone,
                'work_days' => [1, 2, 3, 4, 5, 6],
                'status' => LocationStatus::ACTIVE,
                'created_by' => $actor->id,
            ]);

            $flags = array_values(array_diff($locked->anomaly_flags ?? [], ['FREE_PLACE']));
            $locked->update([
                'outlet_location_id' => $created->id,
                'outlet_radius_m' => $created->radius_m,
                'place_name' => null,
                'place_kind' => null,
                'anomaly_flags' => $flags !== [] ? $flags : null,
            ]);

            return $created;
        });

        $this->audit->log(
            actorId: $actor->id,
            entity: 'locations',
            recordId: $outlet->id,
            action: AuditAction::CREATE,
            newValues: ['code' => $outlet->code, 'name' => $outlet->name, 'from_visit_id' => $salesVisit->id],
            reason: 'Kunjungan bebas dijadikan tempat terdaftar',
        );

        return response()->json(['outlet' => ['id' => $outlet->id, 'code' => $outlet->code, 'name' => $outlet->name]], 201);
    }

    /**
     * Closes the "Perlu dicek" flag on auto-approved visits; status and recap stay untouched.
     */
    public function dismissWatch(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['integer', 'distinct'],
        ]);

        $ids = SalesVisit::query()
            ->whereIn('id', $validated['ids'])
            ->where('user_id', '!=', $actor->id)
            ->where('visit_status', '!=', VisitStatus::CANCELLED)
            ->where('verification_status', VerificationStatus::AUTO_APPROVED)
            ->whereNull('watch_dismissed_at')
            ->pluck('id')
            ->all();

        if ($ids !== []) {
            SalesVisit::query()->whereIn('id', $ids)->update([
                'watch_dismissed_at' => now('UTC'),
                'watch_dismissed_by' => $actor->id,
            ]);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'sales_visits',
                recordId: $ids[0],
                action: AuditAction::BULK_APPROVE,
                newValues: ['dismissed_watch_visit_ids' => $ids],
            );
        }

        return response()->json(['dismissed' => count($ids)]);
    }

    /**
     * Bulk "Perlu dicek" actions for auto-approved visits: dismiss the watch flag, or retract approval.
     */
    public function bulkWatch(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['integer', 'distinct'],
            'action' => ['required', 'in:dismiss,retract'],
            'reject_reason' => ['nullable', 'string', 'min:3', 'max:500', 'required_if:action,retract'],
        ]);

        $action = (string) $validated['action'];
        $rejectReason = trim((string) ($validated['reject_reason'] ?? ''));
        $owners = [];

        $affected = DB::transaction(function () use ($actor, $validated, $action, $rejectReason, &$owners): int {
            $visits = SalesVisit::query()
                ->with('user')
                ->whereIn('id', $validated['ids'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $count = 0;
            foreach ($visits as $visit) {
                if ($visit->user_id === $actor->id
                    || $visit->verification_status !== VerificationStatus::AUTO_APPROVED
                    || $visit->watch_dismissed_at !== null
                    || $visit->visit_status === VisitStatus::CANCELLED) {
                    continue;
                }

                if ($action === 'dismiss') {
                    if (! $visit->isWatch()) {
                        continue;
                    }
                    $dismissedAt = now('UTC');
                    $visit->update(['watch_dismissed_at' => $dismissedAt, 'watch_dismissed_by' => $actor->id]);
                    $this->audit->log(
                        actorId: $actor->id,
                        entity: 'sales_visits',
                        recordId: $visit->id,
                        action: AuditAction::UPDATE,
                        oldValues: ['watch_dismissed_at' => null],
                        newValues: ['watch_dismissed_at' => $dismissedAt->toIso8601String()],
                        reason: 'Perlu dicek ditutup (bulk)',
                    );
                } else {
                    if ($visit->visit_status === VisitStatus::IN_PROGRESS) {
                        continue;
                    }
                    $visit->update([
                        'verification_status' => VerificationStatus::REJECTED,
                        'reviewed_by' => $actor->id,
                        'reviewed_at' => now('UTC'),
                        'reject_reason' => $rejectReason,
                    ]);
                    $this->syncCollectiveLeaveFor($visit->user, $visit->visit_date->toDateString());
                    $this->audit->log(
                        actorId: $actor->id,
                        entity: 'sales_visits',
                        recordId: $visit->id,
                        action: AuditAction::REVIEW_DECISION,
                        oldValues: ['verification_status' => VerificationStatus::AUTO_APPROVED->value],
                        newValues: ['decision' => VerificationStatus::REJECTED->value],
                        reason: $rejectReason,
                    );
                    $owners[] = [$visit->user, $visit->visit_date->toDateString(), $rejectReason];
                }
                $count++;
            }

            return $count;
        });

        foreach ($owners as [$owner, $dateLabel, $reason]) {
            Mail::to($owner->email)->queue(new AttendanceRejectedMail(
                employeeName: $owner->name,
                dateLabel: $dateLabel,
                phaseLabel: 'Kunjungan Sales',
                rejectReason: $reason,
            ));
        }

        return response()->json(['affected' => $affected]);
    }

    public function reviewVisit(Request $request, SalesVisit $salesVisit): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($salesVisit->user_id === $actor->id) {
            abort(403, 'Dilarang memverifikasi kunjungan milik sendiri.');
        }

        $validated = $request->validate([
            'decision' => ['required', 'in:APPROVED,REJECTED'],
            'reject_reason' => ['nullable', 'string', 'max:500'],
            'visit_out_at' => ['nullable', 'date'],
        ]);

        $decision = VerificationStatus::from((string) $validated['decision']);
        $rejectReason = trim((string) ($validated['reject_reason'] ?? ''));
        if ($decision === VerificationStatus::REJECTED && $rejectReason === '') {
            throw ValidationException::withMessages([
                'reject_reason' => ['Alasan penolakan wajib diisi.'],
            ]);
        }

        $previousStatus = $salesVisit->verification_status;
        $updatedVisit = DB::transaction(function () use ($salesVisit, $actor, $decision, $rejectReason, $validated): SalesVisit {
            $locked = SalesVisit::query()
                ->with(['user', 'outletLocation'])
                ->whereKey($salesVisit->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->visit_status === VisitStatus::IN_PROGRESS) {
                throw ValidationException::withMessages([
                    'visit' => ['Kunjungan masih berjalan. Tunggu Visit Out sebelum meninjau.'],
                ]);
            }

            if ($locked->visit_status === VisitStatus::CANCELLED) {
                throw ValidationException::withMessages([
                    'visit' => ['Kunjungan yang sudah dibatalkan tidak dapat diverifikasi.'],
                ]);
            }

            $isRetract = $decision === VerificationStatus::REJECTED
                && $locked->verification_status === VerificationStatus::AUTO_APPROVED;
            if ($locked->verification_status !== VerificationStatus::PENDING_REVIEW && ! $isRetract) {
                throw ValidationException::withMessages([
                    'visit' => ['Status kunjungan tidak dapat diubah lagi.'],
                ]);
            }

            $updates = [
                'verification_status' => $decision,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now('UTC'),
                'reject_reason' => $decision === VerificationStatus::REJECTED ? $rejectReason : null,
            ];

            if ($decision === VerificationStatus::APPROVED && $locked->visit_out_at === null && ! empty($validated['visit_out_at'])) {
                $outAt = CarbonImmutable::parse((string) $validated['visit_out_at'], $locked->outletLocation->timezone)->utc();
                if ($locked->visit_in_at !== null && $outAt->lessThanOrEqualTo($locked->visit_in_at)) {
                    throw ValidationException::withMessages([
                        'visit_out_at' => ['Jam selesai kunjungan harus setelah jam mulai.'],
                    ]);
                }
                $updates['visit_out_at'] = $outAt;
                $updates['duration_minutes'] = $locked->visit_in_at !== null
                    ? (int) $locked->visit_in_at->diffInMinutes($outAt)
                    : null;
            }

            $locked->update($updates);
            $this->syncCollectiveLeaveFor($locked->user, $locked->visit_date->toDateString());

            return $locked->fresh();
        });

        $this->audit->log(
            actorId: $actor->id,
            entity: 'sales_visits',
            recordId: $salesVisit->id,
            action: AuditAction::REVIEW_DECISION,
            oldValues: ['verification_status' => $previousStatus->value],
            newValues: ['decision' => $decision->value],
            reason: $decision === VerificationStatus::REJECTED ? $rejectReason : null,
        );

        if ($decision === VerificationStatus::REJECTED) {
            $owner = $salesVisit->user;
            Mail::to($owner->email)->queue(new AttendanceRejectedMail(
                employeeName: $owner->name,
                dateLabel: $salesVisit->visit_date->toDateString(),
                phaseLabel: 'Kunjungan Sales',
                rejectReason: $rejectReason,
            ));
        }

        return response()->json(['visit' => $updatedVisit]);
    }

    public function bulkApprove(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.kind' => ['required', 'in:attendance'],
            'items.*.id' => ['required', 'integer'],
            'items.*.phase' => ['nullable', 'in:clock_in,clock_out'],
        ]);

        $ids = [];
        foreach ($validated['items'] as $item) {
            if (($item['kind'] ?? null) === 'attendance') {
                $ids[] = (int) $item['id'];
            }
        }
        $ids = array_values(array_unique($ids));

        $approved = 0;
        /** @var list<array{user: User, phase: string, date: string, id: int}> $approvedNotifications */
        $approvedNotifications = [];

        DB::transaction(function () use ($validated, $ids, $actor, &$approved, &$approvedNotifications): void {
            $logsById = AttendanceLog::query()
                ->with('user')
                ->whereIn('id', $ids)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            /** @var array<string, array{user: User, date: string}> $collectiveSyncTargets */
            $collectiveSyncTargets = [];

            foreach ($validated['items'] as $item) {
                if ($item['kind'] === 'attendance') {
                    $log = $logsById->get((int) $item['id']);
                    if ($log === null || $log->user_id === $actor->id) {
                        continue;
                    }
                    $phase = (string) ($item['phase'] ?? 'clock_in');
                    $flags = $phase === 'clock_in' ? ($log->clock_in_anomaly_flags ?? []) : ($log->clock_out_anomaly_flags ?? []);
                    if (array_intersect($flags, self::BULK_EXCLUDED_FLAGS) !== []) {
                        continue;
                    }
                    if ($phase === 'clock_in' && $log->clock_in_status === VerificationStatus::PENDING_REVIEW) {
                        $log->update([
                            'clock_in_status' => VerificationStatus::APPROVED,
                            'clock_in_reviewed_by' => $actor->id,
                            'clock_in_reviewed_at' => now('UTC'),
                        ]);
                        $dateStr = $log->work_date->toDateString();
                        $collectiveSyncTargets[$log->user_id.'|'.$dateStr] = ['user' => $log->user, 'date' => $dateStr];
                        $approvedNotifications[] = ['user' => $log->user, 'phase' => $phase, 'date' => $dateStr, 'id' => $log->id];
                        $approved++;
                    } elseif ($phase === 'clock_out' && $log->clock_out_status === VerificationStatus::PENDING_REVIEW) {
                        $log->update([
                            'clock_out_status' => VerificationStatus::APPROVED,
                            'clock_out_reviewed_by' => $actor->id,
                            'clock_out_reviewed_at' => now('UTC'),
                        ]);
                        $dateStr = $log->work_date->toDateString();
                        $collectiveSyncTargets[$log->user_id.'|'.$dateStr] = ['user' => $log->user, 'date' => $dateStr];
                        $approvedNotifications[] = ['user' => $log->user, 'phase' => $phase, 'date' => $dateStr, 'id' => $log->id];
                        $approved++;
                    }
                }
            }

            foreach ($collectiveSyncTargets as $target) {
                $this->syncCollectiveLeaveFor($target['user'], $target['date']);
            }
        });

        $this->audit->log(
            actorId: $actor->id,
            entity: 'bulk_approve',
            recordId: $actor->id,
            action: AuditAction::BULK_APPROVE,
            newValues: [
                'approved_count' => $approved,
                'requested_count' => count($validated['items']),
                'approved_items' => array_map(fn (array $entry): string => $entry['id'].':'.$entry['phase'], $approvedNotifications),
            ],
        );

        foreach ($approvedNotifications as $entry) {
            $phaseLabel = $entry['phase'] === 'clock_in' ? 'Clock-In' : 'Clock-Out';
            $entry['user']->notify(new StatusChangedNotification(
                'Absensi Disetujui',
                "{$phaseLabel} tanggal {$entry['date']} disetujui HR.",
                '/attendance/history',
            ));
        }

        return response()->json(['approved_count' => $approved]);
    }

    /**
     * Non-effective days (COLLECTIVE_LEAVE / OFF_DAY_ATTENDANCE) never carry
     * EARLY_LEAVE against the effective end time.
     */
    private function earlyLeaveMinutesFor(AttendanceLog $log, CarbonImmutable $clockOutUtc, string $timezone): int
    {
        $flags = [
            ...($log->clock_in_anomaly_flags ?? []),
            ...($log->clock_out_anomaly_flags ?? []),
        ];
        $isNonEffective = in_array('OFF_DAY_ATTENDANCE', $flags, true);
        if ($isNonEffective) {
            return 0;
        }

        $effectiveEnd = $this->effectiveEndForLog($log, $log->work_date->toDateString(), $timezone);

        if ($effectiveEnd === null) {
            return 0;
        }

        $localOut = $clockOutUtc->setTimezone($timezone);

        return $localOut->lessThan($effectiveEnd)
            ? (int) ceil($localOut->diffInSeconds($effectiveEnd) / 60)
            : 0;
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

    /** PRD US-008: any HR decision touching a COLLECTIVE_LEAVE date refreshes the yearly deduction. */
    private function syncCollectiveLeaveFor(User $user, string $date): void
    {
        $this->balanceService->syncCollectiveLeaveForYear(CarbonImmutable::parse($date)->year, $user);
    }
}
