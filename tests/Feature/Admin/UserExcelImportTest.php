<?php

use App\Enums\AuditAction;
use App\Enums\LocationStatus;
use App\Enums\LocationType;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Division;
use App\Models\LeaveBalance;
use App\Models\Location;
use App\Models\Shift;
use App\Models\ShiftPattern;
use App\Models\User;
use App\Models\UserShiftSchedule;
use App\Services\ExcelImportGuard;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

const USER_IMPORT_TEST_HEADERS = [
    'nik', 'name', 'email', 'role', 'office_code', 'join_date', 'employment_status', 'contract_end_date',
    'division_name', 'shift_pattern_name', 'job_position', 'organization', 'password', 'phone', 'nik_ktp',
    'birth_date', 'marital_status', 'religion', 'ktp_address', 'current_address', 'bank_account_number', 'bank_name',
];

/**
 * @param  array<string, mixed>  $overrides  Column => value for one data row.
 * @return list<mixed>
 */
function userImportRow(array $overrides = []): array
{
    $base = array_fill_keys(USER_IMPORT_TEST_HEADERS, null) + [];
    $base = array_merge($base, [
        'nik' => 'IMP001',
        'name' => 'Budi Import',
        'email' => 'budi.import@example.com',
        'role' => 'EMPLOYEE',
        'office_code' => 'JKT',
        'join_date' => '2026-01-05',
        'employment_status' => 'TETAP',
    ], $overrides);

    return array_values($base);
}

/**
 * @param  list<list<mixed>>  $dataRows
 */
