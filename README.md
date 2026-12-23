<p align="center">
  <strong>🇮🇩 Bahasa Indonesia</strong> · <a href="./README.en.md">🇬🇧 English</a>
</p>

# Absensi Website

Aplikasi sistem absensi dan manajemen kehadiran karyawan berbasis web (**portofolio publik**) dengan fitur anti-fraud GPS & kamera langsung, kunjungan sales lapangan, manajemen cuti & ganti hari, rekap harian HR, ekspor laporan Excel multi-sheet, serta audit log append-only berbasis HMAC hash chain.

> **Catatan Portofolio:** Seluruh identitas perusahaan (**PT. Nusantara Demo**), nama cabang, alamat, koordinat peta, logo, dan akun demo di repositori ini adalah **data fiktif/dummy** untuk keperluan demonstrasi.

---

## Arsitektur & Teknologi

| Layer | Teknologi |
| --- | --- |
| **Backend** | PHP 8.5, Laravel 13, Laravel Fortify |
| **Frontend Bridge** | Inertia.js v3 + Laravel Wayfinder (type-safe routes) |
| **UI & Styling** | Svelte 5 (Runes), Tailwind CSS v4, `bits-ui`, Lucide Icons |
| **Peta & Lokasi** | Leaflet + OpenStreetMap (Nominatim Geocode & Google Maps Shortlink Parser) |
| **Ekspor/Impor Data** | `maatwebsite/excel` v4 (Excel/CSV sanitizer anti-formula injection) |
| **Media & Bukti** | `intervention/image` v4 (kompresi, strip EXIF, private signed URL) |
| **Database & Infra** | MySQL 8.4 (atau SQLite untuk pengujian cepat), Redis 7, Nginx, Docker Compose |
| **Testing & Quality** | Pest v5, PHPStan/Larastan, Laravel Pint, ESLint, `svelte-check`, GitHub Actions |

---

## Fitur Utama

### 1. Autentikasi, Keamanan & Kepatuhan
- Login menggunakan **NIK** atau **Email** (registrasi publik & reset password mandiri ditutup untuk kontrol internal HR).
- **Rate-limiting & account lockout** per kombinasi NIK + IP dengan fitur buka kunci oleh HR Admin.
- **Single active session** (mencegah berbagi sesi akun di banyak perangkat).
- Wajib ganti kata sandi pada login pertama (`must_change_password`) dengan validasi kompleksitas Bahasa Indonesia.
- Halaman **persetujuan privasi (UU PDP consent)** untuk akses GPS, kamera, dan dokumen pendukung.
- **Device cookie `httpOnly`** (`absensi_device_id`), security headers ketat (CSP, HSTS, `X-Frame-Options: DENY`), serta enkripsi kolom PII dengan blind index.
- Token sekali pakai (`TokenGuardService`) untuk sesi GPS & kamera langsung.

### 2. Absensi Kantor & Anti-Fraud
- Clock-in & clock-out berbasis **geofencing radius** (validasi jarak Haversine terhadap lokasi kantor aktif).
- **Selfie kamera langsung** (tanpa upload galeri) dengan kompresi client-side dan penyimpanan privat di `storage/app/private`.
- Deteksi anomali/spoofing (`AntiFraudService`) & flagging otomatis untuk ditinjau HR.
- Pengajuan koreksi/izin absensi manual dengan lampiran bukti & alur approval HR.
- Riwayat absensi & kalender kehadiran dengan indikator hari kerja, libur nasional/lokal, dan cuti.

### 3. Kunjungan Sales Lapangan
- Pencarian outlet terdaftar & pengajuan **NOO (New Open Outlet)** untuk diverifikasi HR.
- Alur **Visit In / Visit Out** dengan multi-kategori aktivitas (Cek Stok, Order Barang, Pajang Produk, Toko Tutup, dll.).
- Dukungan **kunjungan tempat bebas (free place)** dan promosi tempat menjadi outlet terdaftar.
- Watchlist kunjungan mencurigakan (durasi singkat/lokasi tidak wajar) dengan fitur review & dismiss.

### 4. Manajemen Cuti & Ganti Hari
- Pengajuan cuti/izin multi-hari dengan perhitungan saldo cuti otomatis (`base_quota`, prorata, cuti bersama, terpakai, pending, adjustment).
- Dukungan pembatalan sebagian tanggal (**partial cancel**) dengan pengembalian saldo otomatis.
- Pengajuan **Ganti Hari** & override jadwal shift karyawan oleh HR Admin.

### 5. Dashboard HR, Master Data & Ekspor
- Dashboard ringkasan kehadiran, antrean approval, pencarian global, dan **rekap harian** detail per karyawan/kunjungan.
- **Master Data lengkap**: Divisi, Kantor & Outlet (dengan **Leaflet Map Picker** + import Excel), Shift & Pola Shift, Hari Libur (nasional & lokal per cabang), Kategori Aktivitas, dan Profil Karyawan (wizard + import Excel).
- Konfigurasi **Export Mapping** & unduh laporan Excel/CSV multi-sheet.

### 6. Audit Log & Otomasi
- **Audit log append-only** dengan rantai hash **HMAC** (dan trigger MySQL pencegah `UPDATE`/`DELETE`).
- Notifikasi in-app & email penolakan absensi.
- Scheduled commands: penutupan otomatis absensi terlewat, generate jadwal shift, pemeliharaan saldo cuti tahunan, serta pruning file yatim & retensi data.

---

