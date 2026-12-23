<script module lang="ts">
    export const layout = {
        breadcrumbs: [
            {
                title: 'Rekap Harian',
                href: '/admin/rekap-harian',
            },
        ],
    };
</script>

<script lang="ts">
    import { Link, page, router } from '@inertiajs/svelte';
    import { onDestroy, untrack } from 'svelte';
    import { SvelteURL } from 'svelte/reactivity';
    import Download from '@lucide/svelte/icons/download';
    import ExternalLink from '@lucide/svelte/icons/external-link';
    import Eye from '@lucide/svelte/icons/eye';
    import RotateCcw from '@lucide/svelte/icons/rotate-ccw';
    import Search from '@lucide/svelte/icons/search';
    import X from '@lucide/svelte/icons/x';
    import AttendanceDetailModal, {
        fetchRecapDetail,
        verificationLabel,
        type AttendanceDetailItem,
    } from '@/components/admin/AttendanceDetailModal.svelte';
    import ExportReportModal, {
        type ExportFilterOption,
    } from '@/components/admin/ExportReportModal.svelte';
    import RowActionMenu from '@/components/admin/RowActionMenu.svelte';
    import AppHead from '@/components/AppHead.svelte';
    import InfoTooltip from '@/components/InfoTooltip.svelte';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import { getStatusHint } from '@/lib/statusHints';
    import { readXsrfToken } from '@/lib/gpsClient';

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
        attendance_status: string;
        verification_status: string;
        flags: string[];
        source: string;
    };

    type DailyVisitRow = {
        id: number;
        user_id: number;
        nik: string;
        name: string;
        branch: string | null;
        outlet_name: string;
        outlet_code: string | null;
        activity_category: string | null;
        activity_categories?: string[];
        visit_in: string | null;
        visit_out: string | null;
        visit_status: string;
        is_within_radius: boolean;
        radius_label: string;
        distance_m: number | null;
        visit_in_notes: string | null;
        visit_out_notes: string | null;
        visit_date?: string;
        flags?: string[];
        verification_status?: string;
        is_watch?: boolean;
        is_free?: boolean;
        default_place_name?: string | null;
    };

    type VisitDetailData = DailyVisitRow & {
        activity_categories?: string[];
        visit_date: string;
        visit_in_at: string | null;
        visit_out_at: string | null;
        visit_in_photo_url: string | null;
        visit_out_photo_url: string | null;
        visit_in_lat: number | null;
        visit_in_lng: number | null;
        visit_out_lat: number | null;
        visit_out_lng: number | null;
        outlet_address: string | null;
        outlet_radius_m: number | null;
        cancel_reason: string | null;
        cancelled_at: string | null;
    };

    type RecapTab = 'clock' | 'visit';

    let {
        selectedDate,
        todayDate,
        dailyRecap,
        dailyVisits = [],
        watchVisits = [],
        offices = [],
        divisions = [],
    }: {
        selectedDate: string;
        todayDate: string;
        dailyRecap: RecapRow[];
        dailyVisits?: DailyVisitRow[];
        watchVisits?: DailyVisitRow[];
        offices?: ExportFilterOption[];
        divisions?: ExportFilterOption[];
    } = $props();

    let exportModalOpen = $state(false);
    let exportNotice = $state<string | null>(null);

    let activeTab = $state<RecapTab>('clock');

    // Clock filters
    let filterDate = $derived(selectedDate);
    let clockSearch = $state('');
    let filterBranch = $state('');
    let filterRole = $state('');
    let filterStatus = $state('');

    // Visit filters
    let visitSearch = $state('');
    let visitBranchFilter = $state('');
    let visitCategoryFilter = $state('');
    let visitRadiusFilter = $state<'' | 'in' | 'out'>('');
    let visitStatusFilter = $state('');
    let visitWatchFilter = $state<'' | 'watch'>('');

    const currentUserId = $derived(page.props.auth.user?.id ?? 0);
    let selectedWatchIds = $state<number[]>([]);
    let watchBusy = $state(false);
    let watchError = $state<string | null>(null);
    let watchDialog = $state<{ row: DailyVisitRow; mode: 'retract' | 'promote' } | null>(null);
    let watchReason = $state('');
    let bulkReason = $state('');
    let promoteName = $state('');
    let promoteAddress = $state('');
    let promoteRadius = $state(100);

    $effect(() => {
        const parsed = new SvelteURL(page.url, 'http://localhost');
        const tabParam = parsed.searchParams.get('tab');
        if (tabParam === 'visit' || tabParam === 'clock') {
            untrack(() => {
                activeTab = tabParam;
            });
        }
    });

    function switchTab(nextTab: RecapTab) {
        activeTab = nextTab;
        if (typeof window !== 'undefined') {
            const url = new SvelteURL(window.location.href);
            url.searchParams.set('tab', nextTab);
            window.history.replaceState(window.history.state, '', url.toString());
        }
    }

    const branches = $derived(
        Array.from(new Set(dailyRecap.map((r) => r.branch))).sort(),
    );

    const visitBranches = $derived(
        Array.from(
            new Set(
                dailyVisits
                    .map((v) => v.branch)
                    .filter((b): b is string => Boolean(b)),
            ),
        ).sort(),
    );

    function visitCategoriesOf(row: {
        activity_categories?: string[];
        activity_category?: string | null;
    }): string[] {
        if (Array.isArray(row.activity_categories)) {
            return row.activity_categories.filter(
                (part) => part !== '' && part !== '-',
            );
        }
        if (row.activity_category && row.activity_category !== '-') {
            return [row.activity_category];
        }
        return [];
    }

    const visitCategories = $derived(
        Array.from(
            new Set(dailyVisits.flatMap((v) => visitCategoriesOf(v))),
        ).sort(),
    );

    const filteredRecap = $derived(
        dailyRecap.filter((r) => {
            if (clockSearch.trim()) {
                const q = clockSearch.trim().toLowerCase();
                if (!r.name.toLowerCase().includes(q) && !r.nik.toLowerCase().includes(q)) {
                    return false;
                }
            }
            if (filterBranch && r.branch !== filterBranch) return false;
            if (filterRole && r.role !== filterRole) return false;
            if (filterStatus && !r.attendance_status.includes(filterStatus))
                return false;
            return true;
        }),
    );

    const activeClockFilterCount = $derived(
        [
            clockSearch.trim() !== '',
            filterBranch !== '',
            filterRole !== '',
            filterStatus !== '',
        ].filter(Boolean).length,
    );

    const activeVisitFilterCount = $derived(
        [
            visitSearch.trim() !== '',
            visitBranchFilter !== '',
            visitCategoryFilter !== '',
            visitRadiusFilter !== '',
            visitStatusFilter !== '',
            visitWatchFilter !== '',
        ].filter(Boolean).length,
    );

    const sourceVisits = $derived(visitWatchFilter === 'watch' ? watchVisits : dailyVisits);

    const filteredVisits = $derived(
        sourceVisits.filter((v) => {
            if (visitBranchFilter && v.branch !== visitBranchFilter) return false;
            if (
                visitCategoryFilter &&
                !visitCategoriesOf(v).includes(visitCategoryFilter)
            ) {
                return false;
            }
            if (visitRadiusFilter === 'in' && !v.is_within_radius) return false;
            if (visitRadiusFilter === 'out' && v.is_within_radius) return false;
            if (visitStatusFilter && v.visit_status !== visitStatusFilter)
                return false;
            if (visitSearch.trim()) {
                const q = visitSearch.trim().toLowerCase();
                if (
                    !v.name.toLowerCase().includes(q) &&
                    !v.nik.toLowerCase().includes(q) &&
                    !v.outlet_name.toLowerCase().includes(q) &&
                    !(v.outlet_code ?? '').toLowerCase().includes(q)
                ) {
                    return false;
                }
            }
            return true;
        }),
    );

    async function postWatch(url: string, payload: Record<string, unknown>): Promise<string | null> {
        try {
            const res = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify(payload),
            });
            if (res.ok) {
                selectedWatchIds = [];
                bulkReason = '';
                router.reload();
                return null;
            }
            const data = (await res.json().catch(() => ({}))) as { message?: string; errors?: Record<string, string[]> };
            return (data.errors ? Object.values(data.errors).flat()[0] : undefined) ?? data.message ?? 'Aksi gagal diproses.';
        } catch {
            return 'Koneksi bermasalah. Coba lagi.';
        }
    }

    async function dismissWatchRows(ids: number[]): Promise<void> {
        if (ids.length === 0 || watchBusy) return;
        watchBusy = true;
        watchError = await postWatch('/admin/visits/bulk-watch', { ids, action: 'dismiss' });
        watchBusy = false;
    }

    async function retractWatchRows(ids: number[], reason: string): Promise<void> {
        if (ids.length === 0 || watchBusy) return;
        if (reason.trim().length < 3) {
            watchError = 'Alasan minimal 3 karakter.';
            return;
        }
        watchBusy = true;
        watchError = await postWatch('/admin/visits/bulk-watch', { ids, action: 'retract', reject_reason: reason.trim() });
        watchBusy = false;
    }

    function openWatchDialog(row: DailyVisitRow, mode: 'retract' | 'promote'): void {
        watchDialog = { row, mode };
        watchError = null;
        watchReason = '';
        promoteName = row.default_place_name ?? row.outlet_name;
        promoteAddress = '';
        promoteRadius = 100;
    }

    async function submitWatchDialog(): Promise<void> {
        if (!watchDialog || watchBusy) return;
        const { row, mode } = watchDialog;
        if (mode === 'retract') {
            if (watchReason.trim().length < 3) { watchError = 'Alasan minimal 3 karakter.'; return; }
            watchBusy = true;
            watchError = await postWatch(`/admin/visits/${row.id}/review`, { decision: 'REJECTED', reject_reason: watchReason.trim() });
            watchBusy = false;
            if (watchError === null) watchDialog = null;
            return;
        }
        if (promoteName.trim().length < 3 || promoteAddress.trim().length < 3) { watchError = 'Nama dan alamat minimal 3 karakter.'; return; }
        watchBusy = true;
        watchError = await postWatch(`/admin/visits/${row.id}/promote-place`, { name: promoteName.trim(), address: promoteAddress.trim(), radius_m: promoteRadius });
        watchBusy = false;
        if (watchError === null) watchDialog = null;
    }

    function toggleWatchSelect(id: number, checked: boolean): void {
        selectedWatchIds = checked ? [...selectedWatchIds, id] : selectedWatchIds.filter((x) => x !== id);
    }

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

    function visitStatusBadgeClass(status: string): string {
        if (status === 'COMPLETED') {
            return `${badgeBase} text-emerald-800 bg-emerald-50 border-emerald-200 dark:text-emerald-300 dark:bg-emerald-950/50 dark:border-emerald-800/60`;
        }
        if (status === 'CANCELLED') {
            return `${badgeBase} text-red-700 bg-red-50 border-red-200 dark:text-red-300 dark:bg-red-950/50 dark:border-red-800/60`;
        }
        return `${badgeBase} text-amber-800 bg-amber-50 border-amber-200 dark:text-amber-300 dark:bg-amber-950/50 dark:border-amber-800/60`;
    }

    function visitStatusLabel(status: string): string {
        if (status === 'IN_PROGRESS') return 'Berlangsung';
        if (status === 'COMPLETED') return 'Selesai';
        if (status === 'AUTO_CLOSED') return 'Ditutup otomatis';
        if (status === 'CANCELLED') return 'Dibatalkan';
        return status;
    }

    function radiusBadgeClass(isWithin: boolean): string {
        if (isWithin) {
            return `${badgeBase} text-emerald-800 bg-emerald-50 border-emerald-200 dark:text-emerald-300 dark:bg-emerald-950/50 dark:border-emerald-800/60`;
        }
        return `${badgeBase} text-amber-800 bg-amber-50 border-amber-200 dark:text-amber-300 dark:bg-amber-950/50 dark:border-amber-800/60`;
    }

    function mapsUrl(lat: number | null, lng: number | null): string | null {
        if (lat === null || lng === null) return null;
        return `https://www.google.com/maps?q=${lat},${lng}`;
    }

    function formatIsoDateTime(value: string | null): string {
        if (!value) return '—';
        const d = new Date(value);
        if (Number.isNaN(d.getTime())) return value;
        return new Intl.DateTimeFormat('id-ID', {
            dateStyle: 'medium',
            timeStyle: 'short',
        }).format(d);
    }

    function applyDateFilter() {
        if (!filterDate) {
            filterDate = todayDate;
            if (selectedDate !== todayDate) {
                router.get('/admin/rekap-harian', {
                    date: todayDate,
                    tab: activeTab,
                });
            }
            return;
        }
        if (filterDate !== selectedDate) {
            router.get('/admin/rekap-harian', {
                date: filterDate,
                tab: activeTab,
            });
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

    let visitDetailOpen = $state(false);
    let visitDetailLoading = $state(false);
    let visitDetailError = $state<string | null>(null);
    let visitDetailSubject = $state<string | null>(null);
    let visitDetail = $state<VisitDetailData | null>(null);
    let visitDetailController: AbortController | null = null;

    function closeVisitDetailModal() {
        visitDetailController?.abort();
        visitDetailController = null;
        visitDetailOpen = false;
        visitDetailLoading = false;
        visitDetailError = null;
        visitDetailSubject = null;
        visitDetail = null;
    }

    async function openVisitDetail(row: DailyVisitRow) {
        visitDetailController?.abort();
        const controller = new AbortController();
        visitDetailController = controller;

        visitDetail = null;
        visitDetailError = null;
        visitDetailSubject = `${row.nik} — ${row.name} · ${row.outlet_name}`;
        visitDetailLoading = true;
        visitDetailOpen = true;

        try {
            const res = await fetch(`/admin/recap/visit-detail/${row.id}`, {
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                },
                signal: controller.signal,
            });
            if (controller.signal.aborted) return;

            const data = (await res.json().catch(() => ({}))) as VisitDetailData & {
                message?: string;
            };

            if (!res.ok) {
                visitDetailError =
                    data.message ?? 'Gagal memuat detail kunjungan.';
                return;
            }

            visitDetail = data;
        } catch (err) {
            if ((err as { name?: string })?.name === 'AbortError') return;
            visitDetailError = 'Koneksi bermasalah. Gagal memuat detail kunjungan.';
        } finally {
            if (visitDetailController === controller) {
                visitDetailLoading = false;
            }
        }
    }

    onDestroy(() => {
        detailController?.abort();
        visitDetailController?.abort();
    });
</script>

<AppHead title="Rekap Harian" />

<div class="flex flex-1 flex-col gap-5 p-6 text-foreground">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-2xl leading-8 font-medium text-foreground">
                Rekap kehadiran &amp; kunjungan harian
            </h1>
            <p class="mt-1.5 text-xs text-muted-foreground">
                Periode: <span class="tabular-nums">{selectedDate}</span> ·
                {#if activeTab === 'clock'}
                    Menampilkan {filteredRecap.length} dari {dailyRecap.length} karyawan
                {:else}
                    Menampilkan {filteredVisits.length} dari {dailyVisits.length} kunjungan
                {/if}
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <Button
                type="button"
                size="sm"
                class="h-10 cursor-pointer rounded-[10px] bg-primary px-4 text-xs font-medium text-primary-foreground hover:bg-[#4E2E17] dark:hover:bg-primary/90"
                onclick={() => {
                    exportNotice = null;
                    exportModalOpen = true;
                }}
            >
                <Download class="mr-1.5 size-3.5" strokeWidth={1.5} />
                Ekspor Laporan
            </Button>
            <Link
                href={`/admin/dashboard?date=${selectedDate}`}
                class="inline-flex h-10 items-center rounded-[10px] border border-border bg-card px-4 text-xs font-medium text-foreground transition-colors hover:border-primary/40"
            >
                Kembali ke dashboard
            </Link>
        </div>
    </div>

    {#if exportNotice}
        <div
            role="status"
            class="rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300"
        >
            {exportNotice}
        </div>
    {/if}

    <!-- Tabs -->
    <div class="flex flex-wrap gap-1.5 rounded-2xl border border-border bg-card p-2">
        <button
            type="button"
            class={`cursor-pointer rounded-full px-4 py-1.5 text-xs font-medium transition-colors ${
                activeTab === 'clock'
                    ? 'bg-primary text-primary-foreground'
                    : 'text-muted-foreground hover:bg-muted hover:text-foreground'
            }`}
            onclick={() => switchTab('clock')}
        >
            Kehadiran · {dailyRecap.length}
        </button>
        <button
            type="button"
            class={`cursor-pointer rounded-full px-4 py-1.5 text-xs font-medium transition-colors ${
                activeTab === 'visit'
                    ? 'bg-primary text-primary-foreground'
                    : 'text-muted-foreground hover:bg-muted hover:text-foreground'
            }`}
            onclick={() => switchTab('visit')}
        >
            Kunjungan · {dailyVisits.length}
        </button>
    </div>

    {#if activeTab === 'clock'}
        <section class="rounded-2xl border border-border bg-card">
        <div class="flex flex-wrap items-center gap-2 border-b border-border p-3">
            <div class="relative min-w-44 flex-1">
                <Search class="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground" />
                <Input
                    bind:value={clockSearch}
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
                class="h-8 w-36 rounded-lg bg-background text-xs tabular-nums"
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

            <div class="ml-auto flex items-center">
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    disabled={activeClockFilterCount === 0}
                    class="h-8 cursor-pointer rounded-lg px-2.5 text-xs disabled:cursor-not-allowed disabled:opacity-45"
                    onclick={() => {
                        clockSearch = '';
                        filterBranch = '';
                        filterRole = '';
                        filterStatus = '';
                    }}
                >
                    <RotateCcw class="mr-1 size-3" />
                    Reset Filter
                </Button>
            </div>
        </div>

        <div class="overflow-x-auto">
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
                    {#each filteredRecap as row (row.user_id)}
                        {@const attHint = getStatusHint(row.attendance_status)}
                        {@const verHint = getStatusHint(row.verification_status)}
                        <tr
                            class="group cursor-pointer transition-colors hover:bg-muted"
                            tabindex="0"
                            onclick={() => openRecapDetail(row)}
                            onkeydown={(e) => {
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
                                <span class={statusBadgeClass(row.verification_status)}>
                                    <span>{verificationLabel(row.verification_status)}</span>
                                    {#if verHint}
                                        <InfoTooltip
                                            text={verHint}
                                            label="Info {verificationLabel(row.verification_status)}"
                                        />
                                    {/if}
                                </span>
                            </td>
                        </tr>
                    {:else}
                        <tr>
                            <td colspan="8" class="px-4 py-6 text-center text-xs text-muted-foreground">
                                Tidak ada karyawan yang cocok dengan filter.
                            </td>
                        </tr>
                    {/each}
                </tbody>
            </table>
        </div>

        {#if filteredRecap.length > 0}
            <div class="border-t border-border px-4 py-3 text-xs text-muted-foreground">
                <span class="tabular-nums">
                    Menampilkan semua {filteredRecap.length} karyawan
                </span>
            </div>
        {/if}
    </section>
    {:else}
        <section class="rounded-2xl border border-border bg-card">
            <div class="flex flex-wrap items-center gap-2 border-b border-border p-3">
                <div class="relative min-w-44 flex-1">
                    <Search class="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground" />
                    <Input
                        bind:value={visitSearch}
                        placeholder="Cari nama, ID, atau toko…"
                        class="h-8 rounded-lg bg-background pl-8 text-xs text-foreground"
                    />
                </div>

                <div class="inline-flex items-center rounded-lg border border-border bg-background p-0.5 text-[11px]">
                    {#each [
                        { val: '', label: 'Semua Radius' },
                        { val: 'in', label: 'Dalam Radius' },
                        { val: 'out', label: 'Luar Radius' },
                    ] as pill (pill.val)}
                        <button
                            type="button"
                            onclick={() => (visitRadiusFilter = pill.val as '' | 'in' | 'out')}
                            class="cursor-pointer rounded-md px-2 py-1 font-medium transition-colors {visitRadiusFilter === pill.val
                                ? 'bg-primary text-primary-foreground'
                                : 'text-muted-foreground hover:text-foreground'}"
                        >
                            {pill.label}
                        </button>
                    {/each}
                </div>

                <Input
                    type="date"
                    bind:value={filterDate}
                    max={todayDate}
                    onchange={applyDateFilter}
                    aria-label="Tanggal rekap"
                    class="h-8 w-36 rounded-lg bg-background text-xs tabular-nums"
                />
                <select
                    bind:value={visitBranchFilter}
                    aria-label="Filter cabang"
                    class="h-8 rounded-lg border border-input bg-background px-2.5 text-xs text-foreground"
                >
                    <option value="">Semua Cabang</option>
                    {#each visitBranches as branch (branch)}
                        <option value={branch}>{branch}</option>
                    {/each}
                </select>
                <select
                    bind:value={visitCategoryFilter}
                    aria-label="Filter kategori"
                    class="h-8 rounded-lg border border-input bg-background px-2.5 text-xs text-foreground"
                >
                    <option value="">Semua Kategori</option>
                    {#each visitCategories as category (category)}
                        <option value={category}>{category}</option>
                    {/each}
                </select>
                <select
                    bind:value={visitStatusFilter}
                    aria-label="Filter status kunjungan"
                    class="h-8 rounded-lg border border-input bg-background px-2.5 text-xs text-foreground"
                >
                    <option value="">Semua Status</option>
                    <option value="IN_PROGRESS">Berlangsung</option>
                    <option value="COMPLETED">Selesai</option>
                    <option value="AUTO_CLOSED">Ditutup Otomatis</option>
                    <option value="CANCELLED">Dibatalkan</option>
                </select>
                <select
                    bind:value={visitWatchFilter}
                    aria-label="Filter perlu dicek"
                    onchange={() => (selectedWatchIds = [])}
                    class="h-8 rounded-lg border border-input bg-background px-2.5 text-xs text-foreground"
                >
                    <option value="">Semua Kunjungan</option>
                    <option value="watch">Perlu dicek ({watchVisits.length})</option>
                </select>

                <div class="ml-auto flex items-center">
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        disabled={activeVisitFilterCount === 0}
                        class="h-8 cursor-pointer rounded-lg px-2.5 text-xs disabled:cursor-not-allowed disabled:opacity-45"
                        onclick={() => {
                            visitSearch = '';
                            visitBranchFilter = '';
                            visitCategoryFilter = '';
                            visitRadiusFilter = '';
                            visitStatusFilter = '';
                            visitWatchFilter = '';
                            selectedWatchIds = [];
                        }}
                    >
                        <RotateCcw class="mr-1 size-3" />
                        Reset Filter
                    </Button>
                </div>
            </div>

            {#if visitWatchFilter === 'watch'}
                <div class="flex flex-wrap items-center gap-2 border-b border-border bg-amber-50 px-4 py-2.5 text-xs text-amber-900 dark:bg-amber-950/40 dark:text-amber-200">
                    <span class="font-medium">Perlu dicek (14 hari terakhir, sudah disetujui otomatis).</span>
                    <span>Tutup untuk menghapus tanda perlu dicek tanpa mengubah status disetujui.</span>
                    <span class="ml-auto flex flex-wrap items-center gap-1.5">
                        <Input bind:value={bulkReason} placeholder="Alasan tarik massal (min. 3 karakter)" maxlength={500} class="h-7 w-52 rounded-lg bg-background text-xs" />
                        <Button type="button" size="sm" variant="outline" disabled={selectedWatchIds.length === 0 || watchBusy} class="h-7 cursor-pointer rounded-lg px-2.5 text-xs" onclick={() => void dismissWatchRows(selectedWatchIds)}>Tutup terpilih ({selectedWatchIds.length})</Button>
                        <Button type="button" size="sm" variant="outline" disabled={selectedWatchIds.length === 0 || watchBusy} class="h-7 cursor-pointer rounded-lg border-red-300 px-2.5 text-xs text-red-700 hover:bg-red-50 dark:border-red-800/60 dark:text-red-300" onclick={() => void retractWatchRows(selectedWatchIds, bulkReason)}>Tarik terpilih</Button>
                    </span>
                </div>
            {/if}
            {#if watchError}
                <div role="alert" class="border-b border-border bg-red-50 px-4 py-2 text-xs text-red-700 dark:bg-red-950/50 dark:text-red-300">{watchError}</div>
            {/if}

            <div class="overflow-x-auto">
                <div class="border-b border-border px-4 py-3">
                    <h2 class="text-base font-medium text-foreground">
                        Rekap kunjungan harian ({filteredVisits.length})
                    </h2>
                </div>
                <table class="w-full text-left">
                    <thead>
                        <tr class="h-10 bg-background text-xs font-medium text-muted-foreground">
                            <th class="w-10 px-3 font-medium">
                                {#if visitWatchFilter === 'watch'}
                                    <input type="checkbox" aria-label="Pilih semua perlu dicek" checked={filteredVisits.length > 0 && filteredVisits.every((v) => !v.is_watch || selectedWatchIds.includes(v.id))} onchange={(e) => { const ids = filteredVisits.filter((v) => v.is_watch).map((v) => v.id); selectedWatchIds = e.currentTarget.checked ? ids : []; }} />
                                {/if}
                            </th>
                            <th class="px-3 font-medium">Karyawan</th>
                            <th class="px-3 font-medium">Cabang</th>
                            <th class="px-3 font-medium">Outlet</th>
                            <th class="px-3 font-medium">Kategori</th>
                            <th class="px-3 font-medium">Visit-In / Out</th>
                            <th class="px-3 font-medium">Radius</th>
                            <th class="px-3 font-medium">Status</th>
                            <th class="px-3 text-right font-medium">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border text-[13px] text-foreground">
                        {#each filteredVisits as v (v.id)}
                            {@const radiusHint = !v.is_within_radius
                                ? getStatusHint('OUT_OF_RADIUS')
                                : null}
                            {@const visitHint = getStatusHint(v.visit_status)}
                            <tr class="transition-colors hover:bg-muted/40">
                                <td class="px-3 py-2.5">
                                    {#if v.is_watch}
                                        <input type="checkbox" aria-label="Pilih kunjungan perlu dicek" checked={selectedWatchIds.includes(v.id)} onchange={(e) => toggleWatchSelect(v.id, e.currentTarget.checked)} />
                                    {/if}
                                </td>
                                <td class="px-3 py-2.5 whitespace-nowrap">
                                    <span class="font-mono text-xs tabular-nums text-muted-foreground">
                                        {v.nik}
                                    </span>
                                    <span class="ml-1.5 font-medium text-foreground">
                                        {v.name}
                                    </span>
                                </td>
                                <td class="px-3 py-2.5 text-xs text-muted-foreground">
                                    {v.branch ?? '—'}
                                </td>
                                <td class="px-3 py-2.5 text-xs">
                                    <p class="font-medium text-foreground">{v.outlet_name}</p>
                                    {#if v.outlet_code}
                                        <p class="font-mono text-[11px] text-muted-foreground">
                                            {v.outlet_code}
                                        </p>
                                    {/if}
                                </td>
                                <td class="px-3 py-2.5 text-xs text-muted-foreground">
                                    {visitCategoriesOf(v).join(', ') || '—'}
                                </td>
                                <td class="px-3 py-2.5 font-mono text-xs whitespace-nowrap tabular-nums">
                                    {v.visit_in ?? '-'} — {v.visit_out ?? '-'}
                                    {#if visitWatchFilter === 'watch' && v.visit_date}
                                        <div class="text-[11px] text-muted-foreground">{v.visit_date}</div>
                                    {/if}
                                </td>
                                <td class="px-3 py-2.5 text-xs">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <span class={radiusBadgeClass(v.is_within_radius)}>
                                            <span>{v.radius_label}</span>
                                            {#if radiusHint}
                                                <InfoTooltip text={radiusHint} label="Info {v.radius_label}" />
                                            {/if}
                                        </span>
                                        {#if v.distance_m !== null}
                                            <span class="font-mono text-[11px] tabular-nums text-muted-foreground">
                                                {v.distance_m} m
                                            </span>
                                        {/if}
                                    </div>
                                </td>
                                <td class="px-3 py-2.5">
                                    {#if v.is_watch}
                                        <span class="{badgeBase} mb-1 border-amber-300 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300">Perlu dicek</span>
                                        <br />
                                    {/if}
                                    <span class={visitStatusBadgeClass(v.visit_status)}>
                                        <span>{visitStatusLabel(v.visit_status)}</span>
                                        {#if visitHint}
                                            <InfoTooltip
                                                text={visitHint}
                                                label="Info {visitStatusLabel(v.visit_status)}"
                                            />
                                        {/if}
                                    </span>
                                </td>
                                <td class="px-3 py-2.5 text-right whitespace-nowrap">
                                    <RowActionMenu
                                        items={[
                                            {
                                                label: 'Lihat Detail',
                                                icon: Eye,
                                                onclick: () => void openVisitDetail(v),
                                            },
                                            ...(v.is_watch && v.user_id !== currentUserId
                                                ? [
                                                      {
                                                          label: 'Tutup (selesai dicek)',
                                                          icon: X,
                                                          onclick: () => void dismissWatchRows([v.id]),
                                                      },
                                                      {
                                                          label: 'Tarik kembali',
                                                          icon: RotateCcw,
                                                          variant: 'danger' as const,
                                                          onclick: () => openWatchDialog(v, 'retract'),
                                                      },
                                                  ]
                                                : []),
                                            ...(v.is_watch && v.is_free && v.user_id !== currentUserId
                                                ? [
                                                      {
                                                          label: 'Jadikan tempat terdaftar',
                                                          icon: Eye,
                                                          onclick: () => openWatchDialog(v, 'promote'),
                                                      },
                                                  ]
                                                : []),
                                        ]}
                                    />
                                </td>
                            </tr>
                        {:else}
                            <tr>
                                <td colspan="9" class="px-4 py-6 text-center text-xs text-muted-foreground">
                                    Tidak ada data kunjungan yang sesuai filter.
                                </td>
                            </tr>
                        {/each}
                    </tbody>
                </table>
            </div>

            {#if filteredVisits.length > 0}
                <div class="border-t border-border px-4 py-3 text-xs text-muted-foreground">
                    <span class="tabular-nums">
                        Menampilkan {filteredVisits.length} kunjungan
                    </span>
                </div>
            {/if}
        </section>
    {/if}
</div>

{#if visitDetailOpen}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
        aria-labelledby="visit-detail-title"
    >
        <div
            class="max-h-[92vh] w-full max-w-2xl overflow-y-auto rounded-2xl border border-border bg-card p-5 text-foreground shadow-xl"
        >
            <div class="mb-4 flex items-start justify-between gap-3 border-b border-border pb-3">
                <div>
                    <h3 id="visit-detail-title" class="text-base font-semibold">
                        Detail Kunjungan Toko
                    </h3>
                    {#if visitDetailSubject}
                        <p class="text-xs text-muted-foreground">{visitDetailSubject}</p>
                    {/if}
                </div>
                <button
                    type="button"
                    aria-label="Tutup detail kunjungan"
                    class="rounded-md p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                    onclick={closeVisitDetailModal}
                >
                    <X class="size-4" />
                </button>
            </div>

            {#if visitDetailLoading}
                <p class="py-8 text-center text-xs text-muted-foreground">
                    Memuat detail kunjungan…
                </p>
            {:else if visitDetailError}
                <div
                    role="alert"
                    class="rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {visitDetailError}
                </div>
            {:else if visitDetail}
                {@const inMap = mapsUrl(visitDetail.visit_in_lat, visitDetail.visit_in_lng)}
                {@const outMap = mapsUrl(visitDetail.visit_out_lat, visitDetail.visit_out_lng)}
                {@const detailCats = visitCategoriesOf(visitDetail)}
                {@const detailVisitHint = getStatusHint(visitDetail.visit_status)}
                {@const detailRadiusHint = !visitDetail.is_within_radius
                    ? getStatusHint('OUT_OF_RADIUS')
                    : null}
                <div class="space-y-4 text-xs">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class={visitStatusBadgeClass(visitDetail.visit_status)}>
                            <span>{visitStatusLabel(visitDetail.visit_status)}</span>
                            {#if detailVisitHint}
                                <InfoTooltip
                                    text={detailVisitHint}
                                    label="Info {visitStatusLabel(visitDetail.visit_status)}"
                                />
                            {/if}
                        </span>
                        <span class={radiusBadgeClass(visitDetail.is_within_radius)}>
                            <span>
                                {visitDetail.radius_label}
                                {#if visitDetail.distance_m !== null}
                                    · {visitDetail.distance_m} m
                                {/if}
                            </span>
                            {#if detailRadiusHint}
                                <InfoTooltip text={detailRadiusHint} label="Info {visitDetail.radius_label}" />
                            {/if}
                        </span>
                    </div>

                    <dl class="grid grid-cols-1 gap-x-4 gap-y-2.5 rounded-xl border border-border bg-background p-3.5 sm:grid-cols-2">
                        <div>
                            <dt class="text-muted-foreground">Karyawan</dt>
                            <dd class="mt-0.5 font-medium">
                                <span class="font-mono text-muted-foreground">{visitDetail.nik}</span> — {visitDetail.name}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">Cabang</dt>
                            <dd class="mt-0.5 font-medium">{visitDetail.branch ?? '—'}</dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">Toko</dt>
                            <dd class="mt-0.5 font-medium">
                                {visitDetail.outlet_name}
                                {#if visitDetail.outlet_code}
                                    <span class="font-mono text-muted-foreground">({visitDetail.outlet_code})</span>
                                {/if}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">Radius Outlet</dt>
                            <dd class="mt-0.5 font-mono font-medium tabular-nums">
                                {visitDetail.outlet_radius_m !== null ? `${visitDetail.outlet_radius_m} m` : '—'}
                            </dd>
                        </div>
                        <div class="sm:col-span-2">
                            <dt class="text-muted-foreground">Alamat Outlet</dt>
                            <dd class="mt-0.5 font-medium">{visitDetail.outlet_address ?? '—'}</dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">Kategori Aktivitas</dt>
                            <dd class="mt-1">
                                {#if detailCats.length > 0}
                                    <div class="flex flex-wrap gap-1.5">
                                        {#each detailCats as cat (cat)}
                                            <span
                                                class="{badgeBase} border-primary/25 bg-muted text-primary dark:border-[#e8b882]/30 dark:text-[#e8b882]"
                                            >
                                                {cat}
                                            </span>
                                        {/each}
                                    </div>
                                {:else}
                                    <span class="font-medium">-</span>
                                {/if}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">Waktu Visit-In / Out</dt>
                            <dd class="mt-0.5 font-mono font-medium tabular-nums">
                                {visitDetail.visit_in ?? '-'} — {visitDetail.visit_out ?? '-'}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">Koordinat Visit-In</dt>
                            <dd class="mt-0.5 font-mono tabular-nums">
                                {#if visitDetail.visit_in_lat !== null && visitDetail.visit_in_lng !== null}
                                    <span>{visitDetail.visit_in_lat}, {visitDetail.visit_in_lng}</span>
                                    {#if inMap}
                                        <a
                                            href={inMap}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="ml-1.5 inline-flex items-center gap-0.5 font-sans font-medium text-primary underline underline-offset-2 dark:text-[#e8b882]"
                                        >
                                            Maps <ExternalLink class="size-3" />
                                        </a>
                                    {/if}
                                {:else}
                                    —
                                {/if}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">Koordinat Visit-Out</dt>
                            <dd class="mt-0.5 font-mono tabular-nums">
                                {#if visitDetail.visit_out_lat !== null && visitDetail.visit_out_lng !== null}
                                    <span>{visitDetail.visit_out_lat}, {visitDetail.visit_out_lng}</span>
                                    {#if outMap}
                                        <a
                                            href={outMap}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="ml-1.5 inline-flex items-center gap-0.5 font-sans font-medium text-primary underline underline-offset-2 dark:text-[#e8b882]"
                                        >
                                            Maps <ExternalLink class="size-3" />
                                        </a>
                                    {/if}
                                {:else}
                                    —
                                {/if}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">Catatan Visit-In</dt>
                            <dd class="mt-0.5 font-medium">{visitDetail.visit_in_notes ?? '—'}</dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">Catatan Visit-Out</dt>
                            <dd class="mt-0.5 font-medium">{visitDetail.visit_out_notes ?? '—'}</dd>
                        </div>
                    </dl>

                    {#if visitDetail.visit_status === 'CANCELLED'}
                        <div class="rounded-xl border border-red-200 bg-red-50 p-3 text-xs text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300">
                            <p class="font-semibold">Kunjungan Dibatalkan</p>
                            <p class="mt-1">Alasan: {visitDetail.cancel_reason ?? '—'}</p>
                            <p class="mt-0.5 tabular-nums">
                                Waktu batal: {formatIsoDateTime(visitDetail.cancelled_at)}
                            </p>
                        </div>
                    {/if}

                    <div class="grid gap-3 sm:grid-cols-2">
                        {#if visitDetail.visit_in_photo_url}
                            <div class="rounded-xl border border-border bg-background p-2.5">
                                <p class="mb-2 font-medium text-muted-foreground">Foto Visit-In</p>
                                <img
                                    src={visitDetail.visit_in_photo_url}
                                    alt={`Foto Visit-In ${visitDetail.name}`}
                                    class="max-h-60 w-full rounded-lg object-cover"
                                />
                            </div>
                        {/if}
                        {#if visitDetail.visit_out_photo_url}
                            <div class="rounded-xl border border-border bg-background p-2.5">
                                <p class="mb-2 font-medium text-muted-foreground">Foto Visit-Out</p>
                                <img
                                    src={visitDetail.visit_out_photo_url}
                                    alt={`Foto Visit-Out ${visitDetail.name}`}
                                    class="max-h-60 w-full rounded-lg object-cover"
                                />
                            </div>
                        {/if}
                    </div>
                </div>
            {/if}

            <div class="mt-5 flex justify-end border-t border-border pt-3">
                <Button type="button" size="sm" variant="outline" onclick={closeVisitDetailModal}>
                    Tutup
                </Button>
            </div>
        </div>
    </div>
{/if}

{#if watchDialog}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="w-full max-w-md rounded-lg border border-border bg-card p-4 shadow-lg">
            <h3 class="text-sm font-semibold text-foreground">{watchDialog.mode === 'retract' ? 'Tarik kembali persetujuan' : 'Jadikan tempat terdaftar'}: {watchDialog.row.name}</h3>
            <div class="mt-3 grid gap-2 text-xs">
                {#if watchDialog.mode === 'retract'}
                    <label class="grid gap-1 font-medium text-foreground">Alasan penarikan (wajib)<textarea bind:value={watchReason} rows="3" maxlength="500" class="rounded-md border border-input bg-background p-2 text-xs"></textarea></label>
                {:else}
                    <label class="grid gap-1 font-medium text-foreground">Nama tempat<input bind:value={promoteName} maxlength="150" class="h-8 rounded-md border border-input bg-background px-2 text-xs" /></label>
                    <label class="grid gap-1 font-medium text-foreground">Alamat<input bind:value={promoteAddress} maxlength="500" class="h-8 rounded-md border border-input bg-background px-2 text-xs" /></label>
                    <label class="grid gap-1 font-medium text-foreground">Radius (m)<input type="number" bind:value={promoteRadius} min="30" max="500" class="h-8 w-28 rounded-md border border-input bg-background px-2 text-xs" /></label>
                {/if}
                {#if watchError}<p role="alert" class="text-red-700 dark:text-red-300">{watchError}</p>{/if}
            </div>
            <div class="mt-4 flex justify-end gap-2">
                <Button type="button" size="sm" variant="outline" class="h-8 cursor-pointer px-3 text-xs" onclick={() => (watchDialog = null)}>Batal</Button>
                <Button type="button" size="sm" disabled={watchBusy} class="h-8 cursor-pointer px-3 text-xs" onclick={submitWatchDialog}>{watchDialog.mode === 'retract' ? 'Tarik kembali' : 'Simpan tempat'}</Button>
            </div>
        </div>
    </div>
{/if}

<AttendanceDetailModal
    item={detailItem}
    readonly={true}
    loading={detailLoading}
    notFoundMessage={detailNotFound}
    errorMessage={detailError}
    subjectLabel={detailSubject}
    onClose={closeDetailModal}
/>

<ExportReportModal
    bind:open={exportModalOpen}
    defaultType={activeTab === 'visit' ? 'sales' : 'office'}
    defaultDate={selectedDate}
    {todayDate}
    {offices}
    {divisions}
    onExported={(message) => {
        exportNotice = message;
    }}
/>
