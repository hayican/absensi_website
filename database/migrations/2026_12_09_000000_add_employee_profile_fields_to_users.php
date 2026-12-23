<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('phone', 30)->nullable()->after('name');
            $table->string('nik_ktp', 16)->nullable()->unique()->after('nik');
            $table->date('birth_date')->nullable()->after('phone');
            $table->string('marital_status', 30)->nullable()->after('birth_date');
            $table->string('religion', 30)->nullable()->after('marital_status');
            $table->text('ktp_address')->nullable()->after('religion');
            $table->text('current_address')->nullable()->after('ktp_address');
            $table->date('contract_end_date')->nullable()->after('join_date');
            $table->string('bank_account_number', 50)->nullable()->after('contract_end_date');
            $table->string('bank_name', 100)->nullable()->after('bank_account_number');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['nik_ktp']);
            $table->dropColumn([
                'phone', 'nik_ktp', 'birth_date', 'marital_status', 'religion',
                'ktp_address', 'current_address', 'contract_end_date',
                'bank_account_number', 'bank_name',
            ]);
        });
    }
};
