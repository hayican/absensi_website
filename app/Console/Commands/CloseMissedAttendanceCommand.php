<?php

namespace App\Console\Commands;

use App\Enums\VerificationStatus;
use App\Enums\VisitStatus;
use App\Models\AttendanceLog;
use App\Models\SalesVisit;
use App\Models\Shift;
use App\Services\LeaveBalanceService;
use App\Services\ScheduleResolverService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CloseMissedAttendanceCommand extends Command
{
    protected $signature = 'attendance:close-missed';

    protected $description = 'Close missed office clock-outs and stale sales visits (idempotent catch-up)';

    public function handle(ScheduleResolverService $scheduleResolver, LeaveBalanceService $balanceService): int
    {
        $nowUtc = CarbonImmutable::now('UTC');
        $closedLogs = 0;
        $closedVisits = 0;

        AttendanceLog::query()
            ->with(['user.officeLocation', 'location', 'shift'])
            ->where('is_active_attempt', 1)
            ->whereNull('clock_out_at')
            ->whereNull('clock_out_status')
            ->chunkById(200, function ($openLogs) use ($nowUtc, $scheduleResolver, $balanceService, &$closedLogs): void {
                foreach ($openLogs as $log) {
                    $homeOffice = $log->user->officeLocation ?? $log->location;
                    $timezone = $homeOffice->timezone;
                    $workDate = $log->work_date->toDateString();
                    $nowLocal = $nowUtc->setTimezone($timezone);

                    $endOfDay = CarbonImmutable::parse("{$workDate} 23:59:59", $timezone);
                    $isHoliday = $scheduleResolver->isHoliday($workDate, $homeOffice->id);
                    $schedule = $log->user->shiftSchedules()->whereDate('work_date', $workDate)->first();
                    $isEffectiveWorkDay = $balanceService->isEffectiveWorkDayFrom($log->user, $workDate, $isHoliday, $schedule, $homeOffice);

                    if (! $isEffectiveWorkDay) {
                        $deadline = $endOfDay;
                    } else {
                        /** @var Shift|null $shift */
                        $shift = $log->shift;

                        $effectiveEnd = $log->schedule_end_time !== null
                            ? CarbonImmutable::parse("{$workDate} {$log->schedule_end_time}", $timezone)
                            : $scheduleResolver->effectiveEndTime($workDate, $timezone, $shift);
                        // @phpstan-ignore nullsafe.neverNull (Larastan treats the nullable shift relation as non-null)
                        $autoCloseHours = $log->auto_close_hours ?? $log->shift?->auto_close_hours ?? 5;

                        $deadline = $effectiveEnd !== null
                            ? $effectiveEnd->addHours($autoCloseHours)
                            : $endOfDay;
                        $deadline = $deadline->greaterThan($endOfDay) ? $endOfDay : $deadline;
                    }

                    if ($nowLocal->greaterThanOrEqualTo($deadline)) {
                        $didClose = DB::transaction(function () use ($log): bool {
                            $locked = AttendanceLog::query()
                                ->whereKey($log->id)
                                ->lockForUpdate()
                                ->first();

                            if (
                                $locked === null
                                || $locked->is_active_attempt !== 1
                                || $locked->clock_out_at !== null
                                || $locked->clock_out_status !== null
                            ) {
                                return false;
                            }

                            $flags = $locked->clock_out_anomaly_flags ?? [];
                            if (! in_array('MISSED_CLOCK_OUT', $flags, true)) {
                                $flags[] = 'MISSED_CLOCK_OUT';
                            }

                            $locked->update([
                                'clock_out_status' => VerificationStatus::PENDING_REVIEW,
                                'clock_out_anomaly_flags' => $flags,
                            ]);

                            return true;
                        });

                        if ($didClose) {
                            $closedLogs++;
                        }
                    }
                }
            });

        SalesVisit::query()
            ->with(['user.officeLocation'])
            ->where('visit_status', VisitStatus::IN_PROGRESS)
            ->chunkById(200, function ($openVisits) use ($nowUtc, &$closedVisits): void {
                foreach ($openVisits as $visit) {
                    $timezone = $visit->user->officeLocation->timezone ?? 'Asia/Jakarta';
                    $visitDate = $visit->visit_date->toDateString();
                    $nowLocal = $nowUtc->setTimezone($timezone);
                    $midnightClose = CarbonImmutable::parse("{$visitDate} 23:59:59", $timezone);

                    if ($nowLocal->greaterThanOrEqualTo($midnightClose)) {
                        $didClose = DB::transaction(function () use ($visit): bool {
                            $locked = SalesVisit::query()
                                ->whereKey($visit->id)
                                ->lockForUpdate()
                                ->first();

                            if ($locked === null || $locked->visit_status !== VisitStatus::IN_PROGRESS) {
                                return false;
                            }

                            $flags = $locked->anomaly_flags ?? [];
                            if (! in_array('MISSED_VISIT_OUT', $flags, true)) {
                                $flags[] = 'MISSED_VISIT_OUT';
                            }

                            $locked->update([
                                'visit_status' => VisitStatus::AUTO_CLOSED,
                                'verification_status' => VerificationStatus::AUTO_APPROVED,
                                'anomaly_flags' => $flags,
                            ]);

                            return true;
                        });

                        if ($didClose) {
                            $closedVisits++;
                        }
                    }
                }
            });

        $this->info("Closed {$closedLogs} missed clock-outs and {$closedVisits} stale sales visits.");

        return self::SUCCESS;
    }
}
