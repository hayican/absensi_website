export const STATUS_HINTS: Record<string, string> = {
    PARTIALLY_CANCELLED:
        'Sebagian tanggal cuti/izin dibatalkan. Saldo cuti untuk tanggal tersebut dikembalikan otomatis.',
    'Sebagian dibatalkan':
        'Sebagian tanggal cuti/izin dibatalkan. Saldo cuti untuk tanggal tersebut dikembalikan otomatis.',
    SHARED_DEVICE:
        'Perangkat yang sama digunakan oleh lebih dari satu karyawan. Wajib ditinjau manual oleh HR.',
    'Perangkat dipakai bersama':
        'Perangkat yang sama digunakan oleh lebih dari satu karyawan. Wajib ditinjau manual oleh HR.',
    OUT_OF_RADIUS:
        'Lokasi GPS saat absen/kunjungan berada di luar radius yang ditentukan.',
    'Di luar radius':
        'Lokasi GPS saat absen/kunjungan berada di luar radius yang ditentukan.',
    OUT_OF_RADIUS_VISIT_OUT:
        'Lokasi GPS saat Visit-Out berada di luar radius toko.',
    'Visit Out di luar radius':
        'Lokasi GPS saat Visit-Out berada di luar radius toko.',
    LOW_GPS_ACCURACY:
        'Sinyal GPS kurang akurat saat mengambil lokasi, sehingga perlu catatan tambahan.',
    LOW_ACCURACY:
        'Sinyal GPS kurang akurat saat mengambil lokasi, sehingga perlu catatan tambahan.',
    'Akurasi rendah':
        'Sinyal GPS kurang akurat saat mengambil lokasi, sehingga perlu catatan tambahan.',
    'Sinyal GPS lemah':
        'Sinyal GPS kurang akurat saat mengambil lokasi, sehingga perlu catatan tambahan.',
    AUTO_CLOSED:
        'Absensi atau kunjungan ditutup otomatis karena melewati batas waktu.',
    'Ditutup otomatis':
        'Absensi atau kunjungan ditutup otomatis karena melewati batas waktu.',
    OFF_DAY_ATTENDANCE:
        'Karyawan hadir pada hari libur/off dan berpotensi memenuhi syarat Ganti Hari.',
    'Hadir di hari libur':
        'Karyawan hadir pada hari libur/off dan berpotensi memenuhi syarat Ganti Hari.',
    PENDING_NOO:
        'Toko baru diajukan karyawan lapangan dan menunggu verifikasi HR sebelum aktif.',
    PENDING_VERIFICATION:
        'Toko baru diajukan karyawan lapangan dan menunggu verifikasi HR sebelum aktif.',
    'Pengajuan Toko Baru':
        'Toko baru diajukan karyawan lapangan dan menunggu verifikasi HR sebelum aktif.',
    'Menunggu verifikasi':
        'Toko baru diajukan karyawan lapangan dan menunggu verifikasi HR sebelum aktif.',
};

export function getStatusHint(statusOrLabel?: string | null): string | null {
    if (!statusOrLabel) return null;
    return STATUS_HINTS[statusOrLabel] ?? null;
}
