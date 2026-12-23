<?php

namespace App\Http\Controllers\Admin\MasterData;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Models\ActivityCategory;
use App\Models\SalesVisit;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ActivityCategoryController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function storeActivityCategory(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', 'unique:activity_categories,name'],
            'exempt_short_duration' => ['required', 'boolean'],
        ]);

        $category = ActivityCategory::query()->create([
            'name' => trim((string) $validated['name']),
            'exempt_short_duration' => (bool) $validated['exempt_short_duration'],
            'is_active' => true,
        ]);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'activity_categories',
            recordId: $category->id,
            action: AuditAction::CREATE,
            newValues: $category->only(['name', 'exempt_short_duration', 'is_active']),
        );

        return response()->json(['category' => $category], 201);
    }

    public function updateActivityCategory(Request $request, ActivityCategory $activityCategory): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:100', Rule::unique('activity_categories', 'name')->ignore($activityCategory->id)],
            'exempt_short_duration' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (isset($validated['name'])) {
            $validated['name'] = trim((string) $validated['name']);
        }

        $old = $activityCategory->only(['name', 'exempt_short_duration', 'is_active']);
        $activityCategory->update($validated);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'activity_categories',
            recordId: $activityCategory->id,
            action: AuditAction::UPDATE,
            oldValues: $old,
            newValues: $activityCategory->only(['name', 'exempt_short_duration', 'is_active']),
        );

        return response()->json(['category' => $activityCategory->fresh()]);
    }

    public function deactivateActivityCategory(Request $request, ActivityCategory $activityCategory): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $activityCategory->update(['is_active' => false]);

        $this->audit->log(
            actorId: $actor->id,
            entity: 'activity_categories',
            recordId: $activityCategory->id,
            action: AuditAction::SOFT_DELETE,
            oldValues: ['is_active' => true],
            newValues: ['is_active' => false],
        );

        return response()->json(['category' => $activityCategory->fresh()]);
    }

    public function destroyActivityCategory(Request $request, ActivityCategory $activityCategory): JsonResponse|RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        try {
            DB::transaction(function () use ($activityCategory, $actor): void {
                $locked = ActivityCategory::query()->whereKey($activityCategory->id)->lockForUpdate()->firstOrFail();

                if ($locked->is_active) {
                    throw ValidationException::withMessages([
                        'category' => ['Nonaktifkan data terlebih dahulu sebelum menghapus permanen.'],
                    ]);
                }

                $isReferenced = SalesVisit::query()
                    ->where('activity_category_id', $locked->id)
                    ->lockForUpdate()
                    ->exists()
                    || SalesVisit::query()
                        ->whereJsonContains('activity_category_ids', $locked->id)
                        ->lockForUpdate()
                        ->exists();

                if ($isReferenced) {
                    throw ValidationException::withMessages([
                        'category' => ['Kategori aktivitas masih dipakai pada data kunjungan sales. Alihkan atau hapus data kunjungan terlebih dahulu sebelum menghapus permanen.'],
                    ]);
                }

                $this->audit->log(
                    actorId: $actor->id,
                    entity: 'activity_categories',
                    recordId: $locked->id,
                    action: AuditAction::DELETE,
                    oldValues: $locked->only(['name', 'is_active']),
                    reason: 'Hapus kategori aktivitas tanpa relasi',
                );

                $locked->delete();
            });
        } catch (QueryException $exception) {
            report($exception);

            throw ValidationException::withMessages([
                'category' => ['Kategori aktivitas gagal dihapus karena masih terkait data lain. Pastikan tidak ada relasi sebelum menghapus permanen.'],
            ]);
        }

        $message = 'Kategori aktivitas berhasil dihapus.';

        return $request->expectsJson()
            ? response()->json(['message' => $message])
            : back()->with('success', $message);
    }
}
