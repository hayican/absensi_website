<?php

namespace App\Models;

use Database\Factories\GantiHariRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Employee request to swap a worked day off (source_date) for a day off on target_date; HR approves.
 *
 * @property int $id
 * @property int $user_id
 * @property Carbon $source_date
 * @property Carbon $target_date
 * @property string $reason
 * @property string $status PENDING|APPROVED|REJECTED|CANCELLED
 * @property int|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property string|null $reject_reason
 */
#[Fillable([
    'user_id',
    'source_date',
    'target_date',
    'reason',
    'status',
    'reviewed_by',
    'reviewed_at',
    'reject_reason',
])]
class GantiHariRequest extends Model
{
    /** @use HasFactory<GantiHariRequestFactory> */
    use HasFactory;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'source_date' => 'date',
            'target_date' => 'date',
            'reviewed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
