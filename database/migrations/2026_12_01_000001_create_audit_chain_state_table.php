<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_chain_state', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('last_hash', 64)->nullable();
        });

        DB::table('audit_chain_state')->insert([
            'id' => 1,
            'last_hash' => DB::table('audit_logs')->orderByDesc('id')->value('row_hash'),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_chain_state');
    }
};
