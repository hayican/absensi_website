<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_visits', function (Blueprint $table): void {
            $table->json('activity_category_ids')->nullable()->after('activity_category_id');
        });

        DB::table('sales_visits')
            ->whereNotNull('activity_category_id')
            ->orderBy('id')
            ->chunkById(500, function ($visits): void {
                foreach ($visits as $visit) {
                    DB::table('sales_visits')->where('id', $visit->id)->update([
                        'activity_category_ids' => json_encode([(int) $visit->activity_category_id]),
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('sales_visits', function (Blueprint $table): void {
            $table->dropColumn('activity_category_ids');
        });
    }
};
