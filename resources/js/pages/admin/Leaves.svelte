<script module lang="ts">
    export const layout = {
        breadcrumbs: [
            {
                title: 'Persetujuan Cuti/Izin',
                href: '/admin/leaves',
            },
        ],
    };
</script>

<script lang="ts">
    import { page, router } from '@inertiajs/svelte';
    import CalendarX from '@lucide/svelte/icons/calendar-x';
    import Check from '@lucide/svelte/icons/check';
    import ChevronDown from '@lucide/svelte/icons/chevron-down';
    import FileText from '@lucide/svelte/icons/file-text';
    import RotateCcw from '@lucide/svelte/icons/rotate-ccw';
    import Search from '@lucide/svelte/icons/search';
    import X from '@lucide/svelte/icons/x';
    import RowActionMenu, { type RowActionItem } from '@/components/admin/RowActionMenu.svelte';
    import AppHead from '@/components/AppHead.svelte';
    import InfoTooltip from '@/components/InfoTooltip.svelte';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import { readXsrfToken } from '@/lib/gpsClient';
    import { getStatusHint } from '@/lib/statusHints';

    type LeaveDayItem = {
        id: number;
        leave_date: string;
        day_value: string | number;
        status: string;
        cancel_reason?: string | null;
    };

    type LeaveItem = {
        id: number;
        user_id: number;
        type: string;
        start_date: string;
        end_date: string;
        total_days: string | number;
        reason: string;
        status: string;
        attachment_url?: string | null;
        attachment_urls?: string[];
        reject_reason?: string | null;
        reviewed_at?: string | null;
        hr_conflict_warning?: boolean;
        monthly_limit_warning?: boolean;
        is_backdate?: boolean;
        backdate_label?: string | null;
        backdate_day_status?: string | null;
        rejected_attendance_dates?: string[];
        rejected_attendance_warning?: boolean;
        submitted_date?: string;
        created_at?: string;
        user: {
            id: number;
            nik: string;
            name: string;
            office_location?: { name: string } | null;
        };
        days?: LeaveDayItem[];
        reviewer?: { id: number; name: string } | null;
    };

    type AttendanceRequestType = 'BOTH' | 'CLOCK_OUT' | 'CLOCK_IN';

    type AdminAttendanceRequestItem = {
        id: number;
        user_id: number;
        work_date: string;
        request_type: AttendanceRequestType;
        clock_in_time: string | null;
        clock_out_time: string | null;
        reason: string;
        status: string;
        reject_reason: string | null;
        reviewed_at?: string | null;
        attachment_url: string | null;
        attachment_urls?: string[];
        submitted_date?: string;
        created_at?: string;
        reviewer?: { id?: number; name: string } | null;
        user: {
            id: number;
            nik: string;
            name: string;
            office_location?: { name: string } | null;
        };
    };

    type UnifiedRow =
        | { kind: 'leave'; sortDate: string; item: LeaveItem }
        | { kind: 'attendance'; sortDate: string; item: AdminAttendanceRequestItem }
        | { kind: 'ganti_hari'; sortDate: string; item: AdminGantiHariItem };

    type AdminGantiHariItem = {
        id: number;
        user_id: number;
        source_date: string;
        target_date: string;
        reason: string;
        status: string;
        reject_reason: string | null;
        reviewed_at?: string | null;
        attachment_url?: string | null;
        submitted_date?: string;
        created_at?: string;
        reviewer?: { name: string } | null;
        user: {
            id: number;
            nik: string;
            name: string;
            office_location?: { name: string } | null;
        };
    };

    let {
        requests,
        attendanceRequests = [],
        gantiHariRequests = [],
        todayDate = '',
    }: {
        requests: LeaveItem[];
        attendanceRequests?: AdminAttendanceRequestItem[];
        gantiHariRequests?: AdminGantiHariItem[];
        todayDate?: string;
    } = $props();

    const resolvedTodayDate = $derived(
        todayDate ? todayDate.slice(0, 10) : '',
    );

    const currentUserId = $derived(page.props.auth.user?.id ?? 0);

    type RowKind = '' | 'CUTI' | 'IZIN' | 'SAKIT' | 'attendance' | 'ganti_hari';
    const initialKind: RowKind =
        new URL(page.url, 'http://localhost').searchParams.get('tab') ===
        'absensi'
            ? 'attendance'
            : '';

    let search = $state('');
    let filterDate = $state('');
    let filterKind = $state<RowKind>(initialKind);
    let filterStatus = $state('');
    let busy = $state(false);
    let feedback = $state<string | null>(null);

    let attRejectTarget = $state<AdminAttendanceRequestItem | null>(null);
    let attRejectError = $state<string | null>(null);
    let attRejectReason = $state('');

    let ghRejectTarget = $state<AdminGantiHariItem | null>(null);
    let ghRejectError = $state<string | null>(null);
    let ghRejectReason = $state('');

    let overrideTarget = $state<{ id: number; message: string } | null>(null);
    let overrideError = $state<string | null>(null);
    let rejectTarget = $state<LeaveItem | null>(null);
    let rejectError = $state<string | null>(null);
    let rejectReason = $state('');
    let cancelTarget = $state<LeaveItem | null>(null);
    let cancelError = $state<string | null>(null);
    let cancelDayIds = $state<number[]>([]);
    let cancelReason = $state('');
    let detailRow = $state<UnifiedRow | null>(null);

    const jakartaDateTimeFormatter = new Intl.DateTimeFormat('id-ID', {
        timeZone: 'Asia/Jakarta',
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });

    function formatJakartaDateTime(value?: string | null): string | null {
        if (!value || value.trim() === '') return null;
        const parsed = new Date(value);
        if (Number.isNaN(parsed.getTime())) return value;
        return `${jakartaDateTimeFormatter.format(parsed)} WIB`;
    }

    function openDetailModal(row: UnifiedRow) {
        detailRow = row;
    }

    function closeDetailModal() {
        detailRow = null;
    }

    function startRejectFromRow(row: UnifiedRow) {
        feedback = null;
        if (row.kind === 'leave') {
            rejectTarget = row.item;
            rejectError = null;
            rejectReason = '';
        } else if (row.kind === 'ganti_hari') {
            ghRejectTarget = row.item;
            ghRejectError = null;
            ghRejectReason = '';
        } else {
            attRejectTarget = row.item;
            attRejectError = null;
            attRejectReason = '';
        }
    }

    async function approveFromRow(row: UnifiedRow) {
        if (row.kind === 'leave') {
            await approve(row.item.id);
        } else if (row.kind === 'ganti_hari') {
            await approveGantiHari(row.item.id);
        } else {
            await approveAttendanceRequest(row.item.id);
        }
    }

    const badgeBase =
        'inline-flex items-center gap-1 rounded px-1.5 py-0.5 text-[11px] font-medium border whitespace-nowrap';

    function attachmentLinksOf(item: {
        attachment_url?: string | null;
        attachment_urls?: string[];
    }): string[] {
        if (item.attachment_urls && item.attachment_urls.length > 0) {
            return item.attachment_urls;
        }
        return item.attachment_url ? [item.attachment_url] : [];
    }

    const jakartaIsoDateFormatter = new Intl.DateTimeFormat('en-CA', {
        timeZone: 'Asia/Jakarta',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    });

    function resolveSubmissionDate(
        item: { submitted_date?: string; created_at?: string },
        fallbackDate: string,
    ): string {
        if (item.submitted_date && item.submitted_date.trim() !== '') {
            return item.submitted_date.slice(0, 10);
        }
        if (item.created_at && item.created_at.trim() !== '') {
            const parsed = new Date(item.created_at);
            if (!Number.isNaN(parsed.getTime())) {
                return jakartaIsoDateFormatter.format(parsed);
            }
        }
        return fallbackDate.slice(0, 10);
    }

    function submissionDateOf(row: UnifiedRow): string {
        const fallbackDate =
            row.kind === 'leave'
                ? row.item.start_date
                : row.kind === 'ganti_hari'
                  ? row.item.target_date
                  : row.item.work_date;
        return resolveSubmissionDate(row.item, fallbackDate);
    }

    const unifiedRows = $derived.by<UnifiedRow[]>(() => {
        const rows: UnifiedRow[] = [
            ...requests.map((item) => ({
                kind: 'leave' as const,
                sortDate: resolveSubmissionDate(item, item.start_date),
                item,
            })),
            ...attendanceRequests.map((item) => ({
                kind: 'attendance' as const,
                sortDate: resolveSubmissionDate(item, item.work_date),
                item,
            })),
            ...gantiHariRequests.map((item) => ({
                kind: 'ganti_hari' as const,
                sortDate: resolveSubmissionDate(item, item.target_date),
                item,
            })),
        ];

        return rows.sort((a, b) => {
            const aPending = a.item.status === 'PENDING' ? 0 : 1;
            const bPending = b.item.status === 'PENDING' ? 0 : 1;
            if (aPending !== bPending) return aPending - bPending;
            const dateCmp = b.sortDate.localeCompare(a.sortDate);
            if (dateCmp !== 0) return dateCmp;
            const aCreated = a.item.created_at ?? '';
            const bCreated = b.item.created_at ?? '';
            if (aCreated !== bCreated) return bCreated.localeCompare(aCreated);
            return b.item.id - a.item.id;
        });
    });

    function rowEventBounds(row: UnifiedRow): { start: string; end: string } {
        if (row.kind === 'leave') {
            return {
                start: row.item.start_date.slice(0, 10),
                end: row.item.end_date.slice(0, 10),
            };
        }
        const date =
            row.kind === 'ganti_hari'
                ? row.item.target_date.slice(0, 10)
                : row.item.work_date.slice(0, 10);
        return { start: date, end: date };
    }

    const filteredRows = $derived(
        unifiedRows.filter((row) => {
            if (
                filterKind &&
                (row.kind === 'leave' ? row.item.type : row.kind) !== filterKind
            ) {
                return false;
            }
            if (filterStatus && row.item.status !== filterStatus) return false;
            if (filterDate) {
                const bounds = rowEventBounds(row);
                if (row.kind === 'leave') {
                    if (!(bounds.start <= filterDate && filterDate <= bounds.end)) {
                        return false;
                    }
                } else if (bounds.start !== filterDate) {
                    return false;
                }
            }
            if (search.trim()) {
                const q = search.trim().toLowerCase();
                const hit =
                    row.item.user.nik.toLowerCase().includes(q) ||
                    row.item.user.name.toLowerCase().includes(q);
                if (!hit) return false;
            }
            return true;
        }),
    );

    const activeFilterCount = $derived(
        [
            search.trim() !== '',
            filterDate !== '',
            filterKind !== '',
            filterStatus !== '',
        ].filter(Boolean).length,
    );

    const groupDateFormatter = new Intl.DateTimeFormat('id-ID', {
        weekday: 'long',
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        timeZone: 'UTC',
    });

    function formatGroupDateLabel(dateStr: string): string {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(dateStr)) {
            return dateStr;
        }
        const parsed = new Date(`${dateStr}T00:00:00Z`);
        return Number.isNaN(parsed.getTime())
            ? dateStr
            : groupDateFormatter.format(parsed);
    }

    type GroupedRowsBucket = {
        date: string;
        label: string;
        rows: UnifiedRow[];
        pendingCount: number;
    };

    const groupedRows = $derived.by<GroupedRowsBucket[]>(() => {
        const buckets: Record<string, UnifiedRow[]> = {};
        for (const row of filteredRows) {
            const groupDate = filterDate ? filterDate : submissionDateOf(row);
            if (!buckets[groupDate]) {
                buckets[groupDate] = [];
            }
            buckets[groupDate].push(row);
        }

        return Object.entries(buckets)
            .sort(([a], [b]) => b.localeCompare(a))
            .map(([date, rows]) => {
                const sorted = [...rows].sort((a, b) => {
                    const aPending = a.item.status === 'PENDING' ? 0 : 1;
                    const bPending = b.item.status === 'PENDING' ? 0 : 1;
                    if (aPending !== bPending) return aPending - bPending;
                    const dateCmp = b.sortDate.localeCompare(a.sortDate);
                    if (dateCmp !== 0) return dateCmp;
                    const aCreated = a.item.created_at ?? '';
                    const bCreated = b.item.created_at ?? '';
                    if (aCreated !== bCreated) {
                        return bCreated.localeCompare(aCreated);
                    }
                    return b.item.id - a.item.id;
                });
                return {
                    date,
                    label: formatGroupDateLabel(date),
                    rows: sorted,
                    pendingCount: sorted.filter((r) => r.item.status === 'PENDING')
                        .length,
                };
            });
    });

    let manualGroupOpen = $state<Record<string, boolean>>({});

    $effect(() => {
        void filterDate;
        void search;
        manualGroupOpen = {};
    });

    function defaultGroupOpen(index: number, pendingCount: number): boolean {
        if (filterDate !== '' || search.trim() !== '') {
            return true;
        }
        return index === 0 || pendingCount > 0;
    }

    function isGroupOpen(
        date: string,
        index: number,
        pendingCount: number,
    ): boolean {
        return manualGroupOpen[date] ?? defaultGroupOpen(index, pendingCount);
    }

    function toggleGroup(
        date: string,
        index: number,
        pendingCount: number,
    ): void {
        const current = isGroupOpen(date, index, pendingCount);
        manualGroupOpen = { ...manualGroupOpen, [date]: !current };
    }

    const allGroupsOpen = $derived(
        groupedRows.length > 0 &&
            groupedRows.every((group, idx) =>
                isGroupOpen(group.date, idx, group.pendingCount),
            ),
    );

    function setAllGroupsOpen(open: boolean): void {
        const next: Record<string, boolean> = {};
        for (const group of groupedRows) {
            next[group.date] = open;
        }
        manualGroupOpen = next;
    }

    const summary = $derived({
        pending: unifiedRows.filter((r) => r.item.status === 'PENDING').length,
        approved: unifiedRows.filter((r) => r.item.status === 'APPROVED').length,
        rejected: unifiedRows.filter((r) => r.item.status === 'REJECTED').length,
        partial: unifiedRows.filter(
            (r) => r.item.status === 'PARTIALLY_CANCELLED',
        ).length,
    });

    function attendanceTypeLabel(type: AttendanceRequestType): string {
        switch (type) {
            case 'CLOCK_IN':
                return 'Clock-In';
            case 'CLOCK_OUT':
                return 'Clock-Out';
            case 'BOTH':
                return 'Clock-In & Out';
            default:
                return type;
        }
    }

    function formatDate(value: string): string {
        return value.slice(0, 10);
    }

    const statusLabels: Record<string, string> = {
        PENDING: 'Menunggu',
        APPROVED: 'Disetujui',
        PARTIALLY_CANCELLED: 'Sebagian dibatalkan',
        REJECTED: 'Ditolak',
        CANCELLED: 'Dibatalkan',
    };

    const typeLabels: Record<string, string> = {
        CUTI: 'Cuti',
        IZIN: 'Izin',
        SAKIT: 'Sakit',
    };

    function statusLabel(status: string): string {
        return statusLabels[status] ?? status;
    }

    function typeLabel(type: string): string {
        return typeLabels[type] ?? type;
    }

    function statusBadgeClass(status: string): string {
        if (status === 'APPROVED') {
            return `${badgeBase} border-emerald-300 bg-emerald-50 text-emerald-700 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300`;
        }
        if (status === 'PENDING') {
            return `${badgeBase} border-amber-300 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300`;
        }
        if (status === 'REJECTED') {
            return `${badgeBase} border-red-300 bg-red-50 text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300`;
        }
        if (status === 'PARTIALLY_CANCELLED') {
            return `${badgeBase} border-blue-300 bg-blue-50 text-blue-700 dark:border-blue-800/60 dark:bg-blue-950/50 dark:text-blue-300`;
        }
        return `${badgeBase} border-border bg-muted text-muted-foreground`;
    }

    function typeBadgeClass(type: string): string {
        if (type === 'SAKIT') {
            return `${badgeBase} border-rose-300 bg-rose-50 text-rose-800 dark:border-rose-800/60 dark:bg-rose-950/50 dark:text-rose-300`;
        }
        return `${badgeBase} border-border bg-muted text-muted-foreground`;
    }

    function extractError(
        data: { message?: string; errors?: Record<string, string[]> },
        fallback: string,
    ): string {
        const firstErr = data.errors
            ? Object.values(data.errors).flat()[0]
            : undefined;
        return firstErr ?? data.message ?? fallback;
    }

    async function approve(id: number, override = false) {
        busy = true;
        if (override) {
            overrideError = null;
        } else {
            feedback = null;
        }
        try {
            const res = await fetch(`/admin/leaves/${id}/approve`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify({ override_monthly_limit: override }),
            });

            const data = (await res.json().catch(() => ({}))) as {
                requires_override_confirmation?: boolean;
                message?: string;
                errors?: Record<string, string[]>;
            };

            if (res.status === 409 && data.requires_override_confirmation) {
                overrideError = null;
                overrideTarget = {
                    id,
                    message:
                        data.message ??
                        'Cuti 2 hari/bulan sudah terpakai. Tetap setujui pengajuan ini?',
                };
                return;
            }

            if (!res.ok) {
                const errMsg = extractError(data, 'Gagal menyetujui pengajuan.');
                if (override) {
                    overrideError = errMsg;
                } else {
                    feedback = errMsg;
                }
                return;
            }

            overrideTarget = null;
            overrideError = null;
            router.reload();
        } catch {
            const errMsg = 'Koneksi bermasalah. Gagal menyetujui pengajuan.';
            if (override) {
                overrideError = errMsg;
            } else {
                feedback = errMsg;
            }
        } finally {
            busy = false;
        }
    }

    async function submitReject() {
        if (!rejectTarget) return;
        if (rejectReason.trim().length < 3) {
            rejectError = 'Alasan penolakan minimal 3 karakter.';
            return;
        }

        busy = true;
        rejectError = null;
        try {
            const res = await fetch(`/admin/leaves/${rejectTarget.id}/reject`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify({ reject_reason: rejectReason.trim() }),
            });

            if (!res.ok) {
                const data = (await res.json().catch(() => ({}))) as {
                    message?: string;
                    errors?: Record<string, string[]>;
                };
                rejectError = extractError(data, 'Gagal menolak pengajuan.');
                return;
            }

            rejectTarget = null;
            rejectError = null;
            rejectReason = '';
            router.reload();
        } catch {
            rejectError = 'Koneksi bermasalah. Gagal menolak pengajuan.';
        } finally {
            busy = false;
        }
    }

    function buildLeaveActions(req: LeaveItem): RowActionItem[] {
        if (
            (req.status === 'APPROVED' || req.status === 'PARTIALLY_CANCELLED') &&
            req.days &&
            req.days.some((d) => d.status === 'APPROVED')
        ) {
            return [
                {
                    label: 'Batalkan Tanggal',
                    icon: CalendarX,
                    variant: 'warning',
                    disabled: busy,
                    onclick: () => openCancelModal(req),
                },
            ];
        }
        return [];
    }

    function openCancelModal(item: LeaveItem) {
        cancelTarget = item;
        cancelError = null;
        cancelDayIds = [];
        cancelReason = '';
        feedback = null;
    }

    async function submitPartialCancel() {
        if (!cancelTarget) return;
        if (cancelDayIds.length === 0) {
            cancelError = 'Pilih minimal 1 tanggal yang ingin dibatalkan.';
            return;
        }
        if (cancelReason.trim().length < 3) {
            cancelError = 'Alasan pembatalan minimal 3 karakter.';
            return;
        }

        busy = true;
        cancelError = null;
        try {
            const res = await fetch(
                `/admin/leaves/${cancelTarget.id}/partial-cancel`,
                {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-XSRF-TOKEN': readXsrfToken(),
                    },
                    body: JSON.stringify({
                        day_ids: cancelDayIds,
                        cancel_reason: cancelReason.trim(),
                    }),
                },
            );

            if (!res.ok) {
                const data = (await res.json().catch(() => ({}))) as {
                    message?: string;
                    errors?: Record<string, string[]>;
                };
                cancelError = extractError(data, 'Gagal membatalkan tanggal cuti.');
                return;
            }

            cancelTarget = null;
            cancelError = null;
            cancelDayIds = [];
            cancelReason = '';
            router.reload();
        } catch {
            cancelError = 'Koneksi bermasalah. Gagal membatalkan tanggal cuti.';
        } finally {
            busy = false;
        }
    }

    async function approveAttendanceRequest(id: number) {
        busy = true;
        feedback = null;
        try {
            const res = await fetch(
                `/admin/attendance-requests/${id}/approve`,
                {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-XSRF-TOKEN': readXsrfToken(),
                    },
                },
            );

            if (!res.ok) {
                const data = (await res.json().catch(() => ({}))) as {
                    message?: string;
                    errors?: Record<string, string[]>;
                };
                feedback = extractError(
                    data,
                    'Gagal menyetujui pengajuan absensi.',
                );
                return;
            }

            router.reload();
        } catch {
            feedback = 'Koneksi bermasalah. Gagal menyetujui pengajuan absensi.';
        } finally {
            busy = false;
        }
    }

    async function submitAttendanceReject() {
        if (!attRejectTarget) return;
        if (attRejectReason.trim().length < 5) {
            attRejectError = 'Alasan penolakan minimal 5 karakter.';
            return;
        }

        busy = true;
        attRejectError = null;
        try {
            const res = await fetch(
                `/admin/attendance-requests/${attRejectTarget.id}/reject`,
                {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-XSRF-TOKEN': readXsrfToken(),
                    },
                    body: JSON.stringify({
                        reject_reason: attRejectReason.trim(),
                    }),
                },
            );

            if (!res.ok) {
                const data = (await res.json().catch(() => ({}))) as {
                    message?: string;
                    errors?: Record<string, string[]>;
                };
                attRejectError = extractError(
                    data,
                    'Gagal menolak pengajuan absensi.',
                );
                return;
            }

            attRejectTarget = null;
            attRejectError = null;
            attRejectReason = '';
            router.reload();
        } catch {
            attRejectError =
                'Koneksi bermasalah. Gagal menolak pengajuan absensi.';
        } finally {
            busy = false;
        }
    }

    async function postGantiHari(
        id: number,
        action: 'approve' | 'reject',
        payload: Record<string, unknown>,
    ): Promise<string | null> {
        try {
            const res = await fetch(`/admin/ganti-hari-requests/${id}/${action}`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify(payload),
            });
            if (res.ok) {
                router.reload();
                return null;
            }
            const data = (await res.json().catch(() => ({}))) as {
                message?: string;
                errors?: Record<string, string[]>;
            };
            return extractError(data, 'Keputusan ganti hari gagal diproses.');
        } catch {
            return 'Koneksi bermasalah. Keputusan ganti hari gagal diproses.';
        }
    }

    async function approveGantiHari(id: number) {
        busy = true;
        feedback = await postGantiHari(id, 'approve', {});
        busy = false;
    }

    async function submitGantiHariReject() {
        if (!ghRejectTarget) return;
        if (ghRejectReason.trim().length < 3) {
            ghRejectError = 'Alasan penolakan minimal 3 karakter.';
            return;
        }
        busy = true;
        ghRejectError = await postGantiHari(ghRejectTarget.id, 'reject', {
            reject_reason: ghRejectReason.trim(),
        });
        if (ghRejectError === null) {
            ghRejectTarget = null;
            ghRejectReason = '';
        }
        busy = false;
    }
