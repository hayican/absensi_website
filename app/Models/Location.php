<?php

namespace App\Models;

use App\Enums\LocationStatus;
use App\Enums\LocationType;
use Database\Factories\LocationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string|null $code
 * @property string $name
 * @property LocationType $type
 * @property string $address
 * @property string $latitude
 * @property string $longitude
 * @property int $radius_m
 * @property string $timezone
 * @property array<int, int> $work_days
 * @property int|null $default_shift_pattern_id
 * @property LocationStatus $status
 * @property string|null $reject_reason
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'code',
    'name',
    'type',
    'address',
    'latitude',
    'longitude',
    'radius_m',
    'timezone',
    'work_days',
    'default_shift_pattern_id',
    'status',
    'reject_reason',
    'created_by',
])]
class Location extends Model
{
    /** @use HasFactory<LocationFactory> */
    use HasFactory;

    public const FREE_VISIT_CODE_PREFIX = 'FREE-';

    /**
     * Shared inactive stand-in so unregistered (free) visits keep a non-null outlet relation; one per timezone.
     */
    public static function freeVisitPlaceholder(string $timezone): self
    {
        return self::query()->firstOrCreate(['code' => self::FREE_VISIT_CODE_PREFIX.str_replace('/', '_', $timezone)], [
            'name' => 'Kunjungan Bebas',
            'type' => LocationType::OUTLET,
            'address' => '-',
            'latitude' => 0,
            'longitude' => 0,
            'radius_m' => 300,
            'timezone' => $timezone,
            'work_days' => [1, 2, 3, 4, 5, 6],
            'status' => LocationStatus::INACTIVE,
        ]);
    }

    /** @param Builder<Location> $query */
    public function scopeWithoutPlaceholders(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->whereNull('code')->orWhere('code', 'not like', self::FREE_VISIT_CODE_PREFIX.'%'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => LocationType::class,
            'status' => LocationStatus::class,
            'work_days' => 'array',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'radius_m' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<ShiftPattern, $this> */
    public function defaultShiftPattern(): BelongsTo
    {
        return $this->belongsTo(ShiftPattern::class, 'default_shift_pattern_id');
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'office_location_id');
    }

    /** @return HasMany<AttendanceLog, $this> */
    public function attendanceLogs(): HasMany
    {
        return $this->hasMany(AttendanceLog::class, 'location_id');
    }

    /** @return HasMany<SalesVisit, $this> */
    public function salesVisits(): HasMany
    {
        return $this->hasMany(SalesVisit::class, 'outlet_location_id');
    }

    /** @return HasMany<Holiday, $this> */
    public function holidays(): HasMany
    {
        return $this->hasMany(Holiday::class, 'location_id');
    }
}
