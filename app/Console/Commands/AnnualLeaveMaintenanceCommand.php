<?php

namespace App\Console\Commands;

use App\Enums\HolidayType;
use App\Enums\VerificationStatus;
use App\Enums\VisitStatus;
use App\Models\AttendanceLog;
use App\Models\Holiday;
use App\Models\SalesVisit;
use App\Models\User;
use App\Services\LeaveBalanceService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

class AnnualLeaveMaintenanceCommand extends Command
{
    protected $signature = 'leave:annual-maintenance';

    protected $description = 'Initialize/reset annual leave balances and process 1-year anniversary prorations (idempotent)';

    public function handle(LeaveBalanceService $balanceService): int
    {
        $nowUtc = CarbonImmutable::now('UTC');
        $processed = 0;
        $collectiveHolidaysByYear = Holiday::query()
            ->where('holiday_type', HolidayType::COLLECTIVE_LEAVE)
            ->whereYear('holiday_date', '>=', (int) $nowUtc->year)
            ->get()
            ->groupBy(fn (Holiday $holiday): int => (int) $holiday->holiday_date->year);

        $collectiveDates = $collectiveHolidaysByYear
            ->flatten(1)
            ->map(fn (Holiday $holiday): string => $holiday->holiday_date->toDateString())
            ->unique()
            ->values()
            ->all();

        User::query()
            ->with('officeLocation')
            ->where('is_active', true)
            ->chunkById(100, function ($users) use ($balanceService, $nowUtc, $collectiveHolidaysByYear, $collectiveDates, &$processed): void {
                $userIds = $users->pluck('id');
                $workedByUser = [];

                if ($collectiveDates !== []) {
                    foreach (AttendanceLog::query()
                        ->whereIn('user_id', $userIds)
                        ->whereIn('work_date', $collectiveDates)
                        ->where('is_active_attempt', 1)
                        ->where('clock_in_status', VerificationStatus::APPROVED)
                        ->where('clock_out_status', VerificationStatus::APPROVED)
                        ->whereNotNull('clock_out_at')
                        ->get(['user_id', 'work_date']) as $log) {
                        $workedByUser[$log->user_id][] = $log->work_date->toDateString();
                    }

                    foreach (SalesVisit::query()
                        ->whereIn('user_id', $userIds)
                        ->whereIn('visit_date', $collectiveDates)
                        ->where('verification_status', VerificationStatus::APPROVED->value)
                        ->whereIn('visit_status', [VisitStatus::COMPLETED->value, VisitStatus::AUTO_CLOSED->value])
                        ->get(['user_id', 'visit_date']) as $visit) {
                        $workedByUser[$visit->user_id][] = $visit->visit_date->toDateString();
                    }
                }

                foreach ($users as $user) {
                    $timezone = $user->officeLocation->timezone ?? 'Asia/Jakarta';
                    $today = $nowUtc->setTimezone($timezone)->startOfDay();
                    $balanceService->ensureBalanceForYear(
                        $user,
                        $today->year,
                        $today,
                        $collectiveHolidaysByYear->get($today->year, Collection::empty()),
                        $workedByUser[$user->id] ?? [],
                    );
                    $processed++;
                }
            });

        $this->info("Processed annual leave balances for {$processed} active users.");

        return self::SUCCESS;
    }
}
