<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'name',
    'mon_shift_id',
    'tue_shift_id',
    'wed_shift_id',
    'thu_shift_id',
    'fri_shift_id',
    'sat_shift_id',
    'sun_shift_id',
    'is_active',
])]
class ShiftPattern extends Model
{
    /** ISO weekday (1=Mon … 7=Sun) → the shift id configured for that day. */
    public function shiftIdForIsoDay(int $isoDay): ?int
    {
        return match ($isoDay) {
            1 => $this->mon_shift_id,
            2 => $this->tue_shift_id,
            3 => $this->wed_shift_id,
            4 => $this->thu_shift_id,
            5 => $this->fri_shift_id,
            6 => $this->sat_shift_id,
            7 => $this->sun_shift_id,
            default => null,
        };
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Shift, $this> */
    public function monShift(): BelongsTo
    {
        return $this->belongsTo(Shift::class, 'mon_shift_id');
    }

    /** @return BelongsTo<Shift, $this> */
    public function tueShift(): BelongsTo
    {
        return $this->belongsTo(Shift::class, 'tue_shift_id');
    }

    /** @return BelongsTo<Shift, $this> */
    public function wedShift(): BelongsTo
    {
        return $this->belongsTo(Shift::class, 'wed_shift_id');
    }

    /** @return BelongsTo<Shift, $this> */
    public function thuShift(): BelongsTo
    {
        return $this->belongsTo(Shift::class, 'thu_shift_id');
    }

    /** @return BelongsTo<Shift, $this> */
    public function friShift(): BelongsTo
    {
        return $this->belongsTo(Shift::class, 'fri_shift_id');
    }

    /** @return BelongsTo<Shift, $this> */
    public function satShift(): BelongsTo
    {
        return $this->belongsTo(Shift::class, 'sat_shift_id');
    }

    /** @return BelongsTo<Shift, $this> */
    public function sunShift(): BelongsTo
    {
        return $this->belongsTo(Shift::class, 'sun_shift_id');
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'default_shift_pattern_id');
    }
}