## Struktur Repositori

```text
app/
â”œâ”€â”€ Console/Commands/        # Job terjadwal (shift, auto-close, retention, maintenance)
â”œâ”€â”€ Enums/                   # Enum domain (role, status absensi, cuti, lokasi, audit)
â”œâ”€â”€ Exports/                 # Generator laporan Excel multi-sheet & tabular
â”œâ”€â”€ Http/
â”‚   â”œâ”€â”€ Controllers/
â”‚   â”‚   â”œâ”€â”€ Admin/           # Dashboard HR, review, recap, export, master data
â”‚   â”‚   â”œâ”€â”€ Attendance/      # Absen kantor, sales visit, riwayat, pengajuan absensi
â”‚   â”‚   â”œâ”€â”€ Auth/            # Consent UU PDP
â”‚   â”‚   â”œâ”€â”€ Leave/           # Cuti & ganti hari
â”‚   â”‚   â”œâ”€â”€ Security/        # Token GPS/kamera & signed URL bukti foto
â”‚   â”‚   â””â”€â”€ Settings/        # Profil & keamanan akun
â”‚   â””â”€â”€ Middleware/          # Active user, single session, consent, role, CSP headers
â”œâ”€â”€ Mail/ & Notifications/   # Notifikasi status & email
â”œâ”€â”€ Models/                  # Eloquent models
â””â”€â”€ Services/                # GeoLocation, AntiFraud, AuditLogger, TokenGuard, dll.
resources/js/
â”œâ”€â”€ components/              # Komponen UI (bits-ui/Tailwind), kamera, peta Leaflet
â”œâ”€â”€ layouts/                 # Layout Auth, App Sidebar (HR), dan Mobile Employee
â”œâ”€â”€ lib/                     # GPS client, kompresi gambar, izin perangkat, theme
â””â”€â”€ pages/                   # Halaman Inertia Svelte 5 (admin, office, auth, settings)
database/                    # 39 migrasi, factory, dan seeder data demo
tests/                       # 42 file automated tests (Pest v5)
```

---

## Cara Menjalankan secara Lokal

### Opsi A â€” Menggunakan PHP & Node Langsung (SQLite, Cepat)

**Prasyarat:** PHP `>= 8.3` (ekstensi `gd`, `mbstring`, `pdo_sqlite`/`pdo_mysql`, `zip`), Composer 2, Node.js `>= 22`.

```bash
# 1. Clone repositori
git clone https://github.com/hayican/absensi_website.git
cd absensi_website

# 2. Instal dependensi backend & frontend
composer install
npm install

# 3. Siapkan environment
cp .env.example .env
php artisan key:generate

# 4. Untuk development cepat dengan SQLite, sesuaikan di .env:
#    DB_CONNECTION=sqlite
#    CACHE_STORE=database
#    SESSION_DRIVER=database
#    QUEUE_CONNECTION=sync
#    SESSION_SECURE_COOKIE=false
touch database/database.sqlite

# 5. Jalankan migrasi & seeder data demo
php artisan migrate --seed

# 6. Build aset frontend (atau jalankan `npm run dev` untuk HMR)
npm run build

# 7. Jalankan server lokal
php artisan serve
```

Akses aplikasi di `http://localhost:8000`.

### Opsi B â€” Menggunakan Docker Compose (MySQL 8.4 + Redis 7 + Nginx)

```bash
cp .env.example .env
docker compose up -d --build
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate --seed
npm install && npm run build
```

Akses aplikasi di `http://localhost:8080`.

> Untuk development lokal dengan Mailpit, file `docker-compose.override.yml` akan otomatis ikut termuat saat menjalankan `docker compose up -d`.

---

## Akun Demo (Seeder)

Seluruh akun di bawah dibuat otomatis oleh `DatabaseSeeder` dengan kata sandi default **`password`** *(wajib diubah sebelum digunakan di lingkungan non-lokal)*:

| Role | NIK | Email | Cabang |
| --- | --- | --- | --- |
| **HR Admin** | `HR001` | `hr1@example.com` | Kantor Pusat (`JKT`, 5 hari kerja) |
| **HR Admin** | `HR002` | `hr2@example.com` | Cabang Barat (`BRW`, 6 hari kerja) |
| **Karyawan** | `OFF001` | `office@example.com` | Kantor Pusat (`JKT`) |
| **Sales / Karyawan** | `SLS001` | `sales@example.com` | Cabang Barat (`BRW`) |

---

## Pengujian & Pemeriksaan Kualitas

```bash
# Menjalankan test suite Pest (SQLite in-memory)
./vendor/bin/pest

# Menjalankan test suite Pest pada MySQL (termasuk verifikasi trigger audit log)
./vendor/bin/pest -c phpunit.mysql.xml

# Code formatting (PHP)
./vendor/bin/pint --test

# Static analysis (PHPStan/Larastan)
./vendor/bin/phpstan analyse

# Type check & lint frontend
npm run types:check
npm run check
```

---

## Catatan Keamanan

- Jangan pernah menyimpan atau mem-commit file `.env`, `APP_KEY`, `AUDIT_HMAC_KEY`, maupun file upload di `storage/app/private`.
- Set `SESSION_SECURE_COOKIE=true` dan `APP_DEBUG=false` di produksi.
- Isi `TRUSTED_PROXIES` secara spesifik dengan IP/CIDR reverse proxy Anda (jangan gunakan `*`).

---

## Lisensi

Dirilis di bawah lisensi **MIT**.
