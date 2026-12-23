<?php

namespace App\Http\Controllers\Leave;

use App\Concerns\AttachmentValidationMessages;
use App\Enums\AttendanceSource;
use App\Enums\LeaveDayStatus;
use App\Enums\LeaveStatus;
use App\Enums\LeaveType;
use App\Enums\ScheduleSource;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Enums\VisitStatus;
use App\Http\Controllers\Controller;
use App\Models\AttendanceLog;
use App\Models\AttendanceRequest;
use App\Models\Holiday;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestDay;
use App\Models\SalesVisit;
use App\Models\User;
use App\Models\UserShiftSchedule;
use App\Notifications\StatusChangedNotification;
use App\Services\AttendanceCalendarService;
use App\Services\ImageEvidenceService;
use App\Services\LeaveBalanceService;
use App\Services\ScheduleOverrideService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class LeaveController extends Controller
{
    use AttachmentValidationMessages;

    public function __construct(
        private readonly LeaveBalanceService $balanceService,
        private readonly ImageEvidenceService $imageEvidence,
        private readonly AttendanceCalendarService $attendanceCalendar,
        private readonly ScheduleOverrideService $scheduleOverrides,
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $component = match ($user->role) {
            UserRole::HR_ADMIN => 'admin/PengajuanSayaMobile',
            default => 'office/Pengajuan',
        };

        return $this->renderIndexPage($request, $user, $component);
    }

    public function adminIndex(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        return $this->renderIndexPage($request, $user, 'admin/PengajuanSaya');
    }

    private function renderIndexPage(Request $request, User $user, string $component): Response
    {
        $user->load('officeLocation');

        $timezone = $user->officeLocation->timezone;
        $todayLocal = CarbonImmutable::now('UTC')->setTimezone($timezone)->startOfDay();
        $balance = $this->balanceService->ensureBalanceForYear($user, $todayLocal->year, $todayLocal);

        $requests = LeaveRequest::query()
            ->with(['days', 'reviewer:id,name'])
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit(30)
            ->get()
            ->map(function (LeaveRequest $item): array {
                $arr = $item->toArray();
                $paths = (array) ($item->attachment_paths ?? []);
                if ($paths === [] && $item->attachment_path !== null) {
                    $paths = [$item->attachment_path];
                }
                $arr['attachment_url'] = $paths !== [] ? $this->imageEvidence->signedUrl($paths[0]) : null;
                $arr['attachment_urls'] = array_map(fn (string $path): string => $this->imageEvidence->signedUrl($path), $paths);

                return $arr;
            });

        $calendar = $this->buildCalendarContext($user, $todayLocal);

        $attendanceRequests = AttendanceRequest::query()
            ->with('reviewer:id,name')
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit(30)
            ->get()
            ->map(function (AttendanceRequest $item): array {
                $paths = (array) ($item->attachment_paths ?? []);
                if ($paths === [] && $item->attachment_path !== null) {
                    $paths = [$item->attachment_path];
                }

                return [
                    ...$item->toArray(),
                    'attachment_url' => $paths !== [] ? $this->imageEvidence->signedUrl($paths[0]) : null,
                    'attachment_urls' => array_map(fn (string $path): string => $this->imageEvidence->signedUrl($path), $paths),
                ];
            });
        $cutiDaysByMonth = $this->cutiDaysByMonth(
            $user,
            $todayLocal,
            CarbonImmutable::parse($calendar['max_date'], $timezone),
        );

        return Inertia::render($component, [
            'balance' => [
                'year' => $balance->year,
                'base_quota' => (float) $balance->base_quota,
                'prorated_deduction' => (float) $balance->prorated_deduction,
                'collective_leave_deduction' => (float) $balance->collective_leave_deduction,
                'used_days' => (float) $balance->used_days,
                'pending_days' => (float) $balance->pending_days,
                'adjustment_days' => (float) $balance->adjustment_days,
                'available_balance' => $balance->availableBalance(),
                'eligible_for_annual_leave' => $this->balanceService->isEligibleForAnnualLeave($user, $todayLocal),
            ],
            'requests' => $requests,
            'todayDate' => $todayLocal->toDateString(),
            'calendar' => $calendar,
            'cutiDaysByMonth' => $cutiDaysByMonth,
            'attendanceCalendarDays' => $this->attendanceCalendar->forRange($user, $todayLocal->subDays(7), $todayLocal),
            'attendanceRequests' => $attendanceRequests,
            'gantiHari' => $user->role === UserRole::EMPLOYEE ? (function () use ($user): array {
                $eligibleOrigins = $this->scheduleOverrides->eligibleOrigins($user);

                return [
                    'eligible_origins' => $eligibleOrigins,
                    'eligible_target_dates' => $this->scheduleOverrides->eligibleTargetDates($user, $eligibleOrigins),
                    'requests' => $user->gantiHariRequests()->with('reviewer:id,name')->latest('id')->limit(20)->get()
                        ->map(fn ($item): array => [
                            'id' => $item->id,
                            'source_date' => $item->source_date->toDateString(),
                            'target_date' => $item->target_date->toDateString(),
                            'reason' => $item->reason,
                            'status' => $item->status,
                            'reject_reason' => $item->reject_reason,
                            'reviewer_name' => $item->reviewer?->name,
                        ])->all(),
                ];
            })() : null,
            'initialTab' => $request->query('tab'),
            'initialDate' => $request->query('date'),
            'initialType' => $request->query('type'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->load('officeLocation');

        $validated = $request->validate([
            'type' => ['required', Rule::enum(LeaveType::class)],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'attachments' => ['nullable', 'array', 'max:10'],
            'attachments.*' => ['file', 'mimes:jpg,jpeg,png,pdf', 'max:2048'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:2048'],
        ], $this->attachmentValidationMessages());

        $files = array_values(array_filter([
            ...($request->file('attachments') ?? []),
            $request->file('attachment'),
        ]));

        if (count($files) > 10) {
            throw ValidationException::withMessages(['attachments' => ['Maksimal 10 lampiran per pengajuan.']]);
        }

        $type = LeaveType::from((string) $validated['type']);
        $timezone = $user->officeLocation->timezone;
        $todayLocal = CarbonImmutable::now('UTC')->setTimezone($timezone)->startOfDay();
        $startDate = CarbonImmutable::parse((string) $validated['start_date'], $timezone)->startOfDay();
        $endDate = CarbonImmutable::parse((string) $validated['end_date'], $timezone)->startOfDay();

        if ($startDate->toDateString() < $user->join_date->toDateString()) {
            throw ValidationException::withMessages([
                'start_date' => ['Tanggal mulai tidak boleh sebelum tanggal masuk kerja.'],
            ]);
        }

        if (in_array($type, [LeaveType::IZIN, LeaveType::SAKIT], true) && $startDate->lessThan($todayLocal->subDays(90))) {
            throw ValidationException::withMessages([
                'start_date' => ['Tanggal mulai pengajuan terlalu jauh di masa lalu (maksimal 90 hari ke belakang).'],
            ]);
        }

        if ($startDate->diffInDays($endDate) > 90) {
            throw ValidationException::withMessages([
                'end_date' => ['Rentang tanggal pengajuan maksimal 90 hari.'],
            ]);
        }

        if ($type === LeaveType::CUTI) {
            if (! $this->balanceService->isEligibleForAnnualLeave($user, $todayLocal)) {
                throw ValidationException::withMessages([
                    'type' => ['Hak Cuti Tahunan baru aktif setelah masa kerja genap 1 tahun.'],
                ]);
            }
            if ($startDate->lessThan($todayLocal)) {
                throw ValidationException::withMessages([
                    'start_date' => ['Cuti Tahunan tidak dapat diajukan mundur (backdate).'],
                ]);
            }

            if (! $this->isAtLeastThreeEffectiveWorkDaysAhead($user, $todayLocal, $startDate)) {
                throw ValidationException::withMessages([
                    'start_date' => ['Cuti Tahunan wajib diajukan minimal H-3 hari kerja efektif sebelum tanggal mulai.'],
                ]);
            }
        }

        if (in_array($type, [LeaveType::IZIN, LeaveType::SAKIT], true)) {
            // PRD v8 counts the H-2 window backwards from end_date, not start_date.
            $minBackdate = $this->findMinBackdateDate($user, $todayLocal, 2);
            if ($endDate->lessThan($minBackdate)) {
                throw ValidationException::withMessages([
                    'end_date' => ['Pengajuan susulan (backdate) maksimal H-2 hari kerja efektif dari tanggal selesai.'],
                ]);
            }
        }

        if ($type === LeaveType::SAKIT && $files === []) {
            throw ValidationException::withMessages([
                'attachment' => ['Surat Keterangan Dokter (SKD) wajib dilampirkan untuk pengajuan Sakit.'],
            ]);
        }

        $startStr = $startDate->toDateString();
        $endStr = $endDate->toDateString();

        $schedulesByDate = UserShiftSchedule::query()
            ->with('shift:id,start_time,end_time')
            ->where('user_id', $user->id)
            ->whereDate('work_date', '>=', $startStr)
            ->whereDate('work_date', '<=', $endStr)
            ->get()
            ->keyBy(fn (UserShiftSchedule $schedule): string => $schedule->work_date->toDateString());

        // Horizon 3 months / 90 days check
        if ($user->default_shift_pattern_id !== null) {
            $cursor = $startDate;
            while ($cursor->lessThanOrEqualTo($endDate)) {
                if (! $schedulesByDate->has($cursor->toDateString())) {
                    throw ValidationException::withMessages([
                        'end_date' => ['Jadwal kerja untuk tanggal tersebut belum diterbitkan. Pengajuan hanya dapat dilakukan untuk tanggal yang jadwalnya sudah tersedia (maksimal 3 bulan ke depan).'],
                    ]);
                }
                $cursor = $cursor->addDay();
            }
        } elseif ($endDate->greaterThan($todayLocal->addDays(90))) {
            throw ValidationException::withMessages([
                'end_date' => ['Pengajuan maksimal 90 hari ke depan.'],
            ]);
        }

        $holidaySet = array_fill_keys(
            Holiday::query()
                ->whereDate('holiday_date', '>=', $startStr)
                ->whereDate('holiday_date', '<=', $endStr)
                ->where(function ($query) use ($user): void {
                    $query->whereNull('location_id')
                        ->orWhere('location_id', $user->office_location_id);
                })
                ->pluck('holiday_date')
                ->map(fn ($date): string => CarbonImmutable::parse((string) $date)->toDateString())
                ->all(),
            true,
        );

        $overlapLeaveSet = array_fill_keys(
            LeaveRequestDay::query()
                ->where('user_id', $user->id)
                ->whereDate('leave_date', '>=', $startStr)
                ->whereDate('leave_date', '<=', $endStr)
                ->whereIn('status', [LeaveDayStatus::PENDING, LeaveDayStatus::APPROVED])
                ->pluck('leave_date')
                ->map(fn ($date): string => CarbonImmutable::parse((string) $date)->toDateString())
                ->all(),
            true,
        );

        $activeAttendanceSet = array_fill_keys(
            AttendanceLog::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', '>=', $startStr)
                ->whereDate('work_date', '<=', $endStr)
                ->where('is_active_attempt', 1)
                ->pluck('work_date')
                ->map(fn ($date): string => CarbonImmutable::parse((string) $date)->toDateString())
                ->all(),
            true,
        );

        $activeVisitSet = array_fill_keys(
            SalesVisit::query()
                ->where('user_id', $user->id)
                ->whereDate('visit_date', '>=', $startStr)
                ->whereDate('visit_date', '<=', $endStr)
                ->where('visit_status', '!=', VisitStatus::CANCELLED)
                ->where('verification_status', '!=', VerificationStatus::REJECTED)
                ->pluck('visit_date')
                ->map(fn ($date): string => CarbonImmutable::parse((string) $date)->toDateString())
                ->all(),
            true,
        );

        $rejectedAttendanceSet = [];
        $rejectedVisitSet = [];
        if ($type === LeaveType::IZIN) {
            $rejectedAttendanceSet = array_fill_keys(
                AttendanceLog::query()
                    ->where('user_id', $user->id)
                    ->whereDate('work_date', '>=', $startStr)
                    ->whereDate('work_date', '<=', $endStr)
                    ->where('clock_in_status', VerificationStatus::REJECTED)
                    ->where('source', AttendanceSource::APP)
                    ->pluck('work_date')
                    ->map(fn ($date): string => CarbonImmutable::parse((string) $date)->toDateString())
                    ->all(),
                true,
            );

            $rejectedVisitSet = array_fill_keys(
                SalesVisit::query()
                    ->where('user_id', $user->id)
                    ->whereDate('visit_date', '>=', $startStr)
                    ->whereDate('visit_date', '<=', $endStr)
                    ->where('verification_status', VerificationStatus::REJECTED)
                    ->pluck('visit_date')
                    ->map(fn ($date): string => CarbonImmutable::parse((string) $date)->toDateString())
                    ->all(),
                true,
            );
        }

        // Build per-date breakdown & check overlaps
        /** @var list<array{date: string, year: int, month: string, value: float}> $dayRows */
        $dayRows = [];
        $totalDays = 0.0;
        /** @var array<int, float> $perYearCuti */
        $perYearCuti = [];

        $cursor = $startDate;
        while ($cursor->lessThanOrEqualTo($endDate)) {
            $dateStr = $cursor->toDateString();

            if (isset($overlapLeaveSet[$dateStr])) {
                throw ValidationException::withMessages([
                    'start_date' => ["Pengajuan gagal: Tanggal {$dateStr} sudah memiliki pengajuan Cuti/Izin/Sakit lain yang sedang diproses atau disetujui."],
                ]);
            }

            if (isset($activeAttendanceSet[$dateStr]) || isset($activeVisitSet[$dateStr])) {
                throw ValidationException::withMessages([
                    'start_date' => ["Pengajuan gagal: Tanggal {$dateStr} sudah memiliki riwayat kehadiran/kunjungan aktif."],
                ]);
            }

            if ($type === LeaveType::IZIN && (isset($rejectedAttendanceSet[$dateStr]) || isset($rejectedVisitSet[$dateStr]))) {
                throw ValidationException::withMessages([
                    'start_date' => ["Pengajuan Izin backdate ditolak pada {$dateStr} karena ada absen/kunjungan REJECTED. Selesaikan lewat Koreksi Status HR."],
                ]);
            }

            /** @var UserShiftSchedule|null $daySchedule */
            $daySchedule = $schedulesByDate->get($dateStr);
            $val = $this->balanceService->isEffectiveWorkDayFrom($user, $dateStr, isset($holidaySet[$dateStr]), $daySchedule) ? 1.0 : 0.0;

            $dayRows[] = [
                'date' => $dateStr,
                'year' => $cursor->year,
                'month' => $cursor->format('Y-m'),
                'value' => $val,
            ];
            $totalDays += $val;

            if ($type === LeaveType::CUTI && $val > 0.0) {
                $perYearCuti[$cursor->year] = ($perYearCuti[$cursor->year] ?? 0.0) + $val;
            }

            $cursor = $cursor->addDay();
        }

        if ($totalDays <= 0.0) {
            throw ValidationException::withMessages([
                'start_date' => ['Rentang tanggal yang dipilih seluruhnya jatuh pada hari libur atau jadwal OFF (0 hari kerja efektif).'],
            ]);
        }

        if ($type === LeaveType::IZIN && $totalDays > 2.0) {
            throw ValidationException::withMessages([
                'end_date' => ['Pengajuan Izin maksimal 2 hari kerja efektif.'],
            ]);
        }

        if ($type === LeaveType::IZIN) {
            /** @var array<string, float> $perMonth */
            $perMonth = [];
            foreach ($dayRows as $row) {
                $perMonth[$row['month']] = ($perMonth[$row['month']] ?? 0.0) + $row['value'];
            }

            foreach ($perMonth as $month => $requested) {
                $monthStart = CarbonImmutable::parse($month.'-01', $timezone)->toDateString();
                $monthEnd = CarbonImmutable::parse($month.'-01', $timezone)->endOfMonth()->toDateString();

                $used = LeaveRequestDay::query()
                    ->where('user_id', $user->id)
                    ->whereIn('status', [LeaveDayStatus::PENDING, LeaveDayStatus::APPROVED])
                    ->whereDate('leave_date', '>=', $monthStart)
                    ->whereDate('leave_date', '<=', $monthEnd)
                    ->whereHas('leaveRequest', fn ($query) => $query->where('type', LeaveType::IZIN))
                    ->sum('day_value');

                if ((float) $used + $requested > 2.0) {
                    throw ValidationException::withMessages([
                        'end_date' => ["Akumulasi Izin bulan {$month} melebihi 2 hari kerja efektif (terpakai {$used} hari)."],
                    ]);
                }
            }
        }

        $monthlyLimitWarning = false;
        if ($type === LeaveType::CUTI) {
            foreach ($perYearCuti as $yr => $needed) {
                $bal = $this->balanceService->ensureBalanceForYear($user, $yr, $todayLocal);
                if ($bal->availableBalance() < $needed) {
                    throw ValidationException::withMessages([
                        'start_date' => ["Saldo cuti tahun {$yr} tidak mencukupi (tersedia {$bal->availableBalance()} hari, dibutuhkan {$needed} hari)."],
                    ]);
                }
            }

            $monthlyLimitWarning = $this->exceedsMonthlyLeaveLimit($user->id, $dayRows);
        }

        $attachmentPaths = [];
        foreach ($files as $file) {
            $attachmentPaths[] = $this->imageEvidence->storePrivateAttachment($file, 'leave-attachments', $user->id);
        }

        $attachmentPath = $attachmentPaths[0] ?? null;

        try {
            $leaveRequest = DB::transaction(function () use (
                $user,
                $type,
                $startStr,
                $endStr,
                $timezone,
                $totalDays,
                $validated,
                $attachmentPath,
                $attachmentPaths,
                $dayRows,
                $perYearCuti,
                $todayLocal,
            ): LeaveRequest {
                User::query()->whereKey($user->id)->lockForUpdate()->first();

                $lockedOverlapLeave = LeaveRequestDay::query()
                    ->where('user_id', $user->id)
                    ->whereDate('leave_date', '>=', $startStr)
                    ->whereDate('leave_date', '<=', $endStr)
                    ->whereIn('status', [LeaveDayStatus::PENDING, LeaveDayStatus::APPROVED])
                    ->exists();
                if ($lockedOverlapLeave) {
                    throw ValidationException::withMessages([
                        'start_date' => ['Pengajuan gagal: Terdapat tanggal pada rentang ini yang sudah memiliki pengajuan lain yang sedang diproses atau disetujui.'],
                    ]);
                }

                $lockedHasActiveAttendance = AttendanceLog::query()
                    ->where('user_id', $user->id)
                    ->whereDate('work_date', '>=', $startStr)
                    ->whereDate('work_date', '<=', $endStr)
                    ->where('is_active_attempt', 1)
                    ->exists();
                $lockedHasActiveVisit = SalesVisit::query()
                    ->where('user_id', $user->id)
                    ->whereDate('visit_date', '>=', $startStr)
                    ->whereDate('visit_date', '<=', $endStr)
                    ->where('visit_status', '!=', VisitStatus::CANCELLED)
                    ->where('verification_status', '!=', VerificationStatus::REJECTED)
                    ->exists();
                if ($lockedHasActiveAttendance || $lockedHasActiveVisit) {
                    throw ValidationException::withMessages([
                        'start_date' => ['Pengajuan gagal: Terdapat tanggal pada rentang ini yang sudah memiliki riwayat kehadiran/kunjungan aktif.'],
                    ]);
                }

                if ($type === LeaveType::IZIN) {
                    $lockedRejectedAttendance = AttendanceLog::query()
                        ->where('user_id', $user->id)
                        ->whereDate('work_date', '>=', $startStr)
                        ->whereDate('work_date', '<=', $endStr)
                        ->where('clock_in_status', VerificationStatus::REJECTED)
                        ->where('source', AttendanceSource::APP)
                        ->lockForUpdate()
                        ->exists();
                    $lockedRejectedVisit = SalesVisit::query()
                        ->where('user_id', $user->id)
                        ->whereDate('visit_date', '>=', $startStr)
                        ->whereDate('visit_date', '<=', $endStr)
                        ->where('verification_status', VerificationStatus::REJECTED)
                        ->lockForUpdate()
                        ->exists();

                    if ($lockedRejectedAttendance || $lockedRejectedVisit) {
                        throw ValidationException::withMessages([
                            'start_date' => ['Pengajuan Izin backdate ditolak karena ada absen/kunjungan REJECTED. Selesaikan lewat Koreksi Status HR.'],
                        ]);
                    }

                    /** @var array<string, float> $lockedPerMonth */
                    $lockedPerMonth = [];
                    foreach ($dayRows as $row) {
                        $lockedPerMonth[$row['month']] = ($lockedPerMonth[$row['month']] ?? 0.0) + $row['value'];
                    }

                    foreach ($lockedPerMonth as $month => $requested) {
                        $monthStart = CarbonImmutable::parse($month.'-01', $timezone)->toDateString();
                        $monthEnd = CarbonImmutable::parse($month.'-01', $timezone)->endOfMonth()->toDateString();

                        $used = (float) LeaveRequestDay::query()
                            ->where('user_id', $user->id)
                            ->whereIn('status', [LeaveDayStatus::PENDING, LeaveDayStatus::APPROVED])
                            ->whereDate('leave_date', '>=', $monthStart)
                            ->whereDate('leave_date', '<=', $monthEnd)
                            ->whereHas('leaveRequest', fn ($query) => $query->where('type', LeaveType::IZIN))
                            ->sum('day_value');

                        if ($used + $requested > 2.0) {
                            throw ValidationException::withMessages([
                                'end_date' => ["Akumulasi Izin bulan {$month} melebihi 2 hari kerja efektif (terpakai {$used} hari)."],
                            ]);
                        }
                    }
                }

                /** @var array<int, LeaveBalance> $lockedBalances */
                $lockedBalances = [];
                if ($type === LeaveType::CUTI) {
                    foreach ($perYearCuti as $yr => $needed) {
                        $this->balanceService->ensureBalanceForYear($user, $yr, $todayLocal);
                        $bal = LeaveBalance::query()
                            ->where('user_id', $user->id)
                            ->where('year', $yr)
                            ->lockForUpdate()
                            ->firstOrFail();

                        if ($bal->availableBalance() < $needed) {
                            throw ValidationException::withMessages([
                                'start_date' => ["Saldo cuti tahun {$yr} tidak mencukupi (tersedia {$bal->availableBalance()} hari, dibutuhkan {$needed} hari)."],
                            ]);
                        }

                        $lockedBalances[$yr] = $bal;
                    }
                }

                $header = LeaveRequest::query()->create([
                    'user_id' => $user->id,
                    'type' => $type,
                    'start_date' => $startStr,
                    'end_date' => $endStr,
                    'total_days' => $totalDays,
                    'reason' => trim((string) $validated['reason']),
                    'attachment_path' => $attachmentPath,
                    'attachment_paths' => $attachmentPaths !== [] ? $attachmentPaths : null,
                    'status' => LeaveStatus::PENDING,
                ]);

                foreach ($dayRows as $row) {
                    LeaveRequestDay::query()->create([
                        'leave_request_id' => $header->id,
                        'user_id' => $user->id,
                        'leave_date' => $row['date'],
                        'day_value' => $row['value'],
                        'status' => LeaveDayStatus::PENDING,
                    ]);
                }

                if ($type === LeaveType::CUTI) {
                    foreach ($perYearCuti as $yr => $needed) {
                        $bal = $lockedBalances[$yr];
                        $bal->update([
                            'pending_days' => (float) $bal->pending_days + $needed,
                        ]);
                    }
                }

                return $header;
            });
        } catch (Throwable $e) {
            foreach ($attachmentPaths as $storedPath) {
                $this->imageEvidence->delete($storedPath);
            }

            throw $e;
        }

        $hrConflictWarning = false;
        if ($user->role === UserRole::HR_ADMIN && in_array($type, [LeaveType::CUTI, LeaveType::IZIN], true)) {
            $warningDates = collect($dayRows)
                ->filter(fn (array $row): bool => $row['value'] > 0.0)
                ->pluck('date')
                ->values()
                ->all();

            if ($warningDates !== []) {
                $activeHrCount = User::query()
                    ->where('role', UserRole::HR_ADMIN)
                    ->where('is_active', true)
                    ->count();

                $otherHrByDate = LeaveRequestDay::query()
                    ->where('user_id', '!=', $user->id)
                    ->whereIn('status', [LeaveDayStatus::PENDING, LeaveDayStatus::APPROVED])
                    ->where(function ($query) use ($warningDates): void {
                        foreach ($warningDates as $date) {
                            $query->orWhereDate('leave_date', $date);
                        }
                    })
                    ->where('day_value', '>', 0)
                    ->whereHas('user', fn ($q) => $q->where('role', UserRole::HR_ADMIN)->where('is_active', true))
                    ->get(['leave_date', 'user_id'])
                    ->groupBy(fn (LeaveRequestDay $day): string => $day->leave_date->toDateString())
                    ->map(fn (Collection $days): int => $days->pluck('user_id')->unique()->count());

                foreach ($warningDates as $date) {
                    if (($activeHrCount - 1 - (int) ($otherHrByDate[$date] ?? 0)) < 2) {
                        $hrConflictWarning = true;

                        break;
                    }
                }
            }
        }

        StatusChangedNotification::notifyHrAdmins(
            $user->id,
            'Pengajuan Baru',
            "{$user->name} mengajukan {$type->label()} ({$startStr} - {$endStr}).",
            '/admin/leaves',
        );

        return response()->json([
            'leave_request' => $leaveRequest->load('days'),
            'monthly_limit_warning' => $monthlyLimitWarning,
            'hr_conflict_warning' => $hrConflictWarning,
        ], 201);
    }

    public function cancelOwn(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($leaveRequest->user_id !== $user->id) {
            abort(403);
        }

        DB::transaction(function () use ($leaveRequest, $user): void {
            $lockedRequest = LeaveRequest::query()
                ->whereKey($leaveRequest->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedRequest->status !== LeaveStatus::PENDING) {
                throw ValidationException::withMessages([
                    'leave' => ['Hanya pengajuan berstatus PENDING yang dapat dibatalkan sendiri.'],
                ]);
            }

            $pendingDays = $lockedRequest->days()
                ->where('status', LeaveDayStatus::PENDING)
                ->lockForUpdate()
                ->get();

            if ($lockedRequest->type === LeaveType::CUTI) {
                foreach ($pendingDays->groupBy(fn (LeaveRequestDay $d): int => (int) $d->leave_date->year) as $year => $days) {
                    $sum = (float) $days->sum(fn (LeaveRequestDay $d): float => (float) $d->day_value);
                    $bal = LeaveBalance::query()
                        ->where('user_id', $user->id)
                        ->where('year', (int) $year)
                        ->lockForUpdate()
                        ->first();
                    if ($bal !== null && $sum > 0.0) {
                        $bal->update(['pending_days' => max(0.0, (float) $bal->pending_days - $sum)]);
                    }
                }
            }

            $lockedRequest->days()
                ->where('status', LeaveDayStatus::PENDING)
                ->update([
                    'status' => LeaveDayStatus::CANCELLED,
                    'cancelled_by' => $user->id,
                    'cancelled_at' => now(),
                    'cancel_reason' => 'Dibatalkan oleh pemohon',
                ]);

            $lockedRequest->update(['status' => LeaveStatus::CANCELLED]);
        });

        return response()->json(['leave_request' => $leaveRequest->fresh('days')]);
    }

    /**
     * @return array{
     *     max_date: string,
     *     work_dates: list<string>,
     *     published_dates: list<string>,
     *     requires_published_schedule: bool,
     *     min_start_dates: array{CUTI: string|null, IZIN: string, SAKIT: string}
     * }
     */
    private function buildCalendarContext(User $user, CarbonImmutable $todayLocal): array
    {
        $timezone = $user->officeLocation->timezone;
        $usesPatternSchedule = $user->default_shift_pattern_id !== null;
        $windowStart = $todayLocal->subDays(21);

        if (! $usesPatternSchedule) {
            $maxDate = $todayLocal->addDays(90);
        } else {
            $latestSchedule = $user->shiftSchedules()->max('work_date');
            $maxDate = $latestSchedule !== null
                ? CarbonImmutable::parse((string) $latestSchedule, $timezone)->startOfDay()
                : $todayLocal->startOfDay();

            if ($maxDate->lessThan($todayLocal)) {
                $maxDate = $todayLocal->startOfDay();
            }
        }

        $holidayDates = Holiday::query()
            ->whereDate('holiday_date', '>=', $windowStart->toDateString())
            ->whereDate('holiday_date', '<=', $maxDate->toDateString())
            ->where(function ($query) use ($user): void {
                $query->whereNull('location_id')
                    ->orWhere('location_id', $user->office_location_id);
            })
            ->pluck('holiday_date')
            ->map(fn ($date): string => CarbonImmutable::parse((string) $date)->toDateString())
            ->all();
        $holidaySet = array_fill_keys($holidayDates, true);

        $workDates = [];
        $publishedDates = [];

        if (! $usesPatternSchedule) {
            $locationWorkDays = $user->officeLocation->work_days;
            $manualDayOffDates = $user->shiftSchedules()
                ->whereDate('work_date', '>=', $windowStart->toDateString())
                ->whereDate('work_date', '<=', $maxDate->toDateString())
                ->where('source', ScheduleSource::MANUAL_OVERRIDE->value)
                ->where('is_day_off', true)
                ->pluck('work_date')
                ->map(fn ($date): string => CarbonImmutable::parse((string) $date)->toDateString())
                ->all();
            $manualDayOffSet = array_fill_keys($manualDayOffDates, true);

            for ($cursor = $windowStart; $cursor->lessThanOrEqualTo($maxDate); $cursor = $cursor->addDay()) {
                $date = $cursor->toDateString();

                if (isset($holidaySet[$date]) || isset($manualDayOffSet[$date])) {
                    continue;
                }

                if (in_array($cursor->dayOfWeekIso, $locationWorkDays, true)) {
                    $workDates[] = $date;
                }
            }
        } else {
            $schedules = $user->shiftSchedules()
                ->whereDate('work_date', '>=', $windowStart->toDateString())
                ->whereDate('work_date', '<=', $maxDate->toDateString())
                ->get(['work_date', 'is_day_off']);

            foreach ($schedules as $schedule) {
                $date = $schedule->work_date->toDateString();
                $publishedDates[] = $date;

                if (! $schedule->is_day_off && ! isset($holidaySet[$date])) {
                    $workDates[] = $date;
                }
            }

            sort($publishedDates);
        }

        sort($workDates);

        $minBackdate = $this->findMinBackdateDate($user, $todayLocal, 2)->toDateString();
        $minStartDates = [
            'CUTI' => null,
            'IZIN' => $minBackdate,
            'SAKIT' => $minBackdate,
        ];

        $workDateSet = array_fill_keys($workDates, true);
        $cursor = $todayLocal;
        $counted = 0;

        while ($counted < 3 && $cursor->lessThanOrEqualTo($maxDate)) {
            if (isset($workDateSet[$cursor->toDateString()])) {
                $counted++;
            }

            $cursor = $cursor->addDay();
        }

        if ($counted >= 3) {
            $minStartDates['CUTI'] = $cursor->toDateString();
        }

        return [
            'max_date' => $maxDate->toDateString(),
            'work_dates' => $workDates,
            'published_dates' => $publishedDates,
            'requires_published_schedule' => $usesPatternSchedule,
            'min_start_dates' => $minStartDates,
        ];
    }

    /**
     * @return array<string, float>
     */
    private function cutiDaysByMonth(User $user, CarbonImmutable $todayLocal, CarbonImmutable $maxDate): array
    {
        $rows = LeaveRequestDay::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [LeaveDayStatus::PENDING, LeaveDayStatus::APPROVED])
            ->whereDate('leave_date', '>=', $todayLocal->startOfMonth()->toDateString())
            ->whereDate('leave_date', '<=', $maxDate->toDateString())
            ->whereHas('leaveRequest', fn ($query) => $query->where('type', LeaveType::CUTI))
            ->get(['leave_date', 'day_value']);

        $byMonth = [];

        foreach ($rows as $row) {
            $month = $row->leave_date->format('Y-m');
            $byMonth[$month] = ($byMonth[$month] ?? 0.0) + (float) $row->day_value;
        }

        return $byMonth;
    }

    private function findMinBackdateDate(User $user, CarbonImmutable $todayLocal, int $effectiveWorkDays): CarbonImmutable
    {
        $cursor = $todayLocal;
        $counted = 0;

        for ($i = 0; $i < 20 && $counted < $effectiveWorkDays; $i++) {
            $cursor = $cursor->subDay();
            if ($this->balanceService->isEffectiveWorkDayReadOnly($user, $cursor->toDateString())) {
                $counted++;
            }
        }

        return $cursor;
    }

    private function isAtLeastThreeEffectiveWorkDaysAhead(
        User $user,
        CarbonImmutable $todayLocal,
        CarbonImmutable $startDate,
    ): bool {
        $cursor = $startDate->subDay();
        $counted = 0;

        for ($i = 0; $i < 30 && $counted < 3; $i++) {
            if ($this->balanceService->isEffectiveWorkDayReadOnly($user, $cursor->toDateString())) {
                $counted++;
                if ($counted === 3) {
                    break;
                }
            }
            $cursor = $cursor->subDay();
        }

        return $counted >= 3 && $todayLocal->lessThanOrEqualTo($cursor);
    }

    /**
     * @param  list<array{date: string, year: int, month: string, value: float}>  $dayRows
     */
    private function exceedsMonthlyLeaveLimit(int $userId, array $dayRows): bool
    {
        /** @var array<string, float> $byMonth */
        $byMonth = [];
        foreach ($dayRows as $row) {
            if ($row['value'] > 0.0) {
                $byMonth[$row['month']] = ($byMonth[$row['month']] ?? 0.0) + $row['value'];
            }
        }

        foreach ($byMonth as $month => $requestedDays) {
            $monthStart = "{$month}-01";
            $monthEnd = CarbonImmutable::parse($monthStart)->endOfMonth()->toDateString();

            $existingInMonth = (float) LeaveRequestDay::query()
                ->where('user_id', $userId)
                ->whereDate('leave_date', '>=', $monthStart)
                ->whereDate('leave_date', '<=', $monthEnd)
                ->whereIn('status', [LeaveDayStatus::PENDING, LeaveDayStatus::APPROVED])
                ->whereHas('leaveRequest', fn ($q) => $q->where('type', LeaveType::CUTI))
                ->sum('day_value');

            if (($existingInMonth + $requestedDays) > 2.0) {
                return true;
            }
        }

        return false;
    }
}
