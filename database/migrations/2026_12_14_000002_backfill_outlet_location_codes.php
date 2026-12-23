<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $locationIds = DB::table('locations')
            ->where('type', 'OUTLET')
            ->where('status', 'ACTIVE')
            ->whereNull('code')
            ->orderBy('id')
            ->pluck('id');

        foreach ($locationIds as $locationId) {
            do {
                $code = 'OUT-'.strtoupper(Str::random(5));
            } while (DB::table('locations')->where('code', $code)->exists());

            DB::table('locations')->where('id', $locationId)->update(['code' => $code]);
        }
    }

    public function down(): void
    {
        // Generated outlet codes are permanent identifiers and are not reverted.
    }
};
