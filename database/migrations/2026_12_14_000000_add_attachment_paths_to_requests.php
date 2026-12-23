<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_requests', function (Blueprint $table): void {
            $table->json('attachment_paths')->nullable()->after('attachment_path');
        });

        Schema::table('leave_requests', function (Blueprint $table): void {
            $table->json('attachment_paths')->nullable()->after('attachment_path');
        });

        Schema::table('attendance_requests', function (Blueprint $table): void {
            $table->text('reason')->nullable()->change();
            $table->string('attachment_path')->nullable()->change();
        });

        DB::table('attendance_requests')
            ->whereNotNull('attachment_path')
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    DB::table('attendance_requests')->where('id', $row->id)->update([
                        'attachment_paths' => json_encode([$row->attachment_path]),
                    ]);
                }
            });

        DB::table('leave_requests')
            ->whereNotNull('attachment_path')
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    DB::table('leave_requests')->where('id', $row->id)->update([
                        'attachment_paths' => json_encode([$row->attachment_path]),
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('attendance_requests', function (Blueprint $table): void {
            $table->dropColumn('attachment_paths');
        });

        Schema::table('leave_requests', function (Blueprint $table): void {
            $table->dropColumn('attachment_paths');
        });
    }
};
