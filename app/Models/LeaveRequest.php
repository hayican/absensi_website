<?php

namespace App\Models;

use App\Enums\LeaveStatus;
use App\Enums\LeaveType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property LeaveType $type
 * @property Carbon $start_date
 * @property Carbon $end_date
 * @property string $total_days
 * @property string|null $attachment_path
 * @property list<string>|null $attachment_paths
 * @property LeaveStatus $status
 * @property-read User $user
 */
#[Fillable([
    'user_id',
    'type',
    'start_date',
    'end_date',
    'total_days',
    'reason',
    'attachment_path',
    'attachment_paths',
    'status',
    'reviewed_by',
    'reviewed_at',
    'reject_reason',
])]
class LeaveRequest extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => LeaveType::class,
            'status' => LeaveStatus::class,
            'start_date' => 'date',
            'attachment_paths' => 'array',
            'end_date' => 'date',
            'total_days' => 'decimal:1',
            'reviewed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** @return HasMany<LeaveRequestDay, $this> */
    public function days(): HasMany
    {
        return $this->hasMany(LeaveRequestDay::class, 'leave_request_id');
    }
}
