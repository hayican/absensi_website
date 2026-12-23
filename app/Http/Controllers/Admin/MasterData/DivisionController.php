<?php

namespace App\Http\Controllers\Admin\MasterData;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Models\Division;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DivisionController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function storeDivision(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', 'unique:divisions,name'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $division = Division::query()->create([
            'name' => trim((string) $validated['name']),
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ]);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'divisions',
            recordId: $division->id,
            action: AuditAction::CREATE,
            newValues: $division->only(['name', 'is_active']),
        );

        return response()->json(['division' => $division], 201);
    }

    public function updateDivision(Request $request, Division $division): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:100', Rule::unique('divisions', 'name')->ignore($division->id)],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('is_active', $validated) && ! (bool) $validated['is_active']
            && User::query()->where('division_id', $division->id)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages([
                'is_active' => ['Divisi masih dipakai karyawan aktif.'],
            ]);
        }

        $old = $division->only(['name', 'is_active']);
        $division->update($validated);

        if (isset($validated['name']) && $validated['name'] !== $old['name']) {
            User::query()->where('division_id', $division->id)->update(['organization' => $division->name]);
        }

        $this->audit->log(
            actorId: $actor->id,
            entity: 'divisions',
            recordId: $division->id,
            action: AuditAction::UPDATE,
            oldValues: $old,
            newValues: $division->only(['name', 'is_active']),
        );

        return response()->json(['division' => $division->fresh()]);
    }

    public function deactivateDivision(Request $request, Division $division): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        if (User::query()->where('division_id', $division->id)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages([
                'division' => ['Divisi masih dipakai karyawan aktif.'],
            ]);
        }

        $division->update(['is_active' => false]);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'divisions',
            recordId: $division->id,
            action: AuditAction::SOFT_DELETE,
            newValues: ['is_active' => false],
        );

        return response()->json(['division' => $division->fresh()]);
    }

    public function destroyDivision(Request $request, Division $division): JsonResponse|RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        try {
            DB::transaction(function () use ($division, $actor): void {
                $locked = Division::query()->whereKey($division->id)->lockForUpdate()->firstOrFail();

                if ($locked->is_active) {
                    throw ValidationException::withMessages([
                        'division' => ['Nonaktifkan data terlebih dahulu sebelum menghapus permanen.'],
                    ]);
                }

                if (User::query()->where('division_id', $locked->id)->lockForUpdate()->exists()) {
                    throw ValidationException::withMessages([
                        'division' => ['Divisi masih dipakai oleh data karyawan. Alihkan karyawan terlebih dahulu sebelum menghapus permanen.'],
                    ]);
                }

                $this->audit->log(
                    actorId: $actor->id,
                    entity: 'divisions',
                    recordId: $locked->id,
                    action: AuditAction::DELETE,
                    oldValues: $locked->only(['name', 'is_active']),
                    reason: 'Hapus divisi tanpa relasi',
                );

                $locked->delete();
            });
        } catch (QueryException $exception) {
            report($exception);

            throw ValidationException::withMessages([
                'division' => ['Divisi gagal dihapus karena masih terkait data lain. Pastikan tidak ada relasi sebelum menghapus permanen.'],
            ]);
        }

        $message = 'Divisi berhasil dihapus.';

        return $request->expectsJson()
            ? response()->json(['message' => $message])
            : back()->with('success', $message);
    }
}
