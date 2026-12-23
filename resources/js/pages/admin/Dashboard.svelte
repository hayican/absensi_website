<script module lang="ts">
    export const layout = {
        breadcrumbs: [
            {
                title: 'Dashboard Rekap',
                href: '/admin/dashboard',
            },
        ],
    };
</script>

<script lang="ts">
    import { Link, page, router } from '@inertiajs/svelte';
    import { onDestroy } from 'svelte';
    import AlertTriangle from '@lucide/svelte/icons/alert-triangle';
    import Calendar from '@lucide/svelte/icons/calendar';
    import FileCheck from '@lucide/svelte/icons/file-check';
    import MapPin from '@lucide/svelte/icons/map-pin';
    import RefreshCw from '@lucide/svelte/icons/refresh-cw';
    import RotateCcw from '@lucide/svelte/icons/rotate-ccw';
    import Search from '@lucide/svelte/icons/search';
    import AttendanceDetailModal, {
        fetchRecapDetail,
        flagBadgeClass,
        flagLabel,
        phaseLabel,
        verificationLabel,
        type AttendanceDetailItem,
    } from '@/components/admin/AttendanceDetailModal.svelte';
    import AppHead from '@/components/AppHead.svelte';
    import InfoTooltip from '@/components/InfoTooltip.svelte';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import { readXsrfToken, requestFreshGps, type FreshGpsResult } from '@/lib/gpsClient';
    import { getStatusHint } from '@/lib/statusHints';

    type QueueItem = {
        kind: 'attendance';
        id: number;
        phase: 'clock_in' | 'clock_out';
        user_id: number;
        nik: string;
        name: string;
        date: string;
        location_name: string;
        target_lat: number;
        target_lng: number;
        radius_m: number;
        user_lat: number | null;
        user_lng: number | null;
        accuracy_m: number | null;
        flags: string[];
        notes: string | null;
        photo_url: string | null;
        reference_photo_url: string | null;
        bulk_eligible: boolean;
        review_locked: boolean;
        visit_status?: 'IN_PROGRESS' | 'COMPLETED' | 'AUTO_CLOSED' | 'CANCELLED';
        default_out_time?: string | null;
        is_collective_leave_date?: boolean;
        shared_device_peers?: { nik: string; name: string; time: string | null }[];
    };

    type RecapRow = {
        user_id: number;
        nik: string;
        name: string;
        role: string;
        branch: string;
        shift: string;
        clock_in: string | null;
        clock_out: string | null;
        late_minutes: number;
        visit_count: number;
        attendance_status: string;
        verification_status: string;
        flags: string[];
        source: string;
        rejected_log_id: number | null;
        rejected_phase: 'clock_in' | 'clock_out' | null;
    };

    type ActiveHoliday = {
        id: number;
        holiday_type: 'NATIONAL' | 'LOCAL' | 'COLLECTIVE_LEAVE';
        description: string;
        location_name: string;
    };

    type SalesVisitRow = {
        id: number;
        user_id?: number;
        nik: string;
        name: string;
        outlet_name: string;
        outlet_code: string;
        activity_category: string;
        visit_in: string | null;
        visit_out: string | null;
        duration_minutes: number | null;
        visit_status: string;
        verification_status: string;
        anomaly_flags: string[];
        notes: string | null;
        is_within_radius?: boolean;
        radius_label?: string;
    };

    type AffectedGantiHariItem = {
        id: number;
        user_id: number;
        user_name: string;
        user_nik: string;
        office_name: string;
        work_date: string;
        compensation_source_date: string;
        effective_deadline: string;
        reschedule_deadline: string | null;
        can_extend_deadline: boolean;
        holiday_name: string | null;
        is_self: boolean;
    };

    type DashboardProps = {
        selectedDate: string;
        todayDate: string;
        showSingleHrBanner: boolean;
        activeHolidays: ActiveHoliday[];
        dailyRecap: RecapRow[];
        salesVisits: SalesVisitRow[];
        pendingQueue: QueueItem[];
        queuePage: number;
        queueHasMore: boolean;
        affectedGantiHari?: AffectedGantiHariItem[];
    };

    let {
        selectedDate,
        todayDate,
        showSingleHrBanner,
        activeHolidays,
        dailyRecap,
        salesVisits,
        pendingQueue,
        queuePage,
        queueHasMore,
        affectedGantiHari = [],
    }: DashboardProps = $props();

    const currentUserId = $derived(page.props.auth.user?.id ?? 0);

    let filterDate = $derived(selectedDate);
    let recapSearch = $state('');
    let filterBranch = $state('');
    let filterRole = $state('');
    let filterStatus = $state('');
    let filterFlag = $state('');
    let filterSource = $state('');

    let activeReview = $state<QueueItem | null>(null);
    let reviewError = $state<string | null>(null);
    let rejectReason = $state('');
    let manualOutTime = $state('');
    let selectedKeys = $state<string[]>([]);

    let correctTarget = $state<RecapRow | null>(null);
    let correctError = $state<string | null>(null);
    let correctReason = $state('');
    let correctClockIn = $state('');
    let correctClockOut = $state('');
    let correctVisitTarget = $state<SalesVisitRow | null>(null);
    let correctVisitError = $state<string | null>(null);
    let correctVisitReason = $state('');
    let bulkApproveConfirm = $state(false);
    let gpsState = $state<FreshGpsResult | null>(null);
    let gpsLoading = $state(false);
    let feedback = $state<string | null>(null);
    let feedbackSuccess = $state<string | null>(null);
    let busy = $state(false);
    let affectedBusyKey = $state<string | null>(null);
    let confirmCancelGantiHariId = $state<number | null>(null);

    async function cancelAffectedGantiHari(item: AffectedGantiHariItem) {
        if (item.is_self) return;
        const key = `cancel:${item.id}`;
        affectedBusyKey = key;
        feedback = null;
        feedbackSuccess = null;

        try {
            const res = await fetch(
                `/admin/users/${item.user_id}/schedule-override/cancel`,
                {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-XSRF-TOKEN': readXsrfToken(),
                    },
                    body: JSON.stringify({ work_date: item.work_date }),
                },
            );
            const data = (await res.json().catch(() => ({}))) as {
                message?: string;
                errors?: Record<string, string[]>;
            };
            if (!res.ok) {
                const firstErr = data.errors
                    ? Object.values(data.errors).flat()[0]
                    : undefined;
                feedback =
                    firstErr ||
                    data.message ||
                    'Gagal membatalkan ganti hari terdampak.';
                return;
            }
            confirmCancelGantiHariId = null;
            feedbackSuccess =
                data.message ||
                `Ganti hari ${item.user_name} (${item.user_nik}) tanggal ${item.work_date} berhasil dibatalkan.`;
            router.reload();
        } catch {
            feedback = 'Koneksi bermasalah. Gagal membatalkan ganti hari.';
        } finally {
            affectedBusyKey = null;
        }
    }

    async function extendAffectedGantiHariDeadline(item: AffectedGantiHariItem) {
        if (item.is_self || !item.can_extend_deadline) return;
        const key = `extend:${item.id}`;
        affectedBusyKey = key;
        feedback = null;
        feedbackSuccess = null;

        try {
            const res = await fetch(
                `/admin/users/${item.user_id}/schedule-override/extend-deadline`,
                {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-XSRF-TOKEN': readXsrfToken(),
                    },
                    body: JSON.stringify({ work_date: item.work_date }),
                },
            );
            const data = (await res.json().catch(() => ({}))) as {
                message?: string;
                errors?: Record<string, string[]>;
            };
            if (!res.ok) {
                const firstErr = data.errors
                    ? Object.values(data.errors).flat()[0]
                    : undefined;
                feedback =
                    firstErr ||
                    data.message ||
                    'Gagal memperpanjang batas jadwal ulang ganti hari.';
                return;
            }
            feedbackSuccess =
                data.message ||
                `Batas jadwal ulang ganti hari ${item.user_name} (${item.user_nik}) berhasil diperpanjang ke tanggal 25 bulan depan.`;
            router.reload();
        } catch {
            feedback =
                'Koneksi bermasalah. Gagal memperpanjang batas jadwal ulang.';
        } finally {
            affectedBusyKey = null;
        }
    }

    let consentModalOpen = $state(false);
    let consentScope = $state<'all' | 'user'>('all');
    let consentUserId = $state<number | ''>('');
    let consentBusy = $state(false);
    let consentError = $state<string | null>(null);

    const consentEligibleEmployees = $derived(
        dailyRecap.filter((row) => row.user_id !== currentUserId),
    );

    function openConsentModal() {
        consentScope = 'all';
        consentUserId = '';
        consentError = null;
        consentModalOpen = true;
    }

    async function submitConsentRequest() {
        if (consentScope === 'user' && !consentUserId) {
            consentError = 'Pilih karyawan terlebih dahulu.';
            return;
        }
        consentBusy = true;
        consentError = null;
        feedback = null;
        feedbackSuccess = null;

        try {
            const payload =
                consentScope === 'user'
                    ? { scope: 'user', user_id: Number(consentUserId) }
                    : { scope: 'all' };
            const res = await fetch('/admin/consent/request', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify(payload),
            });
            const data = (await res.json().catch(() => ({}))) as {
                message?: string;
                errors?: Record<string, string[]>;
            };
            if (!res.ok) {
                const firstErr = data.errors
                    ? Object.values(data.errors).flat()[0]
                    : undefined;
                const msg =
                    firstErr ||
                    data.message ||
                    'Gagal mengirim permintaan perizinan.';
                consentError = msg;
                feedback = msg;
                return;
            }
            consentModalOpen = false;
            feedbackSuccess =
                data.message ||
                (consentScope === 'all'
                    ? 'Permintaan perizinan ulang berhasil dikirim ke semua karyawan aktif.'
                    : 'Permintaan perizinan ulang berhasil dikirim ke karyawan terpilih.');
        } catch {
            const msg = 'Koneksi bermasalah. Gagal mengirim permintaan perizinan.';
            consentError = msg;
            feedback = msg;
        } finally {
            consentBusy = false;
        }
    }

    let detailItem = $state<AttendanceDetailItem | null>(null);
    let detailLoading = $state(false);
    let detailNotFound = $state<string | null>(null);
    let detailError = $state<string | null>(null);
    let detailSubject = $state<string | null>(null);
    let detailController: AbortController | null = null;

    function closeDetailModal() {
        detailController?.abort();
        detailController = null;
        detailLoading = false;
        detailItem = null;
        detailNotFound = null;
        detailError = null;
        detailSubject = null;
    }

    async function openRecapDetail(row: RecapRow) {
        detailController?.abort();
        const controller = new AbortController();
        detailController = controller;

        detailItem = null;
        detailNotFound = null;
        detailError = null;
        detailSubject = `${row.nik} — ${row.name} (${selectedDate})`;
        detailLoading = true;

        try {
            const result = await fetchRecapDetail(
                row.user_id,
                selectedDate,
                controller.signal,
            );
            if (controller.signal.aborted) return;

            if (result.status === 'found') {
                detailItem = result.item;
            } else if (result.status === 'not_found') {
                detailNotFound = result.message;
            } else {
                detailError = result.message;
            }
        } catch (err) {
            if ((err as { name?: string })?.name === 'AbortError') return;
            detailError = 'Gagal memuat detail absensi.';
        } finally {
            if (detailController === controller) {
                detailLoading = false;
            }
        }
    }

    onDestroy(() => {
        detailController?.abort();
    });

    async function refreshAdminGps() {
        gpsLoading = true;
        try {
            gpsState = await requestFreshGps(100, { issueToken: false });
        } finally {
            gpsLoading = false;
        }
    }

    const branches = $derived(
        Array.from(new Set(dailyRecap.map((r) => r.branch))).sort(),
    );

    const filteredRecap = $derived(
        dailyRecap.filter((r) => {
            if (recapSearch.trim()) {
                const q = recapSearch.trim().toLowerCase();
                if (!r.name.toLowerCase().includes(q) && !r.nik.toLowerCase().includes(q)) {
                    return false;
                }
            }
            if (filterBranch && r.branch !== filterBranch) return false;
            if (filterRole && r.role !== filterRole) return false;
            if (filterStatus && !r.attendance_status.includes(filterStatus))
                return false;
            if (filterFlag && !r.flags.includes(filterFlag)) return false;
            if (filterSource && r.source !== filterSource) return false;
            return true;
        }),
    );

    const activeFilterCount = $derived(
        [
            recapSearch.trim() !== '',
            filterBranch !== '',
            filterRole !== '',
            filterStatus !== '',
            filterFlag !== '',
            filterSource !== '',
        ].filter(Boolean).length,
    );

    const filteredQueue = $derived(pendingQueue);

    const eligibleBulkItems = $derived(
        filteredQueue
            .filter(
                (q) =>
                    selectedKeys.includes(itemKey(q)) &&
                    q.bulk_eligible &&
                    q.user_id !== currentUserId,
            )
            .map((q) => ({ kind: q.kind, id: q.id, phase: q.phase })),
    );

    const kpi = $derived.by(() => {
        const tepatWaktu = dailyRecap.filter(
            (r) => r.attendance_status === 'Hadir',
        ).length;
        const terlambat = dailyRecap.filter(
            (r) => r.attendance_status === 'Terlambat',
        ).length;
        const cuti = dailyRecap.filter(
            (r) =>
                r.attendance_status === 'Cuti' ||
                r.attendance_status.startsWith('Cuti Bersama') ||
                r.attendance_status === 'Libur (Ganti Hari)',
        ).length;
        const izin = dailyRecap.filter(
            (r) =>
                r.attendance_status === 'Izin' ||
                r.attendance_status === 'Sakit',
        ).length;
        const libur = dailyRecap.filter(
            (r) => r.attendance_status === 'Libur',
        ).length;

        return {
            total: dailyRecap.length,
            tepatWaktu,
            hadir: tepatWaktu + terlambat,
            terlambat,
            cuti,
            izin,
            libur,
            absen: dailyRecap.filter(
                (r) =>
                    r.attendance_status.startsWith('Belum Absen') ||
                    r.attendance_status.startsWith('Alpa'),
            ).length,
            review: pendingQueue.length,
        };
    });

    const badgeBase =
        'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-medium border whitespace-nowrap';

    function statusBadgeClass(status: string): string {
        if (
            status === 'Hadir' ||
            status === 'AUTO_APPROVED' ||
            status === 'APPROVED'
        ) {
            return `${badgeBase} text-emerald-800 bg-emerald-50 border-emerald-200 dark:text-emerald-300 dark:bg-emerald-950/50 dark:border-emerald-800/60`;
        }
        if (
            status === 'MANUAL_HR' ||
            status === 'PARTIALLY_CANCELLED'
        ) {
            return `${badgeBase} text-primary bg-muted border-primary/25 dark:text-[#e8b882] dark:border-[#e8b882]/30`;
        }
        if (status.startsWith('Alpa') || status === 'REJECTED') {
            return `${badgeBase} text-red-700 bg-red-50 border-red-200 dark:text-red-300 dark:bg-red-950/50 dark:border-red-800/60`;
        }
        if (
            status === 'Terlambat' ||
            status.startsWith('Belum Absen') ||
            status === 'PENDING_REVIEW'
        ) {
            return `${badgeBase} text-amber-800 bg-amber-50 border-amber-200 dark:text-amber-300 dark:bg-amber-950/50 dark:border-amber-800/60`;
        }
        return `${badgeBase} text-muted-foreground bg-muted border-border`;
    }

    const visitStatusLabels: Record<string, string> = {
        IN_PROGRESS: 'Sedang berkunjung',
        COMPLETED: 'Selesai',
        AUTO_CLOSED: 'Ditutup otomatis',
        CANCELLED: 'Dibatalkan',
    };

    const holidayTypeLabels: Record<string, string> = {
        NATIONAL: 'Nasional',
        LOCAL: 'Lokal',
        COLLECTIVE_LEAVE: 'Cuti Bersama',
    };

    function visitStatusLabel(status: string): string {
        return visitStatusLabels[status] ?? status;
    }

    function holidayTypeLabel(type: string): string {
        return holidayTypeLabels[type] ?? type;
    }

    function itemKey(item: QueueItem): string {
        return `${item.kind}:${item.id}:${item.phase}`;
    }

    function applyDateFilter() {
        if (!filterDate) {
            filterDate = todayDate;
            if (selectedDate !== todayDate) {
                router.get('/admin/dashboard', { date: todayDate });
            }
            return;
        }
        if (filterDate !== selectedDate) {
            router.get('/admin/dashboard', { date: filterDate });
        }
    }

    function openReviewModal(item: QueueItem) {
        activeReview = item;
        reviewError = null;
        rejectReason = '';
        manualOutTime = item.default_out_time ?? '';
    }

    async function reviewOne(item: AttendanceDetailItem, decision: 'APPROVED' | 'REJECTED') {
        if (decision === 'REJECTED' && !rejectReason.trim()) {
            reviewError = 'Alasan penolakan wajib diisi.';
            return;
        }

        busy = true;
        reviewError = null;

        try {
            const url = `/admin/attendance/${item.id}/review`;

            const payload: Record<string, string | null> = {
                phase: item.phase,
                decision,
                reject_reason:
                    decision === 'REJECTED' ? rejectReason.trim() : null,
            };

            if (
                decision === 'APPROVED' &&
                manualOutTime &&
                (item.flags ?? []).includes('MISSED_CLOCK_OUT')
            ) {
                payload.clock_out_at = `${item.date} ${manualOutTime}:00`;
            }

            const res = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify(payload),
            });

            if (!res.ok) {
                const err = (await res.json().catch(() => ({}))) as { message?: string };
                reviewError = err.message ?? 'Gagal memproses verifikasi.';
                return;
            }

            activeReview = null;
            reviewError = null;
            router.reload();
        } catch {
            reviewError = 'Koneksi bermasalah. Gagal memproses verifikasi.';
        } finally {
            busy = false;
        }
    }

    async function runBulkApprove() {
        const items = eligibleBulkItems;

        if (items.length === 0) {
            bulkApproveConfirm = false;
            return;
        }

        busy = true;
        feedback = null;
        try {
            const res = await fetch('/admin/reviews/bulk-approve', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify({ items }),
            });

            const data = (await res.json().catch(() => ({}))) as {
                message?: string;
                errors?: Record<string, string[]>;
            };

            if (!res.ok) {
                const firstErr = data.errors
                    ? Object.values(data.errors).flat()[0]
                    : null;
                feedback =
                    firstErr ??
                    data.message ??
                    'Gagal menyetujui pengajuan terpilih.';
                return;
            }

            selectedKeys = [];
            router.reload();
        } catch {
            feedback = 'Koneksi bermasalah. Gagal memproses persetujuan massal.';
        } finally {
            busy = false;
            bulkApproveConfirm = false;
        }
    }

    async function submitCorrection() {
        if (!correctTarget || !correctTarget.rejected_log_id || !correctTarget.rejected_phase) return;
        if (correctReason.trim().length < 3) {
            correctError = 'Alasan koreksi status minimal 3 karakter.';
            return;
        }
        busy = true;
        correctError = null;
        try {
            const res = await fetch(`/admin/attendance/${correctTarget.rejected_log_id}/correct`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify({
                    phase: correctTarget.rejected_phase,
                    reason: correctReason.trim(),
                    ...(correctClockIn ? { clock_in_time: correctClockIn } : {}),
                    ...(correctClockOut ? { clock_out_time: correctClockOut } : {}),
                }),
            });
            const data = (await res.json().catch(() => ({}))) as { message?: string };
            if (!res.ok) {
                correctError = data.message ?? 'Koreksi status gagal.';
                return;
            }
            correctTarget = null;
            correctError = null;
            correctReason = '';
            correctClockIn = '';
            correctClockOut = '';
            router.reload();
        } catch {
            correctError = 'Koneksi bermasalah. Koreksi status gagal.';
        } finally {
            busy = false;
        }
    }

    async function submitVisitCorrection() {
        if (!correctVisitTarget) return;
        if (correctVisitReason.trim().length < 3) {
            correctVisitError = 'Alasan koreksi kunjungan minimal 3 karakter.';
            return;
        }
        busy = true;
        correctVisitError = null;
        try {
            const res = await fetch(`/admin/visits/${correctVisitTarget.id}/correct`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify({
                    reason: correctVisitReason.trim(),
                }),
            });
            const data = (await res.json().catch(() => ({}))) as { message?: string };
            if (!res.ok) {
                correctVisitError = data.message ?? 'Koreksi kunjungan gagal.';
                return;
            }
            correctVisitTarget = null;
            correctVisitError = null;
            correctVisitReason = '';
            router.reload();
        } catch {
            correctVisitError = 'Koneksi bermasalah. Koreksi kunjungan gagal.';
        } finally {
            busy = false;
        }
    }
    function visitDisplayFlags(visit: SalesVisitRow): string[] {
        const seenLabels: string[] = [];
        if (visit.radius_label) {
            seenLabels.push(visit.radius_label.toLowerCase());
        }

        return visit.anomaly_flags.filter((fl) => {
            if (fl === 'OUT_OF_RADIUS' && visit.radius_label && !visit.is_within_radius) {
                return false;
            }
            const label = flagLabel(fl).toLowerCase();
            if (seenLabels.includes(label)) {
                return false;
            }
            seenLabels.push(label);
            return true;
        });
    }
