<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Re-anchor legacy audit rows whose hashes were computed over pre-canonical
     * key order. MySQL JSON storage normalizes object key order, so the
     * original caller order is unrecoverable and those rows can never verify.
     * Rewriting prev_hash/row_hash canonically (in id order) makes the whole
     * chain verifiable again. Already-canonical rows keep identical hashes
     * unless an earlier legacy row changes, in which case the chain cascades.
     */
    public function up(): void
    {
        $isMysql = DB::getDriverName() === 'mysql';

        if ($isMysql) {
            DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_prevent_update');
            DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_prevent_delete');
        }

        try {
            $reanchoredIds = [];
            $canonicalCount = 0;

            DB::transaction(function () use (&$reanchoredIds, &$canonicalCount): void {
                // Serialize against concurrent AuditLogger writes (and other deploys) for the whole rewrite.
                if (Schema::hasTable('audit_chain_state')) {
                    DB::table('audit_chain_state')->insertOrIgnore(['id' => 1, 'last_hash' => null]);
                    DB::table('audit_chain_state')->where('id', 1)->lockForUpdate()->value('last_hash');
                }

                $prevHash = null;
                $lastHash = null;

                DB::table('audit_logs')
                    ->orderBy('id')
                    ->chunkById(500, function ($rows) use (&$prevHash, &$lastHash, &$reanchoredIds, &$canonicalCount): void {
                        foreach ($rows as $row) {
                            $hash = $this->canonicalHash($row, $prevHash);

                            if ($row->prev_hash !== $prevHash || $row->row_hash !== $hash) {
                                DB::table('audit_logs')
                                    ->where('id', $row->id)
                                    ->update(['prev_hash' => $prevHash, 'row_hash' => $hash]);
                                $reanchoredIds[] = (int) $row->id;
                            } else {
                                $canonicalCount++;
                            }

                            $prevHash = $hash;
                            $lastHash = $hash;
                        }
                    }, 'id');

                if (Schema::hasTable('audit_chain_state')) {
                    DB::table('audit_chain_state')->where('id', 1)->update(['last_hash' => $lastHash]);
                }
            });

            $context = [
                'reanchored_count' => count($reanchoredIds),
                'reanchored_ids' => $reanchoredIds,
                'canonical_unchanged_count' => $canonicalCount,
            ];

            if ($reanchoredIds === []) {
                Log::info('audit reanchor migration: no legacy rows needed re-anchoring', $context);
            } else {
                Log::warning('audit reanchor migration: legacy rows re-anchored', $context);
            }
        } finally {
            if ($isMysql) {
                DB::unprepared(<<<'SQL'
                    CREATE TRIGGER audit_logs_prevent_update
                    BEFORE UPDATE ON audit_logs
                    FOR EACH ROW
                    BEGIN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is append-only';
                    END
                SQL);

                DB::unprepared(<<<'SQL'
                    CREATE TRIGGER audit_logs_prevent_delete
                    BEFORE DELETE ON audit_logs
                    FOR EACH ROW
                    BEGIN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is append-only';
                    END
                SQL);
            }
        }
    }

    public function down(): void
    {
        // Re-anchored hashes are permanent; there is no safe reverse transformation.
    }

    private function canonicalHash(stdClass $row, ?string $prevHash): string
    {
        $payload = json_encode([
            'actor_id' => $row->actor_id !== null ? (int) $row->actor_id : null,
            'entity' => $row->entity,
            'record_id' => (int) $row->record_id,
            'action' => $row->action,
            'old_values' => $this->canonicalize($this->decode($row->old_values)),
            'new_values' => $this->canonicalize($this->decode($row->new_values)),
            'reason' => $row->reason,
            'created_at' => substr((string) $row->created_at, 0, 19),
            'prev_hash' => $prevHash,
        ], JSON_THROW_ON_ERROR);

        $hmacKey = (string) (config('app.audit_hmac_key') ?: config('app.key'));

        return $hmacKey !== ''
            ? hash_hmac('sha256', $payload, $hmacKey)
            : hash('sha256', $payload);
    }

    /**
     * @return array<int|string, mixed>|null
     */
    private function decode(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        if (is_array($value)) {
            return $value;
        }

        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Mirror AuditLogger::canonicalize(): recursively ksort associative arrays.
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
            $canonical[$key] = is_array($value) ? $this->canonicalize($value) : $value;
        }

        if (! array_is_list($canonical)) {
            ksort($canonical, SORT_STRING);
        }

        return $canonical;
    }
};
