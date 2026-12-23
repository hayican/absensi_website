<script lang="ts">
    import { untrack } from 'svelte';
    import { page, router } from '@inertiajs/svelte';
    import AlertTriangle from '@lucide/svelte/icons/alert-triangle';
    import CalendarDays from '@lucide/svelte/icons/calendar-days';
    import ChevronDown from '@lucide/svelte/icons/chevron-down';
    import ChevronLeft from '@lucide/svelte/icons/chevron-left';
    import ChevronRight from '@lucide/svelte/icons/chevron-right';
    import CircleCheck from '@lucide/svelte/icons/circle-check';
    import FileText from '@lucide/svelte/icons/file-text';
    import Paperclip from '@lucide/svelte/icons/paperclip';
    import Plus from '@lucide/svelte/icons/plus';
    import AppHead from '@/components/AppHead.svelte';
    import InfoTooltip from '@/components/InfoTooltip.svelte';
    import StatusNotificationCard from '@/components/StatusNotificationCard.svelte';
    import { Button } from '@/components/ui/button';
    import { Dialog, DialogContent } from '@/components/ui/dialog';
    import FileDropzone from '@/components/ui/FileDropzone.svelte';
    import { Input } from '@/components/ui/input';
    import { Sheet, SheetContent } from '@/components/ui/sheet';
    import { readXsrfToken } from '@/lib/gpsClient';
    import type { GantiHariItem, GantiHariProps } from '@/components/attendance/GantiHariRequestSection.svelte';
    import { getStatusHint } from '@/lib/statusHints';
    import { notify } from '@/lib/statusNotify.svelte';

    type LeaveType = 'CUTI' | 'IZIN' | 'SAKIT';

    type LeaveDay = {
        id: number;
        leave_date: string;
        day_value: string | number;
        status: string;
        cancel_reason: string | null;
    };

    type LeaveRequestItem = {
        id: number;
        type: LeaveType;
        start_date: string;
        end_date: string;
        total_days: string | number;
        reason: string;
        status: string;
        reject_reason: string | null;
        reviewed_at: string | null;
        reviewer: { name: string } | null;
        days: LeaveDay[];
        attachment_url: string | null;
        attachment_urls?: string[];
    };

    type LeaveCalendar = {
        max_date: string;
        work_dates: string[];
        published_dates: string[];
        requires_published_schedule: boolean;
        min_start_dates: {
            CUTI: string | null;
            IZIN: string;
            SAKIT: string;
        };
    };

    type AttendanceRequestType = 'BOTH' | 'CLOCK_OUT' | 'CLOCK_IN';
    type CalendarTone = 'green' | 'yellow' | 'red' | 'leave' | 'holiday' | 'neutral';

    type CalendarDayItem = {
        date: string;
        tone: CalendarTone;
        label: string;
        can_request_attendance: boolean;
        suggested_request_type: AttendanceRequestType | null;
        allowed_request_types: AttendanceRequestType[];
        pending_request_id: number | null;
        shift_code?: string | null;
        shift_start?: string | null;
        shift_end?: string | null;
    };

    type AttendanceRequestItem = {
        id: number;
        user_id: number;
        work_date: string;
        request_type: AttendanceRequestType;
        clock_in_time: string | null;
        clock_out_time: string | null;
        reason: string;
        status: string;
        reject_reason: string | null;
        reviewed_at: string | null;
        attachment_url: string | null;
        attachment_urls?: string[];
        reviewer: { id?: number; name: string } | null;
    };

    type LeaveProps = {
        office: {
            timezone: string;
        };
        balance: {
            year: number;
            base_quota: number;
            prorated_deduction: number;
            collective_leave_deduction: number;
            used_days: number;
            pending_days: number;
            adjustment_days: number;
            available_balance: number;
            eligible_for_annual_leave: boolean;
        };
        requests: LeaveRequestItem[];
        todayDate: string;
        calendar: LeaveCalendar;
        cutiDaysByMonth: Record<string, number>;
        attendanceRequests?: AttendanceRequestItem[];
        gantiHari?: GantiHariProps | null;
        attendanceCalendarDays?: CalendarDayItem[];
        initialTab?: string | null;
        initialDate?: string | null;
        initialType?: string | null;
    };

    type LeavePageProps = LeaveProps & {
        desktop?: boolean;
    };

    let {
        office,
        balance,
        requests,
        todayDate,
        calendar,
        cutiDaysByMonth,
        attendanceRequests = [],
        gantiHari = null,
        attendanceCalendarDays = [],
        initialTab = null,
        initialDate = null,
        initialType = null,
        desktop = false,
    }: LeavePageProps = $props();

    const badgeBase =
        'inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] font-medium whitespace-nowrap';
    const toneSuccess =
        'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300';
    const toneWarning =
        'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300';
    const toneError =
        'border-red-200 bg-red-50 text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300';
    const toneInfo = 'border-primary/25 bg-muted text-primary dark:border-[#e8b882]/30 dark:text-[#e8b882]';
    const toneBrand = 'border-primary/30 bg-muted text-primary dark:border-[#e8b882]/30 dark:text-[#e8b882]';
    const toneNeutral = 'border-border bg-muted text-muted-foreground';

    function typeMeta(type: LeaveType): { label: string; className: string } {
        switch (type) {
            case 'CUTI':
                return { label: 'Cuti', className: `${badgeBase} ${toneBrand}` };
            case 'IZIN':
                return { label: 'Izin', className: `${badgeBase} ${toneInfo}` };
            case 'SAKIT':
                return { label: 'Sakit', className: `${badgeBase} ${toneError}` };
            default:
                return { label: type, className: `${badgeBase} ${toneNeutral}` };
        }
    }

    function statusMeta(status: string): { label: string; className: string } {
        switch (status) {
            case 'PENDING':
                return { label: 'Menunggu', className: `${badgeBase} ${toneWarning}` };
            case 'APPROVED':
                return { label: 'Disetujui', className: `${badgeBase} ${toneSuccess}` };
            case 'REJECTED':
                return { label: 'Ditolak', className: `${badgeBase} ${toneError}` };
            case 'PARTIALLY_CANCELLED':
                return { label: 'Sebagian dibatalkan', className: `${badgeBase} ${toneInfo}` };
            case 'CANCELLED':
                return { label: 'Dibatalkan', className: `${badgeBase} ${toneNeutral}` };
            default:
                return { label: status, className: `${badgeBase} ${toneNeutral}` };
        }
    }

    function formatDate(value: string | null | undefined): string {
        if (!value) {
            return '-';
        }

        const datePart = value.slice(0, 10);
        const [year, month, day] = datePart.split('-');

        return year && month && day ? `${day}-${month}-${year}` : value;
    }

    function formatDays(value: string | number): string {
        const raw = Number(value);
        const days = Number.isFinite(raw) ? (Math.abs(raw) < 0.05 ? 0 : raw) : 0;

        return Number.isInteger(days) ? String(days) : days.toFixed(1);
    }

    function formatMonth(value: string): string {
        return new Intl.DateTimeFormat('id-ID', {
            month: 'long',
            year: 'numeric',
            timeZone: office.timezone,
        }).format(new Date(`${value}-01T12:00:00Z`));
    }

    function formatShortIdDate(value: string): string {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(value.slice(0, 10))) {
            return value;
        }
        return new Intl.DateTimeFormat('id-ID', {
            day: 'numeric',
            month: 'short',
            year: 'numeric',
            timeZone: office.timezone,
        }).format(new Date(`${value.slice(0, 10)}T12:00:00Z`));
    }

    function eachDate(start: string, end: string): string[] {
        if (!start || !end || end < start) {
            return [];
        }

        const dates: string[] = [];
        const endMs = Date.parse(`${end}T12:00:00Z`);

        for (let ms = Date.parse(`${start}T12:00:00Z`); ms <= endMs; ms += 86_400_000) {
            dates.push(new Date(ms).toISOString().slice(0, 10));
        }
        return dates;
    }

    let formOpen = $state(false);
    let wasFormOpen = false;
    let type = $state<LeaveType>('IZIN');
    // svelte-ignore state_referenced_locally
    let startDate = $state(desktop ? todayDate : '');
    // svelte-ignore state_referenced_locally
    let endDate = $state(desktop ? todayDate : '');
    let reason = $state('');
    let attachments = $state<File[]>([]);
    let attachmentError = $state<string | null>(null);
    let submitting = $state(false);
    let cancellingId = $state<number | null>(null);
    let cancelTarget = $state<LeaveRequestItem | null>(null);
    let formError = $state<string | null>(null);
    let pageFeedback = $state<{
        type: 'success' | 'error';
        message: string;
    } | null>(null);
    let serverWarnings = $state<string[]>([]);

    $effect(() => {
        const isOpen = formOpen;
        if (!desktop && wasFormOpen && !isOpen) {
            untrack(() => {
                formError = null;
            });
        }
        wasFormOpen = isOpen;
    });

    const typeOptions = $derived.by<
        { value: LeaveType; label: string; hint: string }[]
    >(() => {
        const options: { value: LeaveType; label: string; hint: string }[] = [];

        if (
            balance.eligible_for_annual_leave &&
            calendar.min_start_dates.CUTI !== null &&
            calendar.min_start_dates.CUTI <= calendar.max_date
        ) {
            options.push({
                value: 'CUTI',
                label: 'Cuti',
                hint: 'Ajukan minimal H-3 hari kerja, batas normal 2 hari/bulan, tidak bisa mundur tanggal.',
            });
        }

        options.push({
            value: 'IZIN',
            label: 'Izin',
            hint: 'Maksimal 2 hari kerja, boleh susulan maksimal 2 hari kerja.',
        });

        options.push({
            value: 'SAKIT',
            label: 'Sakit',
            hint: 'Boleh susulan maksimal 2 hari kerja dan wajib lampirkan surat dokter (SKD).',
        });

        return options;
    });

    const selectedTypeHint = $derived(
        typeOptions.find((option) => option.value === type)?.hint ?? '',
    );

    const minStartDate = $derived(
        calendar.min_start_dates[type] ?? todayDate,
    );

    const selectedDates = $derived(eachDate(startDate, endDate));
    const previewCalendarDays = $derived(selectedDates.length);
    const workDateSet = $derived(new Set(calendar.work_dates));
    const publishedDateSet = $derived(new Set(calendar.published_dates));

    const previewWorkDates = $derived(
        selectedDates.filter((date) => workDateSet.has(date)),
    );
    const previewTotalDays = $derived(previewWorkDates.length);

    const unpublishedDates = $derived(
        calendar.requires_published_schedule
            ? selectedDates.filter((date) => !publishedDateSet.has(date))
            : [],
    );

    const monthlyUsage = $derived.by<Record<string, number>>(() => {
        if (type !== 'CUTI') {
            return {};
        }

        const usage: Record<string, number> = { ...cutiDaysByMonth };

        for (const date of previewWorkDates) {
            const month = date.slice(0, 7);
            usage[month] = (usage[month] ?? 0) + 1;
        }

        return usage;
    });

    const monthlyWarningMonths = $derived(
        Object.entries(monthlyUsage)
            .filter(([, value]) => value > 2)
            .map(([month]) => month),
    );

    const invalidRange = $derived(
        startDate === '' || endDate === '' || endDate < startDate,
    );
    const outsideAllowedWindow = $derived(
        startDate < minStartDate || endDate > calendar.max_date,
    );
    const noEffectiveDays = $derived(previewTotalDays <= 0);
    const exceedsBalance = $derived(
        type === 'CUTI' && previewTotalDays > balance.available_balance,
    );
    const izinTooLong = $derived(type === 'IZIN' && previewTotalDays > 2);
    const hasUnpublishedDates = $derived(unpublishedDates.length > 0);
    const reasonInvalid = $derived(reason.trim().length < 3);
    const attachmentMissing = $derived(
        type === 'SAKIT' && attachments.length === 0,
    );
    const hasAttachment = $derived(attachments.length > 0);

    const canSubmit = $derived(
        !submitting &&
            !invalidRange &&
            !outsideAllowedWindow &&
            !noEffectiveDays &&
            !exceedsBalance &&
            !izinTooLong &&
            !hasUnpublishedDates &&
            !reasonInvalid &&
            !attachmentMissing &&
            attachmentError === null,
    );

    function chooseType(nextType: LeaveType) {
        type = nextType;
        formError = null;
        const nextMinDate =
            calendar.min_start_dates[nextType] ?? todayDate;
        startDate = nextMinDate;
        endDate = nextMinDate;

        if (nextType === 'CUTI') {
            clearAttachment();
        }
    }

    function openForm() {
        formTab = 'leave';
        formOpen = true;
        pageFeedback = null;
        serverWarnings = [];
        formError = null;
        reason = '';
        clearAttachment();
        type = 'IZIN';
        startDate = todayDate;
        endDate = todayDate;
    }

    function openGantiHariForm() {
        activateGantiHariTab();
        if (!desktop) {
            formOpen = true;
        }
    }

    function clearAttachment() {
        attachments = [];
        attachmentError = null;
    }

    async function submitLeave() {
        if (!canSubmit) {
            return;
        }

        submitting = true;
        formError = null;

        try {
            const form = new FormData();
            form.append('type', type);
            form.append('start_date', startDate);
            form.append('end_date', endDate);
            form.append('reason', reason.trim());

            if (
                (type === 'SAKIT' || type === 'IZIN') &&
                attachments.length > 0
            ) {
                for (const file of attachments) {
                    form.append('attachments[]', file);
                }
            }

            const res = await fetch('/leave', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: form,
            });

            const data = (await res.json()) as {
                message?: string;
                errors?: Record<string, string[]>;
                monthly_limit_warning?: boolean;
                hr_conflict_warning?: boolean;
            };

            if (!res.ok) {
                const firstError = data.errors
                    ? Object.values(data.errors).flat()[0]
                    : null;
                formError =
                    firstError ??
                    data.message ??
                    'Pengajuan gagal. Periksa kembali data Anda.';
                return;
            }

            serverWarnings = [];

            if (data.monthly_limit_warning) {
                serverWarnings.push(
                    'Cuti melebihi 2 hari/bulan. HR akan meminta konfirmasi sebelum menyetujui.',
                );
            }

            if (data.hr_conflict_warning) {
                serverWarnings.push(
                    'Pada tanggal itu, HR yang masuk kurang dari 2 orang sehingga persetujuan mungkin agak lama.',
                );
            }

            formOpen = false;
            pageFeedback = null;
            notify.success(
                'Pengajuan Terkirim',
                'Menunggu cek HR.',
            );
            reason = '';
            clearAttachment();
            router.reload();
        } catch {
            formError = 'Koneksi bermasalah. Silakan coba lagi.';
        } finally {
            submitting = false;
        }
    }

    async function confirmCancelRequest() {
        if (cancelTarget === null || cancellingId !== null) {
            return;
        }

        const targetId = cancelTarget.id;
        cancellingId = targetId;
        pageFeedback = null;

        try {
            const res = await fetch(`/leave/${targetId}/cancel`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
            });

            if (!res.ok) {
                const data = (await res.json()) as {
                    message?: string;
                    errors?: Record<string, string[]>;
                };
                cancelTarget = null;
                pageFeedback = null;
                notify.error(
                    'Pembatalan Gagal',
                    (data.errors
                        ? Object.values(data.errors).flat()[0]
                        : null) ??
                        data.message ??
                        'Gagal membatalkan pengajuan.',
                );
                return;
            }

            cancelTarget = null;
            pageFeedback = null;
            notify.success(
                'Pengajuan Dibatalkan',
                'Pengajuan berhasil dibatalkan.',
            );
            router.reload();
        } catch {
            cancelTarget = null;
            pageFeedback = null;
            notify.error(
                'Koneksi Bermasalah',
                'Koneksi bermasalah. Silakan coba lagi.',
            );
        } finally {
            cancellingId = null;
        }
    }

    // --- Tab & Pengajuan Absensi / Ganti Hari ---
    type ActiveTab = 'cuti' | 'absensi' | 'ganti_hari';
    type FormTab = 'leave' | 'absensi' | 'ganti_hari';

    const attendanceModeOptions: {
        value: AttendanceRequestType;
        label: string;
    }[] = [
        { value: 'CLOCK_IN', label: 'Clock-In' },
        { value: 'CLOCK_OUT', label: 'Clock-Out' },
    ];

    function normalizeRequestType(
        raw: string | null | undefined,
    ): AttendanceRequestType | null {
        return raw === 'BOTH' || raw === 'CLOCK_IN' || raw === 'CLOCK_OUT'
            ? raw
            : null;
    }

    function parseInitialQuery(url: string): {
        tab: ActiveTab;
        date: string | null;
        type: AttendanceRequestType | null;
    } {
        const params = new URL(url, 'http://localhost').searchParams;
        const rawDate = initialDate || params.get('date');
        const dateParam = rawDate ? rawDate.slice(0, 10) : null;
        const validType = normalizeRequestType(
            initialType || params.get('type'),
        );
        const rawTab = initialTab || params.get('tab');
        const tab: ActiveTab =
            rawTab === 'ganti_hari'
                ? 'ganti_hari'
                : rawTab === 'absensi' || dateParam !== null
                  ? 'absensi'
                  : 'cuti';

        return { tab, date: dateParam, type: validType };
    }

    let attWorkDate = $state('');
    let attRequestType = $state<AttendanceRequestType>('BOTH');
    let attClockInTime = $state('');
    let attClockOutTime = $state('');
    let attReason = $state('');
    let attAttachments = $state<File[]>([]);
    let attAttachmentError = $state<string | null>(null);
    let attSubmitting = $state(false);
    let attFormError = $state<string | null>(null);
    let attCancelTarget = $state<AttendanceRequestItem | null>(null);
    let attCancellingId = $state<number | null>(null);
    let lastAppliedQueryKey = '';

    const requestableCalendarDays = $derived(
        attendanceCalendarDays.filter((d) => d.can_request_attendance),
    );

    const selectedAttDay = $derived(
        attendanceCalendarDays.find(
            (d) => d.date.slice(0, 10) === attWorkDate,
        ) ?? null,
    );

    const allowedAttTypes = $derived<AttendanceRequestType[]>(
        selectedAttDay?.allowed_request_types ?? [],
    );

    const needsClockIn = $derived(
        attRequestType === 'CLOCK_IN' || attRequestType === 'BOTH',
    );
    const needsClockOut = $derived(
        attRequestType === 'CLOCK_OUT' || attRequestType === 'BOTH',
    );

    const selectedShiftStart = $derived(selectedAttDay?.shift_start ?? null);
    const selectedShiftEnd = $derived(selectedAttDay?.shift_end ?? null);
    const hasShiftBounds = $derived(
        selectedShiftStart !== null && selectedShiftEnd !== null,
    );

    function parseHm(value: string): [number, number] {
        const [h = '0', m = '0'] = value.split(':');
        return [Number(h) || 0, Number(m) || 0];
    }

    function pad2(n: number): string {
        return String(n).padStart(2, '0');
    }

    const shiftHourOptions = $derived.by(() => {
        if (!selectedShiftStart || !selectedShiftEnd) return [] as string[];
        const [sh] = parseHm(selectedShiftStart);
        const [eh] = parseHm(selectedShiftEnd);
        const hours: string[] = [];
        for (let h = sh; h <= eh; h++) {
            hours.push(pad2(h));
        }
        return hours;
    });

    function shiftMinuteOptions(hourStr: string): string[] {
        if (!selectedShiftStart || !selectedShiftEnd) return [];
        const [sh, sm] = parseHm(selectedShiftStart);
        const [eh, em] = parseHm(selectedShiftEnd);
        const h = Number(hourStr);
        const minM = h === sh ? sm : 0;
        const maxM = h === eh ? em : 59;
        const mins: string[] = [];
        for (let m = minM; m <= maxM; m++) {
            mins.push(pad2(m));
        }
        return mins;
    }

    function updateShiftTimePart(
        current: string,
        part: 'hour' | 'minute',
        nextVal: string,
    ): string {
        const [ch, cm] = parseHm(current || selectedShiftStart || '08:00');
        const nextHour = part === 'hour' ? nextVal : pad2(ch);
        const validMins = shiftMinuteOptions(nextHour);
        let nextMin = part === 'minute' ? nextVal : pad2(cm);
        if (validMins.length > 0 && !validMins.includes(nextMin)) {
            nextMin = validMins[0];
        }
        return `${nextHour}:${nextMin}`;
    }

    const attDateInvalid = $derived(
        selectedAttDay === null || !selectedAttDay.can_request_attendance,
    );
    const attTypeInvalid = $derived(
        !allowedAttTypes.includes(attRequestType),
    );
    const attTimeOutOfShift = $derived.by(() => {
        if (!selectedShiftStart || !selectedShiftEnd) return false;
        if (
            needsClockIn &&
            attClockInTime &&
            (attClockInTime < selectedShiftStart ||
                attClockInTime > selectedShiftEnd)
        ) {
            return true;
        }
        if (
            needsClockOut &&
            attClockOutTime &&
            (attClockOutTime < selectedShiftStart ||
                attClockOutTime > selectedShiftEnd)
        ) {
            return true;
        }
        return false;
    });
    const attTimeInvalid = $derived(
        (needsClockIn && attClockInTime.trim() === '') ||
            (needsClockOut && attClockOutTime.trim() === '') ||
            attTimeOutOfShift,
    );
    const attAttachmentMissing = $derived(attAttachments.length === 0);

    const canSubmitAttendance = $derived(
        !attSubmitting &&
            !attDateInvalid &&
            !attTypeInvalid &&
            !attTimeInvalid &&
            !attAttachmentMissing &&
            attAttachmentError === null,
    );

    function pickDefaultAttType(
        day: CalendarDayItem,
        preferred?: AttendanceRequestType | null,
    ): AttendanceRequestType {
        if (preferred && day.allowed_request_types.includes(preferred)) {
            return preferred;
        }
        if (
            day.suggested_request_type &&
            day.allowed_request_types.includes(day.suggested_request_type)
        ) {
            return day.suggested_request_type;
        }
        return day.allowed_request_types[0] ?? 'BOTH';
    }

    function selectAttDate(
        day: CalendarDayItem,
        preferredType?: AttendanceRequestType | null,
    ) {
        if (!day.can_request_attendance) {
            return;
        }
        attWorkDate = day.date.slice(0, 10);
        attRequestType = pickDefaultAttType(day, preferredType);
        attClockInTime = day.shift_start ?? '08:00';
        attClockOutTime = day.shift_end ?? '16:00';
        attFormError = null;
    }

    let formTab = $state<FormTab>('leave');
    let historyFilter = $state<'all' | 'leave' | 'attendance' | 'ganti_hari'>('all');

    const gantiHariOrigins = $derived(gantiHari?.eligible_origins ?? []);
    const sortedGantiHariOrigins = $derived(
        [...gantiHariOrigins].sort(
            (a, b) =>
                a.deadline_date.localeCompare(b.deadline_date) ||
                a.source_date.localeCompare(b.source_date),
        ),
    );
    const eligibleTargetDates = $derived(
        gantiHari?.eligible_target_dates ?? [],
    );
    const eligibleTargetSet = $derived(new Set(eligibleTargetDates));
    const gantiHariList = $derived(gantiHari?.requests ?? []);
    const hasEligibleGantiHari = $derived(gantiHariOrigins.length > 0);

    const ghWeekdayLabels = ['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'];

    let ghSelectedOrigins = $state<string[]>([]);
    let ghTargetDates = $state<string[]>([]);
    let ghCalendarMonth = $state('');
    let ghReason = $state('');
    let ghSubmitting = $state(false);
    let ghFormError = $state<string | null>(null);
    let ghCancellingId = $state<number | null>(null);

    const orderedSelectedOrigins = $derived(
        sortedGantiHariOrigins.filter((o) =>
            ghSelectedOrigins.includes(o.source_date),
        ),
    );
    const allGhOriginsSelected = $derived(
        sortedGantiHariOrigins.length > 0 &&
            orderedSelectedOrigins.length === sortedGantiHariOrigins.length,
    );
    const ghMaxDeadline = $derived(
        orderedSelectedOrigins.length > 0
            ? orderedSelectedOrigins[orderedSelectedOrigins.length - 1]
                  .deadline_date
            : '',
    );
    const ghAvailableMonths = $derived.by(() => {
        const months: string[] = [];
        for (const d of eligibleTargetDates) {
            const ym = d.slice(0, 7);
            if (!months.includes(ym)) {
                months.push(ym);
            }
        }
        if (months.length === 0 && todayDate) {
            months.push(todayDate.slice(0, 7));
        }
        return months.sort((a, b) => a.localeCompare(b));
    });
    const ghMonthIndex = $derived(ghAvailableMonths.indexOf(ghCalendarMonth));
    const canPrevGhMonth = $derived(ghMonthIndex > 0);
    const canNextGhMonth = $derived(
        ghMonthIndex >= 0 && ghMonthIndex < ghAvailableMonths.length - 1,
    );

    type GhCalendarCell =
        | { kind: 'empty'; key: string }
        | { kind: 'day'; key: string; dayNumber: number; date: string };

    const ghCalendarCells = $derived.by<GhCalendarCell[]>(() => {
        const [yearStr, monthStr] = ghCalendarMonth.split('-');
        const year = Number(yearStr);
        const monthNum = Number(monthStr);
        if (!year || !monthNum) {
            return [];
        }

        const firstDayWeekday =
            (new Date(Date.UTC(year, monthNum - 1, 1, 12)).getUTCDay() + 6) % 7;
        const daysInMonth = new Date(Date.UTC(year, monthNum, 0)).getUTCDate();

        const cells: GhCalendarCell[] = [];
        for (let i = 0; i < firstDayWeekday; i += 1) {
            cells.push({ kind: 'empty', key: `empty-${i}` });
        }
        for (let day = 1; day <= daysInMonth; day += 1) {
            const dateStr = `${yearStr}-${monthStr}-${String(day).padStart(2, '0')}`;
            cells.push({ kind: 'day', key: dateStr, dayNumber: day, date: dateStr });
        }
        return cells;
    });

    const gantiHariPairs = $derived(
        orderedSelectedOrigins.length > 0 &&
            ghTargetDates.length === orderedSelectedOrigins.length
            ? orderedSelectedOrigins.map((origin, idx) => ({
                  source_date: origin.source_date,
                  target_date: ghTargetDates[idx],
              }))
            : [],
    );

    const canSubmitGantiHari = $derived(
        !ghSubmitting &&
            orderedSelectedOrigins.length > 0 &&
            ghTargetDates.length === orderedSelectedOrigins.length,
    );

    function reconcileGhTargetDates(nextOrigins: string[]) {
        const nextOrdered = sortedGantiHariOrigins.filter((o) =>
            nextOrigins.includes(o.source_date),
        );
        const nextMaxDeadline =
            nextOrdered.length > 0
                ? nextOrdered[nextOrdered.length - 1].deadline_date
                : '';
        let filtered = nextMaxDeadline
            ? ghTargetDates.filter(
                  (d) => eligibleTargetSet.has(d) && d <= nextMaxDeadline,
              )
            : [];
        if (filtered.length > nextOrdered.length) {
            filtered = filtered.slice(0, nextOrdered.length);
        }
        ghTargetDates = filtered;
    }

    function activateGantiHariTab() {
        formTab = 'ganti_hari';
        ghFormError = null;
        if (sortedGantiHariOrigins.length === 1 && ghSelectedOrigins.length === 0) {
            ghSelectedOrigins = [sortedGantiHariOrigins[0].source_date];
        }
    }

    function toggleGhOrigin(sourceDate: string) {
        ghFormError = null;
        const exists = ghSelectedOrigins.includes(sourceDate);
        const next = exists
            ? ghSelectedOrigins.filter((d) => d !== sourceDate)
            : [...ghSelectedOrigins, sourceDate];
        ghSelectedOrigins = next;
        reconcileGhTargetDates(next);
    }

    function toggleAllGhOrigins() {
        ghFormError = null;
        if (allGhOriginsSelected) {
            ghSelectedOrigins = [];
            ghTargetDates = [];
            return;
        }
        const next = sortedGantiHariOrigins.map((o) => o.source_date);
        ghSelectedOrigins = next;
        reconcileGhTargetDates(next);
    }

    function toggleGhTargetDate(dateStr: string) {
        if (ghTargetDates.includes(dateStr)) {
            ghTargetDates = ghTargetDates.filter((d) => d !== dateStr);
            ghFormError = null;
            return;
        }
        const isEligible =
            eligibleTargetSet.has(dateStr) &&
            ghMaxDeadline !== '' &&
            dateStr <= ghMaxDeadline;
        if (
            !isEligible ||
            orderedSelectedOrigins.length === 0 ||
            ghTargetDates.length >= orderedSelectedOrigins.length
        ) {
            return;
        }
        ghTargetDates = [...ghTargetDates, dateStr].sort((a, b) =>
            a.localeCompare(b),
        );
        ghFormError = null;
    }

    function shiftGhCalendarMonth(delta: number) {
        const nextIdx = ghMonthIndex + delta;
        if (nextIdx >= 0 && nextIdx < ghAvailableMonths.length) {
            ghCalendarMonth = ghAvailableMonths[nextIdx];
        }
    }

    $effect(() => {
        if (
            ghAvailableMonths.length > 0 &&
            !ghAvailableMonths.includes(ghCalendarMonth)
        ) {
            untrack(() => {
                ghCalendarMonth = ghAvailableMonths[0];
            });
        }
    });

    $effect(() => {
        if (!hasEligibleGantiHari && formTab === 'ganti_hari') {
            untrack(() => {
                formTab = 'leave';
                ghSelectedOrigins = [];
                ghTargetDates = [];
                ghFormError = null;
            });
            return;
        }
        const validSet = new Set(gantiHariOrigins.map((o) => o.source_date));
        untrack(() => {
            const filtered = ghSelectedOrigins.filter((d) => validSet.has(d));
            if (filtered.length !== ghSelectedOrigins.length) {
                ghSelectedOrigins = filtered;
                reconcileGhTargetDates(filtered);
            }
        });
    });

    $effect(() => {
        const currentUrl = page.url;
        const days = attendanceCalendarDays;
        const isDesktop = desktop;
        const propTab = initialTab;
        const propDate = initialDate;
        const propType = initialType;
        const canGantiHari = hasEligibleGantiHari;

        untrack(() => {
            const parsed = parseInitialQuery(currentUrl);
            const queryKey = `${propTab ?? ''}|${propDate ?? ''}|${propType ?? ''}|${parsed.tab}|${parsed.date ?? ''}|${parsed.type ?? ''}`;

            if (queryKey !== lastAppliedQueryKey) {
                lastAppliedQueryKey = queryKey;
                if (parsed.tab === 'ganti_hari' && canGantiHari) {
                    activateGantiHariTab();
                } else if (parsed.tab === 'absensi' || parsed.date) {
                    formTab = 'absensi';
                }

                if (parsed.date) {
                    const matched = days.find(
                        (d) =>
                            d.date.slice(0, 10) === parsed.date &&
                            d.can_request_attendance,
                    );
                    if (matched) {
                        selectAttDate(matched, parsed.type);
                    }
                    if (!isDesktop) {
                        formOpen = true;
                    }
                }
            }

            if (
                !parsed.date &&
                attWorkDate === '' &&
                days.some((d) => d.can_request_attendance)
            ) {
                const first = days.find((d) => d.can_request_attendance);
                if (first) {
                    selectAttDate(first);
                }
            }
        });
    });

    function clearAttAttachment() {
        attAttachments = [];
        attAttachmentError = null;
    }

    function miniCalToneClass(
        tone: CalendarTone,
        canRequest: boolean,
    ): string {
        if (!canRequest) {
            switch (tone) {
                case 'green':
                    return 'border-emerald-200 bg-emerald-50/60 text-emerald-700/70 opacity-60 dark:border-emerald-900/50 dark:bg-emerald-950/30 dark:text-emerald-400/70';
                case 'leave':
                    return 'border-blue-200 bg-blue-50/60 text-blue-700/70 opacity-60 dark:border-blue-900/50 dark:bg-blue-950/30 dark:text-blue-400/70';
                case 'holiday':
                    return 'border-stone-300 bg-stone-200/90 text-stone-700 opacity-80 dark:border-stone-700 dark:bg-stone-800 dark:text-stone-300';
                default:
                    return 'border-border bg-background text-muted-foreground opacity-55';
            }
        }

        switch (tone) {
            case 'yellow':
                return 'border-amber-300 bg-amber-50 text-amber-900 hover:bg-amber-100 dark:border-amber-800/70 dark:bg-amber-950/60 dark:text-amber-200';
            case 'red':
                return 'border-red-300 bg-red-50 text-red-800 hover:bg-red-100 dark:border-red-800/70 dark:bg-red-950/60 dark:text-red-200';
            default:
                return 'border-border bg-background text-foreground hover:bg-muted';
        }
    }

    function miniDateParts(value: string): {
        weekday: string;
        day: string;
        month: string;
    } {
        const d = new Date(`${value.slice(0, 10)}T12:00:00Z`);
        const weekday = new Intl.DateTimeFormat('id-ID', {
            weekday: 'short',
            timeZone: office.timezone,
        }).format(d);
        const month = new Intl.DateTimeFormat('id-ID', {
            month: 'short',
            timeZone: office.timezone,
        }).format(d);
        const day = value.slice(8, 10);

        return { weekday, day, month };
    }

    function attachmentLinksOf(item: {
        attachment_url?: string | null;
        attachment_urls?: string[];
    }): string[] {
        if (item.attachment_urls && item.attachment_urls.length > 0) {
            return item.attachment_urls;
        }
        return item.attachment_url ? [item.attachment_url] : [];
    }

    function attendanceTypeLabel(reqType: AttendanceRequestType): string {
        switch (reqType) {
            case 'CLOCK_IN':
                return 'Clock-In';
            case 'CLOCK_OUT':
                return 'Clock-Out';
            case 'BOTH':
                return 'Clock-In & Out';
            default:
                return reqType;
        }
    }

    async function submitAttendanceRequest() {
        if (!canSubmitAttendance || attAttachments.length === 0) {
            return;
        }

        attSubmitting = true;
        attFormError = null;

        try {
            const form = new FormData();
            form.append('work_date', attWorkDate);
            form.append('request_type', attRequestType);
            if (needsClockIn) {
                form.append('clock_in_time', attClockInTime.trim());
            }
            if (needsClockOut) {
                form.append('clock_out_time', attClockOutTime.trim());
            }
            form.append('reason', attReason.trim());
            for (const file of attAttachments) {
                form.append('attachments[]', file);
            }

            const res = await fetch('/attendance-requests', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: form,
            });

            const data = (await res.json().catch(() => ({}))) as {
                message?: string;
                errors?: Record<string, string[]>;
            };

            if (!res.ok) {
                const firstError = data.errors
                    ? Object.values(data.errors).flat()[0]
                    : null;
                attFormError =
                    firstError ??
                    data.message ??
                    'Pengajuan absensi gagal. Periksa kembali data Anda.';
                return;
            }

            formOpen = false;
            attClockInTime = selectedAttDay?.shift_start ?? '08:00';
            attClockOutTime = selectedAttDay?.shift_end ?? '16:00';
            attReason = '';
            clearAttAttachment();
            notify.success(
                'Pengajuan Absensi Terkirim',
                'Menunggu cek HR.',
            );
            router.reload();
        } catch {
            attFormError = 'Koneksi bermasalah. Silakan coba lagi.';
        } finally {
            attSubmitting = false;
        }
    }

    async function confirmCancelAttendanceRequest() {
        if (attCancelTarget === null || attCancellingId !== null) {
            return;
        }

        const targetId = attCancelTarget.id;
        attCancellingId = targetId;

        try {
            const res = await fetch(`/attendance-requests/${targetId}/cancel`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
            });

            if (!res.ok) {
                const data = (await res.json().catch(() => ({}))) as {
                    message?: string;
                    errors?: Record<string, string[]>;
                };
                attCancelTarget = null;
                notify.error(
                    'Pembatalan Gagal',
                    (data.errors
                        ? Object.values(data.errors).flat()[0]
                        : null) ??
                        data.message ??
                        'Gagal membatalkan pengajuan absensi.',
                );
                return;
            }

            attCancelTarget = null;
            notify.success(
                'Pengajuan Dibatalkan',
                'Pengajuan absensi berhasil dibatalkan.',
            );
            router.reload();
        } catch {
            attCancelTarget = null;
            notify.error(
                'Koneksi Bermasalah',
                'Koneksi bermasalah. Silakan coba lagi.',
            );
        } finally {
            attCancellingId = null;
        }
    }

    async function submitGantiHariRequest(event: SubmitEvent) {
        event.preventDefault();
        if (!canSubmitGantiHari) {
            return;
        }

        ghSubmitting = true;
        ghFormError = null;

        try {
            const res = await fetch('/ganti-hari-requests', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify({
                    items: gantiHariPairs,
                    reason: ghReason.trim(),
                }),
            });

            const data = (await res.json().catch(() => ({}))) as {
                message?: string;
                errors?: Record<string, string[]>;
                requests?: unknown[];
            };

            if (!res.ok) {
                ghFormError =
                    (data.errors
                        ? Object.values(data.errors).flat()[0]
                        : undefined) ??
                    data.message ??
                    'Gagal mengirim pengajuan ganti hari.';
                return;
            }

            const sentCount = Array.isArray(data.requests)
                ? data.requests.length
                : gantiHariPairs.length;

            formOpen = false;
            ghSelectedOrigins = [];
            ghTargetDates = [];
            ghReason = '';
            notify.success(
                'Pengajuan Ganti Hari Terkirim',
                sentCount > 1
                    ? `${sentCount} pengajuan ganti hari berhasil dikirim.`
                    : 'Pengajuan ganti hari berhasil dikirim.',
            );
            router.reload();
        } catch {
            ghFormError = 'Koneksi bermasalah. Silakan coba lagi.';
        } finally {
            ghSubmitting = false;
        }
    }

    async function cancelGantiHariRequest(item: GantiHariItem) {
        if (ghCancellingId !== null) {
            return;
        }

        ghCancellingId = item.id;
        try {
            const res = await fetch(`/ganti-hari-requests/${item.id}/cancel`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
            });

            if (!res.ok) {
                const data = (await res.json().catch(() => ({}))) as {
                    message?: string;
                    errors?: Record<string, string[]>;
                };
                notify.error(
                    'Pembatalan Gagal',
                    (data.errors
                        ? Object.values(data.errors).flat()[0]
                        : undefined) ??
                        data.message ??
                        'Gagal membatalkan pengajuan ganti hari.',
                );
                return;
            }

            notify.success(
                'Pengajuan Dibatalkan',
                'Pengajuan ganti hari berhasil dibatalkan.',
            );
            router.reload();
        } catch {
            notify.error(
                'Koneksi Bermasalah',
                'Koneksi bermasalah. Silakan coba lagi.',
            );
        } finally {
            ghCancellingId = null;
        }
    }
