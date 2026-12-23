<?php

namespace App\Http\Controllers\Admin\MasterData;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Models\AttendanceLog;
use App\Models\Shift;
use App\Models\ShiftPattern;
use App\Models\User;
use App\Models\UserShiftSchedule;
use App\Services\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ShiftController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function storeShift(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:30', 'unique:shifts,code'],
            'name' => ['required', 'string', 'max:100'],
            'start_time' => ['required', 'string', 'date_format:H:i,H:i:s'],
            'end_time' => ['required', 'string', 'date_format:H:i,H:i:s'],
            'grace_period_minutes' => ['required', 'integer', 'min:0', 'max:120'],
            'auto_close_hours' => ['required', 'integer', 'min:1', 'max:24'],
        ]);

        $startTime = $this->normalizeTime((string) $validated['start_time']);
        $endTime = $this->normalizeTime((string) $validated['end_time']);
        if ($endTime <= $startTime) {
            throw ValidationException::withMessages([
                'end_time' => ['Jam pulang shift harus lebih besar dari jam masuk.'],
            ]);
        }

        $shift = Shift::query()->create([
            'code' => strtoupper(trim((string) $validated['code'])),
            'name' => trim((string) $validated['name']),
            'start_time' => $startTime,
            'end_time' => $endTime,
            'grace_period_minutes' => (int) $validated['grace_period_minutes'],
            'auto_close_hours' => (int) $validated['auto_close_hours'],
            'is_active' => true,
        ]);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'shifts',
            recordId: $shift->id,
            action: AuditAction::CREATE,
            newValues: $shift->only(['code', 'name', 'start_time', 'end_time', 'grace_period_minutes', 'auto_close_hours']),
        );

        return response()->json(['shift' => $shift], 201);
    }

    public function updateShift(Request $request, Shift $shift): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'code' => ['sometimes', 'string', 'max:30', Rule::unique('shifts', 'code')->ignore($shift->id)],
            'name' => ['sometimes', 'string', 'max:100'],
            'start_time' => ['sometimes', 'string', 'date_format:H:i,H:i:s'],
            'end_time' => ['sometimes', 'string', 'date_format:H:i,H:i:s'],
            'grace_period_minutes' => ['sometimes', 'integer', 'min:0', 'max:120'],
            'auto_close_hours' => ['sometimes', 'integer', 'min:1', 'max:24'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $shift = DB::transaction(function () use ($shift, $validated, $actor): Shift {
            $locked = Shift::query()->whereKey($shift->id)->lockForUpdate()->firstOrFail();

            if (array_key_exists('is_active', $validated) && ! (bool) $validated['is_active'] && $locked->is_active) {
                $this->assertShiftUnused($locked);
            }

            $startTime = isset($validated['start_time']) ? $this->normalizeTime((string) $validated['start_time']) : $locked->start_time;
            $endTime = isset($validated['end_time']) ? $this->normalizeTime((string) $validated['end_time']) : $locked->end_time;
            if ($endTime <= $startTime) {
                throw ValidationException::withMessages([
                    'end_time' => ['Jam pulang shift harus lebih besar dari jam masuk.'],
                ]);
            }

            if (isset($validated['code'])) {
                $validated['code'] = strtoupper(trim((string) $validated['code']));
            }
            if (isset($validated['start_time'])) {
                $validated['start_time'] = $startTime;
            }
            if (isset($validated['end_time'])) {
                $validated['end_time'] = $endTime;
            }

            $old = $locked->only(['code', 'name', 'start_time', 'end_time', 'grace_period_minutes', 'auto_close_hours', 'is_active']);
            $locked->update($validated);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'shifts',
                recordId: $locked->id,
                action: AuditAction::UPDATE,
                oldValues: $old,
                newValues: $locked->only(['code', 'name', 'start_time', 'end_time', 'grace_period_minutes', 'auto_close_hours', 'is_active']),
            );

            return $locked;
        });

        return response()->json(['shift' => $shift->fresh()]);
    }

    public function deactivateShift(Request $request, Shift $shift): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $shift = DB::transaction(function () use ($shift, $actor): Shift {
            $locked = Shift::query()->whereKey($shift->id)->lockForUpdate()->firstOrFail();
            $this->assertShiftUnused($locked);
            $locked->update(['is_active' => false]);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'shifts',
                recordId: $locked->id,
                action: AuditAction::SOFT_DELETE,
                oldValues: ['is_active' => true],
                newValues: ['is_active' => false],
            );

            return $locked;
        });

        return response()->json(['shift' => $shift->fresh()]);
    }

    public function destroyShift(Request $request, Shift $shift): JsonResponse|RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        try {
            DB::transaction(function () use ($shift, $actor): void {
                $locked = Shift::query()->whereKey($shift->id)->lockForUpdate()->firstOrFail();

                if ($locked->is_active) {
                    throw ValidationException::withMessages([
                        'shift' => ['Nonaktifkan data terlebih dahulu sebelum menghapus permanen.'],
                    ]);
                }

                $usedInPattern = ShiftPattern::query()
                    ->where(function ($query) use ($locked): void {
                        $query->where('mon_shift_id', $locked->id)
                            ->orWhere('tue_shift_id', $locked->id)
                            ->orWhere('wed_shift_id', $locked->id)
                            ->orWhere('thu_shift_id', $locked->id)
                            ->orWhere('fri_shift_id', $locked->id)
                            ->orWhere('sat_shift_id', $locked->id)
                            ->orWhere('sun_shift_id', $locked->id);
                    })
                    ->lockForUpdate()
                    ->exists();

                $isReferenced = $usedInPattern
                    || UserShiftSchedule::query()
                        ->where('shift_id', $locked->id)
                        ->lockForUpdate()
                        ->exists()
                    || AttendanceLog::query()
                        ->where('shift_id', $locked->id)
                        ->lockForUpdate()
                        ->exists();

                if ($isReferenced) {
                    throw ValidationException::withMessages([
                        'shift' => ['Shift masih dipakai di pola jadwal, jadwal karyawan, atau riwayat absensi. Alihkan atau hapus data terkait terlebih dahulu sebelum menghapus permanen.'],
                    ]);
                }

                $this->audit->log(
                    actorId: $actor->id,
                    entity: 'shifts',
                    recordId: $locked->id,
                    action: AuditAction::DELETE,
                    oldValues: $locked->only(['code', 'name', 'is_active']),
                    reason: 'Hapus shift tanpa relasi',
                );

                $locked->delete();
            });
        } catch (QueryException $exception) {
            report($exception);

            throw ValidationException::withMessages([
                'shift' => ['Shift gagal dihapus karena masih terkait data lain. Pastikan tidak ada relasi sebelum menghapus permanen.'],
            ]);
        }

        $message = 'Shift berhasil dihapus.';

        return $request->expectsJson()
            ? response()->json(['message' => $message])
            : back()->with('success', $message);
    }

    private function assertShiftUnused(Shift $shift): void
    {
        $usedInPattern = ShiftPattern::query()
            ->where('is_active', true)
            ->where(function ($q) use ($shift): void {
                $q->where('mon_shift_id', $shift->id)
                    ->orWhere('tue_shift_id', $shift->id)
                    ->orWhere('wed_shift_id', $shift->id)
                    ->orWhere('thu_shift_id', $shift->id)
                    ->orWhere('fri_shift_id', $shift->id)
                    ->orWhere('sat_shift_id', $shift->id)
                    ->orWhere('sun_shift_id', $shift->id);
            })
            ->lockForUpdate()
            ->count() > 0;

        $usedInFutureSchedule = UserShiftSchedule::query()
            ->where('shift_id', $shift->id)
            ->whereDate('work_date', '>=', CarbonImmutable::now('Asia/Jakarta')->toDateString())
            ->lockForUpdate()
            ->count() > 0;

        if ($usedInPattern || $usedInFutureSchedule) {
            throw ValidationException::withMessages([
                'shift' => ['Shift masih dipakai di pola aktif atau jadwal mendatang. Alihkan terlebih dahulu sebelum menonaktifkan.'],
            ]);
        }
    }

    private function normalizeTime(string $time): string
    {
        return strlen($time) === 5 ? $time.':00' : $time;
    }
}
