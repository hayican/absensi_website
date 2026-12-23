<?php

namespace App\Models;

use App\Enums\AuditAction;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * @property int $id
 * @property int|null $actor_id
 * @property string $entity
 * @property int $record_id
 * @property AuditAction $action
 * @property array<string, mixed>|null $old_values
 * @property array<string, mixed>|null $new_values
 * @property string|null $reason
 * @property string|null $prev_hash
 * @property string|null $row_hash
 * @property Carbon $created_at
 */
#[Fillable([
    'actor_id',
    'entity',
    'record_id',
    'action',
    'old_values',
    'new_values',
    'reason',
    'prev_hash',
    'row_hash',
    'created_at',
])]
class AuditLog extends Model
{
    public $timestamps = false;

    protected static function booted(): void
    {
        static::creating(static function (AuditLog $log): void {
            $log->old_values = self::sanitizeValues($log->old_values);
            $log->new_values = self::sanitizeValues($log->new_values);
        });

        static::updating(static function (): void {
            throw new RuntimeException('audit_logs is append-only');
        });

        static::deleting(static function (): void {
            throw new RuntimeException('audit_logs is append-only');
        });
    }

    /**
     * Remove sensitive keys recursively. Matching is case-insensitive and
     * pattern-based so password_hash, XSRF-TOKEN, Authorization, etc. are all
     * excluded from the permanent audit trail (PRD Lampiran 1).
     *
     * @param  array<string, mixed>|null  $values
     * @return array<string, mixed>|null
     */
    public static function sanitizeValues(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }

        $filtered = [];

        foreach ($values as $key => $value) {
            if (strcasecmp((string) $key, 'must_change_password') === 0) {
                $filtered[$key] = $value;

                continue;
            }

            if (preg_match('/(password|secret|token|cookie|authorization|remember|xsrf|csrf|recovery_codes|nik_ktp|bank_account_number)/i', (string) $key) === 1) {
                continue;
            }

            $filtered[$key] = is_array($value) ? self::sanitizeValues($value) : $value;
        }

        return $filtered;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'record_id' => 'integer',
            'action' => AuditAction::class,
            'old_values' => 'array',
            'new_values' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