function userImportXlsx(array $dataRows, ?array $header = null): UploadedFile
{
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    $allRows = [$header ?? USER_IMPORT_TEST_HEADERS, ...$dataRows];
    $sheet->fromArray($allRows, null, 'A1', true);

    // A previous Excel::download leaves the global StringValueBinder active; keep real numbers numeric.
    foreach ($allRows as $r => $row) {
        foreach (array_values($row) as $c => $value) {
            if (is_int($value) || is_float($value)) {
                $sheet->setCellValueExplicit([$c + 1, $r + 1], $value, DataType::TYPE_NUMERIC);
            }
        }
    }

    $path = tempnam(sys_get_temp_dir(), 'usr').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return new UploadedFile($path, 'karyawan.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
}

/**
 * @return array{0: User, 1: Location, 2: ShiftPattern}
 */
function userImportSetup(): array
{
    $shift = Shift::query()->create(['code' => 'IMPS', 'name' => 'Import Shift', 'start_time' => '08:00:00', 'end_time' => '16:00:00']);
    $pattern = ShiftPattern::query()->create([
        'name' => 'Pola Import',
        'mon_shift_id' => $shift->id,
        'tue_shift_id' => $shift->id,
        'wed_shift_id' => $shift->id,
        'thu_shift_id' => $shift->id,
        'fri_shift_id' => $shift->id,
        'is_active' => true,
    ]);
    $office = Location::factory()->create([
        'type' => LocationType::OFFICE,
        'status' => LocationStatus::ACTIVE,
        'code' => 'JKT',
        'name' => 'Kantor Jakarta',
        'default_shift_pattern_id' => $pattern->id,
    ]);
    $hr = User::factory()->create(['role' => UserRole::HR_ADMIN, 'office_location_id' => $office->id]);

    return [$hr, $office, $pattern];
}

function postUserImport(mixed $test, User $hr, UploadedFile $file, array $extra = []): TestResponse
{
    return $test->actingAs($hr)->post('/admin/users/import', ['file' => $file] + $extra, ['Accept' => 'application/json']);
}

test('user import template and guide each download as a single sheet xlsx with live references', function () {
    [$hr, , $pattern] = userImportSetup();
    Division::query()->create(['name' => 'Divisi Referensi', 'is_active' => true]);

    $template = $this->actingAs($hr)->get('/admin/users/import-template')->assertOk();
    $templateBook = IOFactory::load($template->baseResponse->getFile()->getPathname());
    $templateRows = $templateBook->getSheet(0)->toArray();

    expect($template->headers->get('content-disposition'))->toContain('template-import-karyawan.xlsx')
        ->and($templateBook->getSheetCount())->toBe(1)
        ->and($templateBook->getSheet(0)->getTitle())->toBe('Karyawan')
        ->and($templateRows[0])->toBe(USER_IMPORT_TEST_HEADERS)
        ->and($templateRows[1][4])->toBe('JKT');

    $guide = $this->actingAs($hr)->get('/admin/users/import-guide')->assertOk();
    $guideBook = IOFactory::load($guide->baseResponse->getFile()->getPathname());
    $guideRows = $guideBook->getSheet(0)->toArray();
    $guideText = json_encode($guideRows);

    expect($guide->headers->get('content-disposition'))->toContain('panduan-import-karyawan.xlsx')
        ->and($guideBook->getSheetCount())->toBe(1)
        ->and($guideBook->getSheet(0)->getTitle())->toBe('Panduan Karyawan')
        ->and($guideRows[0])->toBe(['Kolom / Referensi', 'Wajib', 'Aturan & Nilai Valid'])
        ->and($guideText)->toContain('JKT - Kantor Jakarta')
        ->and($guideText)->toContain('Divisi Referensi')
        ->and($guideText)->toContain($pattern->name)
        ->and($guideText)->toContain('BCA')
        ->and($guideBook->getSheet(0)->getColumnDimension('C')->getWidth())->toBe(70.0);
});

test('user import creates accounts with core columns and full personal data', function () {
    [$hr, $office] = userImportSetup();
    Division::query()->updateOrCreate(['name' => 'Operasional'], ['is_active' => true]);

    postUserImport($this, $hr, userImportXlsx([
        userImportRow(),
        userImportRow([
            'nik' => 'imp002',
            'name' => 'Siti Lengkap',
            'email' => 'Siti.Lengkap@example.com',
            'office_code' => 'jkt',
            'employment_status' => 'KONTRAK',
            'contract_end_date' => '2026-12-31',
            'division_name' => 'operasional',
            'shift_pattern_name' => 'pola import',
            'job_position' => 'Staff',
            'password' => 'RahasiaKuat123',
            'phone' => '+6281234567890',
            'nik_ktp' => '3201010101950002',
            'birth_date' => '1995-05-20',
            'marital_status' => 'MENIKAH',
            'religion' => 'ISLAM',
            'ktp_address' => 'Jl. KTP 1',
            'current_address' => 'Jl. Domisili 2',
            'bank_account_number' => '1234567890',
            'bank_name' => 'BCA',
        ]),
        [null, null, null],
    ]), ['default_password' => 'PasswordAwal123'])
        ->assertCreated()
        ->assertJsonPath('imported_count', 2);

    $core = User::query()->where('nik', 'IMP001')->firstOrFail();
    $full = User::query()->where('nik', 'IMP002')->firstOrFail();

    expect($core->must_change_password)->toBeTrue()
        ->and($core->email_verified_at)->not->toBeNull()
        ->and($core->is_active)->toBeTrue()
        ->and($core->office_location_id)->toBe($office->id)
        ->and(Hash::check('PasswordAwal123', $core->password))->toBeTrue()
        ->and(Hash::check('RahasiaKuat123', $full->password))->toBeTrue()
        ->and($full->email)->toBe('siti.lengkap@example.com')
        ->and($full->phone)->toBe('081234567890')
        ->and($full->nik_ktp)->toBe('3201010101950002')
        ->and($full->nik_ktp_hash)->toBe(User::nikKtpHash('3201010101950002'))
        ->and($full->division?->name)->toBe('Operasional')
        ->and($full->employment_status)->toBe('KONTRAK')
        ->and($full->contract_end_date?->toDateString())->toBe('2026-12-31')
        ->and(LeaveBalance::query()->whereIn('user_id', [$core->id, $full->id])->count())->toBe(2)
        ->and(UserShiftSchedule::query()->where('user_id', $core->id)->exists())->toBeTrue()
        ->and(UserShiftSchedule::query()->where('user_id', $full->id)->exists())->toBeTrue()
        ->and(AuditLog::query()->where('action', AuditAction::BULK_IMPORT)->where('reason', 'Impor Excel Karyawan')->where('entity', 'users')->count())->toBe(1);
});

test('user import hashes the default password once, reuses it, and writes one summary audit entry', function () {
    [$hr] = userImportSetup();

    postUserImport($this, $hr, userImportXlsx([
        userImportRow(['nik' => 'HSH001', 'email' => 'hsh1@example.com']),
        userImportRow(['nik' => 'HSH002', 'email' => 'hsh2@example.com']),
        userImportRow(['nik' => 'HSH003', 'email' => 'hsh3@example.com', 'password' => 'PasswordSendiri1']),
    ]), ['default_password' => 'PasswordAwal123'])->assertCreated()->assertJsonPath('imported_count', 3);

    $first = User::query()->where('nik', 'HSH001')->firstOrFail();
    $second = User::query()->where('nik', 'HSH002')->firstOrFail();
    $own = User::query()->where('nik', 'HSH003')->firstOrFail();

    // Identical hashes prove a single Hash::make; the 'hashed' cast must not re-hash it.
    expect(Hash::check('PasswordAwal123', $first->password))->toBeTrue()
        ->and($second->password)->toBe($first->password)
        ->and(Hash::check('PasswordSendiri1', $own->password))->toBeTrue()
        ->and(Hash::check('PasswordAwal123', $own->password))->toBeFalse();

    $audits = AuditLog::query()->where('action', AuditAction::BULK_IMPORT)->where('reason', 'Impor Excel Karyawan')->get();

    expect($audits)->toHaveCount(1)
        ->and((int) $audits->first()->record_id)->toBe(0)
        ->and($audits->first()->new_values['imported_count'])->toBe(3)
        ->and($audits->first()->new_values['niks'])->toBe(['HSH001', 'HSH002', 'HSH003']);
});

test('user import uses shift_pattern_name header and rejects the old shift_pattern_code header', function () {
    [$hr, , $pattern] = userImportSetup();

    $oldHeader = array_map(fn (string $column): string => $column === 'shift_pattern_name' ? 'shift_pattern_code' : $column, USER_IMPORT_TEST_HEADERS);
    postUserImport($this, $hr, userImportXlsx([userImportRow()], $oldHeader), ['default_password' => 'PasswordAwal123'])
        ->assertUnprocessable()->assertJsonValidationErrors('file');

    postUserImport($this, $hr, userImportXlsx([userImportRow(['nik' => 'PAT001', 'email' => 'pat1@example.com', 'shift_pattern_name' => strtoupper($pattern->name)])]), ['default_password' => 'PasswordAwal123'])
        ->assertCreated();

    expect(User::query()->where('nik', 'PAT001')->value('default_shift_pattern_id'))->toBe($pattern->id);

    $guide = $this->actingAs($hr)->get('/admin/users/import-guide')->assertOk();
    $guideText = json_encode(IOFactory::load($guide->baseResponse->getFile()->getPathname())->getSheet(0)->toArray());

    expect($guideText)->toContain('shift_pattern_name')->not->toContain('shift_pattern_code');
});

test('user import rejects plain numeric date cells outside the Excel serial range with a clear message', function () {
    [$hr] = userImportSetup();
    $before = User::query()->count();

    $errors = postUserImport($this, $hr, userImportXlsx([
        userImportRow(['join_date' => 20260105, 'birth_date' => 0]),
    ]), ['default_password' => 'PasswordAwal123'])->assertUnprocessable()->json('errors.file');

    expect($errors)->toBe([
        'Baris 2: Format tanggal join_date tidak valid (gunakan format YYYY-MM-DD atau sel Tanggal Excel, bukan angka polos seperti 20260105).',
        'Baris 2: Format tanggal birth_date tidak valid (gunakan format YYYY-MM-DD atau sel Tanggal Excel, bukan angka polos seperti 20260105).',
    ])->and(User::query()->count())->toBe($before);

    // A genuine Excel date serial (2026-01-05 = 46027) is still accepted.
    postUserImport($this, $hr, userImportXlsx([userImportRow(['nik' => 'DTE001', 'email' => 'dte1@example.com', 'join_date' => 46027])]), ['default_password' => 'PasswordAwal123'])
        ->assertCreated();

    expect(User::query()->where('nik', 'DTE001')->first()->join_date->toDateString())->toBe('2026-01-05');
});

test('user import turns a concurrent duplicate insert into a 422 instead of a 500', function () {
    [$hr] = userImportSetup();
    $before = User::query()->count();
    $armed = true;

    User::creating(function () use (&$armed): void {
        if ($armed) {
            $pdo = new PDOException('Duplicate entry');
            $pdo->errorInfo = ['23000', 1062, 'Duplicate entry'];

            throw new QueryException('testing', 'insert into users', [], $pdo);
        }
    });

    postUserImport($this, $hr, userImportXlsx([userImportRow(['nik' => 'RAC001', 'email' => 'rac1@example.com'])]), ['default_password' => 'PasswordAwal123'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.file.0', 'Data duplikat terdeteksi saat menyimpan karena ada impor/perubahan bersamaan. Muat ulang dan coba lagi.');

    $armed = false;

    expect(User::query()->count())->toBe($before);
});

test('user import template formats nik, phone, nik_ktp and bank account columns as text', function () {
    [$hr] = userImportSetup();

    $template = $this->actingAs($hr)->get('/admin/users/import-template')->assertOk();
    $sheet = IOFactory::load($template->baseResponse->getFile()->getPathname())->getSheet(0);

    foreach (['A2', 'M2', 'N2', 'O2', 'U2'] as $cell) {
        expect($sheet->getStyle($cell)->getNumberFormat()->getFormatCode())->toBe('@');
    }

    expect($sheet->getStyle('B2')->getNumberFormat()->getFormatCode())->not->toBe('@');
});

test('user import rejects numeric cells on text-only columns', function () {
    [$hr] = userImportSetup();
    $before = User::query()->count();

    $errors = postUserImport($this, $hr, userImportXlsx([
        userImportRow(['nik' => 12345, 'phone' => 81234567890, 'nik_ktp' => 3.201010101950001E+15, 'bank_account_number' => 1234567890, 'password' => 12345678]),
    ]), ['default_password' => 'PasswordAwal123'])->assertUnprocessable()->json('errors.file');

    foreach (['nik', 'phone', 'nik_ktp', 'bank_account_number', 'password'] as $column) {
        expect($errors)->toContain("Baris 2: Kolom {$column} harus diformat sebagai Teks agar angka 0 di depan tidak hilang.");
    }

    expect(User::query()->count())->toBe($before);
});

test('user import caps error messages at 50 and rejects more than 500 rows before validating', function () {
    [$hr] = userImportSetup();

    $invalid = [];
    for ($i = 1; $i <= 60; $i++) {
        $invalid[] = userImportRow(['nik' => "CAP{$i}", 'email' => "cap{$i}@example.com", 'office_code' => 'NOPE']);
    }

    $errors = postUserImport($this, $hr, userImportXlsx($invalid), ['default_password' => 'PasswordAwal123'])
        ->assertUnprocessable()->json('errors.file');

    expect($errors)->toHaveCount(51)
        ->and($errors[0])->toStartWith('Baris 2:')
        ->and($errors[50])->toBe('... dan 10 error lainnya.');

    $tooMany = [];
    for ($i = 1; $i <= 501; $i++) {
        $tooMany[] = userImportRow(['nik' => "BIG{$i}", 'email' => "big{$i}@example.com", 'office_code' => 'NOPE']);
    }

    postUserImport($this, $hr, userImportXlsx($tooMany), ['default_password' => 'PasswordAwal123'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.file', ['Maksimal 500 baris data per file.']);
});

test('user import ignores cells beyond row 505 and column V', function () {
    [$hr] = userImportSetup();

    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->fromArray([USER_IMPORT_TEST_HEADERS, userImportRow(['nik' => 'FLT001', 'email' => 'flt1@example.com'])], null, 'A1', true);
    $sheet->setCellValue('X2', 'diabaikan');
    $sheet->setCellValue('A600', 'JUNK');

    $path = tempnam(sys_get_temp_dir(), 'usr').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    postUserImport($this, $hr, new UploadedFile($path, 'karyawan.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true), ['default_password' => 'PasswordAwal123'])
        ->assertCreated()
        ->assertJsonPath('imported_count', 1);

    expect(User::query()->where('nik', 'FLT001')->exists())->toBeTrue()
        ->and(User::query()->where('nik', 'JUNK')->exists())->toBeFalse();
});

test('user import is all-or-nothing and reports Excel row numbers', function () {
    $this->withoutMiddleware(ThrottleRequests::class);

    [$hr] = userImportSetup();
    User::factory()->create(['nik' => 'EXIST01', 'email' => 'exist@example.com', 'nik_ktp' => '3201010101950009']);
    $before = User::query()->count();

    $cases = [
        'duplicate in file' => [
            [userImportRow(['nik' => 'DUP1', 'email' => 'a@example.com']), userImportRow(['nik' => 'dup1', 'email' => 'b@example.com'])],
            'Baris 3', 'duplikat',
        ],
        'duplicate email in file' => [
            [userImportRow(['nik' => 'E1', 'email' => 'same@example.com']), userImportRow(['nik' => 'E2', 'email' => 'SAME@example.com'])],
            'Baris 3', 'duplikat',
        ],
        'duplicate nik ktp in file' => [
            [userImportRow(['nik' => 'K1', 'email' => 'k1@example.com', 'nik_ktp' => '3201010101950010']), userImportRow(['nik' => 'K2', 'email' => 'k2@example.com', 'nik_ktp' => '3201010101950010'])],
            'Baris 3', 'duplikat',
        ],
        'nik exists in db' => [[userImportRow(['nik' => 'exist01'])], 'Baris 2', 'sudah terdaftar'],
        'email exists in db' => [[userImportRow(['email' => 'EXIST@example.com'])], 'Baris 2', 'sudah terdaftar'],
        'nik ktp exists in db' => [[userImportRow(['nik_ktp' => '3201010101950009'])], 'Baris 2', 'sudah terdaftar'],
        'kontrak without end date' => [[userImportRow(['employment_status' => 'KONTRAK'])], 'Baris 2', 'wajib diisi'],
        'unknown office' => [[userImportRow(['office_code' => 'XXX'])], 'Baris 2', 'kode cabang XXX'],
        'unknown division' => [[userImportRow(['division_name' => 'Tidak Ada'])], 'Baris 2', 'divisi Tidak Ada'],
        'unknown shift pattern' => [[userImportRow(['shift_pattern_name' => 'Tidak Ada'])], 'Baris 2', 'pola shift Tidak Ada'],
        'formula injection' => [[userImportRow(['name' => '=HYPERLINK("http://evil")'])], 'Baris 2', 'formula'],
        'invalid optional field' => [[userImportRow(['phone' => '12345'])], 'Baris 2', 'Nomor HP'],
        'invalid role' => [[userImportRow(['role' => 'SUPERUSER'])], 'Baris 2', 'Role'],
    ];

    foreach ($cases as $label => [$rows, $rowLabel, $needle]) {
        $response = postUserImport($this, $hr, userImportXlsx($rows), ['default_password' => 'PasswordAwal123'])
            ->assertUnprocessable();
        $messages = implode(' | ', $response->json('errors.file') ?? []);

        expect(str_contains($messages, $rowLabel) && str_contains($messages, $needle))
            ->toBeTrue("{$label}: {$messages}")
            ->and(User::query()->count())->toBe($before);
    }

    // Valid row mixed with an invalid row: nothing is stored.
    postUserImport($this, $hr, userImportXlsx([
        userImportRow(['nik' => 'GOOD1', 'email' => 'good1@example.com']),
        userImportRow(['nik' => 'BAD1', 'email' => 'bad1@example.com', 'office_code' => 'XXX']),
    ]), ['default_password' => 'PasswordAwal123'])->assertUnprocessable();

    expect(User::query()->count())->toBe($before)
        ->and(User::query()->where('nik', 'GOOD1')->exists())->toBeFalse();
});

test('user import requires a valid default password when a row has none', function () {
    [$hr] = userImportSetup();
    $before = User::query()->count();

    postUserImport($this, $hr, userImportXlsx([userImportRow()]))
        ->assertUnprocessable()->assertJsonValidationErrors('default_password');

    postUserImport($this, $hr, userImportXlsx([userImportRow()]), ['default_password' => 'pendek'])
        ->assertUnprocessable()->assertJsonValidationErrors('default_password');

    // Own password on every row: default_password is not needed, but must still pass the rule.
    postUserImport($this, $hr, userImportXlsx([userImportRow(['password' => 'pendek'])]))
        ->assertUnprocessable()
        ->assertJsonPath('errors.file.0', fn ($message): bool => str_starts_with($message, 'Baris 2:'));

    expect(User::query()->count())->toBe($before);

    postUserImport($this, $hr, userImportXlsx([userImportRow(['password' => 'RahasiaKuat123'])]))
        ->assertCreated();
});

test('user import rejects non-xlsx, wrong header, and empty files, and imports HR admin rows with explicit audit roles', function () {
    [$hr] = userImportSetup();
    $before = User::query()->count();

    postUserImport($this, $hr, UploadedFile::fake()->createWithContent('karyawan.csv', "nik,name\nA,B\n"))
        ->assertUnprocessable()->assertJsonValidationErrors('file');

    postUserImport($this, $hr, userImportXlsx([userImportRow()], ['kode', 'nama']), ['default_password' => 'PasswordAwal123'])
        ->assertUnprocessable()->assertJsonValidationErrors('file');

    postUserImport($this, $hr, userImportXlsx([]), ['default_password' => 'PasswordAwal123'])
        ->assertUnprocessable()->assertJsonValidationErrors('file');

    expect(User::query()->count())->toBe($before);

    postUserImport($this, $hr, userImportXlsx([userImportRow(['role' => 'HR_ADMIN'])]), ['default_password' => 'PasswordAwal123'])
        ->assertCreated();

    expect(User::query()->where('nik', 'IMP001')->value('role'))->toBe(UserRole::HR_ADMIN);

    $audit = AuditLog::query()->where('action', AuditAction::BULK_IMPORT)->where('reason', 'Impor Excel Karyawan')->latest('id')->firstOrFail();

    // Granting HR_ADMIN through import must be explicit in the audit trail.
    expect($audit->new_values['roles'])->toBe(['IMP001' => 'HR_ADMIN'])
        ->and($audit->new_values['hr_admin_count'])->toBe(1);
});

test('user import audit lists roles per nik and counts zero HR admins for employee-only batches', function () {
    [$hr] = userImportSetup();

    postUserImport($this, $hr, userImportXlsx([
        userImportRow(['nik' => 'ROL001', 'email' => 'rol1@example.com']),
        userImportRow(['nik' => 'ROL002', 'email' => 'rol2@example.com']),
    ]), ['default_password' => 'PasswordAwal123'])->assertCreated();

    $audit = AuditLog::query()->where('action', AuditAction::BULK_IMPORT)->where('reason', 'Impor Excel Karyawan')->latest('id')->firstOrFail();

    expect($audit->new_values['roles'])->toBe(['ROL001' => 'EMPLOYEE', 'ROL002' => 'EMPLOYEE'])
        ->and($audit->new_values['hr_admin_count'])->toBe(0);
});

test('user import messages are Indonesian for default password and contract end date', function () {
    [$hr] = userImportSetup();

    $default = postUserImport($this, $hr, userImportXlsx([userImportRow()]), ['default_password' => 'abc'])
        ->assertUnprocessable()->json('errors.default_password.0');

    expect($default)->toContain('Password default wajib diisi dan memenuhi aturan password')
        ->not->toContain('The ')->not->toContain('must be');

    $contract = postUserImport($this, $hr, userImportXlsx([
        userImportRow(['employment_status' => 'KONTRAK', 'join_date' => '2026-01-05', 'contract_end_date' => '2025-12-31']),
    ]), ['default_password' => 'PasswordAwal123'])->assertUnprocessable()->json('errors.file');

    expect($contract)->toBe(['Baris 2: Tanggal akhir kontrak harus setelah atau sama dengan tanggal masuk.']);
});

test('user import rejects a non-zip upload and a zip bomb before parsing the sheet XML', function () {
    [$hr] = userImportSetup();

    $fake = tempnam(sys_get_temp_dir(), 'fake').'.xlsx';
    file_put_contents($fake, 'not a zip');
    postUserImport($this, $hr, new UploadedFile($fake, 'karyawan.xlsx', null, null, true))
        ->assertUnprocessable()->assertJsonValidationErrors('file');

    $bomb = tempnam(sys_get_temp_dir(), 'bomb').'.xlsx';
    $zip = new ZipArchive;
    $zip->open($bomb, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('xl/worksheets/sheet1.xml', str_repeat('A', 40 * 1024 * 1024));
    $zip->close();
    expect(filesize($bomb))->toBeLessThan(2 * 1024 * 1024);
    expect(fn () => ExcelImportGuard::loadFirstSheet($bomb, 505, 'V'))->toThrow(RuntimeException::class, 'terlalu besar');

    postUserImport($this, $hr, new UploadedFile($bomb, 'karyawan.xlsx', null, null, true))
        ->assertUnprocessable()->assertJsonValidationErrors('file');
});

test('user import does not evaluate real formula cells and rejects them as formula injection', function () {
    [$hr] = userImportSetup();
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->fromArray([USER_IMPORT_TEST_HEADERS, userImportRow()], null, 'A1', true);
    $sheet->setCellValueExplicit('B2', '="Budi"&"X"', DataType::TYPE_FORMULA);
    $path = tempnam(sys_get_temp_dir(), 'frm').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    $response = postUserImport($this, $hr, new UploadedFile($path, 'karyawan.xlsx', null, null, true), ['default_password' => 'PasswordAwal123'])
        ->assertUnprocessable();

    expect(implode(' | ', $response->json('errors.file') ?? []))->toContain('formula')
        ->and(User::query()->where('email', 'budi.import@example.com')->exists())->toBeFalse();
});

test('user import default password message mentions 12 characters in production', function () {
    [$hr] = userImportSetup();

    app()->instance('env', 'production');
    $this->withoutMiddleware();

    postUserImport($this, $hr, userImportXlsx([userImportRow()]), ['default_password' => 'abc'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.default_password.0', fn ($message): bool => is_string($message) && str_contains($message, '12 karakter'));
});