</script>

<AppHead title="Pengajuan" />

<div
    class={desktop
        ? 'mx-auto flex w-full max-w-6xl flex-col gap-5 p-6'
        : 'flex flex-col gap-4'}
>
    {#if pageFeedback}
        <StatusNotificationCard
            status={pageFeedback.type}
            title={pageFeedback.type === 'success' ? 'Berhasil' : 'Gagal'}
            message={pageFeedback.message}
            compact
            onDismiss={() => {
                pageFeedback = null;
            }}
        />
    {/if}

    {#if serverWarnings.length > 0}
        <div
            class="animate-pop-in rounded-2xl border border-amber-200 bg-amber-50 p-4 text-xs leading-5 text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-200"
        >
            <p class="flex items-center gap-2 text-sm font-medium">
                <AlertTriangle class="size-4 shrink-0" strokeWidth={1.5} />
                Perhatian
            </p>
            <ul class="mt-1.5 list-disc space-y-0.5 pl-4">
                {#each serverWarnings as warning (warning)}
                    <li>{warning}</li>
                {/each}
            </ul>
        </div>
    {/if}

    <section class="relative overflow-hidden rounded-[20px] bg-primary p-5 text-white dark:bg-[#5C3A1B]">
        <div class="flex items-start justify-between gap-3">
            <div>
                <p class="text-xs text-white/80">
                    Saldo cuti {balance.year}
                </p>
                <p
                    class="mt-1.5 text-[36px] leading-10 font-medium tracking-tight tabular-nums {balance.available_balance <
                    0
                        ? 'text-red-200'
                        : 'text-white'}"
                >
                    {formatDays(balance.available_balance)}
                    <span class="text-sm font-normal text-white/80">hari</span>
                </p>
            </div>
            <span
                class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-[11px] font-medium whitespace-nowrap {balance.eligible_for_annual_leave
                    ? 'border-emerald-300/40 bg-emerald-400/15 text-emerald-100'
                    : 'border-white/20 bg-white/10 text-white/90'}"
            >
                {balance.eligible_for_annual_leave
                    ? 'Cuti aktif'
                    : 'Masa kerja < 1 tahun'}
            </span>
        </div>

        <div
            class="mt-4 grid grid-cols-4 gap-2 rounded-2xl bg-black/15 p-3 text-center"
        >
            <div>
                <p class="text-[11px] text-white/70">Jatah</p>
                <p class="mt-1 text-base leading-none font-medium tabular-nums text-white">
                    {formatDays(balance.base_quota)}
                </p>
            </div>
            <div>
                <p class="text-[11px] text-white/70">Terpakai</p>
                <p class="mt-1 text-base leading-none font-medium tabular-nums text-white">
                    {formatDays(
                        balance.used_days +
                            balance.collective_leave_deduction,
                    )}
                </p>
            </div>
            <div>
                <p class="text-[11px] text-white/70">Menunggu</p>
                <p class="mt-1 text-base leading-none font-medium tabular-nums text-white">
                    {formatDays(balance.pending_days)}
                </p>
            </div>
            <div>
                <p class="text-[11px] text-white/70">Sisa</p>
                <p
                    class="mt-1 text-base leading-none font-medium tabular-nums {balance.available_balance <
                    0
                        ? 'text-red-200'
                        : 'text-white'}"
                >
                    {formatDays(balance.available_balance)}
                </p>
            </div>
        </div>

        <p class="mt-3 text-xs leading-5 text-white/80">
            Prorata {Number(balance.prorated_deduction) > 0
                ? `-${formatDays(balance.prorated_deduction)}`
                : '0'}, Cuti bersama
            {Number(balance.collective_leave_deduction) > 0
                ? `-${formatDays(balance.collective_leave_deduction)}`
                : '0'}{#if balance.adjustment_days !== 0},
                Penyesuaian {balance.adjustment_days > 0 ? '+' : ''}{formatDays(
                    balance.adjustment_days,
                )}{/if}
        </p>

        {#if !balance.eligible_for_annual_leave}
            <p class="mt-1 text-xs leading-5 text-white/90">
                Cuti aktif setelah 1 tahun kerja. Anda tetap bisa ajukan Izin dan Sakit.
            </p>
        {:else if calendar.min_start_dates.CUTI === null}
            <p class="mt-1 text-xs leading-5 text-amber-200">
                Jadwal 3 bulan ke depan belum terbit, jadi Cuti belum
                bisa diajukan.
            </p>
        {/if}

        {#if !desktop}
            <button
                type="button"
                class="mt-4 flex h-14 w-full cursor-pointer items-center justify-center gap-2 rounded-[10px] bg-white px-4 text-sm font-medium text-[#4E2E17] transition-[background-color,transform] hover:bg-white/90 active:scale-[0.98]"
                onclick={openForm}
            >
                <Plus class="size-4" strokeWidth={1.5} />
                <span>Buat pengajuan</span>
            </button>
        {/if}
    </section>

    {#if hasEligibleGantiHari}
        <div
            role="status"
            class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-amber-300 bg-amber-50 px-4 py-3 text-xs text-amber-950 dark:border-amber-800/70 dark:bg-amber-950/50 dark:text-amber-100"
        >
            <div class="flex items-center gap-2.5">
                <AlertTriangle
                    class="size-4 shrink-0 text-amber-700 dark:text-amber-400"
                    strokeWidth={1.5}
                />
                <p class="leading-5 font-medium">
                    Ada <span class="font-semibold tabular-nums">{gantiHariOrigins.length}</span> jatah ganti hari yang bisa diajukan.
                </p>
            </div>
            <Button
                type="button"
                size="sm"
                class="h-9 cursor-pointer rounded-[10px] bg-amber-700 px-3 text-xs font-medium text-white hover:bg-amber-800 dark:bg-amber-600 dark:hover:bg-amber-500"
                onclick={openGantiHariForm}
            >
                Ajukan ganti hari
            </Button>
        </div>
    {/if}

    <div
        class={desktop
            ? 'grid gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,0.95fr)] lg:items-start'
            : ''}
    >
        <section class="space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-base font-medium text-foreground">
                    Riwayat pengajuan
                </h2>
                <div class="relative shrink-0">
                    <select
                        bind:value={historyFilter}
                        aria-label="Filter riwayat pengajuan"
                        class="h-9 cursor-pointer appearance-none rounded-[10px] border border-input bg-card pr-8 pl-3 text-xs font-medium text-foreground shadow-2xs transition-colors outline-none hover:bg-muted/50 focus-visible:border-primary focus-visible:ring-2 focus-visible:ring-primary/20"
                    >
                        <option value="all">
                            Semua ({requests.length + attendanceRequests.length + gantiHariList.length})
                        </option>
                        <option value="leave">
                            Cuti/Izin ({requests.length})
                        </option>
                        <option value="attendance">
                            Absensi ({attendanceRequests.length})
                        </option>
                        <option value="ganti_hari">
                            Ganti Hari ({gantiHariList.length})
                        </option>
                    </select>
                    <ChevronDown
                        class="pointer-events-none absolute top-1/2 right-2.5 size-3.5 -translate-y-1/2 text-muted-foreground"
                        strokeWidth={1.75}
                        aria-hidden="true"
                    />
                </div>
            </div>

            {#if (historyFilter === 'all' || historyFilter === 'ganti_hari') && gantiHariList.length > 0}
                {#each gantiHariList as item (item.id)}
                    {@const statusInfo = statusMeta(item.status)}
                    {@const ghStatusHint = getStatusHint(item.status)}
                    <article
                        class="rounded-2xl border border-border bg-card p-4"
                    >
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span class={`${badgeBase} ${toneBrand}`}>
                                        Ganti Hari
                                    </span>
                                    <span class="text-xs font-medium tabular-nums text-foreground">
                                        {formatDate(item.source_date)} → libur {formatDate(item.target_date)}
                                    </span>
                                </div>
                            </div>
                            <span class={statusInfo.className}>
                                <span>{statusInfo.label}</span>
                                {#if ghStatusHint}
                                    <InfoTooltip text={ghStatusHint} label="Info {statusInfo.label}" />
                                {/if}
                            </span>
                        </div>

                        <p class="mt-2 text-xs leading-5 text-muted-foreground">
                            {item.reason}
                        </p>

                        {#if item.status === 'REJECTED' && item.reject_reason}
                            <p
                                class="mt-2 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs leading-5 text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                            >
                                Alasan ditolak: {item.reject_reason}
                            </p>
                        {/if}

                        <div
                            class="mt-3 flex items-center justify-between gap-2 border-t border-border pt-3"
                        >
                            <span class="text-xs text-muted-foreground">
                                {#if item.reviewer_name}
                                    Ditinjau oleh {item.reviewer_name}
                                {:else if item.status === 'CANCELLED'}
                                    Dibatalkan sendiri
                                {:else if item.status === 'PENDING'}
                                    Menunggu cek HR
                                {:else}
                                    {statusInfo.label}
                                {/if}
                            </span>

                            {#if item.status === 'PENDING'}
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    class={desktop
                                        ? 'h-9 cursor-pointer rounded-[10px] px-3 text-xs'
                                        : 'h-11 cursor-pointer rounded-[10px] px-4'}
                                    disabled={ghCancellingId !== null}
                                    onclick={() => cancelGantiHariRequest(item)}
                                >
                                    {ghCancellingId === item.id
                                        ? 'Membatalkan…'
                                        : 'Batalkan'}
                                </Button>
                            {/if}
                        </div>
                    </article>
                {/each}
            {/if}

            {#if (historyFilter === 'all' || historyFilter === 'attendance') && attendanceRequests.length > 0}
                {#each attendanceRequests as item (item.id)}
                    {@const statusInfo = statusMeta(item.status)}
                    {@const attStatusHint = getStatusHint(item.status)}
                    <article
                        class="rounded-2xl border border-border bg-card p-4"
                    >
                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span class={`${badgeBase} ${toneInfo}`}>
                                        Absensi · {attendanceTypeLabel(item.request_type)}
                                    </span>
                                    <span class="text-xs font-medium tabular-nums text-foreground">
                                        {formatDate(item.work_date)}
                                    </span>
                                </div>
                                <div class="mt-1.5 flex flex-wrap gap-3 text-xs tabular-nums text-muted-foreground">
                                    {#if item.clock_in_time}
                                        <span>Masuk: <strong class="text-foreground">{item.clock_in_time}</strong></span>
                                    {/if}
                                    {#if item.clock_out_time}
                                        <span>Pulang: <strong class="text-foreground">{item.clock_out_time}</strong></span>
                                    {/if}
                                </div>
                            </div>
                            <span class={statusInfo.className}>
                                <span>{statusInfo.label}</span>
                                {#if attStatusHint}
                                    <InfoTooltip text={attStatusHint} label="Info {statusInfo.label}" />
                                {/if}
                            </span>
                        </div>

                        <p class="mt-2 text-xs leading-5 text-muted-foreground">
                            {item.reason}
                        </p>

                        {#if item.reject_reason}
                            <p
                                class="mt-2 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs leading-5 text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                            >
                                Alasan ditolak: {item.reject_reason}
                            </p>
                        {/if}

                        {#if attachmentLinksOf(item).length > 0}
                            <div class="mt-2 flex flex-wrap gap-3">
                                {#each attachmentLinksOf(item) as url, idx (url)}
                                    <a
                                        href={url}
                                        target="_blank"
                                        rel="noreferrer"
                                        class="inline-flex items-center gap-1.5 text-xs font-medium text-primary underline-offset-2 hover:underline dark:text-[#e8b882]"
                                    >
                                        <Paperclip class="size-3.5" strokeWidth={1.5} />
                                        {attachmentLinksOf(item).length > 1
                                            ? `Lampiran ${idx + 1}`
                                            : 'Lihat lampiran'}
                                    </a>
                                {/each}
                            </div>
                        {/if}

                        <div
                            class="mt-3 flex items-center justify-between gap-2 border-t border-border pt-3"
                        >
                            <span class="text-xs text-muted-foreground">
                                {#if item.reviewer}
                                    Ditinjau oleh {item.reviewer.name}
                                {:else if item.status === 'CANCELLED'}
                                    Dibatalkan sendiri
                                {:else if item.status === 'PENDING'}
                                    Menunggu cek HR
                                {:else}
                                    {statusInfo.label}
                                {/if}
                            </span>

                            {#if item.status === 'PENDING'}
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    class={desktop
                                        ? 'h-9 cursor-pointer rounded-[10px] px-3 text-xs'
                                        : 'h-11 cursor-pointer rounded-[10px] px-4'}
                                    disabled={attCancellingId !== null}
                                    onclick={() => {
                                        attCancelTarget = item;
                                    }}
                                >
                                    {attCancellingId === item.id
                                        ? 'Membatalkan…'
                                        : 'Batalkan'}
                                </Button>
                            {/if}
                        </div>
                    </article>
                {/each}
            {/if}

            {#if (historyFilter === 'all' && requests.length === 0 && attendanceRequests.length === 0 && gantiHariList.length === 0) || (historyFilter === 'leave' && requests.length === 0) || (historyFilter === 'attendance' && attendanceRequests.length === 0) || (historyFilter === 'ganti_hari' && gantiHariList.length === 0)}
                <div
                    class="rounded-2xl border border-dashed border-border bg-card p-6 text-center"
                >
                    <CalendarDays
                        class="mx-auto size-6 text-muted-foreground"
                        strokeWidth={1.5}
                    />
                    <p class="mt-2 text-sm font-medium text-foreground">
                        Belum ada pengajuan
                    </p>
                    <p class="mt-1 text-xs text-muted-foreground">
                        Pengajuan cuti, izin, sakit, absensi, dan ganti hari akan tampil di sini.
                    </p>
                </div>
            {:else if historyFilter === 'all' || historyFilter === 'leave'}
                {#each requests as item (item.id)}
                    {@const typeInfo = typeMeta(item.type)}
                    {@const statusInfo = statusMeta(item.status)}
                    {@const leaveStatusHint = getStatusHint(item.status)}
                    {@const cancelledDays = item.days.filter(
                        (day) => day.status === 'CANCELLED',
                    )}
                    <article
                        class="rounded-2xl border border-border bg-card p-4"
                    >
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class={typeInfo.className}>
                                        {typeInfo.label}
                                    </span>
                                    <span class="text-xs tabular-nums text-muted-foreground">
                                        {formatDate(item.start_date)}
                                        {#if item.start_date.slice(0, 10) !== item.end_date.slice(0, 10)}
                                            – {formatDate(item.end_date)}
                                        {/if}
                                    </span>
                                </div>
                                <p class="mt-1.5 text-sm font-medium text-foreground">
                                    {formatDays(item.total_days)} hari kerja efektif
                                </p>
                            </div>
                            <span class={statusInfo.className}>
                                <span>{statusInfo.label}</span>
                                {#if leaveStatusHint}
                                    <InfoTooltip text={leaveStatusHint} label="Info {statusInfo.label}" />
                                {/if}
                            </span>
                        </div>

                        <p class="mt-2 text-xs leading-5 text-muted-foreground">
                            {item.reason}
                        </p>

                        {#if item.reject_reason}
                            <p
                                class="mt-2 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs leading-5 text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                            >
                                Alasan ditolak: {item.reject_reason}
                            </p>
                        {/if}

                        {#if cancelledDays.length > 0}
                            <details class="mt-2 text-xs text-muted-foreground">
                                <summary class="cursor-pointer font-medium text-foreground">
                                    {cancelledDays.length} tanggal dibatalkan
                                </summary>
                                <ul class="mt-1.5 space-y-1 pl-3">
                                    {#each cancelledDays as day (day.id)}
                                        <li>
                                            <span class="tabular-nums">{formatDate(day.leave_date)}</span>
                                            {#if day.cancel_reason}
                                                : {day.cancel_reason}
                                            {/if}
                                        </li>
                                    {/each}
                                </ul>
                            </details>
                        {/if}

                        {#if item.attachment_url}
                            <a
                                href={item.attachment_url}
                                target="_blank"
                                rel="noreferrer"
                                class="mt-2 inline-flex items-center gap-1.5 text-xs font-medium text-primary underline-offset-2 hover:underline dark:text-[#e8b882]"
                            >
                                <Paperclip class="size-3.5" strokeWidth={1.5} />
                                {item.type === 'SAKIT'
                                    ? 'Lihat lampiran SKD'
                                    : 'Lihat lampiran'}
                            </a>
                        {:else if item.type === 'SAKIT'}
                            <p class="mt-2 text-xs text-muted-foreground">
                                Berkas sudah dihapus (lewat 12 bulan)
                            </p>
                        {/if}

                        <div
                            class="mt-3 flex items-center justify-between gap-2 border-t border-border pt-3"
                        >
                            <span class="text-xs text-muted-foreground">
                                {#if item.reviewer}
                                    Ditinjau oleh {item.reviewer.name}
                                {:else if item.status === 'CANCELLED'}
                                    Dibatalkan sendiri
                                {:else if item.status === 'PENDING'}
                                    Menunggu cek HR
                                {:else}
                                    {statusInfo.label}
                                {/if}
                            </span>

                            {#if item.status === 'PENDING'}
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    class={desktop
                                        ? 'h-9 cursor-pointer rounded-[10px] px-3 text-xs'
                                        : 'h-11 cursor-pointer rounded-[10px] px-4'}
                                    disabled={cancellingId !== null}
                                    onclick={() => {
                                        cancelTarget = item;
                                    }}
                                >
                                    {cancellingId === item.id
                                        ? 'Membatalkan…'
                                        : 'Batalkan'}
                                </Button>
                            {/if}
                        </div>
                    </article>
                {/each}
            {/if}
        </section>

        {#if desktop}
            <section class="rounded-2xl border border-border bg-card p-5">
                {@render leaveForm()}
            </section>
        {/if}
    </div>
</div>

{#snippet leaveForm()}
    <div class="flex flex-col gap-4">
        <div class="pr-8">
            <h2 class="text-base font-medium text-foreground">
                Buat pengajuan
            </h2>
            <p class="mt-1 text-xs leading-5 text-muted-foreground">
                {#if formTab === 'ganti_hari'}
                    Pilih hari libur yang pernah dikerjakan lalu tentukan tanggal libur pengganti.
                {:else if formTab === 'absensi'}
                    Pilih tanggal 7 hari terakhir yang belum lengkap atau belum absen, lalu unggah bukti dari galeri.
                {:else}
                    Satu pengajuan untuk minimal 1 hari kerja penuh. Izin setengah
                    hari cukup lewat catatan Clock-In/Clock-Out.
                {/if}
            </p>
        </div>

        <div class="grid grid-cols-2 gap-2">
            {#each typeOptions as option (option.value)}
                <button
                    type="button"
                    class="h-11 cursor-pointer rounded-[10px] border px-3 text-xs font-medium transition-colors {formTab === 'leave' &&
                    type === option.value
                        ? 'border-primary bg-primary text-primary-foreground'
                        : 'border-border bg-background text-foreground hover:bg-muted'}"
                    onclick={() => {
                        formTab = 'leave';
                        chooseType(option.value);
                    }}
                >
                    {option.label}
                </button>
            {/each}
            <button
                type="button"
                class="h-11 cursor-pointer rounded-[10px] border px-3 text-xs font-medium transition-colors {formTab === 'absensi'
                    ? 'border-primary bg-primary text-primary-foreground'
                    : 'border-border bg-background text-foreground hover:bg-muted'}"
                onclick={() => {
                    formTab = 'absensi';
                    attFormError = null;
                }}
            >
                Absensi
            </button>
            {#if hasEligibleGantiHari}
                <button
                    type="button"
                    class="h-11 cursor-pointer rounded-[10px] border px-3 text-xs font-medium transition-colors {formTab === 'ganti_hari'
                        ? 'border-primary bg-primary text-primary-foreground'
                        : 'border-border bg-background text-foreground hover:bg-muted'}"
                    onclick={activateGantiHariTab}
                >
                    Ganti hari
                </button>
            {/if}
        </div>

        {#if formTab === 'ganti_hari'}
            {@render gantiHariForm()}
        {:else if formTab === 'absensi'}
            {@render attendanceForm()}
        {:else}

        {#if selectedTypeHint}
            <p class="-mt-2 text-xs leading-5 text-muted-foreground">
                {selectedTypeHint}
            </p>
        {/if}

        <div class="grid grid-cols-2 gap-3">
            <label class="block text-xs font-medium text-foreground">
                Tanggal mulai
                <Input
                    type="date"
                    bind:value={startDate}
                    min={minStartDate}
                    max={calendar.max_date}
                    class="mt-1.5 h-12 rounded-[10px] bg-background"
                    onchange={() => {
                        if (endDate < startDate) {
                            endDate = startDate;
                        }
                    }}
                />
            </label>
            <label class="block text-xs font-medium text-foreground">
                Tanggal selesai
                <Input
                    type="date"
                    bind:value={endDate}
                    min={startDate || minStartDate}
                    max={calendar.max_date}
                    class="mt-1.5 h-12 rounded-[10px] bg-background"
                />
            </label>
        </div>

        <div class="rounded-2xl border border-border bg-background p-3.5">
            <div class="flex items-baseline justify-between gap-2">
                <p class="text-xs text-muted-foreground">Hari kerja efektif</p>
                <p class="text-base font-medium tabular-nums text-foreground">
                    {previewTotalDays}
                    <span class="text-xs font-normal text-muted-foreground">
                        dari {previewCalendarDays} hari kalender
                    </span>
                </p>
            </div>

            {#if invalidRange}
                <p class="mt-1.5 text-xs font-medium text-red-700 dark:text-red-400">
                    Tanggal selesai tidak boleh sebelum tanggal mulai.
                </p>
            {/if}

            {#if outsideAllowedWindow}
                <p class="mt-1.5 text-xs font-medium text-red-700 dark:text-red-400">
                    Pilih tanggal antara {formatDate(minStartDate)} sampai
                    {formatDate(calendar.max_date)}.
                </p>
            {/if}

            {#if noEffectiveDays}
                <p class="mt-1.5 text-xs font-medium text-red-700 dark:text-red-400">
                    Tidak ada hari kerja di rentang tanggal ini. Pilih tanggal
                    lain.
                </p>
            {/if}

            {#if hasUnpublishedDates}
                <p class="mt-1.5 text-xs font-medium text-red-700 dark:text-red-400">
                    Jadwal kerja belum terbit untuk {unpublishedDates
                        .slice(0, 3)
                        .map(formatDate)
                        .join(', ')}{unpublishedDates.length > 3
                        ? ` dan ${unpublishedDates.length - 3} tanggal lain`
                        : ''}.
                </p>
            {/if}

            {#if exceedsBalance}
                <p class="mt-1.5 text-xs font-medium text-red-700 dark:text-red-400">
                    Saldo cuti tidak mencukupi (tersedia
                    {formatDays(balance.available_balance)} hari).
                </p>
            {/if}

            {#if izinTooLong}
                <p class="mt-1.5 text-xs font-medium text-red-700 dark:text-red-400">
                    Izin maksimal 2 hari kerja efektif.
                </p>
            {/if}

            {#if monthlyWarningMonths.length > 0}
                <p class="mt-1.5 text-xs leading-5 text-amber-800 dark:text-amber-300">
                    Cuti bulan
                    {monthlyWarningMonths.map(formatMonth).join(', ')} melewati
                    batas normal 2 hari/bulan. HR akan meminta konfirmasi.
                </p>
            {/if}
        </div>

        <div>
            <label class="block text-xs font-medium text-foreground">
                Alasan pengajuan
                <textarea
                    bind:value={reason}
                    rows="3"
                    maxlength="1000"
                    placeholder="Jelaskan keperluan pengajuan…"
                    class="mt-1.5 w-full rounded-[10px] border border-input bg-background p-3 text-sm leading-5 text-foreground placeholder:text-muted-foreground focus:border-primary focus:ring-2 focus:ring-primary/20 focus:outline-none"
                ></textarea>
            </label>
            {#if reasonInvalid}
                <p class="mt-1 text-xs text-muted-foreground">
                    Alasan minimal 3 karakter.
                </p>
            {/if}
        </div>

        {#if type === 'SAKIT' || type === 'IZIN'}
            <div
                class="rounded-2xl border p-3.5 {type === 'SAKIT'
                    ? hasAttachment
                        ? 'border-emerald-200 bg-emerald-50/70 dark:border-emerald-800/60 dark:bg-emerald-950/40'
                        : 'border-red-200 bg-red-50/70 dark:border-red-800/60 dark:bg-red-950/40'
                    : 'border-border bg-background'}"
            >
                <p
                    class="flex items-center gap-1.5 text-xs font-medium {type ===
                    'SAKIT'
                        ? hasAttachment
                            ? 'text-emerald-800 dark:text-emerald-300'
                            : 'text-red-800 dark:text-red-300'
                        : 'text-foreground'}"
                >
                    {#if type === 'SAKIT'}
                        {#if hasAttachment}
                            <CircleCheck class="size-4" strokeWidth={1.5} />
                            Surat Keterangan Dokter (terlampir)
                        {:else}
                            <FileText class="size-4" strokeWidth={1.5} />
                            Surat Keterangan Dokter (wajib)
                        {/if}
                    {:else}
                        <Paperclip class="size-4" strokeWidth={1.5} />
                        Lampiran (opsional)
                    {/if}
                </p>
                <div class="mt-2">
                    <FileDropzone
                        multiple
                        maxFiles={10}
                        maxSizeMb={2}
                        maxTotalSizeMb={20}
                        accept=".jpg,.jpeg,.png,.pdf"
                        allowedMimeTypes={['image/jpeg', 'image/png', 'application/pdf']}
                        files={attachments}
                        error={attachmentError}
                        hint="Maksimal 2 MB/file, total 20 MB (maks. 10 file)"
                        placeholder="Pilih foto/file dari galeri atau tarik ke sini"
                        tone={type === 'SAKIT'
                            ? hasAttachment
                                ? 'success'
                                : 'danger'
                            : 'default'}
                        onFilesChange={(next, err) => {
                            attachments = next;
                            attachmentError = err;
                        }}
                    />
                </div>
            </div>
        {/if}

        {#if formError}
            <p
                role="alert"
                class="animate-nudge-x rounded-xl border border-red-200 bg-red-50 p-3 text-xs leading-5 text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
            >
                {formError}
            </p>
        {/if}

        <p class="rounded-xl bg-muted p-3 text-[11px] leading-4 text-muted-foreground">
            {#if calendar.requires_published_schedule}
                Pilih tanggal sesuai jadwal 3 bulan yang sudah terbit. Hari
                libur tidak dihitung.
            {:else}
                Maksimal 90 hari ke depan. Hari libur tidak dihitung.
            {/if}
        </p>

        <Button
            type="button"
            class="h-14 w-full cursor-pointer rounded-[10px] bg-primary text-base font-medium text-primary-foreground transition-colors hover:bg-[#4E2E17] dark:hover:bg-primary/90 active:scale-[0.98]"
            disabled={!canSubmit}
            onclick={submitLeave}
        >
            {submitting ? 'Mengirim…' : 'Kirim pengajuan'}
        </Button>
        {/if}
    </div>
{/snippet}

{#snippet attendanceForm()}
    <div class="flex flex-col gap-4">
        <div>
            <p class="text-xs font-medium text-foreground">
                Pilih tanggal (H-7 s/d hari ini)
            </p>
            {#if attendanceCalendarDays.length === 0}
                <p class="mt-2 rounded-xl border border-dashed border-border p-3 text-xs text-muted-foreground">
                    Data kalender 7 hari terakhir belum tersedia.
                </p>
            {:else}
                <div class="mt-2 grid grid-cols-4 gap-2">
                    {#each attendanceCalendarDays as day (day.date)}
                        {@const parts = miniDateParts(day.date)}
                        {@const isSelected =
                            attWorkDate === day.date.slice(0, 10)}
                        <button
                            type="button"
                            disabled={!day.can_request_attendance}
                            class="flex flex-col items-center justify-center rounded-xl border px-1.5 py-2 text-center transition-all {day.can_request_attendance
                                ? 'cursor-pointer active:scale-95'
                                : 'cursor-not-allowed'} {miniCalToneClass(
                                day.tone,
                                day.can_request_attendance,
                            )} {isSelected
                                ? 'ring-2 ring-primary ring-offset-1 ring-offset-card'
                                : ''}"
                            onclick={() => selectAttDate(day)}
                        >
                            <span class="text-[10px] opacity-80">
                                {parts.weekday}
                            </span>
                            <span class="text-sm leading-tight font-semibold tabular-nums">
                                {parts.day}
                            </span>
                            <span class="text-[10px] opacity-80">
                                {parts.month}
                            </span>
                        </button>
                    {/each}
                </div>
                {#if selectedAttDay}
                    <p class="mt-2 text-xs text-muted-foreground">
                        Terpilih:
                        <span class="font-medium text-foreground tabular-nums">
                            {formatDate(selectedAttDay.date)}
                        </span>
                        — {selectedAttDay.label}
                        {#if selectedAttDay.shift_start && selectedAttDay.shift_end}
                            <span class="ml-1 font-medium text-primary tabular-nums dark:text-[#e8b882]">
                                (Shift {selectedAttDay.shift_code ?? ''}: {selectedAttDay.shift_start}–{selectedAttDay.shift_end})
                            </span>
                        {/if}
                    </p>
                {:else if requestableCalendarDays.length === 0}
                    <p class="mt-2 text-xs text-muted-foreground">
                        Semua tanggal dalam 7 hari terakhir sudah lengkap atau tidak dapat diajukan.
                    </p>
                {/if}
            {/if}
        </div>

        <div>
            <p class="text-xs font-medium text-foreground">Mode pengajuan</p>
            <div class="mt-1.5 grid grid-cols-2 gap-2">
                {#each attendanceModeOptions as opt (opt.value)}
                    {@const allowed = allowedAttTypes.includes(opt.value)}
                    <button
                        type="button"
                        disabled={!allowed}
                        class="h-11 rounded-[10px] border px-2 text-xs font-medium transition-colors {allowed
                            ? attRequestType === opt.value
                                ? 'cursor-pointer border-primary bg-primary text-primary-foreground'
                                : 'cursor-pointer border-border bg-background text-foreground hover:bg-muted'
                            : 'cursor-not-allowed border-border bg-muted/50 text-muted-foreground opacity-50'}"
                        onclick={() => {
                            if (allowed) {
                                attRequestType = opt.value;
                                attFormError = null;
                            }
                        }}
                    >
                        {opt.label}
                    </button>
                {/each}
            </div>
            {#if selectedAttDay}
                <p class="mt-1.5 text-[11px] text-muted-foreground">
                    {#if !allowedAttTypes.includes('CLOCK_OUT')}
                        Clock-Out hanya bisa diajukan jika Clock-In di tanggal ini sudah tercatat.
                    {:else if !allowedAttTypes.includes('CLOCK_IN')}
                        Clock-In sudah tercatat pada tanggal ini, silakan ajukan Clock-Out.
                    {/if}
                </p>
            {/if}
        </div>

        <div
            class="grid gap-3 {needsClockIn && needsClockOut
                ? 'grid-cols-2'
                : 'grid-cols-1'}"
        >
            {#if needsClockIn}
                <div class="block text-xs font-medium text-foreground">
                    <span>Jam Clock-In</span>
                    {#if hasShiftBounds}
                        {@const inHour = (attClockInTime || selectedShiftStart || '08:00').slice(0, 2)}
                        {@const inMin = (attClockInTime || selectedShiftStart || '08:00').slice(3, 5)}
                        <div class="mt-1.5 flex h-12 items-center rounded-[10px] border border-input bg-background px-2.5 focus-within:border-primary focus-within:ring-2 focus-within:ring-primary/20">
                            <select
                                aria-label="Jam Clock-In"
                                value={inHour}
                                onchange={(e) => {
                                    attClockInTime = updateShiftTimePart(
                                        attClockInTime,
                                        'hour',
                                        e.currentTarget.value,
                                    );
                                }}
                                class="h-full flex-1 cursor-pointer bg-transparent text-center text-sm font-medium text-foreground tabular-nums focus:outline-none"
                            >
                                {#each shiftHourOptions as h (h)}
                                    <option value={h}>{h}</option>
                                {/each}
                            </select>
                            <span class="px-1 text-sm font-semibold text-muted-foreground select-none">:</span>
                            <select
                                aria-label="Menit Clock-In"
                                value={inMin}
                                onchange={(e) => {
                                    attClockInTime = updateShiftTimePart(
                                        attClockInTime,
                                        'minute',
                                        e.currentTarget.value,
                                    );
                                }}
                                class="h-full flex-1 cursor-pointer bg-transparent text-center text-sm font-medium text-foreground tabular-nums focus:outline-none"
                            >
                                {#each shiftMinuteOptions(inHour) as m (m)}
                                    <option value={m}>{m}</option>
                                {/each}
                            </select>
                        </div>
                        <p class="mt-1 text-[10px] text-muted-foreground">
                            Jam : Menit ({selectedShiftStart}–{selectedShiftEnd})
                        </p>
                    {:else}
                        <Input
                            type="time"
                            bind:value={attClockInTime}
                            class="mt-1.5 h-12 rounded-[10px] bg-background tabular-nums"
                        />
                    {/if}
                </div>
            {/if}
            {#if needsClockOut}
                <div class="block text-xs font-medium text-foreground">
                    <span>Jam Clock-Out</span>
                    {#if hasShiftBounds}
                        {@const outHour = (attClockOutTime || selectedShiftEnd || '16:00').slice(0, 2)}
                        {@const outMin = (attClockOutTime || selectedShiftEnd || '16:00').slice(3, 5)}
                        <div class="mt-1.5 flex h-12 items-center rounded-[10px] border border-input bg-background px-2.5 focus-within:border-primary focus-within:ring-2 focus-within:ring-primary/20">
                            <select
                                aria-label="Jam Clock-Out"
                                value={outHour}
                                onchange={(e) => {
                                    attClockOutTime = updateShiftTimePart(
                                        attClockOutTime,
                                        'hour',
                                        e.currentTarget.value,
                                    );
                                }}
                                class="h-full flex-1 cursor-pointer bg-transparent text-center text-sm font-medium text-foreground tabular-nums focus:outline-none"
                            >
                                {#each shiftHourOptions as h (h)}
                                    <option value={h}>{h}</option>
                                {/each}
                            </select>
                            <span class="px-1 text-sm font-semibold text-muted-foreground select-none">:</span>
                            <select
                                aria-label="Menit Clock-Out"
                                value={outMin}
                                onchange={(e) => {
                                    attClockOutTime = updateShiftTimePart(
                                        attClockOutTime,
                                        'minute',
                                        e.currentTarget.value,
                                    );
                                }}
                                class="h-full flex-1 cursor-pointer bg-transparent text-center text-sm font-medium text-foreground tabular-nums focus:outline-none"
                            >
                                {#each shiftMinuteOptions(outHour) as m (m)}
                                    <option value={m}>{m}</option>
                                {/each}
                            </select>
                        </div>
                        <p class="mt-1 text-[10px] text-muted-foreground">
                            Jam : Menit ({selectedShiftStart}–{selectedShiftEnd})
                        </p>
                    {:else}
                        <Input
                            type="time"
                            bind:value={attClockOutTime}
                            class="mt-1.5 h-12 rounded-[10px] bg-background tabular-nums"
                        />
                    {/if}
                </div>
            {/if}
        </div>

        <div>
            <label class="block text-xs font-medium text-foreground">
                Alasan pengajuan (opsional)
                <textarea
                    bind:value={attReason}
                    rows="3"
                    maxlength="1000"
                    placeholder="Tulis alasan pengajuan absensi (opsional)…"
                    class="mt-1.5 w-full rounded-[10px] border border-input bg-background p-3 text-sm leading-5 text-foreground placeholder:text-muted-foreground focus:border-primary focus:ring-2 focus:ring-primary/20 focus:outline-none"
                ></textarea>
            </label>
        </div>

        <div
            class="rounded-2xl border p-3.5 {attAttachments.length > 0
                ? 'border-emerald-200 bg-emerald-50/70 dark:border-emerald-800/60 dark:bg-emerald-950/40'
                : 'border-red-200 bg-red-50/70 dark:border-red-800/60 dark:bg-red-950/40'}"
        >
            <p
                class="flex items-center gap-1.5 text-xs font-medium {attAttachments.length >
                0
                    ? 'text-emerald-800 dark:text-emerald-300'
                    : 'text-red-800 dark:text-red-300'}"
            >
                {#if attAttachments.length > 0}
                    <CircleCheck class="size-4" strokeWidth={1.5} />
                    Lampiran bukti ({attAttachments.length} terlampir)
                {:else}
                    <FileText class="size-4" strokeWidth={1.5} />
                    Lampiran bukti dari galeri (wajib)
                {/if}
            </p>
            <div class="mt-2">
                <FileDropzone
                    multiple
                    maxFiles={10}
                    maxSizeMb={2}
                    maxTotalSizeMb={20}
                    accept="image/jpeg,image/png,application/pdf"
                    allowedMimeTypes={['image/jpeg', 'image/png', 'application/pdf']}
                    files={attAttachments}
                    error={attAttachmentError}
                    hint="Maksimal 2 MB/file, total 20 MB (maks. 10 file)"
                    placeholder="Pilih foto/file dari galeri atau tarik ke sini"
                    tone={attAttachments.length > 0 ? 'success' : 'danger'}
                    onFilesChange={(next, err) => {
                        attAttachments = next;
                        attAttachmentError = err;
                    }}
                />
            </div>
        </div>

        {#if attFormError}
            <p
                role="alert"
                class="animate-nudge-x rounded-xl border border-red-200 bg-red-50 p-3 text-xs leading-5 text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
            >
                {attFormError}
            </p>
        {/if}

        <Button
            type="button"
            class="h-14 w-full cursor-pointer rounded-[10px] bg-primary text-base font-medium text-primary-foreground transition-colors hover:bg-[#4E2E17] dark:hover:bg-primary/90 active:scale-[0.98]"
            disabled={!canSubmitAttendance}
            onclick={submitAttendanceRequest}
        >
            {attSubmitting ? 'Mengirim…' : 'Kirim pengajuan absensi'}
        </Button>
    </div>
{/snippet}

{#snippet gantiHariForm()}
    <form class="flex flex-col gap-4" onsubmit={submitGantiHariRequest}>
        <div>
            <div class="flex items-center justify-between gap-2">
                <p class="text-xs font-medium text-foreground">
                    Hari asal
                </p>
                {#if sortedGantiHariOrigins.length > 1}
                    <button
                        type="button"
                        class="cursor-pointer text-[11px] font-medium text-primary hover:underline dark:text-[#e8b882]"
                        onclick={toggleAllGhOrigins}
                    >
                        {allGhOriginsSelected ? 'Batal pilih' : 'Pilih semua'}
                    </button>
                {/if}
            </div>
            <div class="mt-2 space-y-1.5">
                {#each sortedGantiHariOrigins as origin (origin.source_date)}
                    {@const checked = ghSelectedOrigins.includes(origin.source_date)}
                    <label
                        class="flex cursor-pointer items-center justify-between gap-2 rounded-xl border px-3 py-2 text-xs transition-colors {checked
                            ? 'border-primary bg-primary/5 text-foreground dark:bg-primary/15'
                            : 'border-border bg-background text-foreground hover:bg-muted/40'}"
                    >
                        <span class="flex items-center gap-2.5">
                            <input
                                type="checkbox"
                                checked={checked}
                                onchange={() => toggleGhOrigin(origin.source_date)}
                            />
                            <span class="font-medium tabular-nums">
                                {formatShortIdDate(origin.source_date)}
                            </span>
                        </span>
                        <span class="text-[11px] text-muted-foreground tabular-nums">
                            Batas {formatShortIdDate(origin.deadline_date)}
                        </span>
                    </label>
                {/each}
            </div>
        </div>

        <div>
            <p class="text-xs font-medium text-foreground">
                Tanggal libur pengganti
            </p>
            <div class="mt-1.5 rounded-2xl border border-border bg-background p-3">
                <div class="mb-2.5 flex items-center justify-between gap-2">
                    {#if ghAvailableMonths.length > 1}
                        <Button
                            type="button"
                            size="icon"
                            variant="ghost"
                            class="size-8 cursor-pointer rounded-lg text-foreground disabled:opacity-35"
                            disabled={!canPrevGhMonth}
                            aria-label="Bulan sebelumnya"
                            onclick={() => shiftGhCalendarMonth(-1)}
                        >
                            <ChevronLeft class="size-4" strokeWidth={1.75} />
                        </Button>
                    {:else}
                        <span class="size-8" aria-hidden="true"></span>
                    {/if}
                    <span class="text-xs font-semibold capitalize text-foreground">
                        {ghCalendarMonth ? formatMonth(ghCalendarMonth) : ''}
                    </span>
                    {#if ghAvailableMonths.length > 1}
                        <Button
                            type="button"
                            size="icon"
                            variant="ghost"
                            class="size-8 cursor-pointer rounded-lg text-foreground disabled:opacity-35"
                            disabled={!canNextGhMonth}
                            aria-label="Bulan berikutnya"
                            onclick={() => shiftGhCalendarMonth(1)}
                        >
                            <ChevronRight class="size-4" strokeWidth={1.75} />
                        </Button>
                    {:else}
                        <span class="size-8" aria-hidden="true"></span>
                    {/if}
                </div>

                <div class="grid grid-cols-7 gap-1.5 text-center">
                    {#each ghWeekdayLabels as label (label)}
                        <div class="pb-1 text-[11px] font-medium text-muted-foreground">
                            {label}
                        </div>
                    {/each}

                    {#each ghCalendarCells as cell (cell.key)}
                        {#if cell.kind === 'empty'}
                            <div class="h-9" aria-hidden="true"></div>
                        {:else}
                            {@const isSelected = ghTargetDates.includes(cell.date)}
                            {@const isEligible =
                                eligibleTargetSet.has(cell.date) &&
                                ghMaxDeadline !== '' &&
                                cell.date <= ghMaxDeadline}
                            {@const isAtLimit =
                                !isSelected &&
                                orderedSelectedOrigins.length > 0 &&
                                ghTargetDates.length >= orderedSelectedOrigins.length}
                            {@const canClick = isSelected || (isEligible && !isAtLimit)}
                            <button
                                type="button"
                                disabled={!canClick}
                                aria-pressed={isSelected}
                                aria-label={formatShortIdDate(cell.date)}
                                class="flex h-9 items-center justify-center rounded-xl border text-xs tabular-nums transition-all {isSelected
                                    ? 'cursor-pointer border-primary bg-primary font-semibold text-primary-foreground ring-2 ring-primary/30 active:scale-95'
                                    : canClick
                                      ? 'cursor-pointer border-border bg-card font-semibold text-foreground hover:border-primary hover:bg-primary/10 active:scale-95'
                                      : 'cursor-not-allowed border-border/40 bg-muted/40 font-normal text-muted-foreground opacity-45'}"
                                onclick={() => toggleGhTargetDate(cell.date)}
                            >
                                {cell.dayNumber}
                            </button>
                        {/if}
                    {/each}
                </div>
            </div>

            <div class="mt-2 flex flex-wrap items-center justify-between gap-2 text-[11px] text-muted-foreground">
                <span class="font-medium text-foreground tabular-nums">
                    Dipilih {ghTargetDates.length} / {orderedSelectedOrigins.length} tanggal
                </span>
                {#if orderedSelectedOrigins.length === 0}
                    <span>Centang minimal 1 hari asal terlebih dahulu.</span>
                {:else if eligibleTargetDates.length === 0}
                    <span>Tidak ada tanggal pengganti yang tersedia.</span>
                {/if}
            </div>
        </div>

        {#if gantiHariPairs.length > 0}
            <div class="rounded-xl border border-border bg-muted/40 p-3 text-xs">
                <p class="mb-1.5 font-medium text-foreground">
                    Pratinjau pasangan ganti hari ({gantiHariPairs.length})
                </p>
                <ul class="space-y-1 font-mono text-[11px] text-muted-foreground tabular-nums">
                    {#each gantiHariPairs as pair (pair.source_date)}
                        <li>
                            <span class="text-foreground">{formatShortIdDate(pair.source_date)}</span>
                            &rarr;
                            <span class="font-medium text-primary dark:text-[#e8b882]">
                                {formatShortIdDate(pair.target_date)}
                            </span>
                        </li>
                    {/each}
                </ul>
            </div>
        {/if}

        <div>
            <label class="block text-xs font-medium text-foreground">
                Alasan (opsional)
                <textarea
                    bind:value={ghReason}
                    rows="3"
                    maxlength={255}
                    placeholder="Contoh: Ganti hari libur 22 November"
                    class="mt-1.5 w-full rounded-[10px] border border-input bg-background p-3 text-sm leading-5 text-foreground placeholder:text-muted-foreground focus:border-primary focus:ring-2 focus:ring-primary/20 focus:outline-none"
                ></textarea>
            </label>
        </div>

        {#if ghFormError}
            <p
                role="alert"
                class="animate-nudge-x rounded-xl border border-red-200 bg-red-50 p-3 text-xs leading-5 text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
            >
                {ghFormError}
            </p>
        {/if}

        <Button
            type="submit"
            class="h-14 w-full cursor-pointer rounded-[10px] bg-primary text-base font-medium text-primary-foreground transition-colors hover:bg-[#4E2E17] dark:hover:bg-primary/90 active:scale-[0.98]"
            disabled={!canSubmitGantiHari}
        >
            {ghSubmitting ? 'Mengirim…' : 'Ajukan ganti hari'}
        </Button>
    </form>
{/snippet}

{#if !desktop}
    <Sheet bind:open={formOpen}>
        <SheetContent
            side="bottom"
            class="max-h-[92dvh] overflow-y-auto rounded-t-[20px] bg-card p-5 pb-[calc(1.25rem_+_env(safe-area-inset-bottom))]"
        >
            {@render leaveForm()}
        </SheetContent>
    </Sheet>
{/if}

<Dialog
    open={attCancelTarget !== null}
    onOpenChange={(open) => {
        if (!open && attCancellingId === null) {
            attCancelTarget = null;
        }
    }}
>
    <DialogContent class="max-w-sm rounded-2xl border-border bg-card p-5 shadow-lg">
        {#if attCancelTarget}
            <h2 class="text-base font-medium text-foreground">
                Batalkan pengajuan absensi ini?
            </h2>
            <p class="mt-1 text-xs leading-5 text-muted-foreground">
                Pengajuan yang dibatalkan tidak dapat dikembalikan.
            </p>
            <div class="mt-3 rounded-xl border border-border bg-background p-3 text-xs text-muted-foreground">
                <div class="flex flex-wrap items-center gap-2">
                    <span class={`${badgeBase} ${toneInfo}`}>
                        {attendanceTypeLabel(attCancelTarget.request_type)}
                    </span>
                    <span class="tabular-nums text-muted-foreground">
                        {formatDate(attCancelTarget.work_date)}
                    </span>
                </div>
                <p class="mt-1.5 text-foreground">
                    {#if attCancelTarget.clock_in_time}
                        Masuk {attCancelTarget.clock_in_time}
                    {/if}
                    {#if attCancelTarget.clock_in_time && attCancelTarget.clock_out_time}
                        ·
                    {/if}
                    {#if attCancelTarget.clock_out_time}
                        Pulang {attCancelTarget.clock_out_time}
                    {/if}
                </p>
            </div>
            <div class="mt-4 flex gap-2.5">
                <Button
                    type="button"
                    variant="outline"
                    class={desktop
                        ? 'h-10 flex-1 cursor-pointer rounded-[10px] text-xs'
                        : 'h-12 flex-1 cursor-pointer rounded-[10px]'}
                    disabled={attCancellingId !== null}
                    onclick={() => {
                        attCancelTarget = null;
                    }}
                >
                    Kembali
                </Button>
                <Button
                    type="button"
                    variant="destructive"
                    class={desktop
                        ? 'h-10 flex-1 cursor-pointer rounded-[10px] text-xs'
                        : 'h-12 flex-1 cursor-pointer rounded-[10px]'}
                    disabled={attCancellingId !== null}
                    onclick={confirmCancelAttendanceRequest}
                >
                    {attCancellingId !== null ? 'Membatalkan…' : 'Ya, batalkan'}
                </Button>
            </div>
        {/if}
    </DialogContent>
</Dialog>

<Dialog
    open={cancelTarget !== null}
    onOpenChange={(open) => {
        if (!open && cancellingId === null) {
            cancelTarget = null;
        }
    }}
>
    <DialogContent class="max-w-sm rounded-2xl border-border bg-card p-5 shadow-lg">
        {#if cancelTarget}
            {@const targetType = typeMeta(cancelTarget.type)}
            <h2 class="text-base font-medium text-foreground">
                Batalkan pengajuan ini?
            </h2>
            <p class="mt-1 text-xs leading-5 text-muted-foreground">
                Pengajuan yang dibatalkan tidak dapat dikembalikan.
            </p>
            <div class="mt-3 rounded-xl border border-border bg-background p-3 text-xs text-muted-foreground">
                <div class="flex flex-wrap items-center gap-2">
                    <span class={targetType.className}>{targetType.label}</span>
                    <span class="tabular-nums text-muted-foreground">
                        {formatDate(cancelTarget.start_date)}
                        {#if cancelTarget.start_date.slice(0, 10) !== cancelTarget.end_date.slice(0, 10)}
                            – {formatDate(cancelTarget.end_date)}
                        {/if}
                    </span>
                </div>
                <p class="mt-1.5 font-medium tabular-nums text-foreground">
                    {formatDays(cancelTarget.total_days)} hari kerja efektif
                </p>
            </div>
            <div class="mt-4 flex gap-2.5">
                <Button
                    type="button"
                    variant="outline"
                    class={desktop
                        ? 'h-10 flex-1 cursor-pointer rounded-[10px] text-xs'
                        : 'h-12 flex-1 cursor-pointer rounded-[10px]'}
                    disabled={cancellingId !== null}
                    onclick={() => {
                        cancelTarget = null;
                    }}
                >
                    Kembali
                </Button>
                <Button
                    type="button"
                    variant="destructive"
                    class={desktop
                        ? 'h-10 flex-1 cursor-pointer rounded-[10px] text-xs'
                        : 'h-12 flex-1 cursor-pointer rounded-[10px]'}
                    disabled={cancellingId !== null}
                    onclick={confirmCancelRequest}
                >
                    {cancellingId !== null ? 'Membatalkan…' : 'Ya, batalkan'}
                </Button>
            </div>
        {/if}
    </DialogContent>
</Dialog>
