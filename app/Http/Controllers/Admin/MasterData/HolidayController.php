<?php

namespace App\Http\Controllers\Admin\MasterData;

use App\Enums\AuditAction;
use App\Enums\HolidayType;
use App\Enums\LocationStatus;
use App\Enums\LocationType;
use App\Http\Controllers\Controller;
use App\Models\Holiday;
use App\Models\User;
use App\Models\UserShiftSchedule;
use App\Services\AuditLogger;
use App\Services\LeaveBalanceService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class HolidayController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly LeaveBalanceService $balanceService,
    ) {}

    public function storeHoliday(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $endValidated = $request->validate([
            'end_date' => ['nullable', 'date', 'after_or_equal:holiday_date'],
        ]);

        [$holidayDate, $locationId, $description, $type] = $this->validateHolidayPayload($request, skipDuplicateCheck: true);

        $start = CarbonImmutable::parse($holidayDate);
        $end = CarbonImmutable::parse((string) ($endValidated['end_date'] ?? $holidayDate));

        $dates = [];
        for ($day = $start; $day->lessThanOrEqualTo($end); $day = $day->addDay()) {
            $dates[] = $day->toDateString();
            if (count($dates) > 31) {
                throw ValidationException::withMessages([
                    'end_date' => ['Rentang hari libur maksimal 31 hari dalam sekali input.'],
                ]);
            }
        }

        $conflictingDates = Holiday::query()
            ->whereDate('holiday_date', '>=', $dates[0])
            ->whereDate('holiday_date', '<=', $dates[count($dates) - 1])
            ->when(
                $locationId === null,
                fn ($q) => $q->whereNull('location_id'),
                fn ($q) => $q->where('location_id', $locationId)
            )
            ->pluck('holiday_date')
            ->map(fn ($date) => CarbonImmutable::parse((string) $date)->toDateString())
            ->unique()
            ->sort()
            ->values();

        if ($conflictingDates->isNotEmpty()) {
            throw ValidationException::withMessages([
                'holiday_date' => ['Tanggal libur untuk cakupan lokasi tersebut sudah terdaftar: '.$conflictingDates->implode(', ').'.'],
            ]);
        }

        $recalculatedIds = [];
        $createdHolidays = [];
        try {
            DB::transaction(function () use ($dates, $locationId, $description, $type, $actor, &$recalculatedIds, &$createdHolidays): void {
                foreach ($dates as $date) {
                    $created = Holiday::query()->create([
                        'holiday_date' => $date,
                        'location_id' => $locationId,
                        'description' => $description,
                        'holiday_type' => $type,
                    ]);
                    $createdHolidays[] = $created;

                    $this->audit->log(
                        actorId: $actor->id,
                        entity: 'holidays',
                        recordId: $created->id,
                        action: AuditAction::CREATE,
                        newValues: $created->only(['holiday_date', 'location_id', 'description', 'holiday_type']),
                    );
                }

                $collectiveYears = $type === HolidayType::COLLECTIVE_LEAVE
                    ? array_values(array_unique(array_map(fn (string $date): int => (int) CarbonImmutable::parse($date)->year, $dates)))
                    : [];

                $recalculatedIds = $this->syncHolidayEffects(
                    dates: $dates,
                    collectiveYears: $collectiveYears,
                    actor: $actor,
                );
            });
        } catch (QueryException $e) {
            $this->rethrowDuplicateHoliday($e);
        }

        return response()->json([
            'holiday' => $createdHolidays[0],
            'holidays' => $createdHolidays,
            'created_count' => count($createdHolidays),
            'recalculated_leave_request_ids' => $recalculatedIds,
        ], 201);
    }

    public function updateHoliday(Request $request, Holiday $holiday): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        [$holidayDate, $locationId, $description, $type] = $this->validateHolidayPayload($request, $holiday->id);

        $recalculatedIds = [];
        try {
            DB::transaction(function () use ($holiday, $holidayDate, $locationId, $description, $type, $actor, &$recalculatedIds): void {
                $oldDate = $holiday->holiday_date->toDateString();
                $oldYear = (int) $holiday->holiday_date->year;
                $oldType = $holiday->holiday_type;
                $oldValues = $holiday->only(['holiday_date', 'location_id', 'description', 'holiday_type']);

                $holiday->update([
                    'holiday_date' => $holidayDate,
                    'location_id' => $locationId,
                    'description' => $description,
                    'holiday_type' => $type,
                ]);

                $newYear = (int) $holiday->holiday_date->year;
                $collectiveYears = [];
                if ($oldType === HolidayType::COLLECTIVE_LEAVE || $type === HolidayType::COLLECTIVE_LEAVE) {
                    $collectiveYears = array_values(array_unique([$oldYear, $newYear]));
                }

                $recalculatedIds = $this->syncHolidayEffects(
                    dates: [$oldDate, $holiday->holiday_date->toDateString()],
                    collectiveYears: $collectiveYears,
                    actor: $actor,
                );

                $this->audit->log(
                    actorId: $actor->id,
                    entity: 'holidays',
                    recordId: $holiday->id,
                    action: AuditAction::UPDATE,
                    oldValues: $oldValues,
                    newValues: $holiday->only(['holiday_date', 'location_id', 'description', 'holiday_type']),
                );
            });
        } catch (QueryException $e) {
            $this->rethrowDuplicateHoliday($e);
        }

        return response()->json([
            'holiday' => $holiday->fresh(),
            'recalculated_leave_request_ids' => $recalculatedIds,
        ]);
    }

    private function rethrowDuplicateHoliday(QueryException $e): never
    {
        if ((string) $e->getCode() === '23000') {
            throw ValidationException::withMessages([
                'holiday_date' => ['Tanggal libur untuk cakupan ini sudah ada.'],
            ]);
        }

        throw $e;
    }

    public function destroyHoliday(Request $request, Holiday $holiday): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $recalculatedIds = [];
        DB::transaction(function () use ($holiday, $actor, &$recalculatedIds): void {
            $oldDate = $holiday->holiday_date->toDateString();
            $oldYear = (int) $holiday->holiday_date->year;
            $oldType = $holiday->holiday_type;
            $oldValues = $holiday->only(['holiday_date', 'location_id', 'description', 'holiday_type']);
            $recordId = $holiday->id;

            $holiday->delete();

            $recalculatedIds = $this->syncHolidayEffects(
                dates: [$oldDate],
                collectiveYears: $oldType === HolidayType::COLLECTIVE_LEAVE ? [$oldYear] : [],
                actor: $actor,
            );

            $this->audit->log(
                actorId: $actor->id,
                entity: 'holidays',
                recordId: $recordId,
                action: AuditAction::SOFT_DELETE,
                oldValues: $oldValues,
                reason: 'Hapus tanggal libur / cuti bersama',
            );
        });

        return response()->json([
            'deleted' => true,
            'recalculated_leave_request_ids' => $recalculatedIds,
        ]);
    }

    /**
     * @return array{0: string, 1: int|null, 2: string, 3: HolidayType}
     */
    private function validateHolidayPayload(Request $request, ?int $ignoreId = null, bool $skipDuplicateCheck = false): array
    {
        $validated = $request->validate([
            'holiday_date' => ['required', 'date'],
            'location_id' => [
                'nullable',
                'integer',
                Rule::exists('locations', 'id')
                    ->where('type', LocationType::OFFICE->value)
                    ->where('status', LocationStatus::ACTIVE->value),
            ],
            'description' => ['required', 'string', 'max:255'],
            'holiday_type' => ['required', Rule::enum(HolidayType::class)],
        ]);

        $type = HolidayType::from((string) $validated['holiday_type']);
        $locationId = $type === HolidayType::LOCAL ? (isset($validated['location_id']) ? (int) $validated['location_id'] : null) : null;

        if ($type === HolidayType::LOCAL && $locationId === null) {
            throw ValidationException::withMessages([
                'location_id' => ['Libur lokal wajib memilih cabang tertentu.'],
            ]);
        }

        $duplicate = ! $skipDuplicateCheck && Holiday::query()
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->whereDate('holiday_date', (string) $validated['holiday_date'])
            ->when(
                $locationId === null,
                fn ($q) => $q->whereNull('location_id'),
                fn ($q) => $q->where('location_id', $locationId)
            )
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'holiday_date' => ['Tanggal libur untuk cakupan lokasi tersebut sudah terdaftar.'],
            ]);
        }

        return [
            (string) $validated['holiday_date'],
            $locationId,
            trim((string) $validated['description']),
            $type,
        ];
    }

    /**
     * @param  list<string>  $dates
     * @param  list<int>  $collectiveYears
     * @return list<int>
     */
    private function syncHolidayEffects(array $dates, array $collectiveYears, User $actor): array
    {
        $recalculatedIds = $this->syncHolidayEffectsInner($dates, $collectiveYears, $actor);
        $this->syncGantiHariRescheduleNeeds($actor);

        return $recalculatedIds;
    }

    /**
     * @param  list<string>  $dates
     * @param  list<int>  $collectiveYears
     * @return list<int>
     */
    private function syncHolidayEffectsInner(array $dates, array $collectiveYears, User $actor): array
    {
        $todayStr = CarbonImmutable::now('Asia/Jakarta')->toDateString();
        $futureDates = array_values(array_filter($dates, fn (string $d): bool => $d >= $todayStr));

        $recalculatedIds = [];
        if ($futureDates !== []) {
            $recalculatedIds = $this->balanceService->recalculateLeaveRequestDays(min($futureDates));

            if ($recalculatedIds !== []) {
                $this->audit->log(
                    actorId: $actor->id,
                    entity: 'leave_requests',
                    recordId: 0,
                    action: AuditAction::UPDATE,
                    newValues: ['recalculated_leave_request_ids' => $recalculatedIds],
                    reason: 'Rekalkulasi otomatis akibat perubahan hari libur',
                );
            }
        }

        foreach (array_values(array_unique($collectiveYears)) as $year) {
            $changes = $this->balanceService->syncCollectiveLeaveForYear($year);
            foreach ($changes as $change) {
                $this->audit->log(
                    actorId: $actor->id,
                    entity: 'leave_balances',
                    recordId: $change['balance']->id,
                    action: AuditAction::UPDATE,
                    oldValues: ['collective_leave_deduction' => $change['old']],
                    newValues: ['collective_leave_deduction' => $change['new']],
                    reason: 'Sinkronisasi Cuti Bersama',
                );
            }
        }

        return $recalculatedIds;
    }

    /**
     * Ganti hari rows whose replacement day is now covered by a holiday must be
     * rescheduled; rows no longer covered clear the flag (and any extension).
     */
    private function syncGantiHariRescheduleNeeds(User $actor): void
    {
        $nowUtc = CarbonImmutable::now('UTC');
        $minDate = $nowUtc->subDay()->toDateString();

        DB::transaction(function () use ($actor, $nowUtc, $minDate): void {
            $schedules = UserShiftSchedule::query()
                ->with(['user:id,office_location_id', 'user.officeLocation:id,timezone'])
                ->whereNotNull('compensation_source_date')
                ->whereDate('work_date', '>=', $minDate)
                ->lockForUpdate()
                ->get();

            if ($schedules->isEmpty()) {
                return;
            }

            $dates = $schedules
                ->map(fn (UserShiftSchedule $schedule): string => $schedule->work_date->toDateString())
                ->unique()
                ->values();

            $holidaysByDate = Holiday::query()
                ->whereBetween('holiday_date', [$dates->min().' 00:00:00', $dates->max().' 23:59:59'])
                ->get(['holiday_date', 'location_id', 'description'])
                ->groupBy(fn (Holiday $holiday): string => $holiday->holiday_date->toDateString());

            foreach ($schedules as $schedule) {
                $user = $schedule->user;
                if ($user === null || $schedule->compensation_source_date === null) {
                    continue;
                }

                $timezone = $user->officeLocation !== null ? $user->officeLocation->timezone : 'Asia/Jakarta';
                $todayLocal = $nowUtc->setTimezone($timezone)->toDateString();
                $workDate = $schedule->work_date->toDateString();

                if ($workDate < $todayLocal) {
                    continue;
                }

                $holiday = ($holidaysByDate->get($workDate) ?? collect())->first(
                    fn (Holiday $candidate): bool => $candidate->location_id === null
                        || $candidate->location_id === $user->office_location_id
                );

                $needsReschedule = $holiday !== null;
                $deadline = $needsReschedule ? $schedule->reschedule_deadline?->toDateString() : null;

                if ($needsReschedule !== $schedule->needs_reschedule
                    || $deadline !== $schedule->reschedule_deadline?->toDateString()) {
                    $old = [
                        'needs_reschedule' => $schedule->needs_reschedule,
                        'reschedule_deadline' => $schedule->reschedule_deadline?->toDateString(),
                    ];
                    $schedule->update([
                        'needs_reschedule' => $needsReschedule,
                        'reschedule_deadline' => $deadline,
                    ]);
                    $this->audit->log(
                        actorId: $actor->id,
                        entity: 'user_shift_schedules',
                        recordId: $schedule->id,
                        action: AuditAction::UPDATE,
                        oldValues: $old,
                        newValues: [
                            'needs_reschedule' => $needsReschedule,
                            'reschedule_deadline' => $deadline,
                        ],
                        reason: $needsReschedule
                            ? 'Penandaan ganti hari terdampak hari libur'
                            : 'Pencabutan status ganti hari terdampak hari libur',
                    );
                }
            }
        });
    }
}
