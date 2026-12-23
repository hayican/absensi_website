<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'mapping_key',
    'mapping_value',
    'description',
    'updated_by',
])]
class ExportMapping extends Model
{
    public const array BOOLEAN_KEYS = [
        'export_offday_overtime_to_export',
    ];

    /**
     * @var list<array{mapping_key: string, mapping_value: string, description: string}>
     */
    public const array DEFAULT_MAPPINGS = [
        ['mapping_key' => 'attendance_present', 'mapping_value' => 'H', 'description' => 'Hadir tepat waktu pada kolom Status Kehadiran'],
        ['mapping_key' => 'attendance_late', 'mapping_value' => 'TL', 'description' => 'Hadir terlambat pada kolom Status Kehadiran'],
        ['mapping_key' => 'attendance_absent', 'mapping_value' => 'A', 'description' => 'Tidak hadir tanpa keterangan atau ditolak HR'],
        ['mapping_key' => 'attendance_offday', 'mapping_value' => 'L', 'description' => 'Hari libur atau hari non-kerja'],
        ['mapping_key' => 'attendance_ganti_hari', 'mapping_value' => 'GH', 'description' => 'Libur pengganti (Ganti Hari)'],
        ['mapping_key' => 'attendance_overtime_offday', 'mapping_value' => 'LHL', 'description' => 'Masuk di hari libur yang disetujui HR'],
        ['mapping_key' => 'attendance_not_checked_in', 'mapping_value' => 'BA', 'description' => 'Hari ini belum absen (jam kerja belum selesai)'],
        ['mapping_key' => 'timeoff_annual', 'mapping_value' => 'CT', 'description' => 'Cuti Tahunan yang disetujui'],
        ['mapping_key' => 'timeoff_collective', 'mapping_value' => 'CB', 'description' => 'Cuti Bersama (masa kerja >= 1 tahun)'],
        ['mapping_key' => 'timeoff_collective_unpaid', 'mapping_value' => 'CBU', 'description' => 'Cuti Bersama (masa kerja < 1 tahun)'],
        ['mapping_key' => 'timeoff_izin', 'mapping_value' => 'IZ', 'description' => 'Izin yang disetujui'],
        ['mapping_key' => 'timeoff_sakit', 'mapping_value' => 'SK', 'description' => 'Sakit yang disetujui'],
        ['mapping_key' => 'export_offday_overtime_to_export', 'mapping_value' => 'true', 'description' => 'Tampilkan jam masuk di hari libur yang disetujui HR di kolom Masuk Hari Libur & Pulang Hari Libur'],
    ];

    public static function defaultValue(string $key): string
    {
        foreach (self::DEFAULT_MAPPINGS as $item) {
            if ($item['mapping_key'] === $key) {
                return $item['mapping_value'];
            }
        }

        return '';
    }

    public static function ensureDefaults(): void
    {
        foreach (self::DEFAULT_MAPPINGS as $item) {
            self::query()->firstOrCreate(
                ['mapping_key' => $item['mapping_key']],
                ['mapping_value' => $item['mapping_value'], 'description' => $item['description']]
            );
        }
    }

    /** @return BelongsTo<User, $this> */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
