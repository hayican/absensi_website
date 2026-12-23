<?php

namespace App\Http\Controllers\Admin\MasterData;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Models\Location;
use App\Models\ShiftPattern;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\LeaveBalanceService;
use App\Services\ShiftScheduleGeneratorService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ShiftPatternController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly LeaveBalanceService $balanceService,
        private readonly ShiftScheduleGeneratorService $scheduleGenerator,
    ) {}

    public function storeShiftPattern(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $this->validateShiftPattern($request);

        $pattern = ShiftPattern::query()->create([
            'name' => trim((string) $validated['name']),
            'mon_shift_id' => $validated['mon_shift_id'] ?? null,
            'tue_shift_id' => $validated['tue_shift_id'] ?? null,
            'wed_shift_id' => $validated['wed_shift_id'] ?? null,
            'thu_shift_id' => $validated['thu_shift_id'] ?? null,
            'fri_shift_id' => $validated['fri_shift_id'] ?? null,
            'sat_shift_id' => $validated['sat_shift_id'] ?? null,
            'sun_shift_id' => $validated['sun_shift_id'] ?? null,
            'is_active' => true,
        ]);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'shift_patterns',
            recordId: $pattern->id,
            action: AuditAction::CREATE,
            newValues: $pattern->only(['name', 'mon_shift_id', 'tue_shift_id', 'wed_shift_id', 'thu_shift_id', 'fri_shift_id', 'sat_shift_id', 'sun_shift_id']),
        );

        return response()->json(['pattern' => $pattern], 201);
    }

    public function updateShiftPattern(Request $request, ShiftPattern $shiftPattern): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $this->validateShiftPattern($request, true);

        $generatedRows = 0;
        $shiftPattern = DB::transaction(function () use ($shiftPattern, $validated, $actor, &$generatedRows): ShiftPattern {
            $lockedPattern = ShiftPattern::query()->whereKey($shiftPattern->id)->lockForUpdate()->firstOrFail();
            $old = $lockedPattern->only(['name', 'mon_shift_id', 'tue_shift_id', 'wed_shift_id', 'thu_shift_id', 'fri_shift_id', 'sat_shift_id', 'sun_shift_id', 'is_active']);

            if (array_key_exists('is_active', $validated) && ! (bool) $validated['is_active'] && $lockedPattern->is_active) {
                $hasUsers = User::query()
                    ->where('default_shift_pattern_id', $lockedPattern->id)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->count() > 0;

                if ($hasUsers) {
                    throw ValidationException::withMessages([
                        'is_active' => ['Pola jadwal masih dipakai oleh karyawan aktif. Alihkan terlebih dahulu sebelum menonaktifkan.'],
                    ]);
                }
            }

            $lockedPattern->update($validated);

            if ($lockedPattern->is_active) {
                $users = User::query()
                    ->with('officeLocation')
                    ->where('default_shift_pattern_id', $lockedPattern->id)
                    ->where('is_active', true)
                    ->get();

                foreach ($users as $u) {
                    $generatedRows += $this->scheduleGenerator->generateForUser($u);
                    $todayLocal = CarbonImmutable::now('UTC')
                        ->setTimezone($u->officeLocation->timezone ?? 'Asia/Jakarta')
                        ->toDateString();
                    $this->balanceService->recalculateLeaveRequestDays($todayLocal, $u->id);
                }
            }

            $this->audit->log(
                actorId: $actor->id,
                entity: 'shift_patterns',
                recordId: $lockedPattern->id,
                action: AuditAction::UPDATE,
                oldValues: $old,
                newValues: $lockedPattern->only(['name', 'mon_shift_id', 'tue_shift_id', 'wed_shift_id', 'thu_shift_id', 'fri_shift_id', 'sat_shift_id', 'sun_shift_id', 'is_active']),
            );

            return $lockedPattern;
        });

        return response()->json([
            'pattern' => $shiftPattern->fresh(),
            'generated_rows' => $generatedRows,
        ]);
    }

    public function deactivateShiftPattern(Request $request, ShiftPattern $shiftPattern): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $shiftPattern = DB::transaction(function () use ($shiftPattern, $actor): ShiftPattern {
            $locked = ShiftPattern::query()->whereKey($shiftPattern->id)->lockForUpdate()->firstOrFail();

            $hasUsers = User::query()
                ->where('default_shift_pattern_id', $locked->id)
                ->where('is_active', true)
                ->lockForUpdate()
                ->count() > 0;

            if ($hasUsers) {
                throw ValidationException::withMessages([
                    'pattern' => ['Pola jadwal masih dipakai oleh karyawan aktif. Alihkan terlebih dahulu sebelum menonaktifkan.'],
                ]);
            }

            if (Location::query()->where('default_shift_pattern_id', $locked->id)->where('status', 'ACTIVE')->exists()) {
                throw ValidationException::withMessages([
                    'pattern' => ['Pola jadwal masih menjadi default kantor aktif.'],
                ]);
            }

            $locked->update(['is_active' => false]);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'shift_patterns',
                recordId: $locked->id,
                action: AuditAction::SOFT_DELETE,
                oldValues: ['is_active' => true],
                newValues: ['is_active' => false],
            );

            return $locked;
        });

        return response()->json(['pattern' => $shiftPattern->fresh()]);
    }

    public function destroyShiftPattern(Request $request, ShiftPattern $shiftPattern): JsonResponse|RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        try {
            DB::transaction(function () use ($shiftPattern, $actor): void {
                $locked = ShiftPattern::query()->whereKey($shiftPattern->id)->lockForUpdate()->firstOrFail();

                if ($locked->is_active) {
                    throw ValidationException::withMessages([
                        'pattern' => ['Nonaktifkan data terlebih dahulu sebelum menghapus permanen.'],
                    ]);
                }

                $isReferenced = User::query()
                    ->where('default_shift_pattern_id', $locked->id)
                    ->lockForUpdate()
                    ->exists()
                    || Location::query()
                        ->where('default_shift_pattern_id', $locked->id)
                        ->lockForUpdate()
                        ->exists();

                if ($isReferenced) {
                    throw ValidationException::withMessages([
                        'pattern' => ['Pola jadwal masih dipakai oleh karyawan atau lokasi. Alihkan terlebih dahulu sebelum menghapus permanen.'],
                    ]);
                }

                $this->audit->log(
                    actorId: $actor->id,
                    entity: 'shift_patterns',
                    recordId: $locked->id,
                    action: AuditAction::DELETE,
                    oldValues: $locked->only(['name', 'is_active']),
                    reason: 'Hapus pola jadwal tanpa relasi',
                );

                $locked->delete();
            });
        } catch (QueryException $exception) {
            report($exception);

            throw ValidationException::withMessages([
                'pattern' => ['Pola jadwal gagal dihapus karena masih terkait data lain. Pastikan tidak ada relasi sebelum menghapus permanen.'],
            ]);
        }

        $message = 'Pola jadwal berhasil dihapus.';

        return $request->expectsJson()
            ? response()->json(['message' => $message])
            : back()->with('success', $message);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateShiftPattern(Request $request, bool $isUpdate = false): array
    {
        $dayRule = ['nullable', 'integer', Rule::exists('shifts', 'id')->where('is_active', true)];

        return $request->validate([
            'name' => [$isUpdate ? 'sometimes' : 'required', 'string', 'max:100'],
            'mon_shift_id' => $dayRule,
            'tue_shift_id' => $dayRule,
            'wed_shift_id' => $dayRule,
            'thu_shift_id' => $dayRule,
            'fri_shift_id' => $dayRule,
            'sat_shift_id' => $dayRule,
            'sun_shift_id' => $dayRule,
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }
}
