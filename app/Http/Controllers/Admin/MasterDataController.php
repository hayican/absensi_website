<?php

namespace App\Http\Controllers\Admin;

use App\Enums\HolidayType;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Http\Controllers\Controller;
use App\Models\ActivityCategory;
use App\Models\AttendanceLog;
use App\Models\Division;
use App\Models\Holiday;
use App\Models\Location;
use App\Models\Shift;
use App\Models\ShiftPattern;
use App\Models\User;
use App\Models\UserShiftSchedule;
use App\Services\ImageEvidenceService;
use App\Services\ScheduleOverrideService;
use Carbon\CarbonImmutable;
use Inertia\Inertia;
use Inertia\Response;

class MasterDataController extends Controller
{
    public function __construct(
        private readonly ImageEvidenceService $imageEvidence,
        private readonly ScheduleOverrideService $overrides,
    ) {}

    public function index(): Response
    {
        $nowUtc = CarbonImmutable::now('UTC');
        $nowJakarta = $nowUtc->setTimezone('Asia/Jakarta');
        $currentYear = (int) $nowJakarta->year;
        $activeHrCount = User::query()
            ->where('role', UserRole::HR_ADMIN)
            ->where('is_active', true)
            ->count();

        $userModels = User::query()
            ->with([
                'officeLocation:id,name,timezone,work_days',
                'defaultShiftPattern:id,name',
                'division:id,name',
                'leaveBalances' => fn ($q) => $q->where('year', $currentYear),
            ])
            ->orderBy('name')
            ->get();

        $userMeta = [];
        $officeUserIds = [];
        foreach ($userModels as $u) {
            $userMeta[$u->id] = [
                'role' => $u->role,
                'timezone' => $u->officeLocation->timezone ?? 'Asia/Jakarta',
            ];
            if ($u->role === UserRole::EMPLOYEE) {
                $officeUserIds[] = $u->id;
            }
        }

        $users = $userModels->map(function (User $u) use ($nowJakarta): array {
            $arr = $u->only([
                'id', 'nik', 'email', 'name', 'phone', 'bank_name', 'role',
                'office_location_id', 'default_shift_pattern_id', 'join_date',
                'contract_end_date', 'is_active', 'organization', 'job_position',
                'division_id', 'employment_status', 'current_address',
                'birth_date', 'marital_status', 'religion', 'reference_photo_url',
                'created_at', 'updated_at',
            ]);
            $arr['office_location'] = $u->officeLocation?->only(['id', 'name', 'timezone']);
            $arr['default_shift_pattern'] = $u->defaultShiftPattern?->only(['id', 'name']);
            $arr['leave_balances'] = $u->leaveBalances->toArray();
            $arr['join_date'] = $u->join_date->toDateString();
            $arr['reference_photo_signed_url'] = $u->reference_photo_url !== null
                ? $this->imageEvidence->signedUrl($u->reference_photo_url)
                : null;
            $arr['nik_ktp_masked'] = User::maskLastFour($u->nik_ktp);
            $arr['bank_account_number_masked'] = User::maskLastFour($u->bank_account_number);
            $arr['contract_alert'] = $u->contractAlert($nowJakarta);
            $arr['division_name'] = $u->division?->name;

            return $arr;
        });

        $windowStart = $nowJakarta->subDays(35)->toDateString();
        $collectiveDates = Holiday::query()
            ->where('holiday_type', HolidayType::COLLECTIVE_LEAVE)
            ->whereDate('holiday_date', '>=', $windowStart)
            ->get(['holiday_date'])
            ->mapWithKeys(fn (Holiday $h): array => [$h->holiday_date->toDateString() => true])
            ->all();

        $existingOriginSchedules = UserShiftSchedule::query()
            ->whereNotNull('compensation_source_date')
            ->whereDate('compensation_source_date', '>=', $windowStart)
            ->get(['user_id', 'compensation_source_date', 'needs_reschedule', 'reschedule_deadline']);

        $usedOrigins = [];
        $rescheduleDeadlines = [];
        foreach ($existingOriginSchedules as $scheduleRow) {
            $originKey = $scheduleRow->user_id.'|'.($scheduleRow->compensation_source_date?->toDateString() ?? '');
            if ($scheduleRow->needs_reschedule) {
                if ($scheduleRow->reschedule_deadline !== null) {
                    $rescheduleDeadlines[$originKey] = $scheduleRow->reschedule_deadline->toDateString();
                }
            } else {
                $usedOrigins[$originKey] = true;
            }
        }

        $eligibleGantiHariOrigins = [];
        $seenOrigins = [];

        $appendOrigin = function (int $userId, string $sourceDate, string $sourceType, int $sourceId) use (
            $userMeta,
            $nowUtc,
            $collectiveDates,
            $usedOrigins,
            $rescheduleDeadlines,
            &$seenOrigins,
            &$eligibleGantiHariOrigins
        ): void {
            $key = $userId.'|'.$sourceDate;
            if (isset($seenOrigins[$key]) || isset($usedOrigins[$key]) || isset($collectiveDates[$sourceDate])) {
                return;
            }

            $tz = $userMeta[$userId]['timezone'] ?? 'Asia/Jakarta';
            $todayLocal = $nowUtc->setTimezone($tz)->toDateString();
            $deadline = $rescheduleDeadlines[$key] ?? $this->gantiHariDeadline($sourceDate, $tz);
            if ($sourceDate > $todayLocal || $deadline < $todayLocal) {
                return;
            }

            $seenOrigins[$key] = true;
            $eligibleGantiHariOrigins[] = [
                'user_id' => $userId,
                'source_date' => $sourceDate,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'deadline_date' => $deadline,
            ];
        };

        if ($officeUserIds !== []) {
            $offDayLogs = AttendanceLog::query()
                ->whereIn('user_id', $officeUserIds)
                ->whereDate('work_date', '>=', $windowStart)
                ->where('clock_in_status', VerificationStatus::APPROVED)
                ->where('clock_out_status', VerificationStatus::APPROVED)
                ->whereNotNull('clock_out_at')
                ->where('is_active_attempt', 1)
                ->orderByDesc('work_date')
                ->get(['id', 'user_id', 'work_date', 'clock_in_anomaly_flags']);

            foreach ($offDayLogs as $log) {
                if (! in_array('OFF_DAY_ATTENDANCE', $log->clock_in_anomaly_flags ?? [], true)) {
                    continue;
                }
                $appendOrigin($log->user_id, $log->work_date->toDateString(), 'ATTENDANCE_LOG', $log->id);
            }
        }

        $upcomingGantiHari = UserShiftSchedule::query()
            ->whereNotNull('compensation_source_date')
            ->whereDate('work_date', '>=', $nowJakarta->toDateString())
            ->orderBy('work_date')
            ->get(['id', 'user_id', 'work_date', 'compensation_source_date', 'notes', 'needs_reschedule', 'reschedule_deadline'])
            ->filter(function (UserShiftSchedule $schedule) use ($userMeta, $nowUtc): bool {
                $tz = $userMeta[$schedule->user_id]['timezone'] ?? 'Asia/Jakarta';

                return $schedule->work_date->toDateString() >= $nowUtc->setTimezone($tz)->toDateString();
            })
            ->values()
            ->map(function (UserShiftSchedule $schedule) use ($userModels, $userMeta): array {
                $tz = $userMeta[$schedule->user_id]['timezone'] ?? 'Asia/Jakarta';
                $owner = $userModels->firstWhere('id', $schedule->user_id);

                return [
                    'id' => $schedule->id,
                    'user_id' => $schedule->user_id,
                    'work_date' => $schedule->work_date->toDateString(),
                    'compensation_source_date' => $schedule->compensation_source_date?->toDateString() ?? '',
                    'notes' => $schedule->notes,
                    'needs_reschedule' => (bool) $schedule->needs_reschedule,
                    'reschedule_deadline' => $schedule->reschedule_deadline?->toDateString(),
                    'effective_deadline' => $this->overrides->effectiveDeadline($schedule, $tz),
                    'can_extend_deadline' => $owner !== null && $this->overrides->canExtendDeadline($owner, $schedule),
                ];
            })
            ->all();

        return Inertia::render('admin/MasterData', [
            'currentYear' => $currentYear,
            'activeHrCount' => $activeHrCount,
            'users' => $users,
            'locations' => Location::query()->withoutPlaceholders()->with('defaultShiftPattern:id,name')->orderBy('type')->orderBy('name')->get()
                ->map(fn (Location $location): array => [
                    ...$location->toArray(),
                    'default_shift_pattern_name' => $location->defaultShiftPattern?->name,
                ]),
            'divisions' => Division::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'allDivisions' => Division::query()->orderBy('name')->get(['id', 'name', 'is_active']),
            'options' => ['banks' => config('banks.list')],
            'shifts' => Shift::query()->orderBy('code')->get(),
            'patterns' => ShiftPattern::query()->orderBy('name')->get(),
            'holidays' => Holiday::query()->with('location:id,name')->orderByDesc('holiday_date')->get(),
            'categories' => ActivityCategory::query()->orderBy('name')->get(),
            'eligibleGantiHariOrigins' => $eligibleGantiHariOrigins,
            'upcomingGantiHari' => $upcomingGantiHari,
        ]);
    }

    private function gantiHariDeadline(string $sourceDate, string $timezone): string
    {
        $date = CarbonImmutable::parse($sourceDate, $timezone);

        return $date->day <= 24
            ? $date->setDay(25)->toDateString()
            : $date->addMonthNoOverflow()->setDay(25)->toDateString();
    }
}
