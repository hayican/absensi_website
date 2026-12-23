<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_shift_schedules', function (Blueprint $table): void {
            if (! Schema::hasColumn('user_shift_schedules', 'needs_reschedule')) {
                $table->boolean('needs_reschedule')->default(false)->after('compensation_source_date');
            }
            if (! Schema::hasColumn('user_shift_schedules', 'reschedule_deadline')) {
                $table->date('reschedule_deadline')->nullable()->after('needs_reschedule');
            }
        });
    }

    public function down(): void
    {
        Schema::table('user_shift_schedules', function (Blueprint $table): void {
            if (Schema::hasColumn('user_shift_schedules', 'reschedule_deadline')) {
                $table->dropColumn('reschedule_deadline');
            }
            if (Schema::hasColumn('user_shift_schedules', 'needs_reschedule')) {
                $table->dropColumn('needs_reschedule');
            }
        });
    }
};
