<?php

namespace App\Services;

use App\Enums\AuditAction;
use App\Models\AuditLog;
use Illuminate\Support\Facades\DB;

class AuditLogger
{
    /**
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    public function log(
        ?int $actorId,
        string $entity,
        int $recordId,
        AuditAction $action,
        ?array $oldValues = null,
        ?array $newValues = null,
        ?string $reason = null,
    ): ?AuditLog {
        $oldValues = $this->canonicalize(AuditLog::sanitizeValues($oldValues));
        $newValues = $this->canonicalize(AuditLog::sanitizeValues($newValues));
        $createdAt = now('UTC');
        $createdAtString = $createdAt->format('Y-m-d H:i:s');

        $write = function () use ($actorId, $entity, $recordId, $action, $oldValues, $newValues, $reason, $createdAt, $createdAtString): AuditLog {
            /** @var AuditLog $log */
            $log = DB::transaction(function () use ($actorId, $entity, $recordId, $action, $oldValues, $newValues, $reason, $createdAt, $createdAtString): AuditLog {
                // PRD lampiran 1: prev_hash read + insert are serialised by this singleton row.
                DB::table('audit_chain_state')->insertOrIgnore(['id' => 1, 'last_hash' => null]);
                $stored = DB::table('audit_chain_state')->where('id', 1)->lockForUpdate()->value('last_hash');
                $prevHash = $stored === null ? null : (string) $stored;

                if ($prevHash === null) {
                    $prevHash = AuditLog::query()->latest('id')->value('row_hash');

                    if ($prevHash !== null) {
                        DB::table('audit_chain_state')->where('id', 1)->update(['last_hash' => $prevHash]);
                    }
                }

                $rowHash = $this->hashFor($actorId, $entity, $recordId, $action, $oldValues, $newValues, $reason, $createdAtString, $prevHash);

                $created = AuditLog::query()->create([
                    'actor_id' => $actorId,
                    'entity' => $entity,
                    'record_id' => $recordId,
                    'action' => $action,
                    'old_values' => $oldValues,
                    'new_values' => $newValues,
                    'reason' => $reason,
                    'prev_hash' => $prevHash,
                    'row_hash' => $rowHash,
                    'created_at' => $createdAt,
                ]);

                DB::table('audit_chain_state')->where('id', 1)->update(['last_hash' => $rowHash]);

                return $created;
            });

            return $log;
        };

        // RefreshDatabase keeps tests inside a transaction that never commits, so afterCommit would never run there.
        if (DB::transactionLevel() === 0 || app()->runningUnitTests()) {
            return $write();
        }

        // Keep the global chain lock out of the caller's business transaction.
        DB::afterCommit(static function () use ($write): void {
            try {
                $write();
            } catch (\Throwable $e) {
                report($e);
            }
        });

        return null;
    }

    public function verifyHash(AuditLog $log): bool
    {
        if ($log->row_hash === null) {
            return false;
        }

        $expected = $this->hashFor(
            actorId: $log->actor_id,
            entity: $log->entity,
            recordId: $log->record_id,
            action: $log->action,
            oldValues: $this->canonicalize($log->old_values),
            newValues: $this->canonicalize($log->new_values),
            reason: $log->reason,
            createdAt: $log->created_at->format('Y-m-d H:i:s'),
            prevHash: $log->prev_hash,
        );

        if (hash_equals($log->row_hash, $expected)) {
            return true;
        }

        // Fail closed: unkeyed SHA-256 fallback only when AUDIT_LEGACY_MAX_ID is
        // explicitly set (> 0) and this row predates HMAC.
        $legacyMaxId = config('app.audit_legacy_max_id');
        if ($legacyMaxId === null || $legacyMaxId === '' || (int) $legacyMaxId <= 0 || $log->id > (int) $legacyMaxId) {
            return false;
        }

        $plainExpected = $this->hashFor(
            actorId: $log->actor_id,
            entity: $log->entity,
            recordId: $log->record_id,
            action: $log->action,
            oldValues: $this->canonicalize($log->old_values),
            newValues: $this->canonicalize($log->new_values),
            reason: $log->reason,
            createdAt: $log->created_at->format('Y-m-d H:i:s'),
            prevHash: $log->prev_hash,
            keyed: false,
        );

        if (hash_equals($log->row_hash, $plainExpected)) {
            return true;
        }

        // Legacy rows were hashed before values were canonicalized; accept their
        // original key order so valid historical records still verify.
        $legacyExpected = $this->hashFor(
            actorId: $log->actor_id,
            entity: $log->entity,
            recordId: $log->record_id,
            action: $log->action,
            oldValues: $log->old_values,
            newValues: $log->new_values,
            reason: $log->reason,
            createdAt: $log->created_at->format('Y-m-d H:i:s'),
            prevHash: $log->prev_hash,
            keyed: false,
        );

        return hash_equals($log->row_hash, $legacyExpected);
    }

    /**
     * Recursively sort associative arrays so MySQL JSON normalization and SQLite
     * decode produce byte-identical hashes.
     *
     * @param  array<int|string, mixed>|null  $values
     * @return array<int|string, mixed>|null
     */
    private function canonicalize(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }

        $canonical = [];

        foreach ($values as $key => $value) {
            $canonical[$key] = is_array($value)
                ? $this->canonicalize($value)
                : $this->normalizeValue($value);
        }

        if (! array_is_list($canonical)) {
            ksort($canonical, SORT_STRING);
        }

        return $canonical;
    }

    /**
     * Normalize enum/date/stringable scalars so the hashed representation is
     * byte-identical to the stored JSON representation on MySQL and SQLite.
     */
    private function normalizeValue(mixed $value): mixed
    {
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        if ($value instanceof \UnitEnum) {
            return $value->name;
        }

        if ($value instanceof \DateTimeInterface) {
            return gmdate('Y-m-d H:i:s', $value->getTimestamp());
        }

        if ($value instanceof \JsonSerializable) {
            $serialized = $value->jsonSerialize();

            return is_array($serialized) ? $this->canonicalize($serialized) : $this->normalizeValue($serialized);
        }

        return $value instanceof \Stringable ? (string) $value : $value;
    }

    /**
     * @param  array<int|string, mixed>|null  $oldValues
     * @param  array<int|string, mixed>|null  $newValues
     */
    private function hashFor(
        ?int $actorId,
        string $entity,
        int $recordId,
        AuditAction $action,
        ?array $oldValues,
        ?array $newValues,
        ?string $reason,
        string $createdAt,
        ?string $prevHash,
        bool $keyed = true,
    ): string {
        $payload = json_encode([
            'actor_id' => $actorId,
            'entity' => $entity,
            'record_id' => $recordId,
            'action' => $action->value,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'reason' => $reason,
            'created_at' => $createdAt,
            'prev_hash' => $prevHash,
        ], JSON_THROW_ON_ERROR);

        return $keyed
            ? hash_hmac('sha256', $payload, (string) (config('app.audit_hmac_key') ?: config('app.key')))
            : hash('sha256', $payload);
    }
}
