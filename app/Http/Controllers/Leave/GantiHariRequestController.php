<?php

namespace App\Http\Controllers\Leave;

use App\Enums\AuditAction;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\GantiHariRequest;
use App\Models\User;
use App\Notifications\StatusChangedNotification;
use App\Services\AuditLogger;
use App\Services\ScheduleOverrideService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Employee asks to swap a worked day off (source_date) for a day off on target_date; HR approves or rejects.
 * Approval applies the same schedule override rules as HR's direct "Atur Jadwal / Ganti Hari".
 */
class GantiHariRequestController extends Controller
{
    public function __construct(
        private readonly ScheduleOverrideService $overrides,
        private readonly AuditLogger $audit,
    ) {}

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless($user->role === UserRole::EMPLOYEE, 403, 'Pengajuan ganti hari hanya untuk karyawan.');

        if ($request->has('items')) {
            $validated = $request->validate([
                'items' => ['required', 'array', 'min:1', 'max:31'],
                'items.*.source_date' => ['required', 'date_format:Y-m-d'],
                'items.*.target_date' => ['required', 'date_format:Y-m-d'],
                'reason' => ['nullable', 'string', 'max:255'],
            ], [
                'items.required' => 'Pilih minimal 1 pasangan tanggal ganti hari.',
                'items.min' => 'Pilih minimal 1 pasangan tanggal ganti hari.',
                'items.*.source_date.required' => 'Pilih tanggal hari libur yang Anda kerjakan.',
                'items.*.source_date.date_format' => 'Format tanggal asal tidak valid.',
                'items.*.target_date.required' => 'Isi tanggal libur pengganti.',
                'items.*.target_date.date_format' => 'Format tanggal pengganti tidak valid.',
            ]);

            /** @var list<array{source_date: string, target_date: string}> $items */
            $items = array_values($validated['items']);
        } else {
            $validated = $request->validate([
                'source_date' => ['required', 'date_format:Y-m-d'],
                'target_date' => ['required', 'date_format:Y-m-d', 'after:source_date'],
                'reason' => ['nullable', 'string', 'max:255'],
            ], [
                'source_date.required' => 'Pilih tanggal hari libur yang Anda kerjakan.',
                'source_date.date_format' => 'Format tanggal asal tidak valid.',
                'target_date.required' => 'Isi tanggal libur pengganti.',
                'target_date.date_format' => 'Format tanggal pengganti tidak valid.',
                'target_date.after' => 'Tanggal pengganti harus setelah tanggal asal.',
            ]);

            $items = [[
                'source_date' => (string) $validated['source_date'],
                'target_date' => (string) $validated['target_date'],
            ]];
        }

        $reason = trim((string) ($validated['reason'] ?? ''));
        $sources = array_column($items, 'source_date');
        $targets = array_column($items, 'target_date');

        if (count(array_unique($sources)) !== count($sources)) {
            throw ValidationException::withMessages([
                'items' => ['Tanggal hari libur asal tidak boleh duplikat dalam satu pengajuan.'],
            ]);
        }

        if (count(array_unique($targets)) !== count($targets)) {
            throw ValidationException::withMessages([
                'items' => ['Tanggal libur pengganti tidak boleh duplikat dalam satu pengajuan.'],
            ]);
        }

        $user->loadMissing('officeLocation');
        $todayLocal = CarbonImmutable::now('UTC')->setTimezone($user->officeLocation->timezone ?? 'Asia/Jakarta')->toDateString();

        /** @var list<GantiHariRequest> $created */
        $created = DB::transaction(function () use ($user, $items, $reason, $todayLocal): array {
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            foreach ($items as $item) {
                $sourceDate = $item['source_date'];
                $targetDate = $item['target_date'];

                if ($targetDate <= $sourceDate) {
                    throw ValidationException::withMessages([
                        'target_date' => ["Tanggal pengganti ({$targetDate}) harus setelah tanggal asal ({$sourceDate})."],
                    ]);
                }

                if ($targetDate <= $todayLocal) {
                    throw ValidationException::withMessages([
                        'target_date' => ["Tanggal pengganti ({$targetDate}) harus setelah hari ini agar HR sempat memproses."],
                    ]);
                }

                $duplicateSource = $user->gantiHariRequests()
                    ->whereDate('source_date', $sourceDate)
                    ->where('status', 'PENDING')
                    ->exists();
                if ($duplicateSource) {
                    throw ValidationException::withMessages([
                        'source_date' => ["Pengajuan ganti hari untuk tanggal asal {$sourceDate} masih menunggu persetujuan HR."],
                    ]);
                }

                $duplicateTarget = $user->gantiHariRequests()
                    ->whereDate('target_date', $targetDate)
                    ->where('status', 'PENDING')
                    ->exists();
                if ($duplicateTarget) {
                    throw ValidationException::withMessages([
                        'target_date' => ["Tanggal pengganti {$targetDate} sudah dipakai pada pengajuan ganti hari lain yang masih menunggu HR."],
                    ]);
                }

                // Dry run: every ganti hari rule is checked now so the whole batch stays all-or-nothing.
                $this->overrides->override($user, $user, $this->overridePayload($sourceDate, $targetDate, $reason), dryRun: true);
            }

            $rows = [];
            foreach ($items as $item) {
                $rows[] = $user->gantiHariRequests()->create([
                    'source_date' => $item['source_date'],
                    'target_date' => $item['target_date'],
                    'reason' => $reason,
                    'status' => 'PENDING',
                ]);
            }

            return $rows;
        });

