<?php

namespace App\Http\Controllers\Admin\MasterData;

use App\Enums\AuditAction;
use App\Enums\LocationStatus;
use App\Enums\LocationType;
use App\Enums\UserRole;
use App\Enums\VisitStatus;
use App\Exports\TabularReportExport;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureSingleSession;
use App\Models\AttendanceLog;
use App\Models\Division;
use App\Models\LeaveRequest;
use App\Models\Location;
use App\Models\SalesVisit;
use App\Models\ShiftPattern;
use App\Models\User;
use App\Notifications\StatusChangedNotification;
use App\Services\AuditLogger;
use App\Services\CsvSanitizer;
use App\Services\ExcelImportGuard;
use App\Services\ImageEvidenceService;
use App\Services\LeaveBalanceService;
use App\Services\LoginThrottleService;
use App\Services\ShiftScheduleGeneratorService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class UserAdminController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly LeaveBalanceService $balanceService,
        private readonly ShiftScheduleGeneratorService $scheduleGenerator,
        private readonly LoginThrottleService $loginThrottle,
        private readonly ImageEvidenceService $imageEvidence,
        private readonly CsvSanitizer $csvSanitizer,
    ) {}

    public function requestConsent(Request $request): JsonResponse|RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'scope' => ['required', Rule::in(['all', 'user'])],
            'user_id' => ['required_if:scope,user', 'integer', Rule::exists('users', 'id')],
        ]);

        $scope = (string) $validated['scope'];

        if ($scope === 'user') {
            /** @var User $target */
            $target = User::query()->findOrFail((int) $validated['user_id']);

            if ($target->id === $actor->id) {
                abort(403, 'Tidak dapat mengirim permintaan perizinan ke akun sendiri.');
            }

            if (! $target->is_active) {
                throw ValidationException::withMessages([
                    'user_id' => ['Karyawan nonaktif tidak dapat dikirimi permintaan perizinan.'],
                ]);
            }

            $targets = collect([$target]);
        } else {
            $targets = User::query()
                ->where('is_active', true)
                ->where('id', '!=', $actor->id)
                ->get();
        }

        $targetIds = $targets->pluck('id')->all();
        $affectedCount = $targets->count();
        $subjectId = $scope === 'user' ? (int) $validated['user_id'] : null;

        DB::transaction(function () use ($targetIds, $actor, $scope, $affectedCount, $subjectId): void {
            User::query()->whereIn('id', $targetIds)->update(['consent_accepted_at' => null]);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'users',
                recordId: $subjectId ?? 0,
                action: AuditAction::UPDATE,
                oldValues: null,
                newValues: [
                    'action' => 'request_consent',
                    'scope' => $scope,
                    'affected_count' => $affectedCount,
                    'subject_type' => 'User',
                    'subject_id' => $subjectId,
                ],
                reason: 'Minta persetujuan ulang data pribadi',
            );
        });

        foreach ($targets as $targetUser) {
            $targetUser->notify(new StatusChangedNotification(
                title: 'Permintaan Persetujuan Data Pribadi',
                message: 'HR meminta Anda meninjau dan menyetujui ulang kebijakan persetujuan data pribadi.',
                url: route('consent.show'),
            ));
        }

        $message = 'Permintaan perizinan berhasil dikirim ke '.$affectedCount.' karyawan aktif.';

        return $request->expectsJson()
            ? response()->json(['ok' => true, 'affected_count' => $affectedCount, 'message' => $message])
            : back()->with('success', $message);
    }

    public function storeUser(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $this->normalizePhoneAndBank($request);

        $validated = $request->validate([
            'nik' => ['required', 'string', 'max:50', 'unique:users,nik'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'regex:/^08[0-9]{8,11}$/'],
            'nik_ktp' => ['required', 'digits:16', $this->uniqueNikKtp()],
            'birth_date' => ['required', 'date', 'before:today'],
            'marital_status' => ['required', Rule::in(['BELUM_MENIKAH', 'MENIKAH', 'CERAI_HIDUP', 'CERAI_MATI'])],
            'religion' => ['required', Rule::in(['ISLAM', 'KRISTEN_PROTESTAN', 'KATOLIK', 'HINDU', 'BUDDHA', 'KHONGHUCU'])],
            'ktp_address' => ['required', 'string', 'max:1000'],
            'current_address' => ['required', 'string', 'max:1000'],
            'password' => ['required', 'confirmed', 'string', app()->isProduction() ? Password::defaults() : 'min:8'],
            'role' => ['required', Rule::in(array_column(UserRole::cases(), 'value'))],
            'office_location_id' => [
                'required',
                'integer',
                Rule::exists('locations', 'id')
                    ->where('type', LocationType::OFFICE->value)
                    ->where('status', LocationStatus::ACTIVE->value),
            ],
            'default_shift_pattern_id' => [
                'nullable',
                'integer',
                Rule::exists('shift_patterns', 'id')->where('is_active', true),
            ],
            'join_date' => ['required', 'date'],
            'employment_status' => ['required', Rule::in(['KONTRAK', 'TETAP'])],
            'contract_end_date' => ['nullable', 'date', 'required_if:employment_status,KONTRAK', 'after_or_equal:join_date'],
            'bank_account_number' => ['required', 'string', 'digits_between:8,20'],
            'bank_name' => ['nullable', 'string', 'max:100', Rule::in(config('banks.list'))],
            'organization' => ['nullable', 'string', 'max:150'],
            'job_position' => ['nullable', 'string', 'max:150'],
            'division_id' => ['nullable', 'integer', Rule::exists('divisions', 'id')->where('is_active', true)],
            'reference_photo' => ['nullable', 'file', 'max:2048'],
        ], $this->userValidationMessages(), $this->userValidationAttributes());

        $role = UserRole::from((string) $validated['role']);

        if ($role === UserRole::HR_ADMIN) {
            $this->requireActorPassword($request, $actor);
        }

        $office = Location::query()->findOrFail((int) $validated['office_location_id']);
        $patternId = isset($validated['default_shift_pattern_id'])
            ? (int) $validated['default_shift_pattern_id']
            : ($office->default_shift_pattern_id ?? ShiftPattern::query()->where('is_active', true)->orderBy('id')->value('id'));

        if ($patternId === null) {
            throw ValidationException::withMessages([
                'default_shift_pattern_id' => ['Pola jadwal kerja wajib dipilih atau diatur pada kantor cabang.'],
            ]);
        }

        $division = isset($validated['division_id'])
            ? Division::query()->where('is_active', true)->findOrFail((int) $validated['division_id'])
            : null;

        $user = DB::transaction(function () use ($request, $validated, $actor, $role, $patternId, $division): User {
            $created = User::query()->create([
                'nik' => strtoupper(trim((string) $validated['nik'])),
                'email' => mb_strtolower(trim((string) $validated['email'])),
                'name' => trim((string) $validated['name']),
                'password' => Hash::make((string) $validated['password']),
                'must_change_password' => true,
                'role' => $role,
                'office_location_id' => (int) $validated['office_location_id'],
                'default_shift_pattern_id' => $patternId,
                'join_date' => (string) $validated['join_date'],
                'phone' => (string) $validated['phone'],
                'nik_ktp' => (string) $validated['nik_ktp'],
                'birth_date' => (string) $validated['birth_date'],
                'marital_status' => (string) $validated['marital_status'],
                'religion' => (string) $validated['religion'],
                'ktp_address' => (string) $validated['ktp_address'],
                'current_address' => (string) $validated['current_address'],
                'employment_status' => (string) $validated['employment_status'],
                'contract_end_date' => $validated['employment_status'] === 'KONTRAK' ? (string) $validated['contract_end_date'] : null,
                'bank_account_number' => (string) $validated['bank_account_number'],
                'bank_name' => $validated['bank_name'] ?? null,
                'organization' => $division !== null ? $division->name : ($validated['organization'] ?? null),
                'job_position' => $validated['job_position'] ?? null,
                'division_id' => $division !== null ? $division->id : null,
                'is_active' => true,
            ]);

            $created->forceFill(['email_verified_at' => now('UTC')])->save();

            if ($request->hasFile('reference_photo')) {
                $photoPath = $this->imageEvidence->storeReferencePhoto($request->file('reference_photo'), $created->id);
                $created->update(['reference_photo_url' => $photoPath]);
            }

            $nowJakarta = CarbonImmutable::now('Asia/Jakarta');
            $this->balanceService->ensureBalanceForYear($created, $nowJakarta->year, $nowJakarta);
            $this->scheduleGenerator->generateForUser($created);
            $this->audit->log(
                actorId: $actor->id,
                entity: 'users',
                recordId: $created->id,
                action: AuditAction::CREATE,
                newValues: ['nik' => $created->nik, 'role' => $created->role->value, 'office_location_id' => $created->office_location_id],
            );

            return $created;
        });

        return response()->json(['user' => $user->fresh()], 201);
    }

    private const USER_IMPORT_HEADERS = [
        'nik', 'name', 'email', 'role', 'office_code', 'join_date', 'employment_status', 'contract_end_date',
        'division_name', 'shift_pattern_name', 'job_position', 'organization', 'password', 'phone', 'nik_ktp',
        'birth_date', 'marital_status', 'religion', 'ktp_address', 'current_address', 'bank_account_number', 'bank_name',
    ];

    public function downloadUserImportTemplate(): BinaryFileResponse
    {
        $officeCode = Location::query()
            ->where('type', LocationType::OFFICE)
            ->where('status', LocationStatus::ACTIVE)
            ->whereNotNull('code')
            ->orderBy('id')
            ->value('code') ?? 'JKT';

        return Excel::download(
            new TabularReportExport('Karyawan', self::USER_IMPORT_HEADERS, rows: [[
                'EMP001', 'Budi Santoso', 'budi.santoso@example.com', 'EMPLOYEE', (string) $officeCode, '2026-01-05', 'TETAP', '',
                '', '', 'Staff Operasional', '', '', '081234567890', '3201010101950001',
                '1995-05-20', 'BELUM_MENIKAH', 'ISLAM', 'Jl. Contoh No. 1, Jakarta', 'Jl. Contoh No. 1, Jakarta', '1234567890', 'BCA',
            ]], textColumns: ['A', 'M', 'N', 'O', 'U']),
            'template-import-karyawan.xlsx',
            ExcelFormat::XLSX,
        );
    }

    public function downloadUserImportGuide(): BinaryFileResponse
    {
        $list = fn (iterable $items): string => collect($items)->implode('; ');

        $rows = [
            ['nik', 'Ya', 'NIK karyawan unik, maks 50 karakter (disimpan huruf besar).'],
            ['name', 'Ya', 'Nama lengkap, maks 255 karakter.'],
            ['email', 'Ya', 'Email unik yang valid.'],
            ['role', 'Ya', 'EMPLOYEE atau HR_ADMIN.'],
            ['office_code', 'Ya', 'Kode cabang kantor aktif (lihat referensi di bawah; tidak peka huruf besar/kecil).'],
            ['join_date', 'Ya', 'Tanggal masuk, format YYYY-MM-DD atau tanggal Excel.'],
            ['employment_status', 'Ya', 'KONTRAK atau TETAP.'],
            ['contract_end_date', 'Wajib jika KONTRAK', 'Tanggal akhir kontrak, >= join_date.'],
            ['division_name', 'Tidak', 'Nama divisi aktif (lihat referensi). Kosong = tanpa divisi.'],
            ['shift_pattern_name', 'Tidak', 'Nama pola shift aktif (lihat referensi). Kosong = pola default kantor.'],
            ['job_position', 'Tidak', 'Jabatan, maks 150 karakter.'],
            ['organization', 'Tidak', 'Organisasi, maks 150 karakter (diabaikan bila divisi diisi).'],
            ['password', 'Tidak', 'Password awal baris ini. Kosong = pakai default_password yang diisi saat unggah. Karyawan wajib menggantinya saat login pertama.'],
            ['phone', 'Tidak', 'Diawali 08, 10-13 digit. Format kolom sebagai Teks agar angka 0 tidak hilang.'],
            ['nik_ktp', 'Tidak', '16 digit & unik. Format kolom sebagai Teks.'],
            ['birth_date', 'Tidak', 'Tanggal lahir, sebelum hari ini.'],
            ['marital_status', 'Tidak', 'Lihat referensi status pernikahan.'],
            ['religion', 'Tidak', 'Lihat referensi agama.'],
            ['ktp_address', 'Tidak', 'Alamat KTP, maks 1000 karakter.'],
            ['current_address', 'Tidak', 'Alamat domisili, maks 1000 karakter.'],
            ['bank_account_number', 'Tidak', '8-20 digit angka. Format kolom sebagai Teks.'],
            ['bank_name', 'Tidak', 'Salah satu bank pada daftar referensi.'],
            ['Aturan file', '-', 'Format .xlsx maks 2 MB, 1-500 baris data, header baris 1 persis sesuai template. Semua baris harus valid; jika ada satu yang gagal, tidak ada yang disimpan.'],
            ['Referensi: Cabang', '-', $list(Location::query()->where('type', LocationType::OFFICE)->where('status', LocationStatus::ACTIVE)->whereNotNull('code')->orderBy('code')->get(['code', 'name'])->map(fn (Location $l): string => "{$l->code} - {$l->name}"))],
            ['Referensi: Divisi', '-', $list(Division::query()->where('is_active', true)->orderBy('name')->pluck('name'))],
            ['Referensi: Pola Shift', '-', $list(ShiftPattern::query()->where('is_active', true)->orderBy('name')->pluck('name'))],
            ['Referensi: Role', '-', implode('; ', array_column(UserRole::cases(), 'value'))],
            ['Referensi: Status Kerja', '-', 'KONTRAK; TETAP'],
            ['Referensi: Status Pernikahan', '-', 'BELUM_MENIKAH; MENIKAH; CERAI_HIDUP; CERAI_MATI'],
            ['Referensi: Agama', '-', 'ISLAM; KRISTEN_PROTESTAN; KATOLIK; HINDU; BUDDHA; KHONGHUCU'],
            ['Referensi: Bank', '-', $list(config('banks.list'))],
        ];

        return Excel::download(
            new TabularReportExport('Panduan Karyawan', ['Kolom / Referensi', 'Wajib', 'Aturan & Nilai Valid'], $rows, ['A' => 24, 'B' => 12, 'C' => 70]),
            'panduan-import-karyawan.xlsx',
            ExcelFormat::XLSX,
        );
    }

    public function importUsersExcel(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx', 'max:2048'],
            'default_password' => ['nullable', 'string'],
        ], [
            'file.required' => 'File Excel (.xlsx) wajib diunggah.',
            'file.mimes' => 'File harus berformat .xlsx.',
            'file.max' => 'Ukuran file maksimal 2 MB.',
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('file');

        try {
            // Bounded read: header + 500 data rows (+ slack so >500 is still detected), columns A..V.
            $sheet = ExcelImportGuard::loadFirstSheet($file->getRealPath(), 505, 'V');
            // Formulas stay literal (not evaluated) so a "=..." cell is caught by the formula-prefix check.
            $sheetRows = $sheet->toArray(null, false, false, false);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['file' => ['File Excel tidak dapat dibaca. Gunakan template resmi.']]);
        }

        $columnCount = count(self::USER_IMPORT_HEADERS);
        $header = array_map(fn ($cell): string => strtolower(trim((string) $cell)), array_slice(array_shift($sheetRows) ?? [], 0, $columnCount));
        if ($header !== self::USER_IMPORT_HEADERS) {
            throw ValidationException::withMessages([
                'file' => ['Header baris 1 harus: '.implode(', ', self::USER_IMPORT_HEADERS).'.'],
            ]);
        }

        $dateColumns = ['join_date', 'contract_end_date', 'birth_date'];
        $textColumns = ['nik', 'nik_ktp', 'phone', 'bank_account_number', 'password'];
        /** @var list<array<string, string|null>> $rows */
        $rows = [];
        $rowNumbers = [];
        $rowBadDates = [];
        $errors = [];
        foreach ($sheetRows as $index => $cells) {
            $cells = array_slice(array_pad($cells, $columnCount, null), 0, $columnCount);
            if (collect($cells)->every(fn ($cell): bool => $cell === null || trim((string) $cell) === '')) {
                continue;
            }

            foreach ($textColumns as $column) {
                if (ExcelImportGuard::isNumericCell($sheet, (int) array_search($column, self::USER_IMPORT_HEADERS, true) + 1, $index + 2)) {
                    $errors[] = 'Baris '.($index + 2).": Kolom {$column} harus diformat sebagai Teks agar angka 0 di depan tidak hilang.";
                }
            }

            /** @var array<string, string|null> $row */
            $row = [];
            $badDates = [];
            foreach (self::USER_IMPORT_HEADERS as $i => $column) {
                $cell = $cells[$i];
                if ($cell === null || (is_string($cell) && trim($cell) === '')) {
                    $row[$column] = null;
                } elseif (in_array($column, $dateColumns, true) && is_numeric($cell)) {
                    // Valid Excel serials span years 1900-2173; plain numbers like 20260105 fall outside.
                    if ((float) $cell < 1 || (float) $cell > 100000) {
                        $errors[] = 'Baris '.($index + 2).": Format tanggal {$column} tidak valid (gunakan format YYYY-MM-DD atau sel Tanggal Excel, bukan angka polos seperti 20260105).";
                        $badDates[] = $column;
                        $row[$column] = null;

                        continue;
                    }

                    $row[$column] = ExcelDate::excelToDateTimeObject((float) $cell)->format('Y-m-d');
                } elseif (is_float($cell) && floor($cell) === $cell) {
                    $row[$column] = number_format($cell, 0, '', '');
                } else {
                    $row[$column] = trim((string) $cell);
                }
            }

            if ($row['phone'] !== null) {
                $row['phone'] = User::normalizePhoneNumber((string) $row['phone']);
            }

            $rowBadDates[count($rows)] = $badDates;
            $rows[] = $row;
            $rowNumbers[] = $index + 2;
        }

        if ($rows === []) {
            throw ValidationException::withMessages(['file' => ['File tidak berisi baris data.']]);
        }

        if (count($rows) > 500) {
            throw ValidationException::withMessages(['file' => ['Maksimal 500 baris data per file.']]);
        }

        $passwordRule = app()->isProduction() ? Password::defaults() : 'min:8';
        $defaultPassword = (string) $request->input('default_password', '');
        if (collect($rows)->contains(fn (array $row): bool => $row['password'] === null)) {
            $defaultCheck = Validator::make(['default_password' => $defaultPassword], [
                'default_password' => ['required', 'string', $passwordRule],
            ]);

            if ($defaultCheck->fails()) {
                throw ValidationException::withMessages([
                    'default_password' => [app()->isProduction()
                        ? 'Password default wajib diisi dan memenuhi aturan password karena ada baris tanpa password (minimal 12 karakter dengan kombinasi huruf besar-kecil, angka, dan simbol).'
                        : 'Password default wajib diisi dan memenuhi aturan password karena ada baris tanpa password (minimal 8 karakter; di produksi wajib kombinasi huruf besar-kecil, angka, dan simbol).'],
                ]);
            }
        }

        $offices = Location::query()
            ->where('type', LocationType::OFFICE)
            ->where('status', LocationStatus::ACTIVE)
            ->whereNotNull('code')
            ->get()
            ->keyBy(fn (Location $location): string => mb_strtolower((string) $location->code));
        $divisions = Division::query()->where('is_active', true)->get()->keyBy(fn (Division $division): string => mb_strtolower($division->name));
        $patterns = ShiftPattern::query()->where('is_active', true)->orderBy('id')->get()->unique(fn (ShiftPattern $pattern): string => mb_strtolower($pattern->name))->keyBy(fn (ShiftPattern $pattern): string => mb_strtolower($pattern->name));
        $fallbackPatternId = ShiftPattern::query()->where('is_active', true)->orderBy('id')->value('id');

        $existingNiks = User::query()->whereIn('nik', collect($rows)->map(fn (array $row): string => strtoupper((string) $row['nik']))->all())->pluck('nik')->map(fn ($nik): string => strtoupper((string) $nik))->flip();
        $existingEmails = User::query()->whereIn('email', collect($rows)->map(fn (array $row): string => mb_strtolower((string) $row['email']))->all())->pluck('email')->map(fn ($email): string => mb_strtolower((string) $email))->flip();
        $existingKtpHashes = User::query()->whereIn('nik_ktp_hash', collect($rows)->filter(fn (array $row): bool => $row['nik_ktp'] !== null)->map(fn (array $row): string => User::nikKtpHash((string) $row['nik_ktp']))->all())->pluck('nik_ktp_hash')->flip();

        $messages = array_merge($this->userValidationMessages(), [
            'date_format' => ':attribute harus berformat YYYY-MM-DD.',
            'required_if' => ':attribute wajib diisi.',
        ]);
        $attributes = array_merge($this->userValidationAttributes(), [
            'office_code' => 'Kode cabang',
            'division_name' => 'Nama divisi',
            'shift_pattern_name' => 'Pola shift',
        ]);

        $seen = ['nik' => [], 'email' => [], 'nik_ktp' => []];
        $resolved = [];
        foreach ($rows as $i => $row) {
            $n = $rowNumbers[$i];
            $before = count($errors);

            $validator = Validator::make($row, [
                'nik' => ['required', 'string', 'max:50'],
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'email', 'max:255'],
                'role' => ['required', Rule::in(array_column(UserRole::cases(), 'value'))],
                'office_code' => ['required', 'string'],
                'join_date' => ['required', 'date_format:Y-m-d'],
                'employment_status' => ['required', Rule::in(['KONTRAK', 'TETAP'])],
                'contract_end_date' => ['nullable', 'date_format:Y-m-d', 'required_if:employment_status,KONTRAK', 'after_or_equal:join_date'],
                'division_name' => ['nullable', 'string'],
                'shift_pattern_name' => ['nullable', 'string'],
                'job_position' => ['nullable', 'string', 'max:150'],
                'organization' => ['nullable', 'string', 'max:150'],
                'password' => ['nullable', 'string', $passwordRule],
                'phone' => ['nullable', 'string', 'regex:/^08[0-9]{8,11}$/'],
                'nik_ktp' => ['nullable', 'digits:16'],
                'birth_date' => ['nullable', 'date_format:Y-m-d', 'before:today'],
                'marital_status' => ['nullable', Rule::in(['BELUM_MENIKAH', 'MENIKAH', 'CERAI_HIDUP', 'CERAI_MATI'])],
                'religion' => ['nullable', Rule::in(['ISLAM', 'KRISTEN_PROTESTAN', 'KATOLIK', 'HINDU', 'BUDDHA', 'KHONGHUCU'])],
                'ktp_address' => ['nullable', 'string', 'max:1000'],
                'current_address' => ['nullable', 'string', 'max:1000'],
                'bank_account_number' => ['nullable', 'string', 'digits_between:8,20'],
                'bank_name' => ['nullable', 'string', 'max:100', Rule::in(config('banks.list'))],
            ], $messages, $attributes);

            foreach ($validator->errors()->messages() as $field => $fieldMessages) {
                // The bad-date message above already explains this field.
                if (in_array($field, $rowBadDates[$i], true)) {
                    continue;
                }

                foreach ($fieldMessages as $message) {
                    $errors[] = "Baris {$n}: {$message}";
                }
            }

            foreach (['nik', 'name', 'email', 'job_position', 'organization', 'ktp_address', 'current_address', 'division_name', 'shift_pattern_name', 'office_code'] as $field) {
                if ($row[$field] !== null && $this->csvSanitizer->hasFormulaPrefix((string) $row[$field])) {
                    $errors[] = "Baris {$n}: karakter formula berbahaya terdeteksi pada kolom {$field}.";
                }
            }

            $office = $row['office_code'] !== null ? $offices->get(mb_strtolower((string) $row['office_code'])) : null;
            if ($row['office_code'] !== null && $office === null) {
                $errors[] = "Baris {$n}: kode cabang {$row['office_code']} tidak ditemukan atau tidak aktif.";
            }

            $division = null;
            if ($row['division_name'] !== null) {
                $division = $divisions->get(mb_strtolower((string) $row['division_name']));
                if ($division === null) {
                    $errors[] = "Baris {$n}: divisi {$row['division_name']} tidak ditemukan atau tidak aktif.";
                }
            }

            $patternId = null;
            if ($row['shift_pattern_name'] !== null) {
                $pattern = $patterns->get(mb_strtolower((string) $row['shift_pattern_name']));
                if ($pattern === null) {
                    $errors[] = "Baris {$n}: pola shift {$row['shift_pattern_name']} tidak ditemukan atau tidak aktif.";
                }
                $patternId = $pattern?->id;
            } elseif ($office !== null) {
                $patternId = $office->default_shift_pattern_id ?? $fallbackPatternId;
                if ($patternId === null) {
                    $errors[] = "Baris {$n}: pola jadwal kerja wajib dipilih atau diatur pada kantor cabang.";
                }
            }

            $keys = [
                'nik' => $row['nik'] !== null ? strtoupper((string) $row['nik']) : null,
                'email' => $row['email'] !== null ? mb_strtolower((string) $row['email']) : null,
                'nik_ktp' => $row['nik_ktp'],
            ];
            $labels = ['nik' => 'NIK', 'email' => 'Email', 'nik_ktp' => 'NIK KTP'];
            foreach ($keys as $field => $key) {
                if ($key === null || $key === '') {
                    continue;
                }

                $taken = match ($field) {
                    'nik' => $existingNiks->has($key),
                    'email' => $existingEmails->has($key),
                    default => $existingKtpHashes->has(User::nikKtpHash($key)),
                };

                if ($taken) {
                    $errors[] = "Baris {$n}: {$labels[$field]} {$key} sudah terdaftar.";
                } elseif (isset($seen[$field][$key])) {
                    $errors[] = "Baris {$n}: {$labels[$field]} {$key} duplikat dengan baris {$seen[$field][$key]}.";
                } else {
                    $seen[$field][$key] = $n;
                }
            }

            if (count($errors) === $before) {
                $resolved[$i] = [$office, $division, $patternId];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages(['file' => ExcelImportGuard::capErrors($errors)]);
        }

        // Hash once; the User 'hashed' cast leaves an already-hashed value untouched.
        $defaultHash = $defaultPassword !== '' ? Hash::make($defaultPassword) : null;

        try {
            $imported = DB::transaction(function () use ($rows, $resolved, $defaultHash, $actor): int {
                $nowJakarta = CarbonImmutable::now('Asia/Jakarta');
                $niks = [];
                $roles = [];

                foreach ($rows as $i => $row) {
                    [$office, $division, $patternId] = $resolved[$i];

                    $created = User::query()->create([
                        'nik' => strtoupper((string) $row['nik']),
                        'email' => mb_strtolower((string) $row['email']),
                        'name' => (string) $row['name'],
                        'password' => $row['password'] !== null ? Hash::make((string) $row['password']) : $defaultHash,
                        'must_change_password' => true,
                        'role' => UserRole::from((string) $row['role']),
                        'office_location_id' => $office->id,
                        'default_shift_pattern_id' => $patternId,
                        'join_date' => $row['join_date'],
                        'phone' => $row['phone'],
                        'nik_ktp' => $row['nik_ktp'],
                        'birth_date' => $row['birth_date'],
                        'marital_status' => $row['marital_status'],
                        'religion' => $row['religion'],
                        'ktp_address' => $row['ktp_address'],
                        'current_address' => $row['current_address'],
                        'employment_status' => $row['employment_status'],
                        'contract_end_date' => $row['employment_status'] === 'KONTRAK' ? $row['contract_end_date'] : null,
                        'bank_account_number' => $row['bank_account_number'],
                        'bank_name' => $row['bank_name'],
                        'organization' => $division !== null ? $division->name : $row['organization'],
                        'job_position' => $row['job_position'],
                        'division_id' => $division?->id,
                        'is_active' => true,
                    ]);

                    $created->forceFill(['email_verified_at' => now('UTC')])->save();
                    $this->balanceService->ensureBalanceForYear($created, $nowJakarta->year, $nowJakarta);
                    $this->scheduleGenerator->generateForUser($created);
                    $niks[] = $created->nik;
                    $roles[$created->nik] = $created->role->value;
                }

                // One summary entry keeps the audit_chain_state lock short for large batches.
                $this->audit->log(
                    actorId: $actor->id,
                    entity: 'users',
                    recordId: 0,
                    action: AuditAction::BULK_IMPORT,
                    newValues: [
                        'imported_count' => count($niks),
                        'niks' => $niks,
                        'roles' => $roles,
                        'hr_admin_count' => count(array_filter($roles, fn (string $role): bool => $role === UserRole::HR_ADMIN->value)),
                    ],
                    reason: 'Impor Excel Karyawan',
                );

                return count($niks);
            });
        } catch (QueryException $exception) {
            // SQLSTATE 23000: a concurrent import/change took the same NIK, email or NIK KTP.
            if (($exception->errorInfo[0] ?? $exception->getCode()) !== '23000') {
                throw $exception;
            }

            report($exception);

            throw ValidationException::withMessages([
                'file' => ['Data duplikat terdeteksi saat menyimpan karena ada impor/perubahan bersamaan. Muat ulang dan coba lagi.'],
            ]);
        }

        return response()->json(['imported_count' => $imported], 201);
    }

    public function updateUser(Request $request, User $user): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $this->normalizePhoneAndBank($request);

        if ($request->exists('nik')) {
            $request->merge(['nik' => strtoupper(trim((string) $request->input('nik')))]);
        }

        $validated = $request->validate([
            'nik' => ['sometimes', 'required', 'string', 'max:50', Rule::unique('users', 'nik')->ignore($user->id)],
            'name' => ['sometimes', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'regex:/^08[0-9]{8,11}$/'],
            'nik_ktp' => ['sometimes', 'nullable', 'digits:16', $this->uniqueNikKtp($user->id)],
            'birth_date' => ['sometimes', 'nullable', 'date', 'before:today'],
            'marital_status' => ['sometimes', 'nullable', Rule::in(['BELUM_MENIKAH', 'MENIKAH', 'CERAI_HIDUP', 'CERAI_MATI'])],
            'religion' => ['sometimes', 'nullable', Rule::in(['ISLAM', 'KRISTEN_PROTESTAN', 'KATOLIK', 'HINDU', 'BUDDHA', 'KHONGHUCU'])],
            'ktp_address' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'current_address' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'role' => ['sometimes', Rule::in(array_column(UserRole::cases(), 'value'))],
            'office_location_id' => [
                'sometimes',
                'integer',
                Rule::exists('locations', 'id')
                    ->where('type', LocationType::OFFICE->value)
                    ->where('status', LocationStatus::ACTIVE->value),
            ],
            'default_shift_pattern_id' => [
                'nullable',
                'integer',
                Rule::exists('shift_patterns', 'id')->where('is_active', true),
            ],
            'join_date' => ['sometimes', 'date'],
            'is_active' => ['sometimes', 'boolean'],
            'employment_status' => ['sometimes', 'nullable', Rule::in(['KONTRAK', 'TETAP'])],
            'contract_end_date' => ['sometimes', 'nullable', 'date'],
            'bank_account_number' => ['sometimes', 'nullable', 'string', 'digits_between:8,20'],
            'bank_name' => ['sometimes', 'nullable', 'string', 'max:100', Rule::in(array_values(array_unique([...config('banks.list'), $user->bank_name])))],
            'organization' => ['nullable', 'string', 'max:150'],
            'job_position' => ['nullable', 'string', 'max:150'],
            'division_id' => ['sometimes', 'nullable', 'integer', Rule::exists('divisions', 'id')->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $user->division_id))],
            'reference_photo' => ['nullable', 'file', 'max:2048'],
        ], $this->userValidationMessages(), $this->userValidationAttributes());

        $isSelf = $user->id === $actor->id;
        $touchesProtected = isset($validated['role'])
            || isset($validated['join_date'])
            || array_key_exists('is_active', $validated)
            || isset($validated['office_location_id'])
            || array_key_exists('default_shift_pattern_id', $validated)
            || $request->hasFile('reference_photo');

        if ($isSelf && $touchesProtected) {
            abort(403, 'Dilarang mengubah role, lokasi kantor, pola shift, tanggal masuk, foto referensi, atau status aktif akun sendiri.');
        }

        $finalRole = isset($validated['role'])
            ? UserRole::from((string) $validated['role'])
            : $user->role;

        if ($finalRole === UserRole::HR_ADMIN && $user->role !== UserRole::HR_ADMIN) {
            $this->requireActorPassword($request, $actor);
        }

        $finalEmployment = array_key_exists('employment_status', $validated)
            ? $validated['employment_status']
            : $user->employment_status;
        $finalJoinDate = isset($validated['join_date']) ? (string) $validated['join_date'] : $user->join_date->toDateString();

        if ($finalEmployment === 'TETAP') {
            $validated['contract_end_date'] = null;
        } elseif ($finalEmployment === 'KONTRAK') {
            $contractEnd = array_key_exists('contract_end_date', $validated)
                ? $validated['contract_end_date']
                : $user->contract_end_date?->toDateString();

            if ($contractEnd === null) {
                throw ValidationException::withMessages([
                    'contract_end_date' => ['Tanggal berakhir kontrak wajib diisi untuk status KONTRAK.'],
                ]);
            }

            if ($contractEnd < $finalJoinDate) {
                throw ValidationException::withMessages([
                    'contract_end_date' => ['Tanggal berakhir kontrak tidak boleh sebelum tanggal masuk.'],
                ]);
            }

            $validated['contract_end_date'] = $contractEnd;
        }

        $deactivatedUser = false;

        DB::transaction(function () use ($request, $user, $validated, $actor, &$deactivatedUser): void {
            $lockedUser = User::query()
                ->with('officeLocation')
                ->whereKey($user->id)
                ->lockForUpdate()
                ->firstOrFail();

            $oldRole = $lockedUser->role;
            $newRole = isset($validated['role']) ? UserRole::from((string) $validated['role']) : $lockedUser->role;
            $newActive = array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : $lockedUser->is_active;

            if (isset($validated['office_location_id'])
                && (int) $validated['office_location_id'] !== (int) $lockedUser->office_location_id
                && ! array_key_exists('default_shift_pattern_id', $validated)) {
                $newOffice = Location::query()->findOrFail((int) $validated['office_location_id']);
                $resolvedPattern = $newOffice->default_shift_pattern_id
                    ?? ShiftPattern::query()->where('is_active', true)->orderBy('id')->value('id');

                if ($resolvedPattern !== null) {
                    $validated['default_shift_pattern_id'] = $resolvedPattern;
                }
            }

            if (array_key_exists('division_id', $validated)) {
                $divisionId = $validated['division_id'] !== null ? (int) $validated['division_id'] : null;
                $division = $divisionId === null
                    ? null
                    : ($divisionId === $lockedUser->division_id
                        ? Division::query()->find($divisionId)
                        : Division::query()->where('is_active', true)->findOrFail($divisionId));
                if ($division !== null) {
                    $validated['organization'] = $division->name;
                } elseif ($lockedUser->division_id !== null) {
                    $validated['organization'] = null;
                }
            }

            $finalPatternId = array_key_exists('default_shift_pattern_id', $validated)
                ? ($validated['default_shift_pattern_id'] !== null ? (int) $validated['default_shift_pattern_id'] : null)
                : $lockedUser->default_shift_pattern_id;

            if ($finalPatternId === null
                && (array_key_exists('default_shift_pattern_id', $validated) || $newRole !== $oldRole)) {
                throw ValidationException::withMessages([
                    'default_shift_pattern_id' => ['Pola jadwal kerja wajib dipilih untuk semua role.'],
                ]);
            }

            // Protect minimum 2 active HR_ADMINs atomically under row locks
            if ($lockedUser->role === UserRole::HR_ADMIN && ($newRole !== UserRole::HR_ADMIN || ! $newActive)) {
                $remainingHrIds = User::query()
                    ->where('role', UserRole::HR_ADMIN)
                    ->where('is_active', true)
                    ->where('id', '!=', $lockedUser->id)
                    ->lockForUpdate()
                    ->pluck('id')
                    ->all();

                if (count($remainingHrIds) < 2) {
                    throw ValidationException::withMessages([
                        'role' => ['Gagal mengubah status akun. Sistem mewajibkan minimal 2 HR Admin aktif agar proses saling verifikasi (peer review) tetap berjalan. Silakan tunjuk atau aktifkan HR Admin pengganti terlebih dahulu.'],
                    ]);
                }
            }

            $timezone = $lockedUser->officeLocation->timezone ?? 'Asia/Jakarta';
            $todayLocal = CarbonImmutable::now('UTC')->setTimezone($timezone)->toDateString();

            // Prevent role change while an active session exists
            if ($newRole !== $oldRole) {
                $hasOpenVisit = SalesVisit::query()
                    ->where('user_id', $lockedUser->id)
                    ->where('visit_status', VisitStatus::IN_PROGRESS)
                    ->lockForUpdate()
                    ->exists();

                $hasOpenAttendance = AttendanceLog::query()
                    ->where('user_id', $lockedUser->id)
                    ->where('is_active_attempt', 1)
                    ->whereNull('clock_out_at')
                    ->lockForUpdate()
                    ->exists();

                if ($hasOpenVisit || $hasOpenAttendance) {
                    throw ValidationException::withMessages([
                        'role' => ['Tidak dapat mengubah role saat karyawan masih memiliki sesi absensi atau kunjungan berjalan.'],
                    ]);
                }
            }

            $oldValues = [
                'nik' => $lockedUser->nik,
                'role' => $lockedUser->role->value,
                'office_location_id' => $lockedUser->office_location_id,
                'default_shift_pattern_id' => $lockedUser->default_shift_pattern_id,
                'join_date' => $lockedUser->join_date->toDateString(),
                'is_active' => $lockedUser->is_active,
            ];

            $attributes = collect($validated)->except('reference_photo')->all();

            $patternChanged = array_key_exists('default_shift_pattern_id', $attributes)
                && (int) ($attributes['default_shift_pattern_id'] ?? 0) !== (int) ($lockedUser->default_shift_pattern_id ?? 0);
            $officeChanged = array_key_exists('office_location_id', $attributes)
                && (int) $attributes['office_location_id'] !== (int) $lockedUser->office_location_id;
            $joinDateChanged = isset($attributes['join_date'])
                && $attributes['join_date'] !== $lockedUser->join_date->toDateString();

            if (array_key_exists('is_active', $attributes)) {
                $attributes['deactivated_at'] = $newActive
                    ? null
                    : ($lockedUser->deactivated_at ?? now('UTC'));
            }

            $lockedUser->update($attributes);

            if ($request->hasFile('reference_photo')) {
                $photoPath = $this->imageEvidence->storeReferencePhoto($request->file('reference_photo'), $lockedUser->id);
                $lockedUser->update(['reference_photo_url' => $photoPath]);
            }

            if ($joinDateChanged) {
                $nowLocal = CarbonImmutable::now('UTC')->setTimezone($timezone);
                $joinYear = $nowLocal->year;
                $this->balanceService->ensureBalanceForYear($lockedUser->fresh(), $joinYear, $nowLocal);
                $this->balanceService->recalculateLeaveRequestDays($todayLocal, $lockedUser->id);
            }

            if ($patternChanged) {
                $this->scheduleGenerator->generateForUser($lockedUser->fresh());
            }

            if ($newRole !== $oldRole || $patternChanged || $officeChanged) {
                $this->balanceService->recalculateLeaveRequestDays($todayLocal, $lockedUser->id);
            }

            if (! $newActive) {
                $lockedUser->forceFill(['remember_token' => Str::random(60)])->save();
                if (config('session.driver') === 'database') {
                    DB::table((string) config('session.table', 'sessions'))
                        ->where('user_id', $lockedUser->id)
                        ->delete();
                }
                $deactivatedUser = true;
            }

            $this->audit->log(
                actorId: $actor->id,
                entity: 'users',
                recordId: $lockedUser->id,
                action: $newActive ? AuditAction::UPDATE : AuditAction::SOFT_DELETE,
                oldValues: $oldValues,
                newValues: [
                    'nik' => $lockedUser->nik,
                    'role' => $lockedUser->role->value,
                    'office_location_id' => $lockedUser->office_location_id,
                    'default_shift_pattern_id' => $lockedUser->default_shift_pattern_id,
                    'join_date' => $lockedUser->join_date->toDateString(),
                    'is_active' => $lockedUser->is_active,
                ],
            );
        });

        if ($deactivatedUser) {
            Cache::put(
                EnsureSingleSession::key($user->id),
                'revoked:'.Str::uuid(),
                now()->addMinutes((int) config('session.lifetime', 120)),
            );
        }

        return response()->json(['user' => $user->fresh()]);
    }

    public function destroyUser(Request $request, User $user): JsonResponse|RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($user->id === $actor->id) {
            abort(403, 'Dilarang menghapus akun sendiri.');
        }

        $validated = $request->validate([
            'force' => ['sometimes', 'boolean'],
            'confirmation' => ['nullable', 'string', 'max:255'],
        ]);
        $force = (bool) ($validated['force'] ?? false);
        $confirmation = $validated['confirmation'] ?? null;

        try {
            DB::transaction(function () use ($user, $actor, $force, $confirmation): void {
                $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

                if ($lockedUser->is_active) {
                    throw ValidationException::withMessages([
                        'user' => ['Nonaktifkan akun terlebih dahulu sebelum menghapus permanen.'],
                    ]);
                }

                if ($force) {
                    if ($confirmation !== 'HAPUS') {
                        throw ValidationException::withMessages([
                            'confirmation' => ['Ketik HAPUS untuk mengonfirmasi penghapusan permanen.'],
                        ]);
                    }

                    if ($lockedUser->role !== UserRole::EMPLOYEE) {
                        throw ValidationException::withMessages([
                            'user' => ['Akun HR Admin tidak dapat dihapus paksa beserta riwayat. Gunakan Nonaktifkan.'],
                        ]);
                    }

                } else {
                    $hasHistory = AttendanceLog::query()
                        ->where('user_id', $lockedUser->id)
                        ->lockForUpdate()
                        ->exists()
                        || SalesVisit::query()
                            ->where('user_id', $lockedUser->id)
                            ->lockForUpdate()
                            ->exists()
                        || LeaveRequest::query()
                            ->where('user_id', $lockedUser->id)
                            ->lockForUpdate()
                            ->exists()
                        || DB::table('attendance_requests')
                            ->where('user_id', $lockedUser->id)
                            ->lockForUpdate()
                            ->exists();

                    if ($hasHistory) {
                        throw ValidationException::withMessages([
                            'user' => ['Karyawan sudah memiliki riwayat absensi, cuti, atau kunjungan. Gunakan Nonaktifkan (Resign) agar data historis tetap terjaga.'],
                        ]);
                    }
                }

                if ($this->hasRestrictedUserReferences($lockedUser)) {
                    throw ValidationException::withMessages([
                        'user' => ['Karyawan masih menjadi referensi data audit, jadwal, cuti, atau kunjungan. Gunakan Nonaktifkan (Resign) agar data historis tetap terjaga.'],
                    ]);
                }

                if ($force) {
                    $filePaths = $this->collectUserFilePaths($lockedUser);
                    $deletedIds = [
                        'attendance_log_ids' => DB::table('attendance_logs')->where('user_id', $lockedUser->id)->pluck('id')->all(),
                        'sales_visit_ids' => DB::table('sales_visits')->where('user_id', $lockedUser->id)->pluck('id')->all(),
                        'leave_request_ids' => DB::table('leave_requests')->where('user_id', $lockedUser->id)->pluck('id')->all(),
                        'attendance_request_ids' => DB::table('attendance_requests')->where('user_id', $lockedUser->id)->pluck('id')->all(),
                    ];

                    $deletedCounts = [
                        'attendance_logs' => DB::table('attendance_logs')->where('user_id', $lockedUser->id)->delete(),
                        'leave_request_days' => DB::table('leave_request_days')->where('user_id', $lockedUser->id)->delete(),
                        'leave_requests' => DB::table('leave_requests')->where('user_id', $lockedUser->id)->delete(),
                        'attendance_requests' => DB::table('attendance_requests')->where('user_id', $lockedUser->id)->delete(),
                        'sales_visits' => DB::table('sales_visits')->where('user_id', $lockedUser->id)->delete(),
                        'leave_balances' => DB::table('leave_balances')->where('user_id', $lockedUser->id)->delete(),
                        'user_shift_schedules' => DB::table('user_shift_schedules')->where('user_id', $lockedUser->id)->delete(),
                        'notifications' => DB::table('notifications')
                            ->where('notifiable_type', $lockedUser->getMorphClass())
                            ->where('notifiable_id', $lockedUser->id)
                            ->delete(),
                        'sessions' => DB::table((string) config('session.table', 'sessions'))
                            ->where('user_id', $lockedUser->id)
                            ->delete(),
                        'password_reset_tokens' => DB::table('password_reset_tokens')
                            ->where('email', $lockedUser->email)
                            ->delete(),
                    ];

                    $this->audit->log(
                        actorId: $actor->id,
                        entity: 'users',
                        recordId: $lockedUser->id,
                        action: AuditAction::DELETE,
                        oldValues: $lockedUser->only(['nik', 'email', 'name', 'role', 'office_location_id', 'is_active']),
                        newValues: ['force' => true, 'deleted_records' => $deletedCounts, 'deleted_ids' => $deletedIds],
                        reason: 'Hapus permanen karyawan resign beserta riwayat',
                    );

                    $lockedUser->delete();

                    $this->deleteUserFiles($filePaths);
                } else {
                    DB::table('leave_balances')->where('user_id', $lockedUser->id)->delete();
                    DB::table('user_shift_schedules')->where('user_id', $lockedUser->id)->delete();
                    DB::table('notifications')
                        ->where('notifiable_type', $lockedUser->getMorphClass())
                        ->where('notifiable_id', $lockedUser->id)
                        ->delete();

                    DB::table((string) config('session.table', 'sessions'))
                        ->where('user_id', $lockedUser->id)
                        ->delete();
                    DB::table('password_reset_tokens')
                        ->where('email', $lockedUser->email)
                        ->delete();

                    $photoPath = $lockedUser->reference_photo_url;
                    if ($photoPath !== null) {
                        DB::afterCommit(fn () => $this->imageEvidence->delete($photoPath));
                    }

                    $this->audit->log(
                        actorId: $actor->id,
                        entity: 'users',
                        recordId: $lockedUser->id,
                        action: AuditAction::DELETE,
                        oldValues: $lockedUser->only(['nik', 'email', 'name', 'role', 'office_location_id', 'is_active']),
                        reason: 'Hapus akun karyawan tanpa riwayat',
                    );

                    $lockedUser->delete();
                }
            });
        } catch (QueryException $exception) {
            report($exception);

            throw ValidationException::withMessages([
                'user' => ['Akun karyawan gagal dihapus karena masih terkait data lain. Gunakan Nonaktifkan (Resign) agar data historis tetap terjaga.'],
            ]);
        }

        $message = $force
            ? 'Akun karyawan beserta riwayat berhasil dihapus permanen.'
            : 'Akun karyawan berhasil dihapus.';

        return $request->expectsJson()
            ? response()->json(['message' => $message])
            : back()->with('success', $message);
    }

    /**
     * Generic per-rule Indonesian messages; attribute-specific keys win over
     * generic rule keys, so every employee field reports in Bahasa Indonesia
     * even when APP_LOCALE=en.
     *
     * @return array<string, string>
     */
    private function userValidationMessages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'string' => ':attribute harus berupa teks yang valid.',
            'integer' => ':attribute harus berupa angka bulat.',
            'numeric' => ':attribute harus berupa angka.',
            'boolean' => ':attribute harus bernilai benar atau salah.',
            'email' => ':attribute harus berupa alamat email yang valid.',
            'digits' => ':attribute harus terdiri dari :digits digit angka.',
            'digits_between' => ':attribute harus terdiri dari :min sampai :max digit angka.',
            'date' => ':attribute harus berupa tanggal yang valid.',
            'before' => ':attribute harus sebelum tanggal :date.',
            'after_or_equal' => ':attribute harus setelah atau sama dengan tanggal :date.',
            'contract_end_date.after_or_equal' => 'Tanggal akhir kontrak harus setelah atau sama dengan tanggal masuk.',
            'in' => ':attribute yang dipilih tidak valid.',
            'enum' => ':attribute yang dipilih tidak valid.',
            'exists' => ':attribute yang dipilih tidak valid.',
            'unique' => ':attribute sudah digunakan.',
            'confirmed' => 'Konfirmasi :attribute tidak cocok.',
            'min' => ':attribute minimal :min karakter.',
            'max' => ':attribute maksimal :max karakter.',
            'file' => ':attribute harus berupa file yang valid.',
            'regex' => ':attribute formatnya tidak valid.',
            'required_if' => ':attribute wajib diisi.',
            'birth_date.before' => 'Tanggal lahir harus sebelum hari ini.',
            'phone.required' => 'Nomor HP wajib diisi.',
            'phone.regex' => 'Nomor HP harus diawali 08 dan terdiri dari 10–13 digit angka.',
            'bank_account_number.required' => 'Nomor rekening bank wajib diisi.',
            'bank_account_number.digits_between' => 'Nomor rekening bank harus terdiri dari 8–20 digit angka.',
            'reference_photo.max' => 'Ukuran foto referensi maksimal 2 MB.',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function userValidationAttributes(): array
    {
        return [
            'nik' => 'ID Karyawan',
            'email' => 'Email',
            'name' => 'Nama',
            'phone' => 'Nomor HP',
            'nik_ktp' => 'NIK KTP',
            'birth_date' => 'Tanggal lahir',
            'marital_status' => 'Status perkawinan',
            'religion' => 'Agama',
            'ktp_address' => 'Alamat KTP',
            'current_address' => 'Alamat domisili',
            'password' => 'Kata sandi',
            'password_confirmation' => 'Konfirmasi kata sandi',
            'role' => 'Role',
            'office_location_id' => 'Kantor cabang',
            'default_shift_pattern_id' => 'Pola jadwal shift',
            'join_date' => 'Tanggal masuk',
            'employment_status' => 'Status kepegawaian',
            'contract_end_date' => 'Tanggal akhir kontrak',
            'bank_account_number' => 'Nomor rekening bank',
            'bank_name' => 'Nama bank',
            'organization' => 'Organisasi',
            'job_position' => 'Jabatan',
            'division_id' => 'Divisi',
            'reference_photo' => 'Foto referensi',
            'is_active' => 'Status aktif',
        ];
    }

    private function normalizePhoneAndBank(Request $request): void
    {
        if ($request->filled('phone')) {
            $request->merge(['phone' => User::normalizePhoneNumber((string) $request->input('phone'))]);
        }

        if ($request->filled('bank_account_number')) {
            $request->merge(['bank_account_number' => trim((string) $request->input('bank_account_number'))]);
        }
    }

    private function hasRestrictedUserReferences(User $user): bool
    {
        return DB::table('audit_logs')
            ->where('actor_id', $user->id)
            ->lockForUpdate()
            ->exists()
            || DB::table('user_shift_schedules')
                ->where('created_by', $user->id)
                ->lockForUpdate()
                ->exists()
            || DB::table('leave_requests')
                ->where('reviewed_by', $user->id)
                ->lockForUpdate()
                ->exists()
            || DB::table('leave_request_days')
                ->where('cancelled_by', $user->id)
                ->lockForUpdate()
                ->exists()
            || DB::table('attendance_logs')
                ->where(fn ($query) => $query
                    ->where('clock_in_reviewed_by', $user->id)
                    ->orWhere('clock_out_reviewed_by', $user->id))
                ->lockForUpdate()
                ->exists()
            || DB::table('sales_visits')
                ->where('reviewed_by', $user->id)
                ->lockForUpdate()
                ->exists()
            || DB::table('export_mappings')
                ->where('updated_by', $user->id)
                ->lockForUpdate()
                ->exists();
    }

    /**
     * @return list<string>
     */
    private function collectUserFilePaths(User $user): array
    {
        /** @var array<string, true> $paths */
        $paths = [];

        $add = static function (mixed $path) use (&$paths): void {
            if (is_string($path) && $path !== '') {
                $paths[$path] = true;
            }
        };

        $add($user->reference_photo_url);

        foreach (DB::table('attendance_logs')->where('user_id', $user->id)->get(['clock_in_photo_url', 'clock_out_photo_url']) as $row) {
            $add($row->clock_in_photo_url);
            $add($row->clock_out_photo_url);
        }

        foreach (DB::table('sales_visits')->where('user_id', $user->id)->get(['visit_in_photo_url']) as $row) {
            $add($row->visit_in_photo_url);
        }

        foreach (['leave_requests', 'attendance_requests'] as $table) {
            foreach (DB::table($table)->where('user_id', $user->id)->get(['attachment_path', 'attachment_paths']) as $row) {
                $add($row->attachment_path);

                $decoded = json_decode((string) $row->attachment_paths, true);
                foreach (is_array($decoded) ? $decoded : [] as $path) {
                    $add($path);
                }
            }
        }

        return array_keys($paths);
    }

    /**
     * @param  list<string>  $paths
     */
    private function deleteUserFiles(array $paths): void
    {
        $delete = function () use ($paths): void {
            foreach ($paths as $path) {
                $this->imageEvidence->delete($path);
            }
        };

        // RefreshDatabase keeps the test transaction open, so afterCommit never fires there.
        if (app()->runningUnitTests()) {
            $delete();

            return;
        }

        DB::afterCommit($delete);
    }

    public const int HR_RESET_PENDING_MINUTES = 30;

    public static function hrResetPendingKey(int $userId): string
    {
        return "hr_password_reset_pending:{$userId}";
    }

    /**
     * Resetting another HR_ADMIN is two-step: the requester re-enters their own password, then a
     * different HR admin approves. With no other HR admin available only the first step applies.
     */
    public function resetPassword(Request $request, User $user): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($user->id === $actor->id) {
            abort(403, 'Dilarang mereset password akun sendiri lewat panel admin.');
        }

        $isHrTarget = $user->role === UserRole::HR_ADMIN;

        $validated = $request->validate([
            'new_password' => ['required', 'string', app()->isProduction() ? Password::defaults() : 'min:8'],
            'actor_password' => ['required', 'string'],
        ], ['actor_password.required' => 'Password Anda wajib diisi untuk mereset password akun lain.']);

        $this->assertActorPassword($actor, (string) $validated['actor_password']);

        if (! $isHrTarget) {
            $this->applyPasswordReset($user, Hash::make((string) $validated['new_password']), $actor);

            return response()->json(['message' => 'Password direset. Karyawan wajib mengganti password saat login berikutnya.']);
        }

        $hasSecondApprover = User::query()
            ->where('role', UserRole::HR_ADMIN)
            ->where('is_active', true)
            ->whereNotIn('id', [$actor->id, $user->id])
            ->exists();

        if (! $hasSecondApprover) {
            $this->applyPasswordReset($user, Hash::make((string) $validated['new_password']), $actor, ['approval' => 'step_up_only']);

            return response()->json(['message' => 'Password HR Admin direset. Wajib diganti saat login berikutnya.']);
        }

        Cache::put(self::hrResetPendingKey($user->id), [
            'requested_by' => $actor->id,
            'password_hash' => Hash::make((string) $validated['new_password']),
        ], now()->addMinutes(self::HR_RESET_PENDING_MINUTES));

        $this->audit->log(
            actorId: $actor->id,
            entity: 'users',
            recordId: $user->id,
            action: AuditAction::RESET_PASSWORD,
            newValues: ['status' => 'REQUESTED'],
        );

        return response()->json([
            'pending' => true,
            'message' => 'Permintaan reset dikirim. HR Admin lain harus menyetujui dalam '.self::HR_RESET_PENDING_MINUTES.' menit.',
        ], 202);
    }

    public function approveHrPasswordReset(Request $request, User $user): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($user->role !== UserRole::HR_ADMIN) {
            abort(422, 'Persetujuan hanya untuk reset password HR Admin.');
        }
        if ($user->id === $actor->id) {
            abort(403, 'Dilarang menyetujui reset password akun sendiri.');
        }

        $validated = $request->validate(['actor_password' => ['required', 'string']], ['actor_password.required' => 'Password Anda wajib diisi.']);
        $this->assertActorPassword($actor, (string) $validated['actor_password']);

        /** @var array{requested_by: int, password_hash: string}|null $pending */
        $pending = Cache::get(self::hrResetPendingKey($user->id));
        if ($pending === null) {
            abort(404, 'Tidak ada permintaan reset yang menunggu, atau sudah kedaluwarsa.');
        }
        if ($pending['requested_by'] === $actor->id) {
            abort(403, 'Permintaan harus disetujui HR Admin lain, bukan pemohon.');
        }

        Cache::forget(self::hrResetPendingKey($user->id));
        $this->applyPasswordReset($user, $pending['password_hash'], $actor, ['requested_by' => $pending['requested_by'], 'approval' => 'second_admin']);

        return response()->json(['message' => 'Reset password HR Admin disetujui. Wajib diganti saat login berikutnya.']);
    }

    /**
     * nik_ktp is stored encrypted, so uniqueness is checked on its blind index.
     */
    private function uniqueNikKtp(?int $ignoreUserId = null): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($ignoreUserId): void {
            $taken = User::query()
                ->where('nik_ktp_hash', User::nikKtpHash((string) $value))
                ->when($ignoreUserId !== null, fn ($query) => $query->where('id', '!=', $ignoreUserId))
                ->exists();

            if ($taken) {
                $fail('NIK KTP sudah terdaftar.');
            }
        };
    }

    /**
     * Step-up for granting HR_ADMIN: the acting HR must re-enter their own password.
     */
    private function requireActorPassword(Request $request, User $actor): void
    {
        $request->validate(
            ['actor_password' => ['required', 'string']],
            ['actor_password.required' => 'Password Anda wajib diisi untuk memberikan role HR Admin.'],
        );

        $this->assertActorPassword($actor, (string) $request->input('actor_password'));
    }

    private function assertActorPassword(User $actor, string $password): void
    {
        if (! Hash::check($password, (string) $actor->password)) {
            throw ValidationException::withMessages(['actor_password' => ['Password Anda salah.']]);
        }
    }

    /**
     * @param  array<string, mixed>  $auditExtra
     */
    private function applyPasswordReset(User $user, string $passwordHash, User $actor, array $auditExtra = []): void
    {
        $user->forceFill([
            'password' => $passwordHash,
            'must_change_password' => true,
            'remember_token' => Str::random(60),
        ])->save();

        if (config('session.driver') === 'database') {
            DB::table((string) config('session.table', 'sessions'))
                ->where('user_id', $user->id)
                ->delete();
        }

        Cache::put(
            EnsureSingleSession::key($user->id),
            'revoked:'.Str::uuid(),
            now()->addMinutes((int) config('session.lifetime', 120)),
        );
        $this->audit->log(
            actorId: $actor->id,
            entity: 'users',
            recordId: $user->id,
            action: AuditAction::RESET_PASSWORD,
            newValues: ['must_change_password' => true, ...$auditExtra],
        );
    }

    public function unlockUser(Request $request, User $user): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($user->id === $actor->id) {
            abort(403, 'Dilarang membuka kunci akun sendiri.');
        }

        $newVersion = $this->loginThrottle->unlockUser($user->id);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'users',
            recordId: $user->id,
            action: AuditAction::UNLOCK_ACCOUNT,
            newValues: ['user_lock_version' => $newVersion],
        );

        return response()->json(['lock_version' => $newVersion]);
    }
}
