<?php

namespace App\Http\Controllers\Admin\MasterData;

use App\Enums\AuditAction;
use App\Enums\LocationStatus;
use App\Enums\LocationType;
use App\Exports\TabularReportExport;
use App\Http\Controllers\Controller;
use App\Models\AttendanceLog;
use App\Models\Holiday;
use App\Models\Location;
use App\Models\SalesVisit;
use App\Models\User;
use App\Notifications\StatusChangedNotification;
use App\Services\AuditLogger;
use App\Services\CsvSanitizer;
use App\Services\ExcelImportGuard;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class LocationController extends Controller
{
    private const OUTLET_IMPORT_HEADERS = ['code', 'name', 'address', 'latitude', 'longitude', 'radius_m', 'timezone'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly CsvSanitizer $csvSanitizer,
    ) {}

    public function searchAddress(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:3', 'max:200'],
        ], [
            'q.required' => 'Masukkan alamat atau nama tempat minimal 3 karakter.',
            'q.min' => 'Masukkan alamat atau nama tempat minimal 3 karakter.',
            'q.max' => 'Pencarian alamat maksimal 200 karakter.',
        ]);

        $query = preg_replace('/\s+/', ' ', trim((string) $validated['q'])) ?? '';
        if (mb_strlen($query) < 3) {
            throw ValidationException::withMessages([
                'q' => ['Masukkan alamat atau nama tempat minimal 3 karakter.'],
            ]);
        }

        if ($this->isGoogleMapsShortlink($query)) {
            return $this->resolveGoogleMapsShortlink($query);
        }

        $cacheKey = 'geocode:nominatim:v1:'.sha1(mb_strtolower($query));
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return response()->json(['results' => $cached]);
        }

        $appName = is_string(config('app.name')) && config('app.name') !== '' ? config('app.name') : 'AttendanceLSI';
        $appUrl = is_string(config('app.url')) && config('app.url') !== '' ? config('app.url') : 'https://localhost';

        try {
            $response = Http::timeout(6)
                ->withHeaders([
                    'User-Agent' => sprintf('%s/1.0 (%s)', $appName, $appUrl),
                    'Accept-Language' => 'id,en;q=0.8',
                ])
                ->acceptJson()
                ->get('https://nominatim.openstreetmap.org/search', [
                    'q' => $query,
                    'format' => 'jsonv2',
                    'limit' => 5,
                    'countrycodes' => 'id',
                ]);
        } catch (ConnectionException) {
            return response()->json([
                'message' => 'Layanan pencarian alamat sedang tidak dapat dihubungi. Pilih titik langsung di peta atau masukkan koordinat.',
            ], 503);
        }

        if (! $response->successful()) {
            return response()->json([
                'message' => 'Layanan pencarian alamat sedang sibuk. Coba lagi sebentar atau pilih titik langsung di peta.',
            ], 503);
        }

        $rawItems = $response->json();
        if (! is_array($rawItems)) {
            return response()->json([
                'message' => 'Layanan pencarian alamat mengembalikan respons tidak valid. Coba lagi atau pilih titik langsung di peta.',
            ], 503);
        }

        $results = [];
        foreach ($rawItems as $item) {
            if (! is_array($item)) {
                continue;
            }
            $latRaw = $item['lat'] ?? null;
            $lngRaw = $item['lon'] ?? null;
            $displayName = isset($item['display_name']) && is_string($item['display_name'])
                ? trim($item['display_name'])
                : '';

            if (! is_numeric($latRaw) || ! is_numeric($lngRaw) || $displayName === '') {
                continue;
            }

            $lat = round((float) $latRaw, 6);
            $lng = round((float) $lngRaw, 6);
            if ($lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0) {
                continue;
            }

            $results[] = [
                'display_name' => $displayName,
                'latitude' => $lat,
                'longitude' => $lng,
            ];
        }

        Cache::put($cacheKey, $results, now()->addMinutes(10));

        return response()->json(['results' => $results]);
    }

    private function isGoogleMapsShortlink(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return false;
        }

        if (mb_strtolower($parts['scheme']) !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return false;
        }

        $host = mb_strtolower($parts['host']);

        return $host === 'maps.app.goo.gl'
            || ($host === 'goo.gl' && str_starts_with((string) ($parts['path'] ?? ''), '/maps'));
    }

    private function isAllowedGoogleMapsUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return false;
        }

        if (mb_strtolower($parts['scheme']) !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return false;
        }

        return preg_match('/^(maps\.app\.goo\.gl|goo\.gl|(www\.|maps\.)?google\.(com|co\.id))$/', mb_strtolower($parts['host'])) === 1;
    }

    /**
     * @return array{latitude: float, longitude: float, display_name: string}|null
     */
    private function extractGoogleMapsCoordinates(string $url): ?array
    {
        $latLng = null;

        if (preg_match('/!3d(-?\d+(?:\.\d+)?)!4d(-?\d+(?:\.\d+)?)/', $url, $matches) === 1) {
            $latLng = [(float) $matches[1], (float) $matches[2]];
        } else {
            $queryString = (string) (parse_url($url, PHP_URL_QUERY) ?? '');
            parse_str($queryString, $queryParams);

            foreach (['q', 'query', 'll'] as $param) {
                $value = $queryParams[$param] ?? null;
                if (! is_string($value)) {
                    continue;
                }

                $value = trim((string) preg_replace('/^loc:/i', '', trim($value)));
                if (preg_match('/^(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)$/', $value, $matches) === 1) {
                    $latLng = [(float) $matches[1], (float) $matches[2]];
                    break;
                }
            }

            if ($latLng === null && preg_match('/@(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)/', $url, $matches) === 1) {
                $latLng = [(float) $matches[1], (float) $matches[2]];
            }
        }

        if ($latLng === null) {
            return null;
        }

        [$lat, $lng] = [round($latLng[0], 6), round($latLng[1], 6)];
        if ($lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0) {
            return null;
        }

        $displayName = 'Google Maps ('.$lat.', '.$lng.')';
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        if (preg_match('#/maps/place/([^/]+)#', $path, $matches) === 1) {
            $place = trim(str_replace('+', ' ', urldecode($matches[1])));
            if ($place !== '') {
                $displayName = $place;
            }
        }

        return ['latitude' => $lat, 'longitude' => $lng, 'display_name' => $displayName];
    }

    private function resolveGoogleMapsUrl(string $currentUrl, string $location): ?string
    {
        if (preg_match('#^https?://#i', $location) === 1) {
            return $location;
        }

        $parts = parse_url($currentUrl);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        if (str_starts_with($location, '//')) {
            return $parts['scheme'].':'.$location;
        }

        $base = $parts['scheme'].'://'.$parts['host'];

        return str_starts_with($location, '/') ? $base.$location : $base.'/'.ltrim($location, '/');
    }

    private function normalizedShortlinkKey(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return $url;
        }

        $normalized = mb_strtolower($parts['scheme']).'://'.mb_strtolower($parts['host']).((string) ($parts['path'] ?? ''));

        return isset($parts['query']) ? $normalized.'?'.$parts['query'] : $normalized;
    }

    private function resolveGoogleMapsShortlink(string $url): JsonResponse
    {
        $cacheKey = 'geocode:gmaps:v1:'.sha1($this->normalizedShortlinkKey($url));
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return response()->json(['results' => $cached]);
        }

        $current = $url;

        for ($hop = 0; $hop < 3; $hop++) {
            $found = $this->extractGoogleMapsCoordinates($current);
            if ($found !== null) {
                $results = [[
                    'display_name' => $found['display_name'],
                    'latitude' => $found['latitude'],
                    'longitude' => $found['longitude'],
                ]];
                Cache::put($cacheKey, $results, now()->addMinutes(10));

                return response()->json(['results' => $results]);
            }

            try {
                $response = Http::timeout(5)->withoutRedirecting()->get($current);
            } catch (ConnectionException) {
                return response()->json([
                    'message' => 'Layanan pencarian alamat sedang tidak dapat dihubungi. Pilih titik langsung di peta atau masukkan koordinat.',
                ], 503);
            }

            if (! in_array($response->status(), [301, 302, 303, 307, 308], true)) {
                break;
            }

            $location = (string) $response->header('Location');
            if ($location === '') {
                break;
            }

            $target = $this->resolveGoogleMapsUrl($current, $location);
            if ($target === null || ! $this->isAllowedGoogleMapsUrl($target)) {
                return response()->json([
                    'message' => 'Tautan Google Maps tidak valid atau mengarah ke tujuan yang tidak diizinkan.',
                ], 422);
            }

            $current = $target;
        }

        $found = $this->extractGoogleMapsCoordinates($current);
        if ($found !== null) {
            $results = [[
                'display_name' => $found['display_name'],
                'latitude' => $found['latitude'],
                'longitude' => $found['longitude'],
            ]];
            Cache::put($cacheKey, $results, now()->addMinutes(10));

            return response()->json(['results' => $results]);
        }

        return response()->json(['results' => []]);
    }

    public function storeLocation(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'type' => ['required', Rule::enum(LocationType::class)],
            'code' => ['nullable', 'string', 'max:50', 'unique:locations,code'],
            'name' => ['required', 'string', 'max:150'],
            'address' => ['required', 'string', 'max:1000'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'radius_m' => ['required', 'integer', 'min:10', 'max:2000'],
            'timezone' => ['required', 'string', Rule::in(['Asia/Jakarta', 'Asia/Makassar'])],
            'work_days' => ['required', 'array', 'min:1'],
            'work_days.*' => ['integer', 'between:1,7'],
            'default_shift_pattern_id' => ['nullable', 'integer', Rule::exists('shift_patterns', 'id')->where('is_active', true)],
        ]);

        $type = LocationType::from((string) $validated['type']);
        $code = isset($validated['code']) && trim((string) $validated['code']) !== ''
            ? strtoupper(trim((string) $validated['code']))
            : null;

        if ($type === LocationType::OFFICE && $code === null) {
            throw ValidationException::withMessages([
                'code' => ['Kode kantor wajib diisi.'],
            ]);
        }

        if ($type === LocationType::OUTLET && $code === null) {
            $code = $this->generateOutletCode();
        }

        $location = Location::query()->create([
            'code' => $code,
            'name' => trim((string) $validated['name']),
            'type' => $type,
            'address' => trim((string) $validated['address']),
            'latitude' => (float) $validated['latitude'],
            'longitude' => (float) $validated['longitude'],
            'radius_m' => (int) $validated['radius_m'],
            'timezone' => (string) $validated['timezone'],
            'work_days' => array_values(array_unique(array_map('intval', $validated['work_days']))),
            'default_shift_pattern_id' => $type === LocationType::OFFICE ? ($validated['default_shift_pattern_id'] ?? null) : null,
            'status' => LocationStatus::ACTIVE,
            'created_by' => $actor->id,
        ]);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'locations',
            recordId: $location->id,
            action: AuditAction::CREATE,
            newValues: $location->only(['code', 'name', 'type', 'radius_m', 'timezone', 'status']),
        );

        return response()->json(['location' => $location], 201);
    }

    public function updateLocation(Request $request, Location $location): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'code' => ['nullable', 'string', 'max:50', Rule::unique('locations', 'code')->ignore($location->id)],
            'name' => ['sometimes', 'string', 'max:150'],
            'address' => ['sometimes', 'string', 'max:1000'],
            'latitude' => ['sometimes', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'numeric', 'between:-180,180'],
            'radius_m' => ['sometimes', 'integer', 'min:10', 'max:2000'],
            'timezone' => ['sometimes', 'string', Rule::in(['Asia/Jakarta', 'Asia/Makassar'])],
            'work_days' => ['sometimes', 'array', 'min:1'],
            'work_days.*' => ['integer', 'between:1,7'],
            'status' => ['sometimes', Rule::enum(LocationStatus::class)],
            'default_shift_pattern_id' => ['sometimes', 'nullable', 'integer', Rule::exists('shift_patterns', 'id')->where('is_active', true)],
        ]);

        $location = DB::transaction(function () use ($location, $validated, $actor): Location {
            $locked = Location::query()->whereKey($location->id)->lockForUpdate()->firstOrFail();

            if (isset($validated['status']) && $validated['status'] === LocationStatus::INACTIVE->value && $locked->type === LocationType::OFFICE) {
                $hasActiveUsers = User::query()
                    ->where('office_location_id', $locked->id)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->count() > 0;

                if ($hasActiveUsers) {
                    throw ValidationException::withMessages([
                        'status' => ['Tidak dapat menonaktifkan kantor yang masih memiliki karyawan aktif.'],
                    ]);
                }
            }

            $old = $locked->only(['code', 'name', 'latitude', 'longitude', 'radius_m', 'timezone', 'status', 'default_shift_pattern_id']);
            if (array_key_exists('code', $validated)) {
                $trimmedCode = trim((string) ($validated['code'] ?? ''));
                if ($locked->type === LocationType::OFFICE && $trimmedCode === '') {
                    throw ValidationException::withMessages(['code' => ['Kode kantor wajib diisi.']]);
                }
                $validated['code'] = $trimmedCode !== '' ? strtoupper($trimmedCode) : null;
            }
            $prospectiveStatus = $validated['status'] ?? $locked->status->value;
            if ($locked->type === LocationType::OUTLET && $prospectiveStatus === LocationStatus::ACTIVE->value) {
                if (array_key_exists('code', $validated) && $validated['code'] === null) {
                    $validated['code'] = $locked->code ?? $this->generateOutletCode();
                } elseif (! array_key_exists('code', $validated) && $locked->code === null) {
                    $validated['code'] = $this->generateOutletCode();
                }
            }
            if (isset($validated['work_days'])) {
                $validated['work_days'] = array_values(array_unique(array_map('intval', $validated['work_days'])));
            }

            $locked->update($validated);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'locations',
                recordId: $locked->id,
                action: AuditAction::UPDATE,
                oldValues: $old,
                newValues: $locked->only(['code', 'name', 'latitude', 'longitude', 'radius_m', 'timezone', 'status']),
            );

            return $locked;
        });

        return response()->json(['location' => $location->fresh()]);
    }

    public function downloadOutletImportTemplate(): BinaryFileResponse
    {
        return Excel::download(
            new TabularReportExport('Outlet', self::OUTLET_IMPORT_HEADERS, rows: [
                ['OUT-001', 'Toko Contoh', 'Jl. Contoh No. 1, Jakarta', '-6.200000', '106.816666', '100', 'Asia/Jakarta'],
            ], textColumns: ['A']),
            'template-import-outlet.xlsx',
            ExcelFormat::XLSX,
        );
    }

    public function downloadOutletImportGuide(): BinaryFileResponse
    {
        return Excel::download(
            new TabularReportExport('Panduan Outlet', ['Kolom', 'Wajib', 'Aturan & Contoh'], [
                ['code', 'Ya', 'Kode unik outlet, maks 50 karakter. Contoh: OUT-001. Kode yang sudah ada akan diperbarui (status outlet tidak berubah).'],
                ['name', 'Ya', 'Nama outlet, maks 150 karakter. Contoh: Toko Contoh.'],
                ['address', 'Ya', 'Alamat lengkap, maks 1000 karakter. Contoh: Jl. Contoh No. 1, Jakarta.'],
                ['latitude', 'Ya', 'Angka antara -90 dan 90. Contoh: -6.200000.'],
                ['longitude', 'Ya', 'Angka antara -180 dan 180. Contoh: 106.816666.'],
                ['radius_m', 'Tidak', 'Radius absensi dalam meter, 10-2000. Kosong = 100.'],
                ['timezone', 'Ya', 'Asia/Jakarta atau Asia/Makassar.'],
                ['Batas file', '-', 'Format .xlsx, maksimal 2 MB, 1-500 baris data. Baris 1 wajib header sesuai template; baris kosong dilewati.'],
            ]),
            'panduan-import-outlet.xlsx',
            ExcelFormat::XLSX,
        );
    }

    public function importOutletsExcel(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx', 'max:2048'],
        ], [
            'file.required' => 'File Excel (.xlsx) wajib diunggah.',
            'file.mimes' => 'File harus berformat .xlsx.',
            'file.max' => 'Ukuran file maksimal 2 MB.',
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('file');

        try {
            // Bounded read: header + 500 data rows (+ slack so >500 is still detected), columns A..G.
            $sheet = ExcelImportGuard::loadFirstSheet($file->getRealPath(), 505, 'G');
            $sheetRows = $sheet->toArray(null, false, false, false);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['file' => ['File Excel tidak dapat dibaca. Gunakan template resmi.']]);
        }

        $header = array_map(fn ($cell): string => strtolower(trim((string) $cell)), array_slice(array_shift($sheetRows) ?? [], 0, 7));
        if ($header !== self::OUTLET_IMPORT_HEADERS) {
            throw ValidationException::withMessages([
                'file' => ['Header baris 1 harus: '.implode(', ', self::OUTLET_IMPORT_HEADERS).'.'],
            ]);
        }

        $rows = [];
        $rowNumbers = [];
        $errors = [];
        foreach ($sheetRows as $index => $cells) {
            $cells = array_slice(array_pad($cells, 7, null), 0, 7);
            if (collect($cells)->every(fn ($cell): bool => $cell === null || trim((string) $cell) === '')) {
                continue;
            }

            $row = array_combine(self::OUTLET_IMPORT_HEADERS, array_map(
                fn ($cell): ?string => $cell === null ? null : trim((string) $cell),
                $cells,
            ));
            $row['radius_m'] = $row['radius_m'] === '' ? null : $row['radius_m'];

            $rows[] = $row;
            $rowNumbers[] = $index + 2;
        }

        if ($rows === []) {
            throw ValidationException::withMessages(['file' => ['File tidak berisi baris data.']]);
        }

        // Cap the batch before any per-row validation work.
        if (count($rows) > 500) {
            throw ValidationException::withMessages(['file' => ['Maksimal 500 baris data per file.']]);
        }

        foreach ($rows as $i => $row) {
            $excelRow = $rowNumbers[$i];

            if (ExcelImportGuard::isNumericCell($sheet, 1, $excelRow)) {
                $errors[] = "Baris {$excelRow}: Kolom code harus diformat sebagai Teks agar angka 0 di depan tidak hilang.";
            }

            $validator = Validator::make($row, [
                'code' => ['required', 'string', 'max:50'],
                'name' => ['required', 'string', 'max:150'],
                'address' => ['required', 'string', 'max:1000'],
                'latitude' => ['required', 'numeric', 'between:-90,90'],
                'longitude' => ['required', 'numeric', 'between:-180,180'],
                'radius_m' => ['nullable', 'integer', 'min:10', 'max:2000'],
                'timezone' => ['required', 'string', Rule::in(['Asia/Jakarta', 'Asia/Makassar'])],
            ], [
                'required' => 'Kolom :attribute wajib diisi.',
                'max' => 'Kolom :attribute melebihi batas panjang/nilai maksimal.',
                'min' => 'Kolom :attribute di bawah nilai minimal.',
                'between' => 'Kolom :attribute di luar rentang yang diizinkan.',
                'numeric' => 'Kolom :attribute harus berupa angka.',
                'integer' => 'Kolom :attribute harus berupa bilangan bulat.',
                'in' => 'Kolom :attribute tidak valid.',
            ]);

            foreach ($validator->errors()->all() as $message) {
                $errors[] = "Baris {$excelRow}: {$message}";
            }

            foreach (['code', 'name', 'address'] as $field) {
                if ((string) $row[$field] !== '' && $this->csvSanitizer->hasFormulaPrefix((string) $row[$field])) {
                    $errors[] = "Baris {$excelRow}: karakter formula berbahaya terdeteksi pada kolom {$field}.";
                }
            }
        }

        $seen = [];
        foreach ($rows as $i => $row) {
            $code = strtoupper((string) $row['code']);
            if ($code === '') {
                continue;
            }
            if (isset($seen[$code])) {
                $errors[] = "Baris {$rowNumbers[$i]}: kode outlet {$code} duplikat dengan baris {$seen[$code]}.";
            } else {
                $seen[$code] = $rowNumbers[$i];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages(['file' => ExcelImportGuard::capErrors($errors)]);
        }

        $validated = ['rows' => $rows];
        $imported = 0;

        try {
            DB::transaction(function () use ($validated, $actor, &$imported): void {
                $importedCodes = [];
                $normalizedCodes = [];
                foreach ($validated['rows'] as $row) {
                    $normalizedCodes[] = strtoupper(trim((string) $row['code']));
                }

                $locationsByCode = Location::query()
                    ->whereIn('code', array_values(array_unique($normalizedCodes)))
                    ->get()
                    ->keyBy(fn (Location $loc): string => strtoupper((string) $loc->code));

                foreach ($validated['rows'] as $row) {
                    $code = strtoupper(trim((string) $row['code']));
                    /** @var Location|null $existing */
                    $existing = $locationsByCode->get($code);

                    if ($existing !== null && $existing->type !== LocationType::OUTLET) {
                        throw ValidationException::withMessages([
                            'file' => ["Kode {$code} sudah dipakai oleh lokasi kantor."],
                        ]);
                    }

                    $payload = [
                        'name' => trim((string) $row['name']),
                        'type' => LocationType::OUTLET,
                        'address' => trim((string) $row['address']),
                        'latitude' => (float) $row['latitude'],
                        'longitude' => (float) $row['longitude'],
                        'radius_m' => (int) ($row['radius_m'] ?? 100),
                        'timezone' => (string) ($row['timezone'] ?? 'Asia/Jakarta'),
                        'work_days' => [1, 2, 3, 4, 5, 6],
                    ];

                    // Import never changes the status of an existing outlet (keeps NOO verification and deactivation intact).
                    if ($existing !== null) {
                        $existing->update($payload);
                    } else {
                        $created = Location::query()->create(array_merge($payload, [
                            'status' => LocationStatus::ACTIVE,
                            'code' => $code,
                            'created_by' => $actor->id,
                        ]));
                        $locationsByCode->put($code, $created);
                    }
                    $importedCodes[] = $code;
                }

                // One summary entry keeps the audit_chain_state lock short for large batches.
                $this->audit->log(
                    actorId: $actor->id,
                    entity: 'locations',
                    recordId: 0,
                    action: AuditAction::BULK_IMPORT,
                    newValues: ['imported_count' => count($importedCodes), 'codes' => $importedCodes],
                    reason: 'Impor Excel Daftar Outlet',
                );
                $imported = count($importedCodes);
            });
        } catch (QueryException $exception) {
            // SQLSTATE 23000: a concurrent import took the same outlet code.
            if (($exception->errorInfo[0] ?? $exception->getCode()) !== '23000') {
                throw $exception;
            }

            report($exception);

            throw ValidationException::withMessages([
                'file' => ['Data duplikat terdeteksi saat menyimpan karena ada impor/perubahan bersamaan. Muat ulang dan coba lagi.'],
            ]);
        }

        return response()->json(['imported_count' => $imported]);
    }

    public function verifyNooOutlet(Request $request, Location $location): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if ($location->created_by !== null && $location->created_by === $actor->id) {
            abort(403, 'Dilarang memverifikasi Toko Baru yang Anda ajukan sendiri.');
        }

        if ($location->type !== LocationType::OUTLET) {
            abort(422, 'Lokasi bukan tipe OUTLET.');
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in([LocationStatus::ACTIVE->value, LocationStatus::INACTIVE->value])],
            'code' => ['nullable', 'string', 'max:50', Rule::unique('locations', 'code')->ignore($location->id)],
            'radius_m' => ['nullable', 'integer', 'min:10', 'max:2000'],
            'timezone' => ['nullable', 'string', Rule::in(['Asia/Jakarta', 'Asia/Makassar', 'Asia/Jayapura'])],
            'reject_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $newStatus = LocationStatus::from((string) $validated['status']);
        $rejectReason = trim((string) ($validated['reject_reason'] ?? ''));
        if ($newStatus === LocationStatus::INACTIVE && $rejectReason === '') {
            throw ValidationException::withMessages([
                'reject_reason' => ['Alasan penolakan wajib diisi saat menolak Toko Baru.'],
            ]);
        }

        $codeInput = isset($validated['code']) && trim((string) $validated['code']) !== ''
            ? strtoupper(trim((string) $validated['code']))
            : null;

        $updatedLocation = DB::transaction(function () use ($location, $actor, $newStatus, $rejectReason, $codeInput, $validated): Location {
            $locked = Location::query()
                ->with('creator')
                ->whereKey($location->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== LocationStatus::PENDING_VERIFICATION) {
                throw ValidationException::withMessages([
                    'location' => ['Hanya Toko Baru berstatus PENDING_VERIFICATION yang dapat diverifikasi.'],
                ]);
            }

            $old = ['status' => $locked->status->value, 'code' => $locked->code];

            $resolvedCode = $codeInput ?? $locked->code;
            if ($newStatus === LocationStatus::ACTIVE && $resolvedCode === null) {
                $resolvedCode = $this->generateOutletCode();
            }

            $locked->update([
                'status' => $newStatus,
                'code' => $resolvedCode,
                'radius_m' => (int) ($validated['radius_m'] ?? $locked->radius_m),
                'timezone' => (string) ($validated['timezone'] ?? $locked->timezone),
                'reject_reason' => $newStatus === LocationStatus::INACTIVE ? $rejectReason : null,
            ]);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'locations',
                recordId: $locked->id,
                action: AuditAction::UPDATE,
                oldValues: $old,
                newValues: ['status' => $locked->status->value, 'code' => $locked->code, 'timezone' => $locked->timezone],
                reason: $locked->reject_reason,
            );

            return $locked->fresh('creator');
        });

        if ($updatedLocation->creator !== null && $updatedLocation->creator->id !== $actor->id) {
            $updatedLocation->creator->notify(new StatusChangedNotification(
                title: $newStatus === LocationStatus::ACTIVE ? 'Toko Baru disetujui' : 'Toko Baru ditolak',
                message: $newStatus === LocationStatus::ACTIVE
                    ? "Pengajuan toko {$updatedLocation->name} kini ACTIVE dan bisa dikunjungi."
                    : "Pengajuan toko {$updatedLocation->name} ditolak: ".trim((string) $updatedLocation->reject_reason),
                url: '/attendance/sales',
            ));
        }

        return response()->json(['location' => $updatedLocation->unsetRelation('creator')]);
    }

    private function generateOutletCode(): string
    {
        do {
            $candidate = 'OUT-'.strtoupper(Str::random(5));
        } while (Location::query()->where('code', $candidate)->exists());

        return $candidate;
    }

    public function deactivateLocation(Request $request, Location $location): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $location = DB::transaction(function () use ($location, $actor): Location {
            $locked = Location::query()->whereKey($location->id)->lockForUpdate()->firstOrFail();

            if ($locked->type === LocationType::OFFICE) {
                $hasActiveUsers = User::query()
                    ->where('office_location_id', $locked->id)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->count() > 0;

                if ($hasActiveUsers) {
                    throw ValidationException::withMessages([
                        'location' => ['Tidak dapat menonaktifkan kantor yang masih memiliki karyawan aktif.'],
                    ]);
                }
            }

            $old = ['status' => $locked->status->value];
            $locked->update(['status' => LocationStatus::INACTIVE]);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'locations',
                recordId: $locked->id,
                action: AuditAction::SOFT_DELETE,
                oldValues: $old,
                newValues: ['status' => LocationStatus::INACTIVE->value],
            );

            return $locked;
        });

        return response()->json(['location' => $location->fresh()]);
    }

    public function destroyLocation(Request $request, Location $location): JsonResponse|RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        try {
            DB::transaction(function () use ($location, $actor): void {
                $locked = Location::query()->whereKey($location->id)->lockForUpdate()->firstOrFail();

                if ($locked->status === LocationStatus::ACTIVE) {
                    throw ValidationException::withMessages([
                        'location' => ['Nonaktifkan data terlebih dahulu sebelum menghapus permanen.'],
                    ]);
                }

                $inUse = SalesVisit::query()
                    ->where('outlet_location_id', $locked->id)
                    ->lockForUpdate()
                    ->exists()
                    || User::query()
                        ->where('office_location_id', $locked->id)
                        ->lockForUpdate()
                        ->exists()
                    || Holiday::query()
                        ->where('location_id', $locked->id)
                        ->lockForUpdate()
                        ->exists()
                    || AttendanceLog::query()
                        ->where('location_id', $locked->id)
                        ->lockForUpdate()
                        ->exists()
                    || AttendanceLog::query()
                        ->where('clock_out_location_id', $locked->id)
                        ->lockForUpdate()
                        ->exists();

                if ($inUse) {
                    throw ValidationException::withMessages([
                        'location' => ['Lokasi/toko sudah memiliki data kunjungan atau relasi terkait. Gunakan Nonaktifkan agar riwayat tetap terjaga.'],
                    ]);
                }

                $this->audit->log(
                    actorId: $actor->id,
                    entity: 'locations',
                    recordId: $locked->id,
                    action: AuditAction::DELETE,
                    oldValues: $locked->only(['code', 'name', 'type', 'status']),
                    reason: 'Hapus lokasi/toko tanpa relasi',
                );

                $locked->delete();
            });
        } catch (QueryException $exception) {
            report($exception);

            throw ValidationException::withMessages([
                'location' => ['Lokasi/toko gagal dihapus karena masih terkait data lain. Gunakan Nonaktifkan agar riwayat tetap terjaga.'],
            ]);
        }

        $message = 'Lokasi berhasil dihapus.';

        return $request->expectsJson()
            ? response()->json(['message' => $message])
            : back()->with('success', $message);
    }
}
