<?php

namespace App\Models;

use App\Enums\AttendanceSource;
use App\Enums\VerificationStatus;
use App\Enums\VisitStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property int $outlet_location_id
 * @property string|null $outlet_lat
 * @property string|null $outlet_lng
 * @property int|null $outlet_radius_m
 * @property AttendanceSource $source
 * @property Carbon $visit_date
 * @property Carbon|null $visit_in_at
 * @property string|null $visit_in_photo_url
 * @property string|null $visit_in_lat
 * @property string|null $visit_in_lng
 * @property string|null $visit_in_accuracy_m
 * @property string|null $visit_in_distance_m
 * @property string|null $visit_in_device_id
 * @property Carbon|null $visit_out_at
 * @property int|null $duration_minutes
 * @property int|null $activity_category_id
 * @property list<int>|null $activity_category_ids
 * @property string|null $visit_out_lat
 * @property string|null $visit_out_lng
 * @property string|null $visit_out_accuracy_m
 * @property string|null $visit_out_distance_m
 * @property string|null $visit_out_device_id
 * @property VisitStatus $visit_status
 * @property VerificationStatus $verification_status
 * @property string|null $place_name
 * @property string|null $place_kind
 * @property Carbon|null $watch_dismissed_at
 * @property int|null $watch_dismissed_by
 * @property list<string>|null $anomaly_flags
 * @property-read User $user
 * @property-read Location $outletLocation
 */
#[Fillable([
    'user_id',
    'outlet_location_id',
    'outlet_lat',
    'outlet_lng',
    'outlet_radius_m',
    'place_name',
    'place_kind',
    'source',
    'visit_date',
    'visit_in_at',
    'visit_in_photo_url',
    'visit_in_lat',
    'visit_in_lng',
    'visit_in_accuracy_m',
    'visit_in_distance_m',
    'visit_in_device_id',
    'visit_in_ip',
    'visit_in_user_agent',
    'visit_in_notes',
    'cancel_reason',
    'visit_in_idempotency_key',
    'visit_out_at',
    'duration_minutes',
    'activity_category_id',
    'activity_category_ids',
    'visit_notes',
    'visit_out_lat',
    'visit_out_lng',
    'visit_out_accuracy_m',
    'visit_out_distance_m',
    'visit_out_device_id',
    'visit_out_ip',
    'visit_out_user_agent',
    'visit_out_idempotency_key',
    'visit_status',
    'verification_status',
    'anomaly_flags',
    'reviewed_by',
    'reviewed_at',
    'watch_dismissed_at',
    'watch_dismissed_by',
    'reject_reason',
])]
class SalesVisit extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => AttendanceSource::class,
            'visit_date' => 'date',
            'visit_in_at' => 'datetime',
            'outlet_lat' => 'decimal:7',
            'outlet_lng' => 'decimal:7',
            'outlet_radius_m' => 'integer',
            'visit_in_lat' => 'decimal:7',
            'visit_in_lng' => 'decimal:7',
            'visit_in_accuracy_m' => 'decimal:2',
            'visit_in_distance_m' => 'decimal:2',
            'visit_out_at' => 'datetime',
            'duration_minutes' => 'integer',
            'visit_out_lat' => 'decimal:7',
            'visit_out_lng' => 'decimal:7',
            'visit_out_accuracy_m' => 'decimal:2',
            'visit_out_distance_m' => 'decimal:2',
            'activity_category_ids' => 'array',
            'visit_status' => VisitStatus::class,
            'verification_status' => VerificationStatus::class,
            'anomaly_flags' => 'array',
            'reviewed_at' => 'datetime',
            'watch_dismissed_at' => 'datetime',
        ];
    }

    public const PLACE_KINDS = ['PERUSAHAAN' => 'Perusahaan', 'KANTOR' => 'Kantor', 'LAINNYA' => 'Lainnya'];

    public function isFreePlace(): bool
    {
        return $this->place_name !== null;
    }

    /** Display name: registered outlet name, or the typed place for a free visit. */
    public function placeLabel(): string
    {
        if ($this->place_name === null) {
            return $this->outletLocation->name;
        }

        $kind = self::PLACE_KINDS[$this->place_kind ?? ''] ?? 'Lainnya';

        return "{$this->place_name} ({$kind}, bebas)";
    }

    /** Flags that mark an auto-approved visit as needing a second look. */
    public const WATCH_FLAGS = [
        'SHARED_DEVICE',
        'IMPOSSIBLE_TRAVEL',
        'REPEATED_COORDS',
        'CONSTANT_ACCURACY',
        'EXACT_CENTER_COORDS',
        'STALE_TIMESTAMP',
        'UNVERIFIED_OUTLET',
        'FREE_PLACE',
    ];

    public function isWatch(): bool
    {
        return $this->verification_status === VerificationStatus::AUTO_APPROVED
            && $this->visit_status !== VisitStatus::CANCELLED
            && $this->watch_dismissed_at === null
            && ($this->isFreePlace() || array_intersect($this->anomaly_flags ?? [], self::WATCH_FLAGS) !== []);
    }

    public function placeCode(): ?string
    {
        return $this->place_name === null ? $this->outletLocation->code : 'BEBAS';
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<Location, $this> */
    public function outletLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'outlet_location_id');
    }

    /** @return BelongsTo<ActivityCategory, $this> */
    public function activityCategory(): BelongsTo
    {
        return $this->belongsTo(ActivityCategory::class, 'activity_category_id');
    }

    /** @return BelongsTo<User, $this> */
    public function watchDismisser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'watch_dismissed_by');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