</script>

<AppHead title="Dashboard HR Admin" />

<div class="flex-1 space-y-5 p-6 text-foreground">
    {#if showSingleHrBanner}
        <div
            class="flex items-center gap-2.5 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-200"
        >
            <AlertTriangle class="size-4 shrink-0" strokeWidth={1.5} />
            <span>
                Perhatian: Baru ada 1 HR Admin aktif. Segera tambahkan
                minimal 1 HR Admin lagi agar saling verifikasi tetap berjalan.
            </span>
        </div>
    {/if}

    {#if activeHolidays.length > 0}
        <div class="flex flex-wrap items-center justify-between gap-2 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-200">
            <div class="flex flex-wrap items-center gap-2">
                <Calendar class="size-4 shrink-0 text-amber-700 dark:text-amber-400" strokeWidth={1.5} />
                <span class="font-medium">Hari libur / cuti bersama ({selectedDate}):</span>
                {#each activeHolidays as h (h.id)}
                    <span class="inline-flex items-center gap-1.5 rounded-full border border-amber-200 bg-card px-2.5 py-0.5 text-[11px] font-medium text-amber-900 dark:border-amber-800/60 dark:text-amber-200">
                        <span class="text-[11px] text-amber-700 dark:text-amber-400">{holidayTypeLabel(h.holiday_type)}</span>
                        {h.description} ({h.location_name})
                    </span>
                {/each}
            </div>
            <Link href="/admin/master-data" class="text-xs font-medium text-primary underline-offset-2 hover:underline dark:text-[#e8b882]">
                Kelola hari libur
            </Link>
        </div>
    {/if}

    <!-- Clean Page Header -->
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-2xl leading-8 font-medium text-foreground">
                Dashboard kehadiran HR
            </h1>
            <div class="mt-1.5 flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                <span class="tabular-nums">Periode: {selectedDate}</span>
                <span class="inline-flex items-center gap-1.5 rounded-full border border-border bg-card px-2.5 py-0.5 text-xs text-foreground">
                    <MapPin class="size-3.5 text-primary dark:text-[#e8b882]" strokeWidth={1.5} />
                    {#if gpsLoading}
                        Mengambil GPS…
                    {:else if gpsState?.lat !== null && gpsState?.lng !== null && gpsState}
                        <span class="tabular-nums">
                            {gpsState.lat.toFixed(5)}, {gpsState.lng.toFixed(5)} (±{Math.round(gpsState.accuracyM ?? 0)} m)
                        </span>
                    {:else}
                        {gpsState?.message ?? 'GPS belum aktif'}
                    {/if}
                    <button
                        type="button"
                        aria-label="Muat ulang GPS"
                        title="Muat ulang GPS"
                        class="ml-0.5 cursor-pointer text-muted-foreground transition-colors hover:text-primary dark:hover:text-[#e8b882]"
                        disabled={gpsLoading}
                        onclick={refreshAdminGps}
                    >
                        <RefreshCw class="size-3.5 {gpsLoading ? 'animate-spin' : ''}" strokeWidth={1.5} />
                    </button>
                </span>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <Button
                type="button"
                variant="outline"
                class="h-10 cursor-pointer rounded-[10px] px-3.5 text-xs font-medium"
                onclick={openConsentModal}
            >
                <FileCheck class="mr-1.5 size-4" strokeWidth={1.5} />
                Minta Perizinan
            </Button>
            <Link
                href="/admin/absen-saya"
                class="inline-flex h-10 items-center gap-2 rounded-[10px] bg-primary px-4 text-xs font-medium text-primary-foreground transition-colors hover:bg-[#4E2E17] dark:hover:bg-primary/90"
            >
                <MapPin class="size-4" strokeWidth={1.5} />
                Absen saya
            </Link>
        </div>
    </div>

    {#if feedback}
        <div
            role="alert"
            class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
        >
            {feedback}
        </div>
    {/if}

    {#if feedbackSuccess}
        <div
            role="status"
            class="rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300"
        >
            {feedbackSuccess}
        </div>
    {/if}

    {#if affectedGantiHari.length > 0}
        <section
            aria-labelledby="affected-ganti-hari-heading"
            class="rounded-2xl border border-amber-300 bg-amber-50/90 p-4 text-amber-950 dark:border-amber-800/70 dark:bg-amber-950/40 dark:text-amber-100"
        >
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div class="flex items-start gap-2.5">
                    <AlertTriangle
                        class="mt-0.5 size-4 shrink-0 text-amber-700 dark:text-amber-400"
                        strokeWidth={1.75}
                        aria-hidden="true"
                    />
                    <div>
                        <h2
                            id="affected-ganti-hari-heading"
                            class="text-sm font-semibold text-amber-950 dark:text-amber-100"
                        >
                            Pengingat Ganti Hari Terdampak ({affectedGantiHari.length})
                        </h2>
                        <p class="mt-0.5 text-xs text-amber-900/90 dark:text-amber-200/90">
                            Jadwal ganti hari berikut tertimpa hari libur baru dan perlu dibatalkan atau dijadwalkan ulang sebelum batas efektif.
                        </p>
                    </div>
                </div>
            </div>

            <div class="mt-3 space-y-2">
                {#each affectedGantiHari as item (item.id)}
                    {@const isCancelling = affectedBusyKey === `cancel:${item.id}`}
                    {@const isExtending = affectedBusyKey === `extend:${item.id}`}
                    {@const isRowBusy = affectedBusyKey !== null}
                    <div
                        class="flex flex-col gap-3 rounded-xl border border-amber-200/90 bg-card p-3 text-xs text-foreground sm:flex-row sm:items-center sm:justify-between dark:border-amber-800/60"
                    >
                        <div class="min-w-0 space-y-1">
                            <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                <span class="font-semibold text-foreground">
                                    {item.user_name}
                                </span>
                                <span class="font-mono text-[11px] text-muted-foreground tabular-nums">
                                    {item.user_nik}
                                </span>
                                <span class="inline-flex items-center rounded-full border border-border bg-muted px-2 py-0.5 text-[11px] font-medium text-foreground">
                                    {item.office_name}
                                </span>
                            </div>
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-muted-foreground">
                                <span>
                                    Ganti hari terdampak:
                                    <strong class="font-mono font-semibold text-foreground tabular-nums">
                                        {item.work_date}
                                    </strong>
                                    {#if item.holiday_name}
                                        <span class="text-amber-800 dark:text-amber-300">
                                            (Tertimpa: {item.holiday_name})
                                        </span>
                                    {/if}
                                </span>
                                <span>
                                    Libur asal:
                                    <strong class="font-mono font-medium text-foreground tabular-nums">
                                        {item.compensation_source_date}
                                    </strong>
                                </span>
                                <span>
                                    Batas jadwal ulang:
                                    <strong class="font-mono font-semibold text-amber-800 tabular-nums dark:text-amber-300">
                                        {item.effective_deadline}
                                    </strong>
                                    {#if item.reschedule_deadline}
                                        <span class="text-emerald-700 dark:text-emerald-400">
                                            (diperpanjang)
                                        </span>
                                    {/if}
                                </span>
                            </div>
                        </div>

                        {#if !item.is_self}
                            <div class="flex shrink-0 flex-wrap items-center gap-2">
                                {#if confirmCancelGantiHariId === item.id}
                                    <span class="text-[11px] font-medium text-red-700 dark:text-red-300">
                                        Yakin batalkan?
                                    </span>
                                    <Button
                                        type="button"
                                        size="sm"
                                        disabled={isRowBusy}
                                        aria-label={`Konfirmasi batalkan ganti hari ${item.user_name} tanggal ${item.work_date}`}
                                        class="h-8 cursor-pointer rounded-lg bg-red-700 px-2.5 text-[11px] font-medium text-white hover:bg-red-800 dark:bg-red-700 dark:hover:bg-red-600"
                                        onclick={() => void cancelAffectedGantiHari(item)}
                                    >
                                        {isCancelling ? 'Membatalkan…' : 'Ya, Batalkan'}
                                    </Button>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        disabled={isRowBusy}
                                        aria-label="Urungkan pembatalan ganti hari"
                                        class="h-8 cursor-pointer rounded-lg px-2.5 text-[11px]"
                                        onclick={() => {
                                            confirmCancelGantiHariId = null;
                                        }}
                                    >
                                        Batal
                                    </Button>
                                {:else}
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        disabled={isRowBusy}
                                        aria-label={`Batalkan ganti hari ${item.user_name} tanggal ${item.work_date}`}
                                        class="h-8 cursor-pointer rounded-lg border-red-300 px-2.5 text-[11px] font-medium text-red-700 hover:bg-red-50 dark:border-red-800/70 dark:text-red-300 dark:hover:bg-red-950/50"
                                        onclick={() => {
                                            confirmCancelGantiHariId = item.id;
                                        }}
                                    >
                                        Batalkan Ganti Hari
                                    </Button>
                                    {#if item.can_extend_deadline}
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            disabled={isRowBusy}
                                            aria-label={`Perpanjang batas jadwal ulang ganti hari ${item.user_name} tanggal ${item.work_date} ke tanggal 25 bulan depan`}
                                            class="h-8 cursor-pointer rounded-lg border-amber-400 bg-amber-50 px-2.5 text-[11px] font-medium text-amber-900 hover:bg-amber-100 dark:border-amber-700 dark:bg-amber-950/60 dark:text-amber-200 dark:hover:bg-amber-900/60"
                                            onclick={() => void extendAffectedGantiHariDeadline(item)}
                                        >
                                            {isExtending
                                                ? 'Memperpanjang…'
                                                : 'Perpanjang ke Tgl 25 Bulan Depan'}
                                        </Button>
                                    {/if}
                                {/if}
                            </div>
                        {:else}
                            <span class="shrink-0 text-[11px] font-medium text-muted-foreground">
                                Akun sendiri (diproses HR Admin lain)
                            </span>
                        {/if}
                    </div>
                {/each}
            </div>
        </section>
    {/if}

    <!-- 5 KPI Cards + Proportion Bar -->
    <div class="space-y-3">
        <div class="grid grid-cols-2 gap-3 md:grid-cols-5">
            <div class="rounded-2xl border border-border bg-card p-4">
                <p class="text-xs text-muted-foreground">Total aktif</p>
                <p class="mt-2 text-2xl leading-none font-medium tabular-nums text-foreground">
                    {kpi.total}
                </p>
            </div>
            <div class="rounded-2xl border border-border bg-card p-4">
                <p class="text-xs text-muted-foreground">Hadir</p>
                <p class="mt-2 text-2xl leading-none font-medium tabular-nums text-success">
                    {kpi.hadir}
                </p>
            </div>
            <div class="rounded-2xl border border-border bg-card p-4">
                <p class="text-xs text-muted-foreground">Terlambat</p>
                <p class="mt-2 text-2xl leading-none font-medium tabular-nums text-amber-700 dark:text-amber-400">
                    {kpi.terlambat}
                </p>
            </div>
            <div class="rounded-2xl border border-border bg-card p-4">
                <p class="text-xs text-muted-foreground">Belum absen</p>
                <p class="mt-2 text-2xl leading-none font-medium tabular-nums text-danger">
                    {kpi.absen}
                </p>
            </div>
            <div class="rounded-2xl border border-border bg-card p-4">
                <p class="text-xs text-muted-foreground">Antrean review</p>
                <p class="mt-2 text-2xl leading-none font-medium tabular-nums text-primary dark:text-[#e8b882]">
                    {kpi.review}
                </p>
            </div>
        </div>

        {#if kpi.total > 0}
            {@const pctHadir = Math.round((kpi.tepatWaktu / kpi.total) * 100)}
            {@const pctTelat = Math.round((kpi.terlambat / kpi.total) * 100)}
            {@const pctCuti = Math.round((kpi.cuti / kpi.total) * 100)}
            {@const pctIzin = Math.round((kpi.izin / kpi.total) * 100)}
            {@const pctLibur = Math.round((kpi.libur / kpi.total) * 100)}
            {@const pctAbsen = Math.round((kpi.absen / kpi.total) * 100)}
            <div class="rounded-2xl border border-border bg-card p-4">
                <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                    <span class="font-medium text-foreground">Proporsi kehadiran hari ini</span>
                    <div class="flex flex-wrap items-center gap-x-4 gap-y-1.5 text-muted-foreground tabular-nums">
                        <span class="flex items-center gap-1.5">
                            <span class="size-2 rounded-full bg-success"></span>
                            Tepat waktu {pctHadir}%
                        </span>
                        <span class="flex items-center gap-1.5">
                            <span class="size-2 rounded-full bg-warning"></span>
                            Terlambat {pctTelat}%
                        </span>
                        <span class="flex items-center gap-1.5">
                            <span class="size-2 rounded-full bg-sky-500"></span>
                            Cuti {pctCuti}%
                        </span>
                        <span class="flex items-center gap-1.5">
                            <span class="size-2 rounded-full bg-violet-500"></span>
                            Izin {pctIzin}%
                        </span>
                        <span class="flex items-center gap-1.5">
                            <span class="size-2 rounded-full bg-slate-400 dark:bg-slate-500"></span>
                            Libur {pctLibur}%
                        </span>
                        <span class="flex items-center gap-1.5">
                            <span class="size-2 rounded-full bg-danger"></span>
                            Belum absen {pctAbsen}%
                        </span>
                    </div>
                </div>
                <div class="mt-3 flex h-2.5 w-full overflow-hidden rounded-full bg-muted">
                    {#if kpi.tepatWaktu > 0}
                        <div class="h-full bg-success" style={`width: ${(kpi.tepatWaktu / kpi.total) * 100}%`}></div>
                    {/if}
                    {#if kpi.terlambat > 0}
                        <div class="h-full bg-warning" style={`width: ${(kpi.terlambat / kpi.total) * 100}%`}></div>
                    {/if}
                    {#if kpi.cuti > 0}
                        <div class="h-full bg-sky-500" style={`width: ${(kpi.cuti / kpi.total) * 100}%`}></div>
                    {/if}
                    {#if kpi.izin > 0}
                        <div class="h-full bg-violet-500" style={`width: ${(kpi.izin / kpi.total) * 100}%`}></div>
                    {/if}
                    {#if kpi.libur > 0}
                        <div class="h-full bg-slate-400 dark:bg-slate-500" style={`width: ${(kpi.libur / kpi.total) * 100}%`}></div>
                    {/if}
                    {#if kpi.absen > 0}
                        <div class="h-full bg-danger" style={`width: ${(kpi.absen / kpi.total) * 100}%`}></div>
                    {/if}
                </div>
            </div>
        {/if}
    </div>

    <!-- Antrean Review & Bulk Approve Bar -->
    <section class="rounded-2xl border border-border bg-card p-4">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-base font-medium text-foreground">
                Antrean review ({filteredQueue.length})
            </h2>
            {#if selectedKeys.length > 0}
                <Button
                    size="sm"
                    disabled={busy || eligibleBulkItems.length === 0}
                    class="h-9 cursor-pointer rounded-[10px] bg-emerald-700 px-3.5 text-xs font-medium text-white hover:bg-emerald-800"
                    onclick={() => {
                        bulkApproveConfirm = true;
                    }}
                >
                    Setujui terpilih ({eligibleBulkItems.length})
                </Button>
            {/if}
        </div>

        {#if filteredQueue.length === 0}
            <p class="py-3 text-xs text-muted-foreground">
                Tidak ada pengajuan menunggu tinjauan.
            </p>
        {:else}
            <div class="space-y-2">
                {#each filteredQueue as item (itemKey(item))}
                    {@const isSelf = item.user_id === currentUserId}
                    {@const bulkDisabled = !item.bulk_eligible || isSelf}
                    <div
                        class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-border px-3.5 py-2.5"
                    >
                        <div class="flex items-center gap-2.5">
                            <div class="inline-flex items-center gap-1">
                                <input
                                    type="checkbox"
                                    disabled={bulkDisabled}
                                    checked={selectedKeys.includes(itemKey(item))}
                                    aria-label="Pilih {item.name}"
                                    onchange={(e) => {
                                        const checked = (
                                            e.currentTarget as HTMLInputElement
                                        ).checked;
                                        const k = itemKey(item);
                                        selectedKeys = checked
                                            ? [...selectedKeys, k]
                                            : selectedKeys.filter((x) => x !== k);
                                    }}
                                />
                                {#if bulkDisabled}
                                    <InfoTooltip
                                        text={isSelf
                                            ? 'Tidak dapat menyetujui absensi milik sendiri.'
                                            : 'Wajib ditinjau satu per satu karena ada anomali berisiko tinggi.'}
                                        label="Alasan kotak centang nonaktif"
                                    />
                                {/if}
                            </div>
                            <div>
                                <p class="text-[13px] font-medium text-foreground">
                                    <span class="text-xs tabular-nums text-muted-foreground">
                                        {item.nik}
                                    </span>
                                    {item.name}
                                    <span class="ml-1 text-xs tabular-nums text-muted-foreground">
                                        ({item.date})
                                    </span>
                                </p>
                                <div class="mt-1 flex flex-wrap items-center gap-1.5">
                                    <span class="text-xs text-muted-foreground">
                                        {item.location_name}
                                    </span>
                                    {#each item.flags as fl (fl)}
                                        {@const hint = getStatusHint(fl)}
                                        <span class={flagBadgeClass(fl)}>
                                            <span>{flagLabel(fl)}</span>
                                            {#if hint}
                                                <InfoTooltip text={hint} label="Info {flagLabel(fl)}" />
                                            {/if}
                                        </span>
                                    {/each}
                                </div>
                            </div>
                        </div>

                        <Button
                            size="sm"
                            variant="outline"
                            class="h-8 cursor-pointer rounded-[10px] px-3 text-xs"
                            onclick={() => openReviewModal(item)}
                        >
                            Tinjau
                        </Button>
                    </div>
                {/each}
            </div>
        {/if}

        {#if queuePage > 1 || queueHasMore}
            <div class="mt-3 flex items-center justify-end gap-2">
                {#if queuePage > 1}
                    <Button
                        size="sm"
                        variant="outline"
                        class="h-8 cursor-pointer rounded-[10px] text-xs"
                        onclick={() =>
                            router.get('/admin/dashboard', {
                                date: selectedDate,
                                queue_page: queuePage - 1,
                            })}
                    >
                        Halaman sebelumnya
                    </Button>
                {/if}
                {#if queueHasMore}
                    <Button
                        size="sm"
                        variant="outline"
                        class="h-8 cursor-pointer rounded-[10px] text-xs"
                        onclick={() =>
                            router.get('/admin/dashboard', {
                                date: selectedDate,
                                queue_page: queuePage + 1,
                            })}
                    >
                        Halaman berikutnya
                    </Button>
                {/if}
            </div>
        {/if}
    </section>

    <!-- Filter + rekap (satu kartu) -->
    <section class="rounded-2xl border border-border bg-card">
        <div class="space-y-2 border-b border-border p-3">
        <div class="flex flex-wrap items-center gap-2">
            <div class="relative min-w-44 flex-1">
                <Search class="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground" />
                <Input
                    bind:value={recapSearch}
                    aria-label="Cari ID atau nama karyawan"
                    placeholder="Cari ID atau nama…"
                    class="h-8 rounded-lg bg-background pl-8 text-xs text-foreground"
                />
            </div>

            <Input
                type="date"
                bind:value={filterDate}
                max={todayDate}
                onchange={applyDateFilter}
                aria-label="Tanggal rekap"
                class="h-8 w-36 rounded-lg bg-background text-xs tabular-nums {!filterDate
                    ? 'border-red-300'
                    : ''}"
            />
            <select
                bind:value={filterBranch}
                aria-label="Filter cabang"
                class="h-8 rounded-lg border border-input bg-background px-2.5 text-xs text-foreground"
            >
                <option value="">Semua Cabang</option>
                {#each branches as b (b)}
                    <option value={b}>{b}</option>
                {/each}
            </select>
            <select
                bind:value={filterRole}
                aria-label="Filter peran"
                class="h-8 rounded-lg border border-input bg-background px-2.5 text-xs text-foreground"
            >
                <option value="">Semua Peran</option>
                <option value="EMPLOYEE">Karyawan</option>
                <option value="HR_ADMIN">HR Admin</option>
            </select>
            <select
                bind:value={filterStatus}
                aria-label="Filter status"
                class="h-8 rounded-lg border border-input bg-background px-2.5 text-xs text-foreground"
            >
                <option value="">Semua Status</option>
                <option value="Hadir">Hadir</option>
                <option value="Terlambat">Terlambat</option>
                <option value="Belum Absen">Belum Absen</option>
                <option value="Alpa">Alpa</option>
                <option value="Cuti">Cuti</option>
                <option value="Izin">Izin</option>
                <option value="Sakit">Sakit</option>
                <option value="Libur">Libur</option>
            </select>
            <select
                bind:value={filterFlag}
                aria-label="Filter anomali"
                class="h-8 rounded-lg border border-input bg-background px-2.5 text-xs text-foreground"
            >
                <option value="">Semua Anomali</option>
                <option value="OUT_OF_RADIUS">Di luar radius</option>
                <option value="UNCERTAIN_ACCURACY">Akurasi GPS meragukan</option>
                <option value="LOW_ACCURACY">Sinyal GPS lemah</option>
                <option value="SHARED_DEVICE">Perangkat dipakai bersama</option>
                <option value="IMPOSSIBLE_TRAVEL">Perpindahan lokasi terlalu cepat</option>
                <option value="REPEATED_COORDS">Titik GPS berulang</option>
                <option value="CONSTANT_ACCURACY">Akurasi GPS selalu sama</option>
                <option value="STALE_TIMESTAMP">Data GPS kedaluwarsa</option>
                <option value="EARLY_LEAVE">Pulang lebih awal</option>
                <option value="LATE_PERMISSION">Izin masuk siang</option>
                <option value="MISSED_CLOCK_OUT">Belum Pulang</option>
                <option value="MISSED_VISIT_OUT">Belum Keluar Kunjungan</option>
                <option value="OFF_DAY_ATTENDANCE">Hadir di hari libur</option>
                <option value="UNVERIFIED_OUTLET">Toko baru belum diverifikasi</option>
                <option value="SHORT_DURATION">Kunjungan terlalu singkat</option>
            </select>
            <select
                bind:value={filterSource}
                aria-label="Filter sumber kehadiran"
                class="h-8 rounded-lg border border-input bg-background px-2.5 text-xs text-foreground"
            >
                <option value="">Semua Sumber</option>
                <option value="APP">Aplikasi</option>
                <option value="MANUAL_HR">Manual HR</option>
            </select>

            <div class="ml-auto flex items-center">
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    disabled={activeFilterCount === 0}
                    class="h-8 cursor-pointer rounded-lg px-2.5 text-xs disabled:cursor-not-allowed disabled:opacity-45"
                    onclick={() => {
                        recapSearch = '';
                        filterBranch = '';
                        filterRole = '';
                        filterStatus = '';
                        filterFlag = '';
                        filterSource = '';
                    }}
                >
                    <RotateCcw class="mr-1 size-3" />
                    Reset Filter
                </Button>
            </div>
        </div>

        {#if !filterDate}
            <p class="text-xs font-medium text-red-700 dark:text-red-400">
                Tanggal rekap tidak boleh kosong. Pilih tanggal untuk memuat data.
            </p>
        {/if}
        </div>

        <div class="overflow-x-auto">
            <!-- Compact Daily Recap Table -->
            <div class="border-b border-border px-4 py-3">
                    <h2 class="text-base font-medium text-foreground">
                        Rekap kehadiran harian ({filteredRecap.length})
                    </h2>
                </div>
                <table class="w-full text-left">
                    <thead>
                        <tr class="h-10 bg-background text-xs font-medium text-muted-foreground">
                            <th class="sticky left-0 bg-background px-3 font-medium">ID</th>
                            <th class="px-3 font-medium">Nama</th>
                            <th class="px-3 font-medium">Cabang</th>
                            <th class="px-3 font-medium">Shift</th>
                            <th class="px-3 font-medium">Masuk</th>
                            <th class="px-3 font-medium">Pulang</th>
                            <th class="px-3 font-medium">Status</th>
                            <th class="px-3 font-medium">Verifikasi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border text-[13px] text-foreground">
                        {#each filteredRecap.slice(0, 15) as row (row.user_id)}
                            {@const attHint = getStatusHint(row.attendance_status)}
                            {@const verHint = getStatusHint(row.verification_status)}
                            <tr
                                class="group cursor-pointer transition-colors hover:bg-muted"
                                tabindex="0"
                                onclick={() => openRecapDetail(row)}
                                onkeydown={(e) => {
                                    if (
                                        (e.target as HTMLElement | null)?.closest('button, a')
                                    ) {
                                        return;
                                    }
                                    if (e.key === 'Enter' || e.key === ' ') {
                                        e.preventDefault();
                                        void openRecapDetail(row);
                                    }
                                }}
                            >
                                <td class="sticky left-0 bg-card px-3 py-2.5 whitespace-nowrap transition-colors group-hover:bg-muted">
                                    <span class="text-xs tabular-nums text-muted-foreground">
                                        {row.nik}
                                    </span>
                                </td>
                                <td class="px-3 py-2.5 whitespace-nowrap">
                                    <span class="font-medium text-foreground">
                                        {row.name}
                                    </span>
                                    {#if row.source === 'MANUAL_HR'}
                                        <span class="{badgeBase} ml-1.5 border-primary/25 bg-muted text-primary dark:border-[#e8b882]/30 dark:text-[#e8b882]">
                                            Input manual HR
                                        </span>
                                    {/if}
                                </td>
                                <td class="px-2.5 py-1.5 text-xs text-muted-foreground">
                                    {row.branch}
                                </td>
                                <td class="px-2.5 py-1.5 font-mono text-xs tabular-nums">
                                    {row.shift}
                                </td>
                                <td class="px-2.5 py-1.5 font-mono tabular-nums">
                                    {row.clock_in ?? '-'}
                                </td>
                                <td class="px-2.5 py-1.5 font-mono tabular-nums">
                                    {row.clock_out ?? '-'}
                                </td>
                                <td class="px-2.5 py-1.5">
                                    <span class={statusBadgeClass(row.attendance_status)}>
                                        <span>{row.attendance_status}</span>
                                        {#if attHint}
                                            <InfoTooltip text={attHint} label="Info {row.attendance_status}" />
                                        {/if}
                                    </span>
                                </td>
                                <td class="px-2.5 py-1.5">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <span class={statusBadgeClass(row.verification_status)}>
                                            <span>{verificationLabel(row.verification_status)}</span>
                                            {#if verHint}
                                                <InfoTooltip
                                                    text={verHint}
                                                    label="Info {verificationLabel(row.verification_status)}"
                                                />
                                            {/if}
                                        </span>
                                        {#if row.rejected_log_id !== null && row.user_id !== currentUserId}
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                class="h-6 border-amber-300 px-2 text-[11px] text-amber-800 hover:bg-amber-50 dark:border-amber-800/60 dark:text-amber-300 dark:hover:bg-amber-950/50"
                                                onclick={(e: MouseEvent) => {
                                                    e.stopPropagation();
                                                    correctTarget = row;
                                                    correctError = null;
                                                    correctReason = '';
                                                    correctClockIn = '';
                                                    correctClockOut = '';
                                                }}
                                            >
                                                Koreksi
                                            </Button>
                                        {/if}
                                    </div>
                                </td>
                            </tr>
                        {/each}
                    </tbody>
                </table>
            {#if filteredRecap.length > 15}
                <div class="border-t border-border px-4 py-3 text-xs text-muted-foreground">
                    Menampilkan 15 dari {filteredRecap.length} karyawan.
                    <Link
                        href={`/admin/rekap-harian?date=${selectedDate}`}
                        class="ml-1 font-medium text-primary underline-offset-2 hover:underline dark:text-[#e8b882]"
                    >
                        Lihat selengkapnya di Rekap Harian
                    </Link>
                </div>
            {/if}
        </div>
    </section>

            <!-- Rincian Kunjungan Toko Sales -->
            <section class="overflow-x-auto rounded-2xl border border-border bg-card">
                <div class="border-b border-border px-4 py-3">
                    <h2 class="text-base font-medium text-foreground">
                        Rekap Kunjungan ({salesVisits.length})
                    </h2>
                </div>
                {#if salesVisits.length === 0}
                    <p class="px-4 py-4 text-xs text-muted-foreground">
                        Belum ada kunjungan toko pada tanggal {selectedDate}.
                    </p>
                {:else}
                    <table class="w-full text-left">
                        <thead>
                            <tr class="h-10 bg-background text-xs font-medium text-muted-foreground">
                                <th class="px-3 font-medium">Karyawan</th>
                                <th class="px-3 font-medium">Toko</th>
                                <th class="px-3 font-medium">Waktu (Masuk–Pulang)</th>
                                <th class="px-3 font-medium">Durasi</th>
                                <th class="px-3 font-medium">Aktivitas</th>
                                <th class="px-3 font-medium">Status</th>
                                <th class="px-3 font-medium">Catatan</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border text-[13px] text-foreground">
                            {#each salesVisits as v (v.id)}
                                {@const visitStatusHint =
                                    getStatusHint(v.visit_status) ??
                                    getStatusHint(v.verification_status)}
                                {@const radiusHint = !v.is_within_radius
                                    ? getStatusHint('OUT_OF_RADIUS')
                                    : null}
                                <tr class="hover:bg-muted/60">
                                    <td class="px-3 py-2.5 whitespace-nowrap">
                                        <span class="text-xs tabular-nums text-muted-foreground">{v.nik}</span>
                                        <span class="ml-1.5 font-medium">{v.name}</span>
                                    </td>
                                    <td class="px-3 py-2.5 text-xs">
                                        <span class="tabular-nums text-muted-foreground">{v.outlet_code}</span>
                                        {v.outlet_name}
                                    </td>
                                    <td class="px-3 py-2.5 text-xs tabular-nums">
                                        {v.visit_in ?? '-'} – {v.visit_out ?? '-'}
                                    </td>
                                    <td class="px-3 py-2.5 text-xs tabular-nums">
                                        {v.duration_minutes !== null ? `${v.duration_minutes} mnt` : '-'}
                                    </td>
                                    <td class="px-3 py-2.5 text-xs">{v.activity_category}</td>
                                    <td class="px-3 py-2.5">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span class={statusBadgeClass(v.verification_status)}>
                                                <span>{visitStatusLabel(v.visit_status)}, {verificationLabel(v.verification_status)}</span>
                                                {#if visitStatusHint}
                                                    <InfoTooltip
                                                        text={visitStatusHint}
                                                        label="Info {visitStatusLabel(v.visit_status)}"
                                                    />
                                                {/if}
                                            </span>
                                            {#if v.radius_label}
                                                <span
                                                    class="{badgeBase} {v.is_within_radius
                                                        ? 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300'
                                                        : 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300'}"
                                                >
                                                    <span>{v.radius_label}</span>
                                                    {#if radiusHint}
                                                        <InfoTooltip text={radiusHint} label="Info {v.radius_label}" />
                                                    {/if}
                                                </span>
                                            {/if}
                                            {#each visitDisplayFlags(v) as fl (fl)}
                                                {@const flagHint = getStatusHint(fl)}
                                                <span class={flagBadgeClass(fl)}>
                                                    <span>{flagLabel(fl)}</span>
                                                    {#if flagHint}
                                                        <InfoTooltip text={flagHint} label="Info {flagLabel(fl)}" />
                                                    {/if}
                                                </span>
                                            {/each}
                                            {#if v.verification_status === 'REJECTED' && (v.user_id ?? 0) !== currentUserId}
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    class="h-6 border-amber-300 px-2 text-[11px] text-amber-800 hover:bg-amber-50 dark:border-amber-800/60 dark:text-amber-300 dark:hover:bg-amber-950/50"
                                                    onclick={() => {
                                                        correctVisitTarget = v;
                                                        correctVisitError = null;
                                                        correctVisitReason = '';
                                                    }}
                                                >
                                                    Koreksi
                                                </Button>
                                            {/if}
                                        </div>
                                    </td>
                                    <td class="max-w-xs truncate px-2.5 py-1.5 text-xs text-muted-foreground">
                                        {v.notes ?? '-'}
                                    </td>
                                </tr>
                            {/each}
                        </tbody>
                    </table>
                {/if}
            </section>
        </div>

<!-- Verification Review Modal (extracted to AttendanceDetailModal) -->
<AttendanceDetailModal
    item={activeReview}
    readonly={false}
    {currentUserId}
    {busy}
    actionError={reviewError}
    bind:rejectReason
    bind:manualOutTime
    onApprove={(item) => {
        void reviewOne(item, 'APPROVED');
    }}
    onReject={(item) => {
        void reviewOne(item, 'REJECTED');
    }}
    onClose={() => {
        activeReview = null;
        reviewError = null;
    }}
/>

<!-- Recap Row Read-only Detail Modal -->
<AttendanceDetailModal
    item={detailItem}
    readonly={true}
    loading={detailLoading}
    notFoundMessage={detailNotFound}
    errorMessage={detailError}
    subjectLabel={detailSubject}
    onClose={closeDetailModal}
/>

<!-- Modal Koreksi Status REJECTED -> APPROVED -->
{#if correctTarget}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
    >
        <div class="w-full max-w-md rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-base font-medium text-foreground">
                Ubah status jadi disetujui
            </h3>
            <p class="mt-1 text-xs text-muted-foreground">
                <span class="tabular-nums">{correctTarget.nik}</span> {correctTarget.name},
                fase <span class="font-medium text-foreground">{phaseLabel(correctTarget.rejected_phase ?? '')}</span> ({selectedDate})
            </p>
            <div class="mt-3 grid grid-cols-2 gap-2">
                <label class="text-xs font-medium text-foreground">
                    Jam Masuk (opsional)
                    <Input
                        type="time"
                        bind:value={correctClockIn}
                        class="mt-1 h-8 border-input font-mono text-xs"
                    />
                </label>
                <label class="text-xs font-medium text-foreground">
                    Jam Pulang (opsional)
                    <Input
                        type="time"
                        bind:value={correctClockOut}
                        class="mt-1 h-8 border-input font-mono text-xs"
                    />
                </label>
            </div>
            <label class="mt-3 block text-xs font-medium text-foreground">
                Alasan Koreksi (wajib dicatat ke Audit Log)
                <textarea
                    bind:value={correctReason}
                    rows="3"
                    class="mt-1 w-full rounded-md border border-input bg-background p-2 text-xs text-foreground"
                    placeholder="Contoh: Karyawan sudah menunjukkan bukti foto/izin..."
                ></textarea>
            </label>
            {#if correctError}
                <div
                    role="alert"
                    class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {correctError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    class="h-8 px-3 text-xs"
                    onclick={() => {
                        correctTarget = null;
                        correctError = null;
                        correctReason = '';
                        correctClockIn = '';
                        correctClockOut = '';
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy}
                    class="h-8 bg-primary px-3 text-xs text-primary-foreground hover:bg-[#4E2E17] dark:hover:bg-primary/90"
                    onclick={submitCorrection}
                >
                    Simpan Koreksi
                </Button>
            </div>
        </div>
    </div>
{/if}

<!-- Modal Koreksi Kunjungan Sales REJECTED -> APPROVED -->
{#if correctVisitTarget}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
    >
        <div class="w-full max-w-md rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-base font-medium text-foreground">
                Ubah status kunjungan jadi disetujui
            </h3>
            <p class="mt-1 text-xs text-muted-foreground">
                <span class="tabular-nums">{correctVisitTarget.nik}</span> {correctVisitTarget.name},
                {correctVisitTarget.outlet_name} ({selectedDate})
            </p>
            <label class="mt-3 block text-xs font-medium text-foreground">
                Alasan Koreksi (wajib dicatat ke Audit Log)
                <textarea
                    bind:value={correctVisitReason}
                    rows="3"
                    class="mt-1 w-full rounded-md border border-input bg-background p-2 text-xs text-foreground"
                    placeholder="Contoh: Kunjungan valid berdasarkan bukti lapangan..."
                ></textarea>
            </label>
            {#if correctVisitError}
                <div
                    role="alert"
                    class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {correctVisitError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    class="h-8 px-3 text-xs"
                    onclick={() => {
                        correctVisitTarget = null;
                        correctVisitError = null;
                        correctVisitReason = '';
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy}
                    class="h-8 bg-primary px-3 text-xs text-primary-foreground hover:bg-[#4E2E17] dark:hover:bg-primary/90"
                    onclick={submitVisitCorrection}
                >
                    Simpan Koreksi
                </Button>
            </div>
        </div>
    </div>
{/if}

<!-- Bulk Approve Confirmation Modal -->
{#if bulkApproveConfirm}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
    >
        <div class="w-full max-w-md rounded-lg border border-border bg-card p-4 shadow-lg">
            <h3 class="text-sm font-semibold text-foreground">
                Konfirmasi Persetujuan Massal
            </h3>
            <p class="mt-2 text-xs text-muted-foreground">
                Setujui <span class="font-semibold tabular-nums text-foreground">{eligibleBulkItems.length}</span> pengajuan yang dipilih sekaligus?
            </p>
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    disabled={busy}
                    class="h-8 cursor-pointer px-3 text-xs"
                    onclick={() => {
                        bulkApproveConfirm = false;
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy || eligibleBulkItems.length === 0}
                    class="h-8 cursor-pointer bg-emerald-700 px-3 text-xs text-white hover:bg-emerald-800"
                    onclick={runBulkApprove}
                >
                    {busy ? 'Memproses…' : 'Ya, Setujui Semua'}
                </Button>
            </div>
        </div>
    </div>
{/if}

<!-- Request Consent Confirmation Modal -->
{#if consentModalOpen}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
        aria-labelledby="request-consent-title"
    >
        <div class="w-full max-w-md rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 id="request-consent-title" class="text-sm font-semibold text-foreground">
                Kirim Permintaan Perizinan
            </h3>
            <p class="mt-1.5 text-xs leading-relaxed text-muted-foreground">
                Karyawan terpilih akan menerima notifikasi dan wajib menyetujui ulang halaman Persetujuan Data Pribadi (GPS, Kamera, SKD) saat membuka aplikasi.
            </p>

            <div class="mt-3.5 space-y-2.5 text-xs">
                <label class="flex cursor-pointer items-center gap-2 rounded-xl border border-border bg-background px-3 py-2.5">
                    <input
                        type="radio"
                        name="consent_scope"
                        value="all"
                        bind:group={consentScope}
                        class="accent-primary"
                    />
                    <span class="font-medium text-foreground">Semua karyawan aktif</span>
                </label>

                <label class="flex cursor-pointer items-center gap-2 rounded-xl border border-border bg-background px-3 py-2.5">
                    <input
                        type="radio"
                        name="consent_scope"
                        value="user"
                        bind:group={consentScope}
                        class="accent-primary"
                    />
                    <span class="font-medium text-foreground">Karyawan tertentu</span>
                </label>

                {#if consentScope === 'user'}
                    <div class="pt-0.5">
                        <label class="block text-xs">
                            <span class="mb-1 block font-medium text-foreground">
                                Pilih karyawan
                            </span>
                            <select
                                bind:value={consentUserId}
                                class="h-9 w-full rounded-[10px] border border-input bg-background px-2.5 text-xs text-foreground"
                            >
                                <option value="">— Pilih karyawan aktif —</option>
                                {#each consentEligibleEmployees as emp (emp.user_id)}
                                    <option value={emp.user_id}>
                                        {emp.nik} — {emp.name} ({emp.branch})
                                    </option>
                                {/each}
                            </select>
                        </label>
                    </div>
                {/if}
            </div>

            {#if consentError}
                <div
                    role="alert"
                    class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {consentError}
                </div>
            {/if}

            <div class="mt-4 flex justify-end gap-2">
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    disabled={consentBusy}
                    class="h-8 cursor-pointer px-3 text-xs"
                    onclick={() => {
                        consentModalOpen = false;
                        consentError = null;
                    }}
                >
                    Batal
                </Button>
                <Button
                    type="button"
                    size="sm"
                    disabled={consentBusy || (consentScope === 'user' && !consentUserId)}
                    class="h-8 cursor-pointer bg-primary px-3 text-xs text-primary-foreground hover:bg-[#4E2E17] dark:hover:bg-primary/90"
                    onclick={() => void submitConsentRequest()}
                >
                    {consentBusy ? 'Mengirim…' : 'Kirim Permintaan'}
                </Button>
            </div>
        </div>
    </div>
{/if}
