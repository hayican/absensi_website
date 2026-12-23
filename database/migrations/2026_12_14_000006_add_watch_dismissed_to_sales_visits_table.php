<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_visits', function (Blueprint $table): void {
            $table->timestamp('watch_dismissed_at')->nullable()->after('reject_reason');
            $table->foreignId('watch_dismissed_by')->nullable()->after('watch_dismissed_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('sales_visits', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('watch_dismissed_by');
            $table->dropColumn('watch_dismissed_at');
        });
    }
};
