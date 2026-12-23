<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\ShiftScheduleGeneratorService;
use Illuminate\Console\Command;

class GenerateShiftSchedulesCommand extends Command
{
    protected $signature = 'attendance:generate-schedules';

    protected $description = 'Generate 90-day user_shift_schedules from default_shift_pattern_id (preserves MANUAL_OVERRIDE)';

    public function handle(ShiftScheduleGeneratorService $generator): int
    {
        $total = 0;
        User::query()
            ->with(['officeLocation', 'defaultShiftPattern'])
            ->where('is_active', true)
            ->whereNotNull('default_shift_pattern_id')
            ->chunkById(100, function ($users) use ($generator, &$total): void {
                foreach ($users as $user) {
                    $total += $generator->generateForUser($user);
                }
            });

        $this->info("Generated/updated {$total} schedule rows.");

        return self::SUCCESS;
    }
}
