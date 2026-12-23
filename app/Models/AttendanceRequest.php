<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property Carbon $work_date
 * @property string $request_type
 * @property string|null $clock_in_time
 * @property string|null $clock_out_time
 * @property string $reason
 * @property string|null $attachment_path
 * @property list<string>|null $attachment_paths
 * @property string $status
 * @property int|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property string|null $reject_reason
 * @property int|null $attendance_log_id
 */
#[Fillable([
    'user_id',
    'work_date',
    'request_type',
    'clock_in_time',
    'clock_out_time',
    'reason',
    'attachment_path',
    'attachment_paths',
    'status',
    'reviewed_by',
    'reviewed_at',
    'reject_reason',
    'attendance_log_id',
])]
class AttendanceRequest extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'attachment_paths' => 'array',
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

    /** @return BelongsTo<AttendanceLog, $this> */
    public function attendanceLog(): BelongsTo
    {
        return $this->belongsTo(AttendanceLog::class);
    }
}
