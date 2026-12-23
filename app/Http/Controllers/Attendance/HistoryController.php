<?php

namespace App\Http\Controllers\Attendance;

use App\Enums\AttendanceSource;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\ActivityCategory;
use App\Models\AttendanceLog;
use App\Models\SalesVisit;
use App\Models\User;
use App\Services\AttendanceCalendarService;
use App\Services\ImageEvidenceService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class HistoryController extends Controller
{
    public function __construct(
        private readonly ImageEvidenceService $imageEvidence,
        private readonly AttendanceCalendarService $attendanceCalendar,
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $user->loadMissing('officeLocation');
        $timezone = $user->officeLocation->timezone;
        $nowUtc = CarbonImmutable::now('UTC');
        $nowLocal = $nowUtc->setTimezone($timezone)->startOfDay();
        $todayDate = $nowLocal->toDateString();

        $range = $request->query('range') === '30d' ? '30d' : 'month';
        $month = (string) $request->query('month', $nowLocal->format('Y-m'));

        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            $month = $nowLocal->format('Y-m');
        }

        if ($range === '30d') {
            $startDate = $nowLocal->subDays(29)->toDateString();
            $endDate = $todayDate;
            $month = $nowLocal->format('Y-m');
        } else {
            $monthStart = CarbonImmutable::parse("{$month}-01", $timezone)->startOfDay();
            $startDate = $monthStart->toDateString();
            $endDate = $monthStart->endOfMonth()->toDateString();
        }

        $items = AttendanceLog::query()
            ->with(['location:id,name,timezone', 'shift:id,code'])
            ->where('user_id', $user->id)
            ->whereDate('work_date', '>=', $startDate)
            ->whereDate('work_date', '<=', $endDate)
            ->orderByDesc('work_date')
            ->orderByDesc('attempt_no')
            ->get()
            ->map(fn (AttendanceLog $log): array => [
                'id' => $log->id,
                'date' => $log->work_date->toDateString(),
                'attempt_no' => $log->attempt_no,
                'shift' => $log->shift !== null ? $log->shift->code : '-',
                'source' => $log->source->value,
                'clock_in_at' => $log->clock_in_at?->setTimezone($timezone)->format('H:i'),
                'clock_out_at' => $log->clock_out_at?->setTimezone($timezone)->format('H:i'),
                'clock_in_status' => $log->clock_in_status->value,
                'clock_out_status' => $log->clock_out_status?->value,
                'clock_in_flags' => $log->clock_in_anomaly_flags ?? [],
                'clock_out_flags' => $log->clock_out_anomaly_flags ?? [],
                'clock_in_reject_reason' => $log->clock_in_reject_reason,
                'clock_out_reject_reason' => $log->clock_out_reject_reason,
                'late_minutes' => $log->late_minutes,
                'early_leave_minutes' => $log->early_leave_minutes,
                'clock_in_notes' => $log->clock_in_notes,
                'clock_out_notes' => $log->clock_out_notes,
                'clock_in_photo_url' => $log->clock_in_photo_url !== null
                    ? $this->imageEvidence->signedUrl($log->clock_in_photo_url)
                    : null,
                'clock_out_photo_url' => $log->clock_out_photo_url !== null
                    ? $this->imageEvidence->signedUrl($log->clock_out_photo_url)
                    : null,
                'clock_in_photo_notice' => $log->clock_in_photo_url === null
                    ? ($log->source === AttendanceSource::MANUAL_HR
                        ? 'Tanpa foto (input manual HR)'
                        : 'Berkas melewati retensi 12 bulan')
                    : null,
                'clock_out_photo_notice' => $log->clock_out_at !== null && $log->clock_out_photo_url === null
                    ? ($log->source === AttendanceSource::MANUAL_HR
                        ? 'Tanpa foto (input manual HR)'
                        : 'Berkas melewati retensi 12 bulan')
                    : null,
            ]);

        $salesVisits = SalesVisit::query()
            ->with('outletLocation:id,name,code,timezone,radius_m')
            ->where('user_id', $user->id)
            ->whereDate('visit_date', '>=', $startDate)
            ->whereDate('visit_date', '<=', $endDate)
            ->orderByDesc('visit_in_at')
            ->get();

        $visitCategoryIds = $salesVisits
            ->flatMap(fn (SalesVisit $visit): array => is_array($visit->activity_category_ids) && $visit->activity_category_ids !== []
                ? array_map('intval', $visit->activity_category_ids)
                : ($visit->activity_category_id !== null ? [(int) $visit->activity_category_id] : []))
            ->unique()
            ->values();
        $visitCategoryNames = $visitCategoryIds->isEmpty()
            ? []
            : ActivityCategory::query()->whereIn('id', $visitCategoryIds)->pluck('name', 'id')->all();

        $salesVisits = $salesVisits
            ->map(function (SalesVisit $visit) use ($visitCategoryNames): array {
                $radius = $visit->outlet_radius_m ?? $visit->outletLocation->radius_m;
                $distance = (float) ($visit->visit_in_distance_m ?? 0);
                $categoryIds = is_array($visit->activity_category_ids) && $visit->activity_category_ids !== []
                    ? array_map('intval', $visit->activity_category_ids)
                    : ($visit->activity_category_id !== null ? [(int) $visit->activity_category_id] : []);
                $categoryList = array_values(array_filter(array_map(
                    fn (int $id): ?string => $visitCategoryNames[$id] ?? null,
                    $categoryIds,
                )));
                $categoryLabel = implode(', ', $categoryList);

                return [
                    'id' => $visit->id,
                    'date' => $visit->visit_date->toDateString(),
                    'outlet_name' => $visit->placeLabel(),
                    'outlet_code' => $visit->placeCode(),
                    'activity_category' => $categoryLabel !== '' ? $categoryLabel : '-',
                    'activity_categories' => $categoryList,
                    'visit_in_at' => $visit->visit_in_at?->setTimezone($visit->outletLocation->timezone)->format('H:i'),
                    'visit_out_at' => $visit->visit_out_at?->setTimezone($visit->outletLocation->timezone)->format('H:i'),
                    'visit_status' => $visit->visit_status->value,
                    'verification_status' => $visit->verification_status->value,
                    'is_within_radius' => $distance <= $radius,
                    'radius_label' => $distance <= $radius ? 'Di dalam radius' : 'Di luar radius',
                ];
            });

        $component = $user->role === UserRole::HR_ADMIN
            ? 'admin/RiwayatSaya'
            : 'office/Riwayat';

        return Inertia::render($component, [
            'mode' => 'office',
            'range' => $range,
            'month' => $month,
            'todayDate' => $todayDate,
            'items' => $items,
            'attendanceLogs' => $items,
            'salesVisits' => $salesVisits,
            'calendarDays' => $this->attendanceCalendar->forMonth(
                $user,
                CarbonImmutable::parse("{$month}-01", $timezone),
            ),
        ]);
    }
}
