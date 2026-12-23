<?php

namespace App\Models;

use App\Enums\UserRole;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $nik
 * @property string|null $nik_ktp
 * @property string|null $nik_ktp_hash
 * @property string|null $phone
 * @property Carbon|null $birth_date
 * @property string|null $marital_status
 * @property string|null $religion
 * @property string|null $ktp_address
 * @property string|null $current_address
 * @property Carbon|null $contract_end_date
 * @property string|null $bank_account_number
 * @property string|null $bank_name
 * @property string $email
 * @property string $name
 * @property string $password
 * @property bool $must_change_password
 * @property UserRole $role
 * @property int $office_location_id
 * @property int|null $default_shift_pattern_id
 * @property Carbon $join_date
 * @property string|null $reference_photo_url
 * @property Carbon|null $consent_accepted_at
 * @property string|null $organization
 * @property string|null $job_position
 * @property int|null $division_id
 * @property string|null $employment_status
 * @property bool $is_active
 * @property bool $can_view_audit_logs
 * @property Carbon|null $deactivated_at
 * @property Carbon|null $email_verified_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'nik',
    'nik_ktp',
    'phone',
    'birth_date',
    'marital_status',
    'religion',
    'ktp_address',
    'current_address',
    'contract_end_date',
    'bank_account_number',
    'bank_name',
    'email',
    'name',
    'password',
    'must_change_password',
    'role',
    'office_location_id',
    'default_shift_pattern_id',
    'join_date',
    'reference_photo_url',
    'consent_accepted_at',
    'organization',
    'job_position',
    'division_id',
    'employment_status',
    'is_active',
    'can_view_audit_logs',
    'deactivated_at',
])]
#[Hidden(['password', 'remember_token', 'nik_ktp_hash', 'nik_ktp', 'bank_account_number', 'ktp_address'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => UserRole::class,
            'must_change_password' => 'boolean',
            'is_active' => 'boolean',
            'can_view_audit_logs' => 'boolean',
            'deactivated_at' => 'datetime',
            'join_date' => 'date',
            'birth_date' => 'date',
            'contract_end_date' => 'date',
            'consent_accepted_at' => 'datetime',
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'nik_ktp' => 'encrypted',
            'bank_account_number' => 'encrypted',
            'ktp_address' => 'encrypted',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (User $user): void {
            if ($user->isDirty('nik_ktp') || ($user->nik_ktp !== null && $user->nik_ktp_hash === null)) {
                $user->nik_ktp_hash = $user->nik_ktp === null ? null : self::nikKtpHash($user->nik_ktp);
            }
        });
    }

    /**
     * Deterministic blind index so the encrypted nik_ktp can still be checked for uniqueness.
     */
    public static function nikKtpHash(string $nikKtp): string
    {
        return hash_hmac('sha256', trim($nikKtp), (string) config('app.key'));
    }

    /** @return BelongsTo<Location, $this> */
    public function officeLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'office_location_id');
    }

    /** @return BelongsTo<ShiftPattern, $this> */
    public function defaultShiftPattern(): BelongsTo
    {
        return $this->belongsTo(ShiftPattern::class, 'default_shift_pattern_id');
    }

    /** @return HasMany<UserShiftSchedule, $this> */
    public function shiftSchedules(): HasMany
    {
        return $this->hasMany(UserShiftSchedule::class, 'user_id');
    }

    /** @return HasMany<GantiHariRequest, $this> */
    public function gantiHariRequests(): HasMany
    {
        return $this->hasMany(GantiHariRequest::class, 'user_id');
    }

    /** @return BelongsTo<Division, $this> */
    public function division(): BelongsTo
    {
        return $this->belongsTo(Division::class);
    }

    /** @return HasMany<AttendanceLog, $this> */
    public function attendanceLogs(): HasMany
    {
        return $this->hasMany(AttendanceLog::class, 'user_id');
    }

    /** @return HasMany<SalesVisit, $this> */
    public function salesVisits(): HasMany
    {
        return $this->hasMany(SalesVisit::class, 'user_id');
    }

    /** @return HasMany<LeaveRequest, $this> */
    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class, 'user_id');
    }

    /** @return HasMany<LeaveBalance, $this> */
    public function leaveBalances(): HasMany
    {
        return $this->hasMany(LeaveBalance::class, 'user_id');
    }

    public static function normalizePhoneNumber(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (str_starts_with($digits, '62')) {
            $digits = '0'.substr($digits, 2);
        }

        return $digits;
    }

    public static function maskLastFour(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return str_repeat('*', max(0, strlen($value) - 4)).substr($value, -4);
    }

    public function contractAlert(CarbonImmutable $today): ?string
    {
        if ($this->contract_end_date === null) {
            return null;
        }

        $start = $today->startOfDay();

        if ($this->contract_end_date->lt($start)) {
            return 'EXPIRED';
        }

        return $this->contract_end_date->lte($start->addDays(30)) ? 'EXPIRING_SOON' : null;
    }
}
