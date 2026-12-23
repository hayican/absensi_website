<?php

namespace App\Services;

use App\Enums\ScheduleSource;
use App\Models\ShiftPattern;
use App\Models\User;
use App\Models\UserShiftSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ShiftScheduleGeneratorService
{
    public const int HORIZON_DAYS = 90;

    public function generateForUser(User $user, ?CarbonImmutable $fromDate = null, int $days = self::HORIZON_DAYS): int
    {
        if ($user->default_shift_pattern_id === null) {
            return 0;
        }

        $pattern = $user->relationLoaded('defaultShiftPattern')
            ? $user->defaultShiftPattern
            : ShiftPattern::query()->find($user->default_shift_pattern_id);
        if ($pattern === null) {
            return 0;
        }

        $timezone = $user->officeLocation->timezone ?? 'Asia/Jakarta';
        $start = ($fromDate ?? CarbonImmutable::now($timezone))->startOfDay();
        $end = $start->addDays($days);

        return DB::transaction(function () use ($user, $pattern, $start, $end, $days): int {
            // Serialise against Ganti Hari / manual override writers: those paths lock
            // the user row first, so a stale read can never clobber a MANUAL_OVERRIDE.
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            $existingByDate = UserShiftSchedule::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', '>=', $start->toDateString())
                ->whereDate('work_date', '<=', $end->toDateString())
                ->lockForUpdate()
                ->get()
                ->keyBy(static fn (UserShiftSchedule $row): string => $row->work_date->toDateString());

            $rows = [];

            for ($i = 0; $i <= $days; $i++) {
                $date = $start->addDays($i);
                $dateStr = $date->toDateString();

                /** @var UserShiftSchedule|null $existing */
                $existing = $existingByDate->get($dateStr);
                if ($existing !== null && $existing->source === ScheduleSource::MANUAL_OVERRIDE) {
                    continue;
                }

                $shiftId = $pattern->shiftIdForIsoDay($date->dayOfWeekIso);
                $rawWorkDate = $existing !== null
                    ? (string) $existing->getRawOriginal('work_date')
                    : $dateStr;

                $rows[] = [
                    'user_id' => $user->id,
                    'work_date' => $rawWorkDate,
                    'shift_id' => $shiftId,
                    'is_day_off' => $shiftId === null,
                    'source' => ScheduleSource::PATTERN->value,
                    'created_by' => null,
                ];
            }

            if ($rows !== []) {
                UserShiftSchedule::query()->upsert(
                    $rows,
                    ['user_id', 'work_date'],
                    ['shift_id', 'is_day_off', 'source', 'created_by', 'updated_at'],
                );
            }

            return count($rows);
        });
    }
}
