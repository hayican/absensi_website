<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $fallbackPatternId = DB::table('shift_patterns')
            ->where('is_active', true)
            ->orderBy('id')
            ->value('id');

        if ($fallbackPatternId !== null) {
            DB::table('users')
                ->where('role', 'EMPLOYEE_SALES')
                ->whereNull('default_shift_pattern_id')
                ->update(['default_shift_pattern_id' => $fallbackPatternId]);
        }

        DB::table('users')
            ->whereIn('role', ['EMPLOYEE_OFFICE', 'EMPLOYEE_SALES'])
            ->update(['role' => 'EMPLOYEE']);
    }

    public function down(): void
    {
        DB::table('users')
            ->where('role', 'EMPLOYEE')
            ->update(['role' => 'EMPLOYEE_OFFICE']);
    }
};
