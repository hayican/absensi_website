<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('divisions', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100)->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        DB::table('divisions')->insert(array_map(
            fn (string $name): array => ['name' => $name, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['Marketing', 'Sales', 'Finance & Accounting', 'HRGA', 'Operasional', 'IT', 'Logistik / Gudang'],
        ));

        Schema::table('locations', function (Blueprint $table): void {
            $table->foreignId('default_shift_pattern_id')->nullable()->after('work_days')
                ->constrained('shift_patterns')->nullOnDelete();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('division_id')->nullable()->after('job_level')
                ->constrained('divisions')->nullOnDelete();
        });

        $patterns = DB::table('shift_patterns')->where('is_active', true)->orderBy('id')->get();
        $fallback = $patterns->first();
        $fiveDay = $patterns->first(fn ($pattern): bool => $pattern->sat_shift_id === null && $pattern->sun_shift_id === null) ?? $fallback;
        $sixDay = $patterns->first(fn ($pattern): bool => $pattern->sat_shift_id !== null) ?? $fallback;

        if ($patterns->isEmpty()) {
            return;
        }

        foreach (DB::table('locations')->where('type', 'OFFICE')->get() as $office) {
            $patternId = str_contains(mb_strtolower((string) $office->name), 'jakarta')
                ? $fiveDay?->id
                : $sixDay?->id;

            DB::table('locations')->where('id', $office->id)->update([
                'default_shift_pattern_id' => $patternId ?? $fallback?->id,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('division_id');
        });

        Schema::table('locations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('default_shift_pattern_id');
        });

        Schema::dropIfExists('divisions');
    }
};