        $summary = count($created) === 1
            ? "{$items[0]['source_date']} menjadi libur {$items[0]['target_date']}"
            : count($created).' tanggal sekaligus ('.implode(', ', array_map(
                static fn (array $item): string => "{$item['source_date']} → {$item['target_date']}",
                $items
            )).')';

        Notification::send(
            User::query()->where('role', UserRole::HR_ADMIN)->where('is_active', true)->get(),
            new StatusChangedNotification(
                title: 'Pengajuan Ganti Hari',
                message: "{$user->name} mengajukan ganti hari {$summary}.",
                url: '/admin/leaves',
            ),
        );

        return response()->json([
            'request' => $created[0],
            'requests' => $created,
        ], 201);
    }

    public function cancel(Request $request, GantiHariRequest $gantiHariRequest): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless($gantiHariRequest->user_id === $user->id, 403);

        $updated = GantiHariRequest::query()
            ->whereKey($gantiHariRequest->id)
            ->where('status', 'PENDING')
            ->update(['status' => 'CANCELLED']);

        if ($updated === 0) {
            throw ValidationException::withMessages(['request' => ['Pengajuan ini sudah diproses.']]);
        }

        return response()->json(['cancelled' => true]);
    }

    public function approve(Request $request, GantiHariRequest $gantiHariRequest): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        abort_if($gantiHariRequest->user_id === $actor->id, 403, 'Dilarang menyetujui pengajuan milik sendiri.');

        $decided = DB::transaction(function () use ($gantiHariRequest, $actor): GantiHariRequest {
            $employee = User::query()->with('officeLocation')->whereKey($gantiHariRequest->user_id)->lockForUpdate()->firstOrFail();

            $locked = GantiHariRequest::query()->whereKey($gantiHariRequest->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'PENDING') {
                throw ValidationException::withMessages(['request' => ['Pengajuan ini sudah diproses.']]);
            }
            $this->overrides->override(
                $employee,
                $actor,
                $this->overridePayload($locked->source_date->toDateString(), $locked->target_date->toDateString(), $locked->reason),
            );

            $locked->update(['status' => 'APPROVED', 'reviewed_by' => $actor->id, 'reviewed_at' => now('UTC'), 'reject_reason' => null]);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'ganti_hari_requests',
                recordId: $locked->id,
                action: AuditAction::REVIEW_DECISION,
                newValues: ['decision' => 'APPROVED', 'source_date' => $locked->source_date->toDateString(), 'target_date' => $locked->target_date->toDateString()],
            );

            return $locked;
        });

        $decided->user->notify(new StatusChangedNotification(
            title: 'Ganti Hari Disetujui',
            message: "Ganti hari {$decided->source_date->toDateString()} disetujui. Libur pada {$decided->target_date->toDateString()}.",
            url: '/leave',
        ));

        return response()->json(['request' => $decided]);
    }

    public function reject(Request $request, GantiHariRequest $gantiHariRequest): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        abort_if($gantiHariRequest->user_id === $actor->id, 403, 'Dilarang menolak pengajuan milik sendiri.');

        $validated = $request->validate(['reject_reason' => ['required', 'string', 'min:3', 'max:500']], [
            'reject_reason.required' => 'Alasan penolakan wajib diisi.',
            'reject_reason.min' => 'Alasan penolakan minimal :min karakter.',
            'reject_reason.max' => 'Alasan penolakan maksimal :max karakter.',
        ]);
        $reason = trim((string) $validated['reject_reason']);

        $decided = DB::transaction(function () use ($gantiHariRequest, $actor, $reason): GantiHariRequest {
            $locked = GantiHariRequest::query()->whereKey($gantiHariRequest->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'PENDING') {
                throw ValidationException::withMessages(['request' => ['Pengajuan ini sudah diproses.']]);
            }

            $locked->update(['status' => 'REJECTED', 'reviewed_by' => $actor->id, 'reviewed_at' => now('UTC'), 'reject_reason' => $reason]);

            $this->audit->log(
                actorId: $actor->id,
                entity: 'ganti_hari_requests',
                recordId: $locked->id,
                action: AuditAction::REVIEW_DECISION,
                newValues: ['decision' => 'REJECTED'],
                reason: $reason,
            );

            return $locked;
        });

        $decided->user->notify(new StatusChangedNotification(
            title: 'Ganti Hari Ditolak',
            message: "Ganti hari {$decided->source_date->toDateString()} ditolak HR: {$reason}",
            url: '/leave',
        ));

        return response()->json(['request' => $decided]);
    }

    /**
     * @return array{work_date: string, is_day_off: bool, shift_id: null, replacement_for_date: string, notes: string}
     */
    private function overridePayload(string $sourceDate, string $targetDate, ?string $reason): array
    {
        $trimmed = trim((string) $reason);

        return [
            'work_date' => $targetDate,
            'is_day_off' => true,
            'shift_id' => null,
            'replacement_for_date' => $sourceDate,
            'notes' => $trimmed !== '' ? $trimmed : "Ganti hari ({$sourceDate} -> {$targetDate})",
        ];
    }
}
