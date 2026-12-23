<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const ENCRYPTED_COLUMNS = ['nik_ktp', 'bank_account_number', 'ktp_address'];

    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['nik_ktp']);
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->text('nik_ktp')->nullable()->change();
            $table->text('bank_account_number')->nullable()->change();
            $table->text('ktp_address')->nullable()->change();
            $table->string('nik_ktp_hash', 64)->nullable()->unique()->after('nik_ktp');
        });

        DB::table('users')->orderBy('id')->chunkById(200, function ($users): void {
            foreach ($users as $user) {
                $update = [];

                foreach (self::ENCRYPTED_COLUMNS as $column) {
                    $value = $user->{$column};

                    if ($value !== null && $value !== '' && ! $this->isEncrypted($value)) {
                        $update[$column] = Crypt::encryptString($value);
                    }
                }

                $plainNik = $this->plain($user->nik_ktp);

                if ($plainNik !== null && $plainNik !== '') {
                    $update['nik_ktp_hash'] = hash_hmac('sha256', trim($plainNik), (string) config('app.key'));
                }

                if ($update !== []) {
                    DB::table('users')->where('id', $user->id)->update($update);
                }
            }
        });
    }

    public function down(): void
    {
        DB::table('users')->orderBy('id')->chunkById(200, function ($users): void {
            foreach ($users as $user) {
                $update = [];

                foreach (self::ENCRYPTED_COLUMNS as $column) {
                    $update[$column] = $this->plain($user->{$column});
                }

                DB::table('users')->where('id', $user->id)->update($update);
            }
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['nik_ktp_hash']);
            $table->dropColumn('nik_ktp_hash');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->string('nik_ktp', 16)->nullable()->change();
            $table->string('bank_account_number', 50)->nullable()->change();
            $table->unique('nik_ktp');
        });
    }

    private function isEncrypted(string $value): bool
    {
        try {
            Crypt::decryptString($value);

            return true;
        } catch (DecryptException) {
            return false;
        }
    }

    private function plain(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return $value;
        }
    }
};
