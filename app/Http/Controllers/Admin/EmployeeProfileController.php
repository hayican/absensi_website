<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AuditAction;
use App\Enums\LocationStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Admin\MasterData\UserAdminController;
use App\Http\Controllers\Controller;
use App\Models\Division;
use App\Models\Location;
use App\Models\ShiftPattern;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\ImageEvidenceService;
use App\Services\LoginThrottleService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class EmployeeProfileController extends Controller
{
    public function __construct(
        private readonly ImageEvidenceService $imageEvidence,
        private readonly AuditLogger $audit,
        private readonly LoginThrottleService $loginThrottle,
    ) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'office_location_id' => ['nullable', 'integer'],
            'employment_status' => ['nullable', 'in:KONTRAK,TETAP'],
            'division_id' => ['nullable', 'integer'],
            'is_active' => ['nullable', Rule::in(['1', '0', 'all'])],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $activeFilter = $filters['is_active'] ?? '1';
        $filters['is_active'] = $activeFilter;

        $today = CarbonImmutable::now('Asia/Jakarta')->startOfDay();

        $users = User::query()
            ->with(['officeLocation:id,name', 'defaultShiftPattern:id,name', 'division:id,name'])
            ->when(isset($filters['office_location_id']), fn ($q) => $q->where('office_location_id', (int) $filters['office_location_id']))
            ->when(isset($filters['employment_status']), fn ($q) => $q->where('employment_status', $filters['employment_status']))
            ->when(isset($filters['division_id']), fn ($q) => $q->where('division_id', (int) $filters['division_id']))
            ->when($activeFilter === '1', fn ($q) => $q->where('is_active', true))
            ->when($activeFilter === '0', fn ($q) => $q->where('is_active', false))
            ->when(isset($filters['search']), function ($q) use ($filters): void {
                $term = trim((string) $filters['search']);
                $escaped = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
                $q->where(function ($inner) use ($escaped): void {
                    $inner->whereRaw("name LIKE ? ESCAPE '!'", [$escaped])
                        ->orWhereRaw("nik LIKE ? ESCAPE '!'", [$escaped])
                        ->orWhereRaw("email LIKE ? ESCAPE '!'", [$escaped]);
                });
            })
            ->orderBy('name')
            // shortcut: full list per HR request; shape stays identical for the Vue table.
            ->get()
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'nik' => $user->nik,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'nik_ktp_masked' => User::maskLastFour($user->nik_ktp),
                'bank_account_number_masked' => User::maskLastFour($user->bank_account_number),
                'bank_name' => $user->bank_name,
                'role' => $user->role->value,
                'office_location_id' => $user->office_location_id,
                'office_location_name' => $user->officeLocation?->name,
                'default_shift_pattern_id' => $user->default_shift_pattern_id,
                'default_shift_pattern_name' => $user->defaultShiftPattern?->name,
                'employment_status' => $user->employment_status,
                'division_id' => $user->division_id,
                'division_name' => $user->division?->name,
                'is_active' => $user->is_active,
                'is_locked' => $this->loginThrottle->isUserLocked($user->id),
                'join_date' => $user->join_date->toDateString(),
                'contract_end_date' => $user->contract_end_date?->toDateString(),
                'contract_alert' => $user->contractAlert($today),
            ]);

        return Inertia::render('admin/EmployeeProfiles', [
            'users' => $users,
            'offices' => Location::query()->where('type', 'OFFICE')->where('status', LocationStatus::ACTIVE)->orderBy('name')->get(['id', 'name']),
            'shiftPatterns' => ShiftPattern::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'divisions' => Division::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'filters' => $filters,
            'pendingHrResets' => $this->pendingHrResets($request->user()),
            'options' => [
                'employment_status' => ['KONTRAK', 'TETAP'],
                'marital_status' => ['BELUM_MENIKAH', 'MENIKAH', 'CERAI_HIDUP', 'CERAI_MATI'],
                'religion' => ['ISLAM', 'KRISTEN_PROTESTAN', 'KATOLIK', 'HINDU', 'BUDDHA', 'KHONGHUCU'],
                'banks' => config('banks.list'),
            ],
        ]);
    }

    public function show(Request $request, User $user): JsonResponse
    {
        $user->loadMissing(['officeLocation:id,name', 'defaultShiftPattern:id,name', 'division:id,name']);

        $this->audit->log(
            actorId: $request->user()?->id,
            entity: 'users',
            recordId: $user->id,
            action: AuditAction::VIEW_EMPLOYEE_PII,
        );

        return response()->json([
            'id' => $user->id,
            'nik' => $user->nik,
            'email' => $user->email,
            'name' => $user->name,
            'phone' => $user->phone,
            'nik_ktp' => $user->nik_ktp,
            'birth_date' => $user->birth_date?->toDateString(),
            'marital_status' => $user->marital_status,
            'religion' => $user->religion,
            'ktp_address' => $user->ktp_address,
            'current_address' => $user->current_address,
            'role' => $user->role->value,
            'office_location_id' => $user->office_location_id,
            'office_location_name' => $user->officeLocation?->name,
            'default_shift_pattern_id' => $user->default_shift_pattern_id,
            'default_shift_pattern_name' => $user->defaultShiftPattern?->name,
            'join_date' => $user->join_date->toDateString(),
            'employment_status' => $user->employment_status,
            'contract_end_date' => $user->contract_end_date?->toDateString(),
            'organization' => $user->organization,
            'job_position' => $user->job_position,
            'division_id' => $user->division_id,
            'division_name' => $user->division?->name,
            'bank_account_number' => $user->bank_account_number,
            'bank_name' => $user->bank_name,
            'is_active' => $user->is_active,
            'is_locked' => $this->loginThrottle->isUserLocked($user->id),
            'reference_photo_url' => $user->reference_photo_url !== null
                ? $this->imageEvidence->signedUrl($user->reference_photo_url)
                : null,
        ]);
    }

    /**
     * Open two-step password reset requests for HR admins.
     *
     * @return list<array{user_id: int, nik: string, name: string, requested_by_name: string|null, can_approve: bool}>
     */
    private function pendingHrResets(?User $actor): array
    {
        $pending = [];

        foreach (User::query()->where('role', UserRole::HR_ADMIN)->where('is_active', true)->get(['id', 'nik', 'name']) as $target) {
            /** @var array{requested_by: int}|null $entry */
            $entry = Cache::get(UserAdminController::hrResetPendingKey($target->id));
            if ($entry === null) {
                continue;
            }

            $pending[] = [
                'user_id' => $target->id,
                'nik' => $target->nik,
                'name' => $target->name,
                'requested_by_name' => User::query()->whereKey($entry['requested_by'])->value('name'),
                'can_approve' => $actor !== null && $actor->id !== $target->id && $actor->id !== $entry['requested_by'],
            ];
        }

        return $pending;
    }
}
