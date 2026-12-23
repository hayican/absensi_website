<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('attendance_logs')
            ->whereIn('leave_request_id', DB::table('leave_requests')->select('id')->where('type', 'DINAS_LUAR'))
            ->update(['leave_request_id' => null]);

        DB::table('leave_request_days')
            ->whereIn('leave_request_id', DB::table('leave_requests')->select('id')->where('type', 'DINAS_LUAR'))
            ->delete();

        DB::table('leave_requests')->where('type', 'DINAS_LUAR')->delete();

        DB::table('export_mappings')->where('mapping_key', 'use_offsite_schedule_for_export')->delete();
    }

    public function down(): void
    {
        // Historical Dinas Luar data cannot be reconstructed.
    }
};
