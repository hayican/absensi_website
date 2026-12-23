<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_visits', function (Blueprint $table): void {
            $table->string('place_name', 150)->nullable()->after('outlet_radius_m');
            $table->string('place_kind', 20)->nullable()->after('place_name');
        });
    }

    public function down(): void
    {
        Schema::table('sales_visits', function (Blueprint $table): void {
            $table->dropColumn(['place_name', 'place_kind']);
        });
    }
};
