<?php

namespace App\Http\Controllers\Admin\MasterData;

use App\Enums\AuditAction;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AuditLogController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function auditLogsIndex(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->role !== UserRole::HR_ADMIN && ! $user->can_view_audit_logs) {
            abort(403, 'Anda tidak berwenang melihat riwayat audit.');
        }

        $entity = trim((string) $request->query('entity', ''));
        $action = trim((string) $request->query('action', ''));
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));
        $isFiltered = $entity !== '' || $action !== '' || $dateFrom !== '' || $dateTo !== '';

        $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $query = AuditLog::query()
            ->with('actor:id,nik,name')
            ->latest('id');

        if ($entity !== '') {
            $query->where('entity', $entity);
        }
        if ($action !== '') {
            $query->where('action', $action);
        }
        if ($dateFrom !== '') {
            $query->whereDate('created_at', '>=', $dateFrom);
        }
        if ($dateTo !== '') {
            $query->whereDate('created_at', '<=', $dateTo);
        }

        $records = $query->limit(201)->get();

        $previousHashes = [];

        if ($isFiltered && $records->isNotEmpty()) {
            $visibleIds = $records->take(200)->pluck('id')->all();
            $previousHashes = AuditLog::query()
                ->from('audit_logs as a')
                ->whereIn('a.id', $visibleIds)
                ->selectRaw('a.id, (SELECT p.row_hash FROM audit_logs p WHERE p.id < a.id ORDER BY p.id DESC LIMIT 1) AS previous_hash')
                ->get()
                ->mapWithKeys(fn (AuditLog $row): array => [
                    (int) $row->id => $row->getAttribute('previous_hash'),
                ])
                ->all();
        }

        $logs = [];

        foreach ($records as $index => $log) {
            if ($index >= 200) {
                break;
            }

            $olderHash = null;

            if ($isFiltered) {
                $olderHash = $previousHashes[$log->id] ?? null;
            } else {
                $olderHash = $records->get($index + 1)?->row_hash;
            }

            $hasHash = $log->row_hash !== null;

            if (! $hasHash) {
                $chainValid = true;
            } elseif ($log->prev_hash === null) {
                $chainValid = $olderHash === null;
            } else {
                $chainValid = $olderHash !== null && hash_equals((string) $olderHash, $log->prev_hash);
            }

            $logs[] = [
                'id' => $log->id,
                'actor' => $log->actor !== null
                    ? ['nik' => $log->actor->nik, 'name' => $log->actor->name]
                    : null,
                'entity' => $log->entity,
                'record_id' => $log->record_id,
                'action' => $log->action->value,
                'reason' => $log->reason,
                'old_values' => $log->old_values,
                'new_values' => $log->new_values,
                'prev_hash' => $log->prev_hash,
                'row_hash' => $log->row_hash,
                'has_hash' => $hasHash,
                'hash_valid' => $this->audit->verifyHash($log),
                'chain_valid' => $chainValid,
                'created_at' => $log->created_at->toIso8601String(),
            ];
        }

        return Inertia::render('admin/AuditLogs', [
            'logs' => $logs,
            'filters' => [
                'entity' => $entity,
                'action' => $action,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
            'availableEntities' => AuditLog::query()->distinct()->orderBy('entity')->pluck('entity')->values(),
            'availableActions' => array_map(fn (AuditAction $a): string => $a->value, AuditAction::cases()),
        ]);
    }
}
