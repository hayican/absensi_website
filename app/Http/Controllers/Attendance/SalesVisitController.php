<?php

namespace App\Http\Controllers\Attendance;

use App\Enums\AttendanceSource;
use App\Enums\LocationStatus;
use App\Enums\LocationType;
use App\Enums\VerificationStatus;
use App\Enums\VisitStatus;
use App\Http\Controllers\Controller;
use App\Models\ActivityCategory;
use App\Models\AttendanceLog;
use App\Models\Location;
use App\Models\SalesVisit;
use App\Models\User;
use App\Notifications\StatusChangedNotification;
use App\Services\AntiFraudService;
use App\Services\AttendanceHelperService;
use App\Services\GeoLocationService;
use App\Services\ImageEvidenceService;
use App\Services\LeaveBalanceService;
use App\Services\ScheduleResolverService;
use App\Services\TokenGuardService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class SalesVisitController extends Controller
{
    public const MAX_CANCELS_PER_DAY = 3;

    public function __construct(
        private readonly GeoLocationService $geo,
        private readonly ScheduleResolverService $scheduleResolver,
        private readonly AntiFraudService $antiFraud,
        private readonly TokenGuardService $tokenGuard,
        private readonly ImageEvidenceService $imageEvidence,
        private readonly AttendanceHelperService $helper,
        private readonly LeaveBalanceService $balanceService,
    ) {}

    public function searchOutlets(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $queryText = trim((string) ($validated['q'] ?? ''));
        $lat = isset($validated['lat']) ? (float) $validated['lat'] : null;
        $lng = isset($validated['lng']) ? (float) $validated['lng'] : null;

        // shortcut: reads every matching outlet to rank the nearest 30; add a spatial index / bounding box when the outlet table outgrows a few thousand rows.
        $outlets = Location::query()
            ->where('type', LocationType::OUTLET)
            ->where(function ($query) use ($user): void {
                $query->where('status', LocationStatus::ACTIVE)
                    ->orWhere(function ($sub) use ($user): void {
                        $sub->where('status', LocationStatus::PENDING_VERIFICATION)
                            ->where('created_by', $user->id);
                    });
            })
            ->when($queryText !== '', function ($query) use ($queryText): void {
                $escapedQuery = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $queryText);
                $like = '%'.$escapedQuery.'%';
                $query->where(function ($sub) use ($like): void {
                    $sub->whereRaw("name LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("code LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("address LIKE ? ESCAPE '!'", [$like]);
                });
            })
            ->when($lat === null || $lng === null, fn ($query) => $query->limit(30))
            ->get(['id', 'code', 'name', 'address', 'radius_m', 'status', 'latitude', 'longitude'])
            ->map(function (Location $loc) use ($lat, $lng): array {
                $distance = ($lat !== null && $lng !== null)
                    ? $this->geo->haversineMeters($lat, $lng, (float) $loc->latitude, (float) $loc->longitude)
                    : null;

                return $this->serializeOutlet($loc, $distance);
            });

        if ($lat !== null && $lng !== null) {
            $outlets = $outlets->sortBy('distance_m');
        }

        return response()->json([
            'outlets' => $outlets->take(30)->values(),
        ]);
    }

    public function storeNoo(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->load('officeLocation');

        /** @var Location $homeOffice */
        $homeOffice = $user->officeLocation;
        $todayBranch = CarbonImmutable::now('UTC')->setTimezone($homeOffice->timezone)->toDateString();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'address' => ['required', 'string', 'max:500'],
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'accuracy_m' => ['required', 'numeric', 'min:0'],
            'timezone' => ['nullable', 'in:Asia/Jakarta,Asia/Makassar'],
            'confirm_duplicate' => ['nullable', 'boolean'],
        ]);

        if ((float) $validated['accuracy_m'] > 50.0) {
            throw ValidationException::withMessages([
                'accuracy_m' => ['Akurasi GPS untuk pengajuan Toko Baru wajib <= 50m. Silakan cari area terbuka dan muat ulang GPS.'],
            ]);
        }

        // created_at is UTC; the daily quota must follow the branch's calendar day.
        $dayStartUtc = CarbonImmutable::parse($todayBranch, $homeOffice->timezone)->startOfDay()->utc();
        $dayEndUtc = CarbonImmutable::parse($todayBranch, $homeOffice->timezone)->endOfDay()->utc();

        $lat = (float) $validated['lat'];
        $lng = (float) $validated['lng'];

        $result = DB::transaction(function () use ($user, $homeOffice, $dayStartUtc, $dayEndUtc, $lat, $lng, $validated): array {
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            $todayNooCount = Location::query()
                ->where('type', LocationType::OUTLET)
                ->where('created_by', $user->id)
                ->whereBetween('created_at', [$dayStartUtc, $dayEndUtc])
                ->count();

            if ($todayNooCount >= 5) {
                throw ValidationException::withMessages([
                    'noo' => ['Batas pengajuan Toko Baru maksimal 5 toko per hari.'],
                ]);
            }

            $nearby = Location::query()
                ->where('type', LocationType::OUTLET)
                ->whereIn('status', [LocationStatus::ACTIVE, LocationStatus::PENDING_VERIFICATION])
                ->whereBetween('latitude', [$lat - 0.001, $lat + 0.001])
                ->whereBetween('longitude', [$lng - 0.001, $lng + 0.001])
                ->get()
                ->map(function (Location $loc) use ($lat, $lng): array {
                    $distance = $this->geo->haversineMeters($lat, $lng, (float) $loc->latitude, (float) $loc->longitude);

                    return $this->serializeOutlet($loc, $distance);
                })
                ->filter(fn (array $item): bool => ($item['distance_m'] ?? 9999) <= 100.0)
                ->values();

            if ($nearby->isNotEmpty() && ! (bool) ($validated['confirm_duplicate'] ?? false)) {
                return [
                    'duplicate' => true,
                    'nearby_outlets' => $nearby,
                ];
            }

            $outlet = Location::query()->create([
                'code' => 'NOO-'.strtoupper(Str::random(6)),
                'name' => trim((string) $validated['name']),
                'type' => LocationType::OUTLET,
                'address' => trim((string) $validated['address']),
                'latitude' => $lat,
                'longitude' => $lng,
                'radius_m' => 100,
                'timezone' => (string) ($validated['timezone'] ?? $homeOffice->timezone),
                'work_days' => [1, 2, 3, 4, 5, 6],
                'status' => LocationStatus::PENDING_VERIFICATION,
                'created_by' => $user->id,
            ]);

            return [
                'duplicate' => false,
                'outlet' => $outlet,
            ];
        });

        if ($result['duplicate']) {
            return response()->json([
                'duplicate_warning' => true,
                'nearby_outlets' => $result['nearby_outlets'],
            ], 409);
        }

        StatusChangedNotification::notifyHrAdmins(
            $user->id,
            'Pengajuan Toko Baru',
            "{$user->name} mengajukan toko baru: {$result['outlet']->name}.",
            '/admin/master-data?tab=outlets',
        );

        return response()->json([
            'outlet' => $this->serializeOutlet($result['outlet'], 0.0),
        ], 201);
    }

    public function visitIn(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->load('officeLocation');

        $validated = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'outlet_location_id' => ['required_without:place_name', 'nullable', 'integer', 'exists:locations,id'],
            'place_name' => ['required_without:outlet_location_id', 'nullable', 'string', 'min:3', 'max:150'],
            'place_kind' => ['required_with:place_name', 'nullable', Rule::in(array_keys(SalesVisit::PLACE_KINDS))],
            'confirm_duplicate' => ['nullable', 'boolean'],
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'accuracy_m' => ['required', 'numeric', 'min:0'],
            'gps_session_token' => ['required', 'string'],
            'camera_token' => ['required', 'string'],
            'photo' => ['required', 'file', 'max:2048'],
            'notes' => [Rule::requiredIf(fn (): bool => $request->filled('place_name')), 'nullable', 'string', 'min:5', 'max:500'],
        ]);

        $idempotencyKey = (string) $validated['idempotency_key'];

        $existingByKey = SalesVisit::query()
            ->where('visit_in_idempotency_key', $idempotencyKey)
            ->first();

        if ($existingByKey !== null) {
            if ($existingByKey->user_id !== $user->id) {
                return response()->json(['message' => 'Idempotency key sudah digunakan oleh pengguna lain.'], 409);
            }

            return response()->json(['visit' => $this->employeeVisitPayload($existingByKey), 'idempotent_replay' => true]);
        }

        /** @var Location $homeOffice */
        $homeOffice = $user->officeLocation;
        $nowUtc = CarbonImmutable::now('UTC');
        $visitDate = $nowUtc->setTimezone($homeOffice->timezone)->toDateString();
        $isEffectiveWorkDay = $this->balanceService->isEffectiveWorkDay($user, $visitDate);

        $activeAttendance = AttendanceLog::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $visitDate)
            ->where('is_active_attempt', 1)
            ->first();

        if ($activeAttendance === null
            || ! in_array($activeAttendance->clock_in_status, [VerificationStatus::AUTO_APPROVED, VerificationStatus::PENDING_REVIEW, VerificationStatus::APPROVED], true)) {
            throw ValidationException::withMessages([
                'visit' => ['Clock-In aktif hari ini wajib dilakukan sebelum Visit-In.'],
            ]);
        }

        if ($activeAttendance->clock_out_at !== null || $activeAttendance->clock_out_status !== null) {
            throw ValidationException::withMessages([
                'visit' => ['Anda sudah Clock-Out hari ini; Visit-In tidak dapat dilakukan.'],
            ]);
        }

        if ($this->scheduleResolver->hasApprovedTimeOff($user->id, $visitDate)) {
            throw ValidationException::withMessages([
                'visit' => ['Anda tidak dapat berkunjung karena sedang dalam status Cuti/Izin/Sakit yang telah disetujui hari ini.'],
            ]);
        }

        $isFree = trim((string) ($validated['place_name'] ?? '')) !== '';
        $placeName = $isFree ? trim((string) $validated['place_name']) : null;
        $placeKind = $isFree ? (string) $validated['place_kind'] : null;
        $lat = (float) $validated['lat'];
        $lng = (float) $validated['lng'];
        $accuracyM = (float) $validated['accuracy_m'];

        if ($isFree) {
            $this->assertFreeVisitAllowed($user, $visitDate, $accuracyM);
            $nearby = $this->registeredOutletsNear($lat, $lng, self::FREE_VISIT_SUGGEST_RADIUS_M);
            if ($nearby->isNotEmpty() && ! (bool) ($validated['confirm_duplicate'] ?? false)) {
                return response()->json(['nearby_outlets' => $nearby, 'free_visit_nearby' => true], 409);
            }
            $outlet = Location::freeVisitPlaceholder($homeOffice->timezone);
            $centerLat = $lat;
            $centerLng = $lng;
        } else {
            /** @var Location $outlet */
            $outlet = Location::query()->findOrFail((int) $validated['outlet_location_id']);
            if ($outlet->type !== LocationType::OUTLET || $outlet->status === LocationStatus::INACTIVE) {
                throw ValidationException::withMessages([
                    'outlet_location_id' => ['Toko tidak aktif atau tidak valid.'],
                ]);
            }
            if ($outlet->status === LocationStatus::PENDING_VERIFICATION && $outlet->created_by !== $user->id) {
                throw ValidationException::withMessages([
                    'outlet_location_id' => ['Toko Baru masih menunggu verifikasi HR dan hanya dapat dikunjungi pengajunya.'],
                ]);
            }
            $centerLat = (float) $outlet->latitude;
            $centerLng = (float) $outlet->longitude;
        }

        $distanceM = $this->geo->haversineMeters($lat, $lng, $centerLat, $centerLng);

        $geoEval = $this->geo->evaluate(
            distanceM: $distanceM,
            accuracyM: $accuracyM,
            radiusM: $outlet->radius_m,
            isEntryPhase: false,
        );
        if ($isFree) {
            $geoEval['flags'] = array_values(array_diff($geoEval['flags'], ['EXACT_CENTER_COORDS']));
        }

        $isUnverifiedOutlet = $outlet->status === LocationStatus::PENDING_VERIFICATION;
        $notes = trim((string) ($validated['notes'] ?? ''));

        $gpsTokenResult = $this->tokenGuard->validateGpsSessionToken((string) $validated['gps_session_token'], $user->id);

        $this->tokenGuard->validateCameraToken((string) $validated['camera_token'], $user->id);

        $deviceId = $this->helper->resolveDeviceId($request);
        /** @var UploadedFile $photo */
        $photo = $request->file('photo');
        $photoPath = $this->imageEvidence->storeWatermarkedPhoto(
            file: $photo,
            userId: $user->id,
            nik: $user->nik,
            locationLabel: $placeName ?? $outlet->name,
            lat: $lat,
            lng: $lng,
            accuracyM: $accuracyM,
            serverTime: $nowUtc,
            timezone: $outlet->timezone,
            employeeName: $user->name,
            distanceM: $distanceM,
        );

        $idempotentReplay = false;

        try {
            $visit = DB::transaction(function () use (
                $user,
                $outlet,
                $visitDate,
                $nowUtc,
                $photoPath,
                $lat,
                $lng,
                $accuracyM,
                $distanceM,
                $deviceId,
                $request,
                $notes,
                $isFree,
                $placeName,
                $placeKind,
                $centerLat,
                $centerLng,
                $idempotencyKey,
                $geoEval,
                $gpsTokenResult,
                $isEffectiveWorkDay,
                $isUnverifiedOutlet,
                $validated,
                &$idempotentReplay,
            ): SalesVisit {
                User::query()->whereKey($user->id)->lockForUpdate()->first();

                $this->tokenGuard->validateGpsSessionToken((string) $validated['gps_session_token'], $user->id);
                $this->tokenGuard->validateCameraToken((string) $validated['camera_token'], $user->id);

                $existingIdempotent = SalesVisit::query()
                    ->where('user_id', $user->id)
                    ->where('visit_in_idempotency_key', $idempotencyKey)
                    ->first();
                if ($existingIdempotent !== null) {
                    $idempotentReplay = true;

                    return $existingIdempotent;
                }

                $lockedAttendance = AttendanceLog::query()
                    ->where('user_id', $user->id)
                    ->whereDate('work_date', $visitDate)
                    ->where('is_active_attempt', 1)
                    ->whereNull('clock_out_at')
                    ->whereNull('clock_out_status')
                    ->whereIn('clock_in_status', [VerificationStatus::AUTO_APPROVED, VerificationStatus::PENDING_REVIEW, VerificationStatus::APPROVED])
                    ->lockForUpdate()
                    ->first();

                if ($lockedAttendance === null) {
                    throw ValidationException::withMessages([
                        'visit' => ['Clock-In aktif hari ini wajib dilakukan sebelum Visit-In.'],
                    ]);
                }

                if ($this->scheduleResolver->hasApprovedTimeOff($user->id, $visitDate)) {
                    throw ValidationException::withMessages([
                        'visit' => ['Anda tidak dapat melakukan kunjungan karena sedang dalam status Cuti/Izin/Sakit yang telah disetujui hari ini.'],
                    ]);
                }
                $this->autoCloseStaleVisits($user->id, $visitDate);

                $hasInProgress = SalesVisit::query()
                    ->where('user_id', $user->id)
                    ->where('visit_status', VisitStatus::IN_PROGRESS)
                    ->exists();

                if ($hasInProgress) {
                    throw ValidationException::withMessages([
                        'visit' => ['Anda masih memiliki kunjungan yang sedang berjalan. Selesaikan Visit Out terlebih dahulu.'],
                    ]);
                }

                $this->helper->cancelPendingLeaveDayOnPresence($user->id, $visitDate);

                $fraud = $this->antiFraud->evaluate(
                    userId: $user->id,
                    localDate: $visitDate,
                    lat: $lat,
                    lng: $lng,
                    accuracyM: $accuracyM,
                    nowUtc: $nowUtc,
                    deviceId: $deviceId,
                    isInsideRadius: $distanceM <= $outlet->radius_m,
                    isStaleTimestamp: $gpsTokenResult['stale'],
                    currentOutletId: $outlet->id,
                );

                $flags = [...$geoEval['flags'], ...$fraud['flags']];
                if (! $isEffectiveWorkDay) {
                    $flags[] = 'OFF_DAY_ATTENDANCE';
                }
                if ($isUnverifiedOutlet) {
                    $flags[] = 'UNVERIFIED_OUTLET';
                }
                if ($isFree) {
                    $flags[] = 'FREE_PLACE';
                }
                $flags = array_values(array_unique($flags));

                $created = SalesVisit::query()->create([
                    'user_id' => $user->id,
                    'outlet_location_id' => $outlet->id,
                    'outlet_lat' => $centerLat,
                    'outlet_lng' => $centerLng,
                    'outlet_radius_m' => $outlet->radius_m,
                    'place_name' => $placeName,
                    'place_kind' => $placeKind,
                    'source' => AttendanceSource::APP,
                    'visit_date' => $visitDate,
                    'visit_in_at' => $nowUtc,
                    'visit_in_photo_url' => $photoPath,
                    'visit_in_lat' => $lat,
                    'visit_in_lng' => $lng,
                    'visit_in_accuracy_m' => $accuracyM,
                    'visit_in_distance_m' => $distanceM,
                    'visit_in_device_id' => $deviceId !== '' ? $deviceId : null,
                    'visit_in_ip' => $request->ip(),
                    'visit_in_user_agent' => $request->userAgent(),
                    'visit_in_notes' => $notes !== '' ? $notes : null,
                    'visit_in_idempotency_key' => $idempotencyKey,
                    'visit_status' => VisitStatus::IN_PROGRESS,
                    'verification_status' => VerificationStatus::AUTO_APPROVED,
                    'anomaly_flags' => $flags !== [] ? $flags : null,
                ]);

                $this->tokenGuard->consumeAfterCommit((string) $validated['gps_session_token'], (string) $validated['camera_token'], $user->id);

                return $created;
            });
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                $replayed = SalesVisit::query()
                    ->where('user_id', $user->id)
                    ->where('visit_in_idempotency_key', $idempotencyKey)
                    ->first();

                if ($replayed !== null) {
                    $this->imageEvidence->delete($photoPath);

                    return response()->json(['visit' => $this->employeeVisitPayload($replayed), 'idempotent_replay' => true]);
                }
            }

            $this->imageEvidence->delete($photoPath);

            throw $e;
        } catch (Throwable $e) {
            $this->imageEvidence->delete($photoPath);

            throw $e;
        }

        if ($idempotentReplay) {
            $this->imageEvidence->delete($photoPath);

            return response()->json(['visit' => $this->employeeVisitPayload($visit), 'idempotent_replay' => true]);
        }

        return response()->json(['visit' => [...$this->employeeVisitPayload($visit),
            'is_within_radius' => $distanceM <= $outlet->radius_m,
            'radius_label' => $distanceM <= $outlet->radius_m ? 'Di dalam radius' : 'Di luar radius',
        ]], 201);
    }

    public function cancelVisitIn(Request $request, SalesVisit $visit): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($visit->user_id !== $user->id) {
            abort(403);
        }

        $validated = $request->validate([
            'cancel_reason' => ['required', 'string', 'min:10', 'max:255'],
        ]);

        $updatedVisit = DB::transaction(function () use ($visit, $user, $validated): SalesVisit {
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $lockedVisit = SalesVisit::query()->whereKey($visit->id)->lockForUpdate()->firstOrFail();

            if ($lockedVisit->visit_status !== VisitStatus::IN_PROGRESS || $lockedVisit->visit_out_at !== null) {
                throw ValidationException::withMessages([
                    'visit' => ['Kunjungan sudah selesai atau tidak dapat dibatalkan.'],
                ]);
            }

            if ($lockedVisit->visit_in_at === null || $lockedVisit->visit_in_at->diffInSeconds(now('UTC')) > 300) {
                throw ValidationException::withMessages([
                    'visit' => ['Batas waktu pembatalan Visit In (5 menit) sudah terlewati.'],
                ]);
            }

            $cancelledToday = SalesVisit::query()
                ->where('user_id', $user->id)
                ->whereDate('visit_date', $lockedVisit->visit_date->toDateString())
                ->where('visit_status', VisitStatus::CANCELLED)
                ->count();

            if ($cancelledToday >= self::MAX_CANCELS_PER_DAY) {
                throw ValidationException::withMessages([
                    'visit' => [sprintf(
                        'Batas pembatalan Visit In maksimal %d kali per hari telah tercapai.',
                        self::MAX_CANCELS_PER_DAY,
                    )],
                ]);
            }

            $lockedVisit->update([
                'visit_status' => VisitStatus::CANCELLED,
                'cancel_reason' => trim((string) $validated['cancel_reason']),
            ]);

            return $lockedVisit->fresh();
        });

        return response()->json(['visit' => $this->employeeVisitPayload($updatedVisit)]);
    }

    public function visitOut(Request $request, SalesVisit $visit): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($visit->user_id !== $user->id) {
            abort(403);
        }

        $validated = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'activity_category_ids' => ['nullable', 'array', 'max:20'],
            'activity_category_ids.*' => ['integer', 'distinct', Rule::exists('activity_categories', 'id')->where('is_active', true)],
            'activity_category_id' => ['nullable', 'integer', Rule::exists('activity_categories', 'id')->where('is_active', true)],
            'visit_notes' => ['nullable', 'string', 'max:1000'],
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'accuracy_m' => ['required', 'numeric', 'min:0'],
            'gps_session_token' => ['required', 'string'],
        ]);

        $idempotencyKey = (string) $validated['idempotency_key'];

        $existingByKey = SalesVisit::query()
            ->where('visit_out_idempotency_key', $idempotencyKey)
            ->first();

        if ($existingByKey !== null) {
            if ($existingByKey->user_id !== $user->id) {
                return response()->json(['message' => 'Idempotency key sudah digunakan oleh pengguna lain.'], 409);
            }

            return response()->json(['visit' => $this->employeeVisitPayload($existingByKey), 'idempotent_replay' => true]);
        }

        if ($visit->visit_status !== VisitStatus::IN_PROGRESS) {
            throw ValidationException::withMessages([
                'visit' => ['Kunjungan ini tidak sedang dalam status berjalan.'],
            ]);
        }

        $user->load('officeLocation');
        /** @var Location $homeOffice */
        $homeOffice = $user->officeLocation;
        $nowUtc = CarbonImmutable::now('UTC');
        $todayBranch = $nowUtc->setTimezone($homeOffice->timezone)->toDateString();
        $visitDate = $visit->visit_date->toDateString();

        if ($visitDate < $todayBranch) {
            $this->autoCloseStaleVisits($user->id, $todayBranch);

            throw ValidationException::withMessages([
                'visit' => ['Kunjungan dari hari sebelumnya sudah ditutup otomatis (MISSED_VISIT_OUT) dan tidak dapat di-Visit Out.'],
            ]);
        }

        /** @var Location $outlet */
        $outlet = $visit->outletLocation;
        // Snapshot from Visit In wins: HR may later edit outlet coords/radius, history must stay truthful.
        $outletLat = $visit->outlet_lat !== null ? (float) $visit->outlet_lat : (float) $outlet->latitude;
        $outletLng = $visit->outlet_lng !== null ? (float) $visit->outlet_lng : (float) $outlet->longitude;
        $outletRadiusM = $visit->outlet_radius_m ?? $outlet->radius_m;
        $rawCategoryIds = $validated['activity_category_ids'] ?? [];
        $categoryIds = is_array($rawCategoryIds) ? array_map('intval', $rawCategoryIds) : [];
        $categoryIds = array_values(array_unique($categoryIds));

        if ($categoryIds === [] && isset($validated['activity_category_id'])) {
            $categoryIds = [(int) $validated['activity_category_id']];
        }
        $notes = trim((string) ($validated['visit_notes'] ?? ''));

        if ($categoryIds === [] && $notes === '') {
            throw ValidationException::withMessages([
                'activity_category_ids' => ['Pilih minimal 1 kategori aktivitas atau isi catatan kunjungan.'],
            ]);
        }

        $categories = ActivityCategory::query()
            ->whereIn('id', $categoryIds)
            ->get()
            ->keyBy('id');
        $exemptShortDuration = collect($categoryIds)
            ->contains(fn (int $id): bool => (bool) $categories->get($id)?->exempt_short_duration);

        $lat = (float) $validated['lat'];
        $lng = (float) $validated['lng'];
        $accuracyM = (float) $validated['accuracy_m'];
        $distanceM = $this->geo->haversineMeters($lat, $lng, $outletLat, $outletLng);

        $geoEval = $this->geo->evaluate(
            distanceM: $distanceM,
            accuracyM: $accuracyM,
            radiusM: $outletRadiusM,
            isEntryPhase: false,
            bypassRadius: false,
            isVisitOut: true,
        );

        if ($visit->isFreePlace()) {
            $geoEval['flags'] = array_values(array_diff($geoEval['flags'], ['EXACT_CENTER_COORDS']));
        }

        $notesRequired = $geoEval['requires_notes'] || in_array('OUT_OF_RADIUS', $geoEval['flags'], true)
            || in_array('UNCERTAIN_ACCURACY', $geoEval['flags'], true)
            || in_array('LOW_ACCURACY', $geoEval['flags'], true);

        if ($notesRequired && mb_strlen($notes) < 10) {
            throw ValidationException::withMessages([
                'visit_notes' => ['Catatan Visit Out wajib diisi minimal 10 karakter karena di luar radius atau akurasi GPS rendah.'],
            ]);
        }

        if ($categoryIds !== []) {
            $activeCount = ActivityCategory::query()->whereIn('id', $categoryIds)->where('is_active', true)->count();

            if ($activeCount !== count($categoryIds)) {
                throw ValidationException::withMessages([
                    'activity_category_ids' => ['Kategori aktivitas tidak valid atau sudah nonaktif.'],
                ]);
            }
        }

        $gpsTokenResult = $this->tokenGuard->validateGpsSessionToken((string) $validated['gps_session_token'], $user->id);

        $deviceId = $this->helper->resolveDeviceId($request);
        $durationMinutes = $visit->visit_in_at !== null
            ? (int) $visit->visit_in_at->diffInMinutes($nowUtc)
            : 0;

        $idempotentReplay = false;

        try {
            $updatedVisit = DB::transaction(function () use (
                $visit,
                $visitDate,
                $outlet,
                $outletRadiusM,
                $geoEval,
                $gpsTokenResult,
                $nowUtc,
                $durationMinutes,
                $categoryIds,
                $exemptShortDuration,
                $notes,
                $validated,
                $lat,
                $lng,
                $accuracyM,
                $distanceM,
                $deviceId,
                $request,
                $idempotencyKey,
                $user,
                &$idempotentReplay,
            ): SalesVisit {
                User::query()->whereKey($user->id)->lockForUpdate()->first();

                $lockedVisit = SalesVisit::query()
                    ->whereKey($visit->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($lockedVisit->visit_out_idempotency_key === $idempotencyKey) {
                    $idempotentReplay = true;

                    return $lockedVisit;
                }

                if ($lockedVisit->visit_status !== VisitStatus::IN_PROGRESS || $lockedVisit->visit_out_at !== null) {
                    throw ValidationException::withMessages([
                        'visit' => ['Kunjungan ini sudah selesai atau dibatalkan.'],
                    ]);
                }

                $this->tokenGuard->validateGpsSessionToken((string) $validated['gps_session_token'], $user->id);

                $fraud = $this->antiFraud->evaluate(
                    userId: $user->id,
                    localDate: $visitDate,
                    lat: $lat,
                    lng: $lng,
                    accuracyM: $accuracyM,
                    nowUtc: $nowUtc,
                    deviceId: $deviceId,
                    isInsideRadius: $distanceM <= $outletRadiusM,
                    isStaleTimestamp: $gpsTokenResult['stale'],
                    currentOutletId: $outlet->id,
                );

                $existingFlags = $lockedVisit->anomaly_flags ?? [];
                $outFlags = [...$existingFlags, ...$geoEval['flags'], ...$fraud['flags']];

                if (! $this->balanceService->isEffectiveWorkDay($user, $visitDate)) {
                    $outFlags[] = 'OFF_DAY_ATTENDANCE';
                }

                if ($durationMinutes < 3 && ! $exemptShortDuration) {
                    $outFlags[] = 'SHORT_DURATION';
                }

                if ($outlet->status !== LocationStatus::ACTIVE && ! $lockedVisit->isFreePlace()) {
                    $outFlags[] = 'UNVERIFIED_OUTLET';
                }

                $outFlags = array_values(array_unique($outFlags));
                $verificationStatus = VerificationStatus::AUTO_APPROVED;

                $lockedVisit->update([
                    'visit_out_at' => $nowUtc,
                    'duration_minutes' => $durationMinutes,
                    'activity_category_ids' => $categoryIds !== [] ? $categoryIds : null,
                    'activity_category_id' => $categoryIds[0] ?? null,
                    'visit_notes' => $notes !== '' ? $notes : null,
                    'visit_out_lat' => $lat,
                    'visit_out_lng' => $lng,
                    'visit_out_accuracy_m' => $accuracyM,
                    'visit_out_distance_m' => $distanceM,
                    'visit_out_device_id' => $deviceId !== '' ? $deviceId : null,
                    'visit_out_ip' => $request->ip(),
                    'visit_out_user_agent' => $request->userAgent(),
                    'visit_out_idempotency_key' => $idempotencyKey,
                    'visit_status' => VisitStatus::COMPLETED,
                    'verification_status' => $verificationStatus,
                    'anomaly_flags' => $outFlags !== [] ? $outFlags : null,
                ]);

                $this->tokenGuard->consumeAfterCommit((string) $validated['gps_session_token'], null, $user->id);

                return $lockedVisit->fresh();
            });
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                $replayed = SalesVisit::query()
                    ->where('user_id', $user->id)
                    ->where('visit_out_idempotency_key', $idempotencyKey)
                    ->first();

                if ($replayed !== null) {
                    return response()->json(['visit' => $this->employeeVisitPayload($replayed), 'idempotent_replay' => true]);
                }
            }

            throw $e;
        }

        if ($idempotentReplay) {
            return response()->json(['visit' => $this->employeeVisitPayload($updatedVisit), 'idempotent_replay' => true]);
        }

        $radius = $updatedVisit->outlet_radius_m ?? $updatedVisit->outletLocation->radius_m;

        return response()->json(['visit' => [...$this->employeeVisitPayload($updatedVisit),
            'is_within_radius' => $distanceM <= $radius,
            'radius_label' => $distanceM <= $radius ? 'Di dalam radius' : 'Di luar radius',
        ]]);
    }

    private const FREE_VISIT_DAILY_LIMIT = 3;

    private const FREE_VISIT_MAX_ACCURACY_M = 50.0;

    private const FREE_VISIT_SUGGEST_RADIUS_M = 150.0;

    private function assertFreeVisitAllowed(User $user, string $visitDate, float $accuracyM): void
    {
        if ($accuracyM > self::FREE_VISIT_MAX_ACCURACY_M) {
            throw ValidationException::withMessages([
                'accuracy_m' => ['Akurasi GPS untuk kunjungan bebas wajib <= 50m. Pindah ke area terbuka lalu muat ulang GPS.'],
            ]);
        }

        $todayCount = SalesVisit::query()
            ->where('user_id', $user->id)
            ->whereDate('visit_date', $visitDate)
            ->whereNotNull('place_name')
            ->where('visit_status', '!=', VisitStatus::CANCELLED)
            ->count();

        if ($todayCount >= self::FREE_VISIT_DAILY_LIMIT) {
            throw ValidationException::withMessages([
                'visit' => ['Batas kunjungan bebas maksimal '.self::FREE_VISIT_DAILY_LIMIT.' per hari sudah tercapai.'],
            ]);
        }
    }

    /**
     * Registered active outlets within $radiusM of the point, so a free visit is not used to dodge a real outlet's radius.
     *
     * @return Collection<int, array{id: int, code: string|null, name: string, address: string, radius_m: int, status: string, distance_m: float|null}>
     */
    private function registeredOutletsNear(float $lat, float $lng, float $radiusM): Collection
    {
        return Location::query()
            ->where('type', LocationType::OUTLET)
            ->where('status', LocationStatus::ACTIVE)
            ->whereBetween('latitude', [$lat - 0.002, $lat + 0.002])
            ->whereBetween('longitude', [$lng - 0.002, $lng + 0.002])
            ->get()
            ->map(fn (Location $loc): array => $this->serializeOutlet($loc, $this->geo->haversineMeters($lat, $lng, (float) $loc->latitude, (float) $loc->longitude)))
            ->filter(fn (array $item): bool => ($item['distance_m'] ?? 9999) <= $radiusM)
            ->values();
    }

    private function autoCloseStaleVisits(int $userId, string $todayBranch): void
    {
        $staleVisits = SalesVisit::query()
            ->where('user_id', $userId)
            ->where('visit_status', VisitStatus::IN_PROGRESS)
            ->whereDate('visit_date', '<', $todayBranch)
            ->get();

        foreach ($staleVisits as $stale) {
            $flags = $stale->anomaly_flags ?? [];
            if (! in_array('MISSED_VISIT_OUT', $flags, true)) {
                $flags[] = 'MISSED_VISIT_OUT';
            }

            $stale->update([
                'visit_status' => VisitStatus::AUTO_CLOSED,
                'verification_status' => VerificationStatus::AUTO_APPROVED,
                'anomaly_flags' => $flags,
            ]);
        }
    }

    /**
     * Never expose exact outlet lat/lng to frontend (US-005 privacy rule).
     *
     * @return array{id: int, code: string|null, name: string, address: string, radius_m: int, status: string, distance_m: float|null}
     */
    private function serializeOutlet(Location $loc, ?float $distanceM): array
    {
        return [
            'id' => $loc->id,
            'code' => $loc->code,
            'name' => $loc->name,
            'address' => $loc->address,
            'radius_m' => $loc->radius_m,
            'status' => $loc->status->value,
            'distance_m' => $distanceM === null ? null : round($distanceM / 10) * 10.0,
        ];
    }

    /**
     * Employee-facing visit payload: raw outlet coordinates, IPs, device ids and user agents stay server-side.
     *
     * @return array<string, mixed>
     */
    private function employeeVisitPayload(SalesVisit $visit): array
    {
        $payload = $visit->makeHidden([
            'outlet_lat', 'outlet_lng',
            'visit_in_ip', 'visit_in_device_id', 'visit_in_user_agent',
            'visit_out_ip', 'visit_out_device_id', 'visit_out_user_agent',
        ])->toArray();
        unset($payload['outlet_location']['latitude'], $payload['outlet_location']['longitude']);

        return $payload;
    }
}