</script>

<svelte:window
    onkeydown={(e) => {
        if (e.key === 'Escape' && detailRow) {
            closeDetailModal();
        }
    }}
/>

<AppHead title="Persetujuan Cuti & Izin" />

<div class="space-y-4 p-4 text-foreground lg:p-5">
    <div
        class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-primary p-4 text-white shadow-sm"
    >
        <div>
            <h1
                class="text-lg font-semibold tracking-tight text-white md:text-xl"
            >
                Persetujuan Cuti, Izin &amp; Absensi
            </h1>
            <p class="text-xs text-white/80">
                Verifikasi pengajuan cuti/izin, pembatalan sebagian tanggal, dan pengajuan absensi dalam satu daftar
            </p>
        </div>
    </div>

    {#if feedback}
        <div
            class="rounded-md border border-red-300 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
        >
            {feedback}
        </div>
    {/if}

    <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
        <div
            class="rounded-lg border border-border border-t-2 border-t-primary bg-card p-3 shadow-xs"
        >
            <p class="text-xs text-muted-foreground">Menunggu Persetujuan</p>
            <p
                class="mt-1 font-mono text-xl font-semibold text-amber-800 tabular-nums dark:text-amber-300"
            >
                {summary.pending}
            </p>
        </div>
        <div
            class="rounded-lg border border-border border-t-2 border-t-primary bg-card p-3 shadow-xs"
        >
            <p class="text-xs text-muted-foreground">Disetujui</p>
            <p
                class="mt-1 font-mono text-xl font-semibold text-emerald-700 tabular-nums dark:text-emerald-400"
            >
                {summary.approved}
            </p>
        </div>
        <div
            class="rounded-lg border border-border border-t-2 border-t-primary bg-card p-3 shadow-xs"
        >
            <p class="text-xs text-muted-foreground">Ditolak</p>
            <p
                class="mt-1 font-mono text-xl font-semibold text-red-700 tabular-nums dark:text-red-400"
            >
                {summary.rejected}
            </p>
        </div>
        <div
            class="rounded-lg border border-border border-t-2 border-t-primary bg-card p-3 shadow-xs"
        >
            <p class="flex items-center gap-1 text-xs text-muted-foreground">
                <span>Sebagian Dibatalkan</span>
                <InfoTooltip
                    text="Pengajuan cuti/izin multi-hari yang sudah disetujui, lalu HR membatalkan sebagian tanggalnya. Saldo cuti untuk tanggal yang dibatalkan otomatis dikembalikan."
                    label="Info Sebagian Dibatalkan"
                />
            </p>
            <p
                class="mt-1 font-mono text-xl font-semibold text-blue-700 tabular-nums dark:text-blue-400"
            >
                {summary.partial}
            </p>
        </div>
    </div>

    <div
        class="flex flex-wrap items-center gap-2 rounded-2xl border border-border bg-card p-3"
    >
        <div class="relative min-w-48 flex-1">
            <Search class="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground" />
            <Input
                bind:value={search}
                placeholder="Cari ID atau nama…"
                class="h-8 rounded-lg border-input bg-background pl-8 text-xs text-foreground"
            />
        </div>

        <Input
            type="date"
            bind:value={filterDate}
            aria-label="Filter tanggal kejadian"
            class="h-8 w-36 rounded-lg bg-background text-xs tabular-nums"
        />

        <select
            bind:value={filterKind}
            aria-label="Filter jenis pengajuan"
            class="h-8 rounded-lg border border-input bg-background px-2.5 text-xs text-foreground"
        >
            <option value="">Semua Jenis</option>
            <option value="CUTI">Cuti</option>
            <option value="IZIN">Izin</option>
            <option value="SAKIT">Sakit</option>
            <option value="attendance">Pengajuan Absensi</option>
            <option value="ganti_hari">Ganti Hari</option>
        </select>

        <select
            bind:value={filterStatus}
            aria-label="Filter status pengajuan"
            class="h-8 rounded-lg border border-input bg-background px-2.5 text-xs text-foreground"
        >
            <option value="">Semua Status</option>
            <option value="PENDING">Menunggu</option>
            <option value="APPROVED">Disetujui</option>
            <option value="REJECTED">Ditolak</option>
            <option value="PARTIALLY_CANCELLED">Sebagian dibatalkan</option>
            <option value="CANCELLED">Dibatalkan</option>
        </select>

        <div class="ml-auto flex items-center">
            <Button
                type="button"
                size="sm"
                variant="outline"
                disabled={activeFilterCount === 0}
                class="h-8 cursor-pointer rounded-lg px-2.5 text-xs disabled:cursor-not-allowed disabled:opacity-45"
                onclick={() => {
                    search = '';
                    filterDate = '';
                    filterKind = '';
                    filterStatus = '';
                    manualGroupOpen = {};
                }}
            >
                <RotateCcw class="mr-1 size-3" />
                Reset Filter
            </Button>
        </div>
    </div>

    <div class="space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2 px-1">
            <h2 class="text-sm font-semibold text-foreground">
                Daftar Pengajuan ({filteredRows.length})
            </h2>
            {#if groupedRows.length > 0}
                <button
                    type="button"
                    class="cursor-pointer text-xs font-medium text-primary transition-colors hover:underline dark:text-[#e8b882]"
                    onclick={() => setAllGroupsOpen(!allGroupsOpen)}
                >
                    {allGroupsOpen ? 'Lipat semua' : 'Buka semua'}
                </button>
            {/if}
        </div>

        {#if filteredRows.length === 0}
            <div class="rounded-2xl border border-border bg-card p-6 text-center text-xs text-muted-foreground">
                Tidak ada pengajuan yang sesuai filter.
            </div>
        {:else}
            {#each groupedRows as group, idx (group.date)}
                {@const isOpen = isGroupOpen(group.date, idx, group.pendingCount)}
                <section class="overflow-hidden rounded-2xl border border-border bg-card shadow-xs">
                    <button
                        type="button"
                        aria-expanded={isOpen}
                        onclick={() => toggleGroup(group.date, idx, group.pendingCount)}
                        class="flex w-full cursor-pointer flex-wrap items-center justify-between gap-2 px-4 py-3 text-left transition-colors hover:bg-muted/40"
                    >
                        <span class="flex flex-wrap items-center gap-2">
                            <ChevronDown
                                class="size-4 shrink-0 text-muted-foreground transition-transform duration-150 {isOpen
                                    ? ''
                                    : '-rotate-90'}"
                            />
                            <span class="text-sm font-semibold text-foreground">
                                {group.label}
                            </span>
                            <span
                                class="inline-flex items-center rounded-full border border-border bg-muted px-2 py-0.5 text-[11px] font-medium tabular-nums text-muted-foreground"
                            >
                                {group.rows.length} pengajuan
                            </span>
                            {#if group.pendingCount > 0}
                                <span
                                    class="inline-flex items-center rounded-full border border-amber-300 bg-amber-50 px-2 py-0.5 text-[11px] font-medium tabular-nums text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300"
                                >
                                    {group.pendingCount} menunggu
                                </span>
                            {/if}
                        </span>
                        <span class="text-[11px] font-medium text-muted-foreground">
                            {isOpen ? 'Tutup' : 'Buka'}
                        </span>
                    </button>

                    {#if isOpen}
                        <div class="overflow-x-auto border-t border-border">
                            <table class="w-full text-left">
                                <thead>
                                    <tr
                                        class="h-8 bg-muted text-[11px] tracking-wide text-muted-foreground uppercase"
                                    >
                                        <th class="px-2.5">Karyawan</th>
                                        <th class="px-2.5">Jenis</th>
                                        <th class="px-2.5">Tanggal &amp; Waktu</th>
                                        <th class="px-2.5">Alasan &amp; Bukti</th>
                                        <th class="px-2.5">Status</th>
                                        <th class="px-2.5 text-right">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody
                                    class="divide-y divide-border text-[13px] text-foreground"
                                >
                                    {#each group.rows as row (`${row.kind}-${row.item.id}`)}
                                        {@const isSelf = row.item.user_id === currentUserId}
                        {@const statusHint = getStatusHint(row.item.status)}
                        <tr
                            class="cursor-pointer align-top transition-colors hover:bg-muted/40"
                            onclick={() => openDetailModal(row)}
                        >
                            <td class="px-2.5 py-2 whitespace-nowrap">
                                <span
                                    class="font-mono text-xs tabular-nums text-muted-foreground"
                                >
                                    {row.item.user.nik}
                                </span>
                                <span
                                    class="ml-1 font-medium text-foreground"
                                >
                                    {row.item.user.name}
                                </span>
                                {#if row.item.user.office_location}
                                    <p class="text-[11px] text-muted-foreground">
                                        {row.item.user.office_location.name}
                                    </p>
                                {/if}
                            </td>
                            <td class="px-2.5 py-2">
                                {#if row.kind === 'leave'}
                                    <span class={typeBadgeClass(row.item.type)}>
                                        {typeLabel(row.item.type)}
                                    </span>
                                    {#if row.item.hr_conflict_warning}
                                        <div class="mt-1 inline-flex items-center gap-1 rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[11px] font-medium whitespace-nowrap text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300">
                                            <span>HR &lt; 2 orang</span>
                                            <InfoTooltip
                                                text="HR Admin yang masuk kerja kurang dari 2 orang pada tanggal ini. Pengajuan tetap dapat disetujui, namun pastikan ada HR lain untuk memantau persetujuan."
                                                label="Info peringatan jumlah HR Admin"
                                            />
                                        </div>
                                    {/if}
                                {:else if row.kind === 'attendance'}
                                    <span
                                        class="{badgeBase} border-border bg-muted text-muted-foreground"
                                    >
                                        Absensi · {attendanceTypeLabel(row.item.request_type)}
                                    </span>
                                {:else}
                                    <span
                                        class="{badgeBase} border-border bg-muted text-muted-foreground"
                                    >
                                        Ganti Hari
                                    </span>
                                {/if}
                            </td>
                            <td
                                class="px-2.5 py-2 font-mono text-xs whitespace-nowrap tabular-nums"
                            >
                                {#if row.kind === 'leave'}
                                    <div>
                                        {formatDate(row.item.start_date)} s/d
                                        {formatDate(row.item.end_date)}
                                    </div>
                                    <div class="text-[11px] text-muted-foreground">
                                        {row.item.total_days} hari kerja
                                    </div>
                                    {#if row.item.backdate_label}
                                        <div class="mt-1 flex flex-wrap items-center gap-1">
                                            <span
                                                class="{badgeBase} border-amber-300 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300"
                                            >
                                                {row.item.backdate_label}
                                            </span>
                                            {#if row.item.backdate_day_status}
                                                <span
                                                    class="{badgeBase} border-rose-300 bg-rose-50 text-rose-700 dark:border-rose-800/60 dark:bg-rose-950/50 dark:text-rose-300"
                                                >
                                                    Hari itu: {row.item.backdate_day_status}
                                                </span>
                                            {/if}
                                        </div>
                                    {/if}
                                    {#if row.item.rejected_attendance_warning}
                                        <p
                                            class="mt-1 max-w-56 rounded bg-rose-50 px-1.5 py-1 text-[11px] leading-snug text-rose-800 dark:bg-rose-950/50 dark:text-rose-300"
                                        >
                                            Ada absen/kunjungan ditolak pada tanggal ini
                                        </p>
                                    {/if}
                                    {#if row.item.monthly_limit_warning}
                                        <p
                                            class="mt-1 max-w-56 rounded bg-amber-50 px-1.5 py-1 text-[11px] leading-snug text-amber-800 dark:bg-amber-950/50 dark:text-amber-300"
                                        >
                                            Cuti &gt; 2 hari/bulan
                                        </p>
                                    {/if}
                                {:else if row.kind === 'ganti_hari'}
                                    <div>Libur pengganti: {formatDate(row.item.target_date)}</div>
                                    <div class="text-[11px] text-muted-foreground">
                                        Masuk di hari libur: {formatDate(row.item.source_date)}
                                    </div>
                                {:else}
                                    <div>
                                        {formatDate(row.item.work_date)}
                                    </div>
                                    {#if row.item.clock_in_time}
                                        <div class="text-[11px] text-muted-foreground">
                                            Masuk: {row.item.clock_in_time}
                                        </div>
                                    {/if}
                                    {#if row.item.clock_out_time}
                                        <div class="text-[11px] text-muted-foreground">
                                            Pulang: {row.item.clock_out_time}
                                        </div>
                                    {/if}
                                {/if}
                            </td>
                            <td class="max-w-xs px-2.5 py-2 text-xs">
                                <p class="text-foreground">{row.item.reason}</p>
                                {#if row.item.reject_reason}
                                    <p
                                        class="mt-1 rounded bg-red-50 px-1.5 py-1 text-[11px] text-red-700 dark:bg-red-950/50 dark:text-red-300"
                                    >
                                        Ditolak: {row.item.reject_reason}
                                    </p>
                                {/if}
                                {#if attachmentLinksOf(row.item).length > 0}
                                    <div class="mt-1 flex flex-wrap gap-2">
                                        {#each attachmentLinksOf(row.item) as url, idx (url)}
                                            <a
                                                href={url}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                onclick={(e) => e.stopPropagation()}
                                                class="inline-flex items-center gap-1 text-[11px] font-medium text-primary hover:underline dark:text-[#e8b882]"
                                            >
                                                <FileText class="size-3" />
                                                {attachmentLinksOf(row.item).length > 1
                                                    ? `Lampiran ${idx + 1}`
                                                    : 'Lihat Lampiran'}
                                            </a>
                                        {/each}
                                    </div>
                                {/if}
                            </td>
                            <td class="px-2.5 py-2">
                                <span
                                    class={statusBadgeClass(row.item.status)}
                                >
                                    <span>{statusLabel(row.item.status)}</span>
                                    {#if statusHint}
                                        <InfoTooltip
                                            text={statusHint}
                                            label="Info {statusLabel(row.item.status)}"
                                        />
                                    {/if}
                                </span>
                                {#if row.item.reviewer}
                                    <p
                                        class="mt-1 text-[11px] text-muted-foreground"
                                    >
                                        Oleh: {row.item.reviewer.name}
                                    </p>
                                {/if}
                            </td>
                            <td
                                class="px-2.5 py-2 text-right whitespace-nowrap"
                                onclick={(e) => e.stopPropagation()}
                            >
                                {#if isSelf}
                                    <span
                                        class="text-[11px] text-muted-foreground"
                                    >
                                        Akun sendiri
                                    </span>
                                {:else if row.item.status === 'PENDING'}
                                    <div class="inline-flex items-center justify-end gap-1.5">
                                        <Button
                                            type="button"
                                            size="sm"
                                            disabled={busy}
                                            class="h-7 cursor-pointer bg-emerald-700 px-2.5 text-xs text-white hover:bg-emerald-800"
                                            onclick={() => void approveFromRow(row)}
                                        >
                                            <Check class="mr-1 size-3.5" />
                                            Setujui
                                        </Button>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            disabled={busy}
                                            class="h-7 cursor-pointer border-red-300 px-2.5 text-xs text-red-700 hover:bg-red-50 dark:border-red-800/60 dark:text-red-300 dark:hover:bg-red-950/50"
                                            onclick={() => startRejectFromRow(row)}
                                        >
                                            <X class="mr-1 size-3.5" />
                                            Tolak
                                        </Button>
                                    </div>
                                {:else if row.kind === 'leave'}
                                    {@const actions = buildLeaveActions(row.item)}
                                    {#if actions.length > 0}
                                        <RowActionMenu items={actions} />
                                    {:else}
                                        <span class="text-xs text-muted-foreground">—</span>
                                    {/if}
                                {:else}
                                    <span class="text-xs text-muted-foreground">—</span>
                                {/if}
                            </td>
                                    </tr>
                                    {/each}
                                </tbody>
                            </table>
                        </div>
                    {/if}
                </section>
            {/each}
        {/if}
    </div>
</div>

<!-- Modal Detail Pengajuan -->
{#if detailRow}
    {@const activeDetail = detailRow}
    {@const detailIsSelf = activeDetail.item.user_id === currentUserId}
    {@const detailAttachments = attachmentLinksOf(activeDetail.item)}
    {@const submittedDisplay =
        formatJakartaDateTime(activeDetail.item.created_at) ??
        (activeDetail.item.submitted_date
            ? formatGroupDateLabel(activeDetail.item.submitted_date.slice(0, 10))
            : '—')}
    {@const reviewedDisplay = formatJakartaDateTime(activeDetail.item.reviewed_at)}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
        aria-labelledby="leave-detail-modal-title"
    >
        <div
            class="flex max-h-[90vh] w-full max-w-xl flex-col overflow-hidden rounded-2xl border border-border bg-card shadow-xl"
        >
            <div
                class="flex items-start justify-between gap-3 border-b border-border px-5 py-3.5"
            >
                <div class="min-w-0 space-y-1.5">
                    <h3
                        id="leave-detail-modal-title"
                        class="text-sm font-semibold text-foreground"
                    >
                        Detail Pengajuan
                    </h3>
                    <div class="flex flex-wrap items-center gap-1.5">
                        {#if activeDetail.kind === 'leave'}
                            <span class={typeBadgeClass(activeDetail.item.type)}>
                                {typeLabel(activeDetail.item.type)}
                            </span>
                        {:else if activeDetail.kind === 'attendance'}
                            <span
                                class="{badgeBase} border-border bg-muted text-muted-foreground"
                            >
                                Absensi · {attendanceTypeLabel(activeDetail.item.request_type)}
                            </span>
                        {:else}
                            <span
                                class="{badgeBase} border-border bg-muted text-muted-foreground"
                            >
                                Ganti Hari
                            </span>
                        {/if}
                        <span class={statusBadgeClass(activeDetail.item.status)}>
                            {statusLabel(activeDetail.item.status)}
                        </span>
                    </div>
                </div>
                <button
                    type="button"
                    class="cursor-pointer rounded-md p-1 text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                    aria-label="Tutup detail pengajuan"
                    onclick={closeDetailModal}
                >
                    <X class="size-4" />
                </button>
            </div>

            <div class="space-y-4 overflow-y-auto px-5 py-4 text-xs">
                <!-- Info Pemohon -->
                <div class="rounded-xl border border-border bg-muted/30 p-3">
                    <p
                        class="mb-2 text-[11px] font-semibold tracking-wide text-muted-foreground uppercase"
                    >
                        Info Pemohon
                    </p>
                    <dl class="grid grid-cols-1 gap-x-4 gap-y-2 sm:grid-cols-2">
                        <div>
                            <dt class="text-[11px] text-muted-foreground">Nama</dt>
                            <dd class="font-medium text-foreground">
                                {activeDetail.item.user.name}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-[11px] text-muted-foreground">ID</dt>
                            <dd class="font-mono text-foreground tabular-nums">
                                {activeDetail.item.user.nik}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-[11px] text-muted-foreground">Cabang</dt>
                            <dd class="text-foreground">
                                {activeDetail.item.user.office_location?.name ?? '—'}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-[11px] text-muted-foreground">
                                Tanggal &amp; Jam Pengajuan
                            </dt>
                            <dd class="font-mono text-foreground tabular-nums">
                                {submittedDisplay}
                            </dd>
                        </div>
                    </dl>
                </div>

                <!-- Rincian Pengajuan -->
                <div class="rounded-xl border border-border bg-card p-3">
                    <p
                        class="mb-2 text-[11px] font-semibold tracking-wide text-muted-foreground uppercase"
                    >
                        Rincian Pengajuan
                    </p>

                    {#if activeDetail.kind === 'leave'}
                        <dl class="grid grid-cols-1 gap-x-4 gap-y-2 sm:grid-cols-2">
                            <div>
                                <dt class="text-[11px] text-muted-foreground">
                                    Rentang Tanggal
                                </dt>
                                <dd class="font-mono font-medium text-foreground tabular-nums">
                                    {formatDate(activeDetail.item.start_date)} s/d
                                    {formatDate(activeDetail.item.end_date)}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-[11px] text-muted-foreground">
                                    Total Hari Kerja Efektif
                                </dt>
                                <dd class="font-mono font-medium text-foreground tabular-nums">
                                    {activeDetail.item.total_days} hari kerja
                                </dd>
                            </div>
                        </dl>

                        {#if activeDetail.item.backdate_label || activeDetail.item.rejected_attendance_warning || activeDetail.item.monthly_limit_warning || activeDetail.item.hr_conflict_warning}
                            <div class="mt-3 space-y-1.5">
                                {#if activeDetail.item.backdate_label}
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <span
                                            class="{badgeBase} border-amber-300 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300"
                                        >
                                            {activeDetail.item.backdate_label}
                                        </span>
                                        {#if activeDetail.item.backdate_day_status}
                                            <span
                                                class="{badgeBase} border-rose-300 bg-rose-50 text-rose-700 dark:border-rose-800/60 dark:bg-rose-950/50 dark:text-rose-300"
                                            >
                                                Hari itu: {activeDetail.item.backdate_day_status}
                                            </span>
                                        {/if}
                                    </div>
                                {/if}
                                {#if activeDetail.item.rejected_attendance_warning}
                                    <p
                                        class="rounded-lg border border-rose-200 bg-rose-50 px-2.5 py-1.5 text-[11px] text-rose-800 dark:border-rose-800/60 dark:bg-rose-950/50 dark:text-rose-300"
                                    >
                                        Ada absen/kunjungan ditolak pada tanggal ini
                                        {#if activeDetail.item.rejected_attendance_dates && activeDetail.item.rejected_attendance_dates.length > 0}
                                            ({activeDetail.item.rejected_attendance_dates.join(', ')})
                                        {/if}
                                    </p>
                                {/if}
                                {#if activeDetail.item.monthly_limit_warning}
                                    <p
                                        class="rounded-lg border border-amber-200 bg-amber-50 px-2.5 py-1.5 text-[11px] text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300"
                                    >
                                        Peringatan: Cuti &gt; 2 hari/bulan
                                    </p>
                                {/if}
                                {#if activeDetail.item.hr_conflict_warning}
                                    <p
                                        class="rounded-lg border border-amber-200 bg-amber-50 px-2.5 py-1.5 text-[11px] text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300"
                                    >
                                        Peringatan: HR Admin yang masuk kerja &lt; 2 orang pada tanggal ini
                                    </p>
                                {/if}
                            </div>
                        {/if}

                        {#if activeDetail.item.days && activeDetail.item.days.length > 0}
                            <div class="mt-3">
                                <p class="mb-1.5 text-[11px] font-medium text-muted-foreground">
                                    Rincian Per Tanggal ({activeDetail.item.days.length})
                                </p>
                                <div class="max-h-44 space-y-1.5 overflow-y-auto">
                                    {#each activeDetail.item.days as day (day.id)}
                                        <div
                                            class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-border bg-muted/25 px-2.5 py-1.5"
                                        >
                                            <div class="flex flex-wrap items-center gap-2">
                                                <span class="font-mono font-medium text-foreground tabular-nums">
                                                    {formatDate(day.leave_date)}
                                                </span>
                                                <span class="font-mono text-[11px] text-muted-foreground tabular-nums">
                                                    {day.day_value} hari
                                                </span>
                                            </div>
                                            <span class={statusBadgeClass(day.status)}>
                                                {statusLabel(day.status)}
                                            </span>
                                            {#if day.cancel_reason}
                                                <p class="w-full text-[11px] text-muted-foreground">
                                                    Alasan batal: {day.cancel_reason}
                                                </p>
                                            {/if}
                                        </div>
                                    {/each}
                                </div>
                            </div>
                        {/if}
                    {:else if activeDetail.kind === 'attendance'}
                        <dl class="grid grid-cols-1 gap-x-4 gap-y-2 sm:grid-cols-2">
                            <div>
                                <dt class="text-[11px] text-muted-foreground">
                                    Tipe Pengajuan
                                </dt>
                                <dd class="font-medium text-foreground">
                                    {attendanceTypeLabel(activeDetail.item.request_type)}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-[11px] text-muted-foreground">
                                    Tanggal Kerja
                                </dt>
                                <dd class="font-mono font-medium text-foreground tabular-nums">
                                    {formatDate(activeDetail.item.work_date)}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-[11px] text-muted-foreground">
                                    Jam Masuk
                                </dt>
                                <dd class="font-mono text-foreground tabular-nums">
                                    {activeDetail.item.clock_in_time ?? '—'}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-[11px] text-muted-foreground">
                                    Jam Pulang
                                </dt>
                                <dd class="font-mono text-foreground tabular-nums">
                                    {activeDetail.item.clock_out_time ?? '—'}
                                </dd>
                            </div>
                        </dl>
                    {:else}
                        <dl class="grid grid-cols-1 gap-x-4 gap-y-2 sm:grid-cols-2">
                            <div>
                                <dt class="text-[11px] text-muted-foreground">
                                    Tanggal Libur Pengganti
                                </dt>
                                <dd class="font-mono font-medium text-foreground tabular-nums">
                                    {formatDate(activeDetail.item.target_date)}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-[11px] text-muted-foreground">
                                    Tanggal Masuk Hari Libur Asal
                                </dt>
                                <dd class="font-mono font-medium text-foreground tabular-nums">
                                    {formatDate(activeDetail.item.source_date)}
                                </dd>
                            </div>
                        </dl>
                    {/if}
                </div>

                <!-- Alasan & Lampiran -->
                <div class="rounded-xl border border-border bg-card p-3">
                    <p
                        class="mb-1.5 text-[11px] font-semibold tracking-wide text-muted-foreground uppercase"
                    >
                        Alasan &amp; Lampiran
                    </p>
                    <p class="leading-relaxed whitespace-pre-wrap break-words text-foreground">
                        {activeDetail.item.reason || '—'}
                    </p>
                    {#if detailAttachments.length > 0}
                        <div class="mt-2.5 flex flex-wrap gap-2 border-t border-border pt-2.5">
                            {#each detailAttachments as url, idx (url)}
                                <a
                                    href={url}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="inline-flex items-center gap-1.5 rounded-lg border border-border bg-muted/40 px-2.5 py-1 text-[11px] font-medium text-primary transition-colors hover:bg-muted hover:underline dark:text-[#e8b882]"
                                >
                                    <FileText class="size-3.5 shrink-0" />
                                    {detailAttachments.length > 1
                                        ? `Lampiran ${idx + 1}`
                                        : 'Lihat Lampiran'}
                                </a>
                            {/each}
                        </div>
                    {/if}
                </div>

                <!-- Info Verifikasi -->
                {#if activeDetail.item.reviewer || reviewedDisplay || activeDetail.item.reject_reason}
                    <div class="rounded-xl border border-border bg-muted/30 p-3">
                        <p
                            class="mb-2 text-[11px] font-semibold tracking-wide text-muted-foreground uppercase"
                        >
                            Info Verifikasi
                        </p>
                        <dl class="grid grid-cols-1 gap-x-4 gap-y-2 sm:grid-cols-2">
                            <div>
                                <dt class="text-[11px] text-muted-foreground">
                                    Ditinjau Oleh
                                </dt>
                                <dd class="font-medium text-foreground">
                                    {activeDetail.item.reviewer?.name ?? '—'}
                                </dd>
                            </div>
                            {#if reviewedDisplay}
                                <div>
                                    <dt class="text-[11px] text-muted-foreground">
                                        Waktu Verifikasi
                                    </dt>
                                    <dd class="font-mono text-foreground tabular-nums">
                                        {reviewedDisplay}
                                    </dd>
                                </div>
                            {/if}
                        </dl>
                        {#if activeDetail.item.reject_reason}
                            <div
                                class="mt-2.5 rounded-lg border border-red-200 bg-red-50 px-2.5 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                            >
                                <span class="font-semibold">Alasan Ditolak:</span>
                                <p class="mt-0.5 whitespace-pre-wrap break-words">
                                    {activeDetail.item.reject_reason}
                                </p>
                            </div>
                        {/if}
                    </div>
                {/if}
            </div>

            <div
                class="flex flex-wrap items-center justify-end gap-2 border-t border-border bg-muted/20 px-5 py-3"
            >
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    class="h-8 cursor-pointer px-3 text-xs"
                    onclick={closeDetailModal}
                >
                    Tutup
                </Button>
                {#if !detailIsSelf && activeDetail.item.status === 'PENDING'}
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        disabled={busy}
                        class="h-8 cursor-pointer border-red-300 px-3 text-xs text-red-700 hover:bg-red-50 dark:border-red-800/60 dark:text-red-300 dark:hover:bg-red-950/50"
                        onclick={() => {
                            const row = activeDetail;
                            closeDetailModal();
                            startRejectFromRow(row);
                        }}
                    >
                        <X class="mr-1 size-3.5" />
                        Tolak
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        disabled={busy}
                        class="h-8 cursor-pointer bg-emerald-700 px-3 text-xs text-white hover:bg-emerald-800"
                        onclick={async () => {
                            const row = activeDetail;
                            closeDetailModal();
                            await approveFromRow(row);
                        }}
                    >
                        <Check class="mr-1 size-3.5" />
                        Setujui
                    </Button>
                {/if}
            </div>
        </div>
    </div>
{/if}

<!-- Dialog Tolak Ganti Hari -->
{#if ghRejectTarget}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
    >
        <div class="w-full max-w-md rounded-lg border border-border bg-card p-4 shadow-lg">
            <h3 class="text-sm font-semibold text-foreground">
                Tolak Ganti Hari {ghRejectTarget.user.name}
            </h3>
            <label class="mt-3 block text-xs font-medium text-foreground">
                Alasan Penolakan
                <textarea
                    bind:value={ghRejectReason}
                    rows="3"
                    class="mt-1 w-full rounded-md border border-input bg-background p-2 text-xs text-foreground"
                    placeholder="Tulis alasan penolakan (min. 3 karakter)..."
                ></textarea>
            </label>
            {#if ghRejectError}
                <div
                    role="alert"
                    class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {ghRejectError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    class="h-8 cursor-pointer px-3 text-xs"
                    onclick={() => {
                        ghRejectTarget = null;
                        ghRejectError = null;
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy}
                    class="h-8 cursor-pointer bg-red-700 px-3 text-xs text-white hover:bg-red-800"
                    onclick={submitGantiHariReject}
                >
                    Tolak Pengajuan
                </Button>
            </div>
        </div>
    </div>
{/if}

<!-- Dialog Override Batas Cuti 2 Hari/Bulan -->
{#if overrideTarget}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
    >
        <div
            class="w-full max-w-md rounded-lg border border-border bg-card p-4 shadow-lg"
        >
            <h3 class="text-sm font-semibold text-foreground">
                Konfirmasi Persetujuan Lewat Batas Cuti
            </h3>
            <p class="mt-2 text-xs text-muted-foreground">{overrideTarget.message}</p>
            {#if overrideError}
                <div
                    role="alert"
                    class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {overrideError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    class="h-8 cursor-pointer px-3 text-xs"
                    onclick={() => {
                        overrideTarget = null;
                        overrideError = null;
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy}
                    class="h-8 cursor-pointer bg-primary px-3 text-xs text-primary-foreground hover:bg-[#4E2E17]"
                    onclick={() =>
                        overrideTarget && approve(overrideTarget.id, true)}
                >
                    Lanjutkan
                </Button>
            </div>
        </div>
    </div>
{/if}

<!-- Dialog Reject Pengajuan -->
{#if rejectTarget}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
    >
        <div
            class="w-full max-w-md rounded-lg border border-border bg-card p-4 shadow-lg"
        >
            <div
                class="flex items-center justify-between border-b border-border pb-2"
            >
                <h3 class="text-sm font-semibold text-foreground">
                    Tolak Pengajuan {rejectTarget.user.name}
                </h3>
                <button
                    type="button"
                    class="cursor-pointer"
                    aria-label="Tutup"
                    onclick={() => {
                        rejectTarget = null;
                        rejectError = null;
                    }}
                >
                    <X class="size-4 text-muted-foreground" />
                </button>
            </div>
            <label class="mt-3 block text-xs font-medium text-foreground">
                Alasan Penolakan
                <textarea
                    bind:value={rejectReason}
                    rows="3"
                    class="mt-1 w-full rounded-md border border-input bg-background p-2 text-xs text-foreground"
                    placeholder="Tulis alasan penolakan (min. 3 karakter)..."
                ></textarea>
            </label>
            {#if rejectError}
                <div
                    role="alert"
                    class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {rejectError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    class="h-8 cursor-pointer px-3 text-xs"
                    onclick={() => {
                        rejectTarget = null;
                        rejectError = null;
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy}
                    class="h-8 cursor-pointer bg-red-700 px-3 text-xs text-white hover:bg-red-800"
                    onclick={submitReject}
                >
                    Tolak Pengajuan
                </Button>
            </div>
        </div>
    </div>
{/if}

<!-- Dialog Pembatalan Parsial HR -->
{#if cancelTarget}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
    >
        <div
            class="w-full max-w-md rounded-lg border border-border bg-card p-4 shadow-lg"
        >
            <div
                class="flex items-center justify-between border-b border-border pb-2"
            >
                <h3 class="text-sm font-semibold text-foreground">
                    Batalkan Sebagian Tanggal: {cancelTarget.user.name}
                </h3>
                <button
                    type="button"
                    class="cursor-pointer"
                    aria-label="Tutup"
                    onclick={() => {
                        cancelTarget = null;
                        cancelError = null;
                    }}
                >
                    <X class="size-4 text-muted-foreground" />
                </button>
            </div>
            <div class="mt-3 max-h-48 space-y-1.5 overflow-y-auto">
                <p class="text-xs font-medium text-foreground">
                    Pilih tanggal yang ingin dibatalkan:
                </p>
                {#each (cancelTarget.days ?? []).filter((d) => d.status === 'APPROVED') as day (day.id)}
                    {@const isPastDay =
                        Boolean(resolvedTodayDate) &&
                        day.leave_date.slice(0, 10) < resolvedTodayDate}
                    <label
                        class="flex items-center justify-between rounded border border-border px-2.5 py-1.5 text-xs {isPastDay
                            ? 'cursor-not-allowed bg-muted/50 text-muted-foreground opacity-60'
                            : 'cursor-pointer hover:bg-muted/50'}"
                    >
                        <span class="flex items-center gap-2 font-mono tabular-nums">
                            <input
                                type="checkbox"
                                disabled={isPastDay}
                                checked={cancelDayIds.includes(day.id)}
                                onchange={(e) => {
                                    if (isPastDay) return;
                                    const checked = (
                                        e.currentTarget as HTMLInputElement
                                    ).checked;
                                    cancelDayIds = checked
                                        ? [...cancelDayIds, day.id]
                                        : cancelDayIds.filter(
                                              (id) => id !== day.id,
                                          );
                                }}
                            />
                            {formatDate(day.leave_date)}
                            {#if isPastDay}
                                <span class="font-sans text-[10px] text-muted-foreground">
                                    (sudah lewat)
                                </span>
                            {/if}
                        </span>
                        <span class="font-mono tabular-nums text-muted-foreground">
                            {day.day_value} hari
                        </span>
                    </label>
                {/each}
            </div>
            <label class="mt-3 block text-xs font-medium text-foreground">
                Alasan Pembatalan
                <textarea
                    bind:value={cancelReason}
                    rows="2"
                    class="mt-1 w-full rounded-md border border-input bg-background p-2 text-xs text-foreground"
                    placeholder="Tulis alasan pembatalan..."
                ></textarea>
            </label>
            {#if cancelError}
                <div
                    role="alert"
                    class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {cancelError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    class="h-8 cursor-pointer px-3 text-xs"
                    onclick={() => {
                        cancelTarget = null;
                        cancelError = null;
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy}
                    class="h-8 cursor-pointer bg-primary px-3 text-xs text-primary-foreground hover:bg-[#4E2E17]"
                    onclick={submitPartialCancel}
                >
                    Batalkan Tanggal Terpilih
                </Button>
            </div>
        </div>
    </div>
{/if}

<!-- Dialog Reject Pengajuan Absensi -->
{#if attRejectTarget}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
    >
        <div
            class="w-full max-w-md rounded-lg border border-border bg-card p-4 shadow-lg"
        >
            <div
                class="flex items-center justify-between border-b border-border pb-2"
            >
                <h3 class="text-sm font-semibold text-foreground">
                    Tolak Pengajuan Absensi {attRejectTarget.user.name}
                </h3>
                <button
                    type="button"
                    class="cursor-pointer"
                    aria-label="Tutup"
                    onclick={() => {
                        attRejectTarget = null;
                        attRejectError = null;
                    }}
                >
                    <X class="size-4 text-muted-foreground" />
                </button>
            </div>
            <label class="mt-3 block text-xs font-medium text-foreground">
                Alasan Penolakan
                <textarea
                    bind:value={attRejectReason}
                    rows="3"
                    class="mt-1 w-full rounded-md border border-input bg-background p-2 text-xs text-foreground"
                    placeholder="Tulis alasan penolakan (min. 5 karakter)..."
                ></textarea>
            </label>
            {#if attRejectError}
                <div
                    role="alert"
                    class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {attRejectError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    class="h-8 cursor-pointer px-3 text-xs"
                    onclick={() => {
                        attRejectTarget = null;
                        attRejectError = null;
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy}
                    class="h-8 cursor-pointer bg-red-700 px-3 text-xs text-white hover:bg-red-800"
                    onclick={submitAttendanceReject}
                >
                    Tolak Pengajuan
                </Button>
            </div>
        </div>
    </div>
{/if}
