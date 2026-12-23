<script module lang="ts">
    export type VisitVerificationStatus =
        | 'AUTO_APPROVED'
        | 'PENDING_REVIEW'
        | 'APPROVED'
        | 'REJECTED';

    export type VisitStatus =
        | 'IN_PROGRESS'
        | 'COMPLETED'
        | 'CANCELLED'
        | 'AUTO_CLOSED';

    export type ActiveVisitData = {
        id: number;
        outlet_location_id?: number;
        visit_in_at: string | null;
        visit_status: VisitStatus;
        verification_status: VisitVerificationStatus;
        visit_in_distance_m?: string | number | null;
        outlet_radius_m?: number | null;
        reject_reason?: string | null;
        outlet_location?: {
            id: number;
            name: string;
            code: string | null;
            address: string;
            timezone: string;
            radius_m: number;
            status?: string;
        } | null;
    };

    export type TodayVisitSummary = {
        id: number;
        outlet_name: string;
        outlet_code: string | null;
        visit_in_at: string | null;
        visit_out_at: string | null;
        visit_status: VisitStatus;
        verification_status: VisitVerificationStatus;
        is_within_radius: boolean;
        radius_label: string;
    };

    export type RecentOutletRef = {
        id: number;
        name: string;
        code: string | null;
    };

    export type VisitCategoryItem = {
        id: number;
        name: string;
    };

    export type VisitDataProp = {
        activeVisit: ActiveVisitData | null;
        todayVisits: TodayVisitSummary[];
        recentOutlets: RecentOutletRef[];
        activityCategories: VisitCategoryItem[];
        cancelQuotaRemaining: number;
        canVisitIn: boolean;
        visitInBlockedReason: string | null;
    };
</script>

<script lang="ts">
    import { router } from '@inertiajs/svelte';
    import { onMount, untrack } from 'svelte';
    import { SvelteURLSearchParams } from 'svelte/reactivity';
    import AlertTriangle from '@lucide/svelte/icons/alert-triangle';
    import ArrowRight from '@lucide/svelte/icons/arrow-right';
    import CircleCheck from '@lucide/svelte/icons/circle-check';
    import LogIn from '@lucide/svelte/icons/log-in';
    import LogOut from '@lucide/svelte/icons/log-out';
    import MapPin from '@lucide/svelte/icons/map-pin';
    import Plus from '@lucide/svelte/icons/plus';
    import RefreshCw from '@lucide/svelte/icons/refresh-cw';
    import Store from '@lucide/svelte/icons/store';
    import LiveCameraCapture from '@/components/LiveCameraCapture.svelte';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import { Sheet, SheetContent } from '@/components/ui/sheet';
    import { type FreshGpsResult, readXsrfToken } from '@/lib/gpsClient';
    import { timezoneLabel } from '@/lib/timezone';

    type OutletItem = {
        id: number;
        code: string | null;
        name: string;
        address: string;
        radius_m: number;
        status: string;
        distance_m: number | null;
    };

    let {
        visitData,
        homeTimezone,
        todayDate,
        isDayOff = false,
        hasApprovedTimeOff = false,
        inAppWarning = false,
        gps,
        refreshingGps,
        nowMs,
        localNowMs = undefined,
        onRefreshGps,
        onInvalidateGpsToken = () => {},
        onSwitchToAbsensi,
    }: {
        visitData: VisitDataProp;
        homeTimezone: string;
        todayDate: string;
        isDayOff?: boolean;
        hasApprovedTimeOff?: boolean;
        inAppWarning?: boolean;
        gps: FreshGpsResult | null;
        refreshingGps: boolean;
        nowMs: number;
        localNowMs?: number;
        onRefreshGps: () => Promise<void>;
        onInvalidateGpsToken?: () => void;
        onSwitchToAbsensi: () => void;
    } = $props();

    const badgeBase =
        'inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] font-medium whitespace-nowrap';
    const toneSuccess =
        'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300';
    const toneWarning =
        'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300';
    const toneError =
        'border-red-200 bg-red-50 text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300';
    const toneInfo = 'border-primary/25 bg-muted text-primary dark:border-[#e8b882]/30 dark:text-[#e8b882]';
    const toneNeutral = 'border-border bg-muted text-muted-foreground';

    let searchQuery = $state('');
    let searchResults = $state<OutletItem[]>([]);
    let outletsLoading = $state(false);
    let selectedOutlet = $state<OutletItem | null>(null);
    let capturedPhoto = $state<{
        blob: Blob;
        cameraToken: string;
    } | null>(null);
    let cameraKey = $state(0);
    let visitInNotes = $state('');
    let visitOutNotes = $state('');
    let selectedCategoryIds = $state<number[]>([]);
    let restoredDraftVisitId = $state<number | null>(null);
    let cancelReason = $state('');
    let visitInSheetOpen = $state(false);
    let visitOutSheetOpen = $state(false);
    let cancelSheetOpen = $state(false);
    let nooOpen = $state(false);
    let freeOpen = $state(false);
    let freeName = $state('');
    let freeKind = $state<'PERUSAHAAN' | 'KANTOR' | 'LAINNYA'>('PERUSAHAAN');
    let freeNearby = $state<OutletItem[] | null>(null);
    let confirmFreeNearby = false;
    const FREE_KIND_LABELS = {
        PERUSAHAAN: 'Perusahaan',
        KANTOR: 'Kantor',
        LAINNYA: 'Lainnya',
    } as const;
    const isFreeVisit = $derived(selectedOutlet?.id === 0);
    let nooName = $state('');
    let nooAddress = $state('');
    let nooTimezone = $state('');
    let nooNearby = $state<OutletItem[] | null>(null);
    let submitting = $state(false);
    let pendingVisitInKey = $state<string | null>(null);
    let pendingVisitOutKey = $state<string | null>(null);
    let visitOutNotesError = $state<string | null>(null);
    let feedback = $state<{ type: 'error' | 'success'; message: string } | null>(
        null,
    );
    let wasAnySheetOpen = false;

    $effect(() => {
        if (!nooTimezone) {
            nooTimezone =
                homeTimezone === 'Asia/Makassar' ? 'Asia/Makassar' : 'Asia/Jakarta';
        }
    });

    $effect(() => {
        const anyOpen =
            visitInSheetOpen ||
            visitOutSheetOpen ||
            cancelSheetOpen ||
            nooOpen ||
            freeOpen;
        if (wasAnySheetOpen && !anyOpen) {
            untrack(() => {
                if (feedback?.type === 'error') {
                    feedback = null;
                }
                visitOutNotesError = null;
            });
        }
        wasAnySheetOpen = anyOpen;
    });

    const activeVisit = $derived(visitData.activeVisit);
    const todayVisits = $derived(visitData.todayVisits);
    const recentOutlets = $derived(visitData.recentOutlets);
    const categories = $derived(visitData.activityCategories);

    function draftStorageKey(visitId: number): string {
        return `visit_out_draft:${visitId}`;
    }

    function clearVisitOutDraft(visitId: number) {
        if (typeof window === 'undefined') return;
        try {
            window.localStorage.removeItem(draftStorageKey(visitId));
        } catch {
            // Ignore blocked localStorage.
        }
    }

    function toggleCategory(categoryId: number) {
        selectedCategoryIds = selectedCategoryIds.includes(categoryId)
            ? selectedCategoryIds.filter((id) => id !== categoryId)
            : [...selectedCategoryIds, categoryId];
        pendingVisitOutKey = null;
    }

    $effect(() => {
        const visitId = activeVisit?.id ?? null;
        const validCategoryIds = new Set(categories.map((c) => c.id));

        if (visitId === null) {
            untrack(() => {
                if (restoredDraftVisitId !== null) {
                    restoredDraftVisitId = null;
                    selectedCategoryIds = [];
                    visitOutNotes = '';
                }
            });
            return;
        }

        if (restoredDraftVisitId !== visitId) {
            untrack(() => {
                restoredDraftVisitId = visitId;
                try {
                    const raw =
                        typeof window !== 'undefined'
                            ? window.localStorage.getItem(draftStorageKey(visitId))
                            : null;
                    if (raw) {
                        const parsed = JSON.parse(raw) as {
                            activity_category_ids?: unknown;
                            visit_notes?: unknown;
                        };
                        const restoredIds = Array.isArray(parsed.activity_category_ids)
                            ? parsed.activity_category_ids
                                  .map((id) => Number(id))
                                  .filter(
                                      (id) =>
                                          Number.isInteger(id) &&
                                          validCategoryIds.has(id),
                                  )
                            : [];
                        selectedCategoryIds = Array.from(new Set(restoredIds));
                        visitOutNotes =
                            typeof parsed.visit_notes === 'string'
                                ? parsed.visit_notes
                                : '';
                        return;
                    }
                } catch {
                    // Ignore malformed draft in localStorage.
                }
                selectedCategoryIds = [];
                visitOutNotes = '';
            });
        }
    });

    $effect(() => {
        const visitId = activeVisit?.id ?? null;
        if (
            visitId === null ||
            restoredDraftVisitId !== visitId ||
            typeof window === 'undefined'
        ) {
            return;
        }

        try {
            if (selectedCategoryIds.length === 0 && visitOutNotes === '') {
                window.localStorage.removeItem(draftStorageKey(visitId));
            } else {
                window.localStorage.setItem(
                    draftStorageKey(visitId),
                    JSON.stringify({
                        activity_category_ids: selectedCategoryIds,
                        visit_notes: visitOutNotes,
                    }),
                );
            }
        } catch {
            // Ignore storage quota / privacy mode errors.
        }
    });

    const activeOutletTimezone = $derived(
        activeVisit?.outlet_location?.timezone ?? homeTimezone,
    );
    const activeOutletRadius = $derived(
        activeVisit?.outlet_radius_m ??
            activeVisit?.outlet_location?.radius_m ??
            100,
    );
    const activeVisitWithinRadius = $derived(
        activeVisit !== null && activeVisit.visit_in_distance_m != null
            ? Number(activeVisit.visit_in_distance_m) <= activeOutletRadius
            : null,
    );

    const visitInStartMs = $derived(
        activeVisit?.visit_in_at ? Date.parse(activeVisit.visit_in_at) : null,
    );

    let anchoredVisit = $state<{ id: number; startMs: number } | null>(null);

    $effect(() => {
        const visitId = activeVisit?.id ?? null;
        const parsedStart = visitInStartMs;

        if (
            visitId === null ||
            parsedStart === null ||
            Number.isNaN(parsedStart)
        ) {
            if (untrack(() => anchoredVisit) !== null) {
                anchoredVisit = null;
            }
            return;
        }

        if (untrack(() => anchoredVisit?.id) !== visitId) {
            const currentNow = untrack(() => nowMs);
            anchoredVisit = {
                id: visitId,
                startMs: Math.min(parsedStart, currentNow),
            };
        }
    });

    const effectiveVisitStartMs = $derived(
        anchoredVisit !== null && anchoredVisit.id === activeVisit?.id
            ? anchoredVisit.startMs
            : visitInStartMs,
    );

    const activeVisitInTimeLabel = $derived.by(() => {
        if (!activeVisit?.visit_in_at) return '-';
        const ms = Date.parse(activeVisit.visit_in_at);
        if (Number.isNaN(ms)) return '-';
        return new Intl.DateTimeFormat('id-ID', {
            timeZone: activeOutletTimezone,
            hour: '2-digit',
            minute: '2-digit',
            hour12: false,
        }).format(new Date(ms));
    });

    const elapsedLabel = $derived(
        effectiveVisitStartMs === null || Number.isNaN(effectiveVisitStartMs)
            ? '00:00:00'
            : formatElapsed(Math.max(0, nowMs - effectiveVisitStartMs)),
    );

    const canCancelNow = $derived(
        activeVisit !== null &&
            visitData.cancelQuotaRemaining > 0 &&
            visitInStartMs !== null &&
            !Number.isNaN(visitInStartMs) &&
            nowMs - visitInStartMs <= 5 * 60 * 1000,
    );

    const DEFAULT_GPS_TOKEN_TTL_SECONDS = 600;

    const gpsUnavailable = $derived(
        gps?.status === 'PERMISSION_DENIED' ||
            gps?.status === 'GPS_UNAVAILABLE',
    );

    const gpsTokenTtlSeconds = $derived(
        gps?.ttlSeconds && gps.ttlSeconds > 0
            ? gps.ttlSeconds
            : DEFAULT_GPS_TOKEN_TTL_SECONDS,
    );

    const gpsTokenAgeSeconds = $derived.by(() => {
        if (!gps?.gpsSessionToken || gps.receivedAtMs === null) return null;
        const currentLocalMs = localNowMs ?? Date.now();
        return Math.max(0, Math.floor((currentLocalMs - gps.receivedAtMs) / 1000));
    });

    const isGpsTokenExpired = $derived(
        gpsTokenAgeSeconds !== null &&
            gpsTokenAgeSeconds >= gpsTokenTtlSeconds,
    );

    const isGpsTokenMissing = $derived(
        gps === null ||
            gps.lat === null ||
            gps.lng === null ||
            gps.gpsSessionToken === null,
    );

    const needsGpsRefresh = $derived(
        !refreshingGps &&
            !gpsUnavailable &&
            (isGpsTokenMissing || isGpsTokenExpired),
    );

    const visitActionBlocked = $derived(inAppWarning || gpsUnavailable);

    const visitOutPoorAccuracy = $derived(
        activeVisit !== null &&
            gps?.accuracyM != null &&
            (gps.accuracyM > activeOutletRadius || gps.accuracyM > 100),
    );

    const canVisitIn = $derived(
        visitData.canVisitIn &&
            !hasApprovedTimeOff &&
            activeVisit === null &&
            !inAppWarning,
    );
    const canVisitOut = $derived(activeVisit !== null && !inAppWarning);
    const hasVisitOutInput = $derived(
        selectedCategoryIds.length > 0 || visitOutNotes.trim().length > 0,
    );

    const completedVisitsCount = $derived(
        todayVisits.filter((v) => v.visit_status !== 'CANCELLED').length,
    );

    const dateLabel = $derived.by(() =>
        new Intl.DateTimeFormat('id-ID', {
            timeZone: homeTimezone,
            weekday: 'long',
            day: 'numeric',
            month: 'long',
            year: 'numeric',
        }).format(new Date(`${todayDate}T12:00:00Z`)),
    );

    const summaryMeta = $derived.by<{ label: string; className: string }>(() => {
        if (activeVisit !== null) {
            return {
                label: 'Sedang berkunjung',
                className: `${badgeBase} ${toneInfo}`,
            };
        }
        if (!visitData.canVisitIn) {
            return {
                label: 'Perlu Clock-In',
                className: `${badgeBase} ${toneWarning}`,
            };
        }
        if (hasApprovedTimeOff) {
            return {
                label: 'Cuti / Izin',
                className: `${badgeBase} ${toneNeutral}`,
            };
        }
        if (completedVisitsCount > 0) {
            return {
                label: `Sudah ${completedVisitsCount} kunjungan`,
                className: `${badgeBase} ${toneSuccess}`,
            };
        }
        return {
            label: 'Siap berkunjung',
            className: `${badgeBase} ${toneInfo}`,
        };
    });

    const selectedOutletWithinRadius = $derived(
        selectedOutlet !== null && selectedOutlet.distance_m !== null
            ? selectedOutlet.distance_m <= selectedOutlet.radius_m
            : null,
    );

    const outletLocationMeta = $derived.by<{ label: string; className: string }>(
        () => {
            if (refreshingGps) {
                return {
                    label: 'Memuat ulang lokasi & sesi GPS…',
                    className: 'text-muted-foreground',
                };
            }
            if (gps === null) {
                return {
                    label: 'Menunggu lokasi GPS…',
                    className: 'text-muted-foreground',
                };
            }
            if (gps.status === 'PERMISSION_DENIED') {
                return {
                    label: 'Izin lokasi ditolak. Aktifkan izin GPS di browser.',
                    className: 'font-medium text-red-700 dark:text-red-400',
                };
            }
            if (gps.status === 'GPS_UNAVAILABLE') {
                return {
                    label: 'GPS tidak tersedia. Pastikan GPS aktif lalu muat ulang.',
                    className: 'font-medium text-red-700 dark:text-red-400',
                };
            }
            if (gps.lat === null || gps.lng === null) {
                return {
                    label: 'Menunggu lokasi GPS…',
                    className: 'text-muted-foreground',
                };
            }
            if (gps.gpsSessionToken === null || isGpsTokenExpired) {
                return {
                    label: 'Sesi GPS kedaluwarsa atau perlu dimuat ulang. Tekan Muat ulang GPS.',
                    className: 'font-medium text-amber-800 dark:text-amber-300',
                };
            }
            if (selectedOutlet === null) {
                return {
                    label: 'Pilih toko dulu untuk cek jarak lokasi.',
                    className: 'text-muted-foreground',
                };
            }
            if (selectedOutlet.id === 0) {
                const freeAccuracy = gps.accuracyM ?? null;
                return freeAccuracy !== null && freeAccuracy > 50
                    ? {
                          label: 'Akurasi GPS lebih dari 50 m. Kunjungan bebas ditolak, muat ulang GPS di area terbuka.',
                          className: 'font-medium text-amber-800 dark:text-amber-300',
                      }
                    : {
                          label: 'Kunjungan bebas: posisi Anda dicatat sebagai titik kunjungan.',
                          className: 'font-medium text-emerald-700 dark:text-emerald-400',
                      };
            }
            if (selectedOutlet.status !== 'ACTIVE') {
                return {
                    label: 'Toko baru menunggu cek HR. Tetap bisa Visit-In (catatan opsional).',
                    className: 'font-medium text-amber-800 dark:text-amber-300',
                };
            }
            if (
                selectedOutlet.distance_m !== null &&
                selectedOutlet.distance_m > selectedOutlet.radius_m
            ) {
                return {
                    label: 'Di luar radius toko. Tetap bisa Visit-In (catatan opsional).',
                    className: 'font-medium text-amber-800 dark:text-amber-300',
                };
            }
            const accuracy = gps.accuracyM ?? null;
            if (
                accuracy !== null &&
                (accuracy > selectedOutlet.radius_m || accuracy > 100)
            ) {
                return {
                    label: 'Sinyal GPS lemah. Tetap bisa Visit-In (catatan opsional).',
                    className: 'font-medium text-amber-800 dark:text-amber-300',
                };
            }
            return {
                label: 'Di dalam radius toko.',
                className: 'font-medium text-emerald-700 dark:text-emerald-400',
            };
        },
    );

    function formatElapsed(ms: number): string {
        const totalSeconds = Math.floor(ms / 1000);
        const hours = Math.floor(totalSeconds / 3600);
        const minutes = Math.floor((totalSeconds % 3600) / 60);
        const seconds = totalSeconds % 60;
        return [hours, minutes, seconds]
            .map((part) => String(part).padStart(2, '0'))
            .join(':');
    }

    function outletCodeLabel(
        code: string | null | undefined,
        status?: string | null,
    ): string | null {
        const trimmed = code?.trim();
        if (trimmed) return trimmed;
        if (status === 'PENDING_VERIFICATION') return 'Toko baru';
        return null;
    }

    function outletStatusLabel(status: string): string {
        switch (status) {
            case 'ACTIVE':
                return 'Aktif';
            case 'PENDING_VERIFICATION':
                return 'Menunggu verifikasi';
            case 'INACTIVE':
                return 'Nonaktif';
            default:
                return status;
        }
    }

    function verificationMeta(status: VisitVerificationStatus | null): {
        label: string;
        className: string;
    } | null {
        switch (status) {
            case 'APPROVED':
                return {
                    label: 'Disetujui',
                    className: `${badgeBase} ${toneSuccess}`,
                };
            case 'PENDING_REVIEW':
                return {
                    label: 'Menunggu cek HR',
                    className: `${badgeBase} ${toneWarning}`,
                };
            case 'REJECTED':
                return {
                    label: 'Ditolak',
                    className: `${badgeBase} ${toneError}`,
                };
            default:
                return null;
        }
    }

    function visitStatusMeta(status: VisitStatus): {
        label: string;
        className: string;
    } {
        switch (status) {
            case 'IN_PROGRESS':
                return { label: 'Sedang berkunjung', className: `${badgeBase} ${toneInfo}` };
            case 'COMPLETED':
                return { label: 'Selesai', className: `${badgeBase} ${toneSuccess}` };
            case 'CANCELLED':
                return { label: 'Dibatalkan', className: `${badgeBase} ${toneNeutral}` };
            case 'AUTO_CLOSED':
                return {
                    label: 'Ditutup otomatis',
                    className: `${badgeBase} ${toneWarning}`,
                };
            default:
                return { label: status, className: `${badgeBase} ${toneNeutral}` };
        }
    }

    async function readJson(res: Response): Promise<{
        message?: string;
        errors?: Record<string, string[]>;
        duplicate_warning?: boolean;
        free_visit_nearby?: boolean;
        nearby_outlets?: OutletItem[];
    }> {
        try {
            return (await res.json()) as {
                message?: string;
                errors?: Record<string, string[]>;
                duplicate_warning?: boolean;
                free_visit_nearby?: boolean;
                nearby_outlets?: OutletItem[];
            };
        } catch {
            return {};
        }
    }

    function requestErrorMessage(
        res: Response,
        data: { message?: string; errors?: Record<string, string[]> },
        fallback: string,
    ): string {
        if (res.status === 419) {
            return 'Sesi berakhir. Muat ulang halaman lalu coba lagi.';
        }
        const first = data.errors ? Object.values(data.errors).flat()[0] : undefined;
        return first ?? data.message ?? fallback;
    }

    async function loadOutlets() {
        outletsLoading = true;
        try {
            const params = new SvelteURLSearchParams();
            params.set('limit', '10');
            if (searchQuery.trim() !== '') {
                params.set('q', searchQuery.trim());
            }
            if (gps?.lat != null && gps?.lng != null) {
                params.set('lat', String(gps.lat));
                params.set('lng', String(gps.lng));
            }
            const res = await fetch(
                `/attendance/sales/outlets?${params.toString()}`,
                {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                },
            );
            if (!res.ok) {
                feedback = {
                    type: 'error',
                    message: 'Gagal memuat daftar toko. Periksa koneksi.',
                };
                return;
            }
            const data = (await res.json()) as { outlets: OutletItem[] };
            searchResults = data.outlets;
            if (selectedOutlet !== null) {
                const updated = data.outlets.find(
                    (o) => o.id === selectedOutlet?.id,
                );
                if (updated) {
                    selectedOutlet = updated;
                }
            }
        } catch {
            feedback = {
                type: 'error',
                message: 'Gagal memuat daftar toko. Periksa koneksi.',
            };
        } finally {
            outletsLoading = false;
        }
    }

    async function refreshGpsAndOutlets() {
        await onRefreshGps();
        if (
            gps !== null &&
            gps.gpsSessionToken !== null &&
            !isGpsTokenExpired &&
            feedback?.type === 'error'
        ) {
            feedback = null;
        }
        if (activeVisit === null) {
            await loadOutlets();
        }
    }

    onMount(() => {
        if (!hasApprovedTimeOff && activeVisit === null) {
            void loadOutlets();
        }
    });

    function applyFreePlace() {
        const name = freeName.trim();
        if (name.length < 3) {
            feedback = { type: 'error', message: 'Nama tempat minimal 3 karakter.' };
            return;
        }
        selectedOutlet = {
            id: 0,
            code: null,
            name,
            address: `Tempat lain · ${FREE_KIND_LABELS[freeKind]}`,
            radius_m: 300,
            status: 'ACTIVE',
            distance_m: null,
        };
        freeNearby = null;
        confirmFreeNearby = false;
        freeOpen = false;
        feedback = null;
    }

    function openVisitInSheet() {
        if (selectedOutlet === null || !canVisitIn) {
            return;
        }
        feedback = null;
        if (isGpsTokenMissing || isGpsTokenExpired) {
            onInvalidateGpsToken();
            void onRefreshGps();
        }
        visitInSheetOpen = true;
    }

    function openVisitOutSheet() {
        if (!canVisitOut) return;
        feedback = null;
        visitOutNotesError = null;
        onInvalidateGpsToken();
        void onRefreshGps();
        visitOutSheetOpen = true;
    }

    function openCancelSheet() {
        visitOutSheetOpen = false;
        cancelReason = '';
        cancelSheetOpen = true;
        feedback = null;
    }

    async function submitNoo(confirmDuplicate: boolean) {
        if (submitting) return;
        if (nooName.trim() === '' || nooAddress.trim() === '') {
            feedback = {
                type: 'error',
                message: 'Nama dan alamat toko wajib diisi.',
            };
            return;
        }

        submitting = true;
        feedback = null;
        nooNearby = null;

        try {
            if (
                gps === null ||
                gps.lat === null ||
                gps.lng === null ||
                gps.accuracyM === null
            ) {
                await onRefreshGps();
            }
            const fresh = gps;
            if (
                fresh === null ||
                fresh.lat === null ||
                fresh.lng === null ||
                fresh.accuracyM === null
            ) {
                feedback = {
                    type: 'error',
                    message:
                        fresh?.message ?? 'Lokasi GPS belum siap. Muat ulang GPS.',
                };
                return;
            }
            if (fresh.accuracyM > 50) {
                feedback = {
                    type: 'error',
                    message:
                        'Akurasi GPS harus 50 m atau lebih baik untuk mengajukan toko baru. Pindah ke area terbuka lalu muat ulang GPS.',
                };
                return;
            }

            const res = await fetch('/attendance/sales/noo', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify({
                    name: nooName.trim(),
                    address: nooAddress.trim(),
                    lat: fresh.lat,
                    lng: fresh.lng,
                    accuracy_m: fresh.accuracyM,
                    timezone: nooTimezone,
                    confirm_duplicate: confirmDuplicate,
                }),
            });
            const data = await readJson(res);

            if (res.status === 409 && data.duplicate_warning === true) {
                nooNearby = data.nearby_outlets ?? [];
                feedback = {
                    type: 'error',
                    message:
                        'Ada toko lain dalam radius 100 m. Cek daftar di bawah dulu sebelum tetap mengajukan.',
                };
                return;
            }
            if (!res.ok) {
                feedback = {
                    type: 'error',
                    message: requestErrorMessage(res, data, 'Gagal mengajukan toko baru.'),
                };
                return;
            }

            nooOpen = false;
            nooName = '';
            nooAddress = '';
            nooNearby = null;
            searchQuery = '';
            await loadOutlets();
            feedback = {
                type: 'success',
                message: 'Pengajuan toko baru terkirim. Menunggu cek HR.',
            };
        } catch {
            feedback = {
                type: 'error',
                message: 'Koneksi bermasalah. Silakan coba lagi.',
            };
        } finally {
            submitting = false;
        }
    }

    async function submitVisitIn() {
        if (submitting) return;
        if (selectedOutlet === null) {
            feedback = { type: 'error', message: 'Pilih toko tujuan dulu.' };
            return;
        }
        const isFree = selectedOutlet.id === 0;
        if (isFree && visitInNotes.trim().length < 5) {
            feedback = {
                type: 'error',
                message: 'Tujuan kunjungan wajib diisi (min. 5 karakter).',
            };
            return;
        }
        if (capturedPhoto === null) {
            feedback = {
                type: 'error',
                message: 'Ambil foto selfie dulu pakai kamera sebelum Visit In.',
            };
            return;
        }

        submitting = true;
        feedback = null;

        try {
            const fresh = gps;
            if (
                fresh === null ||
                fresh.gpsSessionToken === null ||
                fresh.lat === null ||
                fresh.lng === null ||
                isGpsTokenExpired
            ) {
                if (isGpsTokenExpired) {
                    onInvalidateGpsToken();
                }
                feedback = {
                    type: 'error',
                    message:
                        'Sesi GPS belum siap atau sudah kedaluwarsa. Tekan Muat ulang GPS lalu coba kirim lagi.',
                };
                return;
            }

            if (pendingVisitInKey === null) {
                pendingVisitInKey = crypto.randomUUID();
            }

            const form = new FormData();
            form.append('idempotency_key', pendingVisitInKey);
            if (isFree) {
                form.append('place_name', selectedOutlet.name);
                form.append('place_kind', freeKind);
                if (confirmFreeNearby) {
                    form.append('confirm_duplicate', '1');
                }
            } else {
                form.append('outlet_location_id', String(selectedOutlet.id));
            }
            form.append('lat', String(fresh.lat));
            form.append('lng', String(fresh.lng));
            form.append('accuracy_m', String(fresh.accuracyM ?? 0));
            form.append('gps_session_token', fresh.gpsSessionToken);
            form.append('camera_token', capturedPhoto.cameraToken);
            form.append('photo', capturedPhoto.blob, 'visit-in.jpg');
            if (visitInNotes.trim() !== '') {
                form.append('notes', visitInNotes.trim());
            }

            const res = await fetch('/attendance/sales/visit-in', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: form,
            });
            const data = await readJson(res);

            if (res.status === 409 && data.free_visit_nearby === true) {
                freeNearby = data.nearby_outlets ?? [];
                return;
            }

            if (!res.ok) {
                pendingVisitInKey = null;
                const msg = requestErrorMessage(res, data, 'Visit In gagal.');
                if (
                    res.status === 403 ||
                    (res.status === 422 &&
                        (Boolean(data.errors?.gps_session_token) ||
                            /gps|sesi|kedaluwarsa|token/i.test(msg)))
                ) {
                    onInvalidateGpsToken();
                }
                feedback = {
                    type: 'error',
                    message: msg,
                };
                return;
            }

            pendingVisitInKey = null;
            capturedPhoto = null;
            cameraKey += 1;
            visitInNotes = '';
            selectedOutlet = null;
            freeNearby = null;
            confirmFreeNearby = false;
            freeName = '';
            visitInSheetOpen = false;
            onInvalidateGpsToken();
            feedback = {
                type: 'success',
                message: 'Visit In berhasil dicatat.',
            };
            router.reload();
        } catch {
            feedback = {
                type: 'error',
                message: 'Koneksi bermasalah. Silakan coba lagi.',
            };
        } finally {
            submitting = false;
        }
    }

    async function submitVisitOut() {
        if (submitting || activeVisit === null) return;
        const trimmedNotes = visitOutNotes.trim();
        visitOutNotesError = null;
        if (selectedCategoryIds.length === 0 && trimmedNotes.length === 0) {
            const msg =
                'Pilih minimal 1 kategori aktivitas atau isi catatan kunjungan.';
            visitOutNotesError = msg;
            feedback = {
                type: 'error',
                message: msg,
            };
            return;
        }
        if (visitOutPoorAccuracy && trimmedNotes.length < 10) {
            const msg =
                'Sinyal GPS lemah. Tulis catatan kunjungan minimal 10 karakter.';
            visitOutNotesError = msg;
            feedback = {
                type: 'error',
                message: msg,
            };
            return;
        }

        submitting = true;
        feedback = null;

        try {
            const fresh = gps;
            if (
                fresh === null ||
                fresh.gpsSessionToken === null ||
                fresh.lat === null ||
                fresh.lng === null ||
                isGpsTokenExpired
            ) {
                if (isGpsTokenExpired) {
                    onInvalidateGpsToken();
                }
                feedback = {
                    type: 'error',
                    message:
                        'Sesi GPS belum siap atau sudah kedaluwarsa. Tekan Muat ulang GPS lalu coba kirim lagi.',
                };
                return;
            }
            if (pendingVisitOutKey === null) {
                pendingVisitOutKey = crypto.randomUUID();
            }

            const completedVisitId = activeVisit.id;
            const res = await fetch(
                `/attendance/sales/${completedVisitId}/visit-out`,
                {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-XSRF-TOKEN': readXsrfToken(),
                    },
                    body: JSON.stringify({
                        idempotency_key: pendingVisitOutKey,
                        activity_category_ids: selectedCategoryIds,
                        visit_notes: trimmedNotes || null,
                        lat: fresh.lat,
                        lng: fresh.lng,
                        accuracy_m: fresh.accuracyM ?? 0,
                        gps_session_token: fresh.gpsSessionToken,
                    }),
                },
            );
            const data = await readJson(res);

            if (!res.ok) {
                pendingVisitOutKey = null;
                const serverNotesErr = data.errors?.visit_notes?.[0] ?? null;
                const msg = requestErrorMessage(res, data, 'Visit Out gagal.');
                if (
                    res.status === 403 ||
                    (res.status === 422 &&
                        (Boolean(data.errors?.gps_session_token) ||
                            /gps|sesi|kedaluwarsa|token/i.test(msg)))
                ) {
                    onInvalidateGpsToken();
                }
                visitOutNotesError = serverNotesErr;
                feedback = {
                    type: 'error',
                    message: msg,
                };
                return;
            }

            pendingVisitOutKey = null;
            visitOutNotesError = null;
            visitOutNotes = '';
            selectedCategoryIds = [];
            clearVisitOutDraft(completedVisitId);
            visitOutSheetOpen = false;
            onInvalidateGpsToken();
            feedback = {
                type: 'success',
                message: 'Visit Out berhasil dicatat.',
            };
            router.reload();
        } catch {
            feedback = {
                type: 'error',
                message: 'Koneksi bermasalah. Silakan coba lagi.',
            };
        } finally {
            submitting = false;
        }
    }

    async function cancelActiveVisit() {
        if (activeVisit === null || submitting) return;
        if (cancelReason.trim().length < 10) {
            feedback = {
                type: 'error',
                message: 'Alasan pembatalan wajib diisi minimal 10 karakter.',
            };
            return;
        }

        submitting = true;
        feedback = null;

        try {
            const cancelledVisitId = activeVisit.id;
            const res = await fetch(
                `/attendance/sales/${cancelledVisitId}/cancel`,
                {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-XSRF-TOKEN': readXsrfToken(),
                    },
                    body: JSON.stringify({ cancel_reason: cancelReason.trim() }),
                },
            );
            const data = await readJson(res);

            if (!res.ok) {
                feedback = {
                    type: 'error',
                    message: requestErrorMessage(
                        res,
                        data,
                        'Gagal membatalkan Visit In.',
                    ),
                };
                return;
            }

            clearVisitOutDraft(cancelledVisitId);
            selectedCategoryIds = [];
            visitOutNotes = '';
            cancelSheetOpen = false;
            feedback = {
                type: 'success',
                message: 'Visit In dibatalkan.',
            };
            router.reload();
        } catch {
            feedback = {
                type: 'error',
                message: 'Koneksi bermasalah. Silakan coba lagi.',
            };
        } finally {
            submitting = false;
        }
    }
</script>

{#snippet gpsBox(
    radius: number | null,
    distance: number | null,
    meta: { label: string; className: string },
)}
    {@const accuracy = gps?.accuracyM ?? null}
    <div class="rounded-2xl border border-border bg-background p-3.5">
        <div class="flex items-center justify-between gap-2">
            <p class="flex items-center gap-1.5 text-xs font-medium text-foreground">
                <MapPin class="size-4 text-primary dark:text-[#e8b882]" strokeWidth={1.5} />
                Lokasi GPS
            </p>
            <Button
                type="button"
                size="sm"
                variant="outline"
                class="h-11 cursor-pointer rounded-[10px] active:scale-95 {needsGpsRefresh
                    ? 'border-amber-400 bg-amber-50 text-amber-900 hover:bg-amber-100 dark:border-amber-700 dark:bg-amber-950/60 dark:text-amber-200'
                    : 'bg-card'}"
                disabled={refreshingGps || outletsLoading || submitting}
                onclick={refreshGpsAndOutlets}
            >
                <RefreshCw
                    class="size-3.5 {refreshingGps ? 'animate-spin' : ''}"
                    strokeWidth={1.5}
                />
                {refreshingGps ? 'Memuat…' : 'Muat ulang'}
            </Button>
        </div>
        <div class="mt-3 grid grid-cols-3 gap-2 text-center">
            {#each [['Jarak', distance], ['Akurasi', accuracy], ['Radius', radius]] as [label, value] (label)}
                <div class="rounded-xl bg-card p-2.5">
                    <p class="text-[11px] text-muted-foreground">{label}</p>
                    <p class="mt-0.5 text-sm font-medium tabular-nums text-foreground">
                        {value !== null ? `${Math.round(Number(value))} m` : '-'}
                    </p>
                </div>
            {/each}
        </div>
        <p class="mt-2.5 text-xs leading-5 {meta.className}">{meta.label}</p>
        {#if gps?.message && gps.status === 'POOR_ACCURACY'}
            <p class="mt-1 text-xs leading-5 text-amber-800 dark:text-amber-300">
                {gps.message}
            </p>
        {/if}
    </div>
{/snippet}

<div class="flex flex-col gap-4">
    <section class="relative overflow-hidden rounded-[20px] bg-primary p-5 text-white dark:bg-[#5C3A1B]">
        <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
                <p class="text-xs text-white/80">{dateLabel}</p>
                <h2 class="mt-1 text-xl leading-7 font-medium text-white">
                    {activeVisit ? 'Sedang berkunjung' : 'Kunjungan'}
                </h2>
            </div>
            <span class={summaryMeta.className}>{summaryMeta.label}</span>
        </div>

        {#if activeVisit}
            {@const activeVerifMeta = verificationMeta(activeVisit.verification_status)}
            <div class="mt-4 rounded-2xl bg-black/15 p-3.5">
                <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                        <p class="text-sm font-medium text-white">
                            {activeVisit.outlet_location?.name ?? 'Toko'}
                        </p>
                        <p class="mt-0.5 text-xs text-white/75">
                            {[
                                outletCodeLabel(
                                    activeVisit.outlet_location?.code,
                                    activeVisit.outlet_location?.status,
                                ),
                                activeVisit.outlet_location?.address,
                            ]
                                .filter(Boolean)
                                .join(', ') || 'Toko'}
                        </p>
                    </div>
                    {#if activeVerifMeta || activeVisitWithinRadius !== null}
                        <div class="flex shrink-0 flex-col items-end gap-1">
                            {#if activeVerifMeta}
                                <span class={activeVerifMeta.className}>
                                    {activeVerifMeta.label}
                                </span>
                            {/if}
                            {#if activeVisitWithinRadius !== null}
                                <span
                                    class="{badgeBase} {activeVisitWithinRadius ? toneSuccess : toneWarning}"
                                >
                                    {activeVisitWithinRadius ? 'Di dalam radius' : 'Di luar radius'}
                                </span>
                            {/if}
                        </div>
                    {/if}
                </div>

                <div class="mt-3 grid grid-cols-2 gap-2.5">
                    <div class="rounded-xl bg-white/10 px-3.5 py-2.5">
                        <p class="text-[11px] text-white/70">Visit In</p>
                        <p class="mt-1 text-base leading-none font-medium tabular-nums text-white">
                            {activeVisitInTimeLabel}
                            <span class="text-xs font-normal text-white/75">
                                {timezoneLabel(activeOutletTimezone)}
                            </span>
                        </p>
                    </div>
                    <div class="rounded-xl bg-white/10 px-3.5 py-2.5">
                        <p class="text-[11px] text-white/70">Durasi</p>
                        <p class="mt-1 text-base leading-none font-medium tabular-nums text-white">
                            {elapsedLabel}
                        </p>
                    </div>
                </div>

                {#if activeVisit.reject_reason}
                    <p class="mt-2.5 rounded-xl bg-red-50 px-3 py-2 text-xs text-red-800 dark:bg-red-950/70 dark:text-red-200">
                        Ditolak HR: {activeVisit.reject_reason}
                    </p>
                {/if}

                <div class="mt-3 border-t border-white/15 pt-2.5">
                    {#if canCancelNow}
                        <div class="flex items-center justify-between gap-2">
                            <p class="text-[11px] text-white/75">
                                Sisa kuota batal hari ini:
                                <span class="font-medium tabular-nums text-white">
                                    {visitData.cancelQuotaRemaining}
                                </span>
                            </p>
                            <button
                                type="button"
                                class="cursor-pointer rounded-lg border border-white/20 bg-white/10 px-3 py-1.5 text-xs font-medium text-white transition-colors hover:bg-white/20 disabled:opacity-60"
                                disabled={submitting}
                                onclick={openCancelSheet}
                            >
                                Batalkan Visit In
                            </button>
                        </div>
                    {:else if visitData.cancelQuotaRemaining === 0}
                        <p class="text-[11px] text-white/70">
                            Kuota pembatalan Visit In hari ini sudah habis.
                        </p>
                    {:else}
                        <p class="text-[11px] text-white/70">
                            Batas pembatalan Visit In (5 menit) sudah terlewati.
                        </p>
                    {/if}
                </div>
            </div>
        {:else if selectedOutlet}
            <div class="mt-4 rounded-2xl bg-black/15 p-3.5">
                <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                        <p class="text-[11px] text-white/70">Kunjungan dipilih</p>
                        <p class="mt-0.5 text-sm font-medium text-white">
                            {selectedOutlet.name}
                        </p>
                        {#if selectedOutlet.address}
                            <p class="mt-0.5 text-xs text-white/75">
                                {[
                                    outletCodeLabel(
                                        selectedOutlet.code,
                                        selectedOutlet.status,
                                    ),
                                    selectedOutlet.address,
                                ]
                                    .filter(Boolean)
                                    .join(', ')}
                            </p>
                        {/if}
                    </div>
                    {#if selectedOutlet.distance_m !== null}
                        <div class="flex shrink-0 flex-col items-end gap-1">
                            <span class="rounded-full bg-white/15 px-2.5 py-1 text-xs font-medium tabular-nums text-white">
                                ±{Math.round(selectedOutlet.distance_m)} m
                            </span>
                            {#if selectedOutletWithinRadius !== null}
                                <span
                                    class="{badgeBase} {selectedOutletWithinRadius ? toneSuccess : toneWarning}"
                                >
                                    {selectedOutletWithinRadius ? 'Di dalam radius' : 'Di luar radius'}
                                </span>
                            {/if}
                        </div>
                    {/if}
                </div>
            </div>
        {:else}
            <div class="mt-4 flex items-center gap-3 rounded-2xl bg-black/15 px-3.5 py-3 text-xs text-white/80">
                <Store class="size-4 shrink-0 text-white/75" strokeWidth={1.5} />
                <span>Pilih toko tujuan di bawah untuk mulai Visit In.</span>
            </div>
        {/if}

        <div class="mt-4 grid grid-cols-2 gap-3">
            <button
                type="button"
                class="flex h-14 cursor-pointer items-center justify-center gap-2 rounded-[10px] px-4 text-sm font-medium transition-[background-color,transform] active:scale-[0.98] disabled:cursor-not-allowed {canVisitIn && selectedOutlet !== null
                    ? 'bg-white text-[#4E2E17] hover:bg-white/90'
                    : 'border border-white/15 bg-white/10 text-white/50'}"
                disabled={!canVisitIn || selectedOutlet === null}
                onclick={openVisitInSheet}
            >
                <LogIn class="size-4 shrink-0" strokeWidth={1.5} />
                <span>Visit In</span>
            </button>
            <button
                type="button"
                class="flex h-14 cursor-pointer items-center justify-center gap-2 rounded-[10px] px-4 text-sm font-medium transition-[background-color,transform] active:scale-[0.98] disabled:cursor-not-allowed {canVisitOut
                    ? 'bg-white text-[#4E2E17] hover:bg-white/90'
                    : 'border border-white/15 bg-white/10 text-white/50'}"
                disabled={!canVisitOut}
                onclick={openVisitOutSheet}
            >
                <LogOut class="size-4 shrink-0" strokeWidth={1.5} />
                <span>Visit Out</span>
            </button>
        </div>
    </section>

    {#if !visitData.canVisitIn && !activeVisit}
        <section
            class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-xs leading-5 text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-200"
        >
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0 flex-1">
                    <p class="flex items-center gap-1.5 font-semibold">
                        <AlertTriangle class="size-4 shrink-0" strokeWidth={1.5} />
                        Visit-In dikunci
                    </p>
                    <p class="mt-1">
                        {visitData.visitInBlockedReason ??
                            'Anda harus Clock-In dulu hari ini sebelum Visit-In.'}
                    </p>
                </div>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    class="h-9 shrink-0 cursor-pointer rounded-[10px] border-amber-300 bg-card text-xs font-medium text-foreground hover:bg-muted dark:border-amber-700"
                    onclick={onSwitchToAbsensi}
                >
                    Ke tab Absensi
                    <ArrowRight class="size-3.5" strokeWidth={1.5} />
                </Button>
            </div>
        </section>
    {/if}

    {#if feedback && !visitInSheetOpen && !visitOutSheetOpen && !cancelSheetOpen && !nooOpen}
        <div
            role={feedback.type === 'error' ? 'alert' : 'status'}
            class="rounded-2xl border p-4 text-xs leading-5 {feedback.type === 'error'
                ? 'border-red-200 bg-red-50 text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300'
                : 'border-emerald-200 bg-emerald-50 text-emerald-900 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-200'}"
        >
            <p class="flex items-start gap-2">
                {#if feedback.type === 'error'}
                    <AlertTriangle class="mt-0.5 size-4 shrink-0" strokeWidth={1.5} />
                {:else}
                    <CircleCheck class="mt-0.5 size-4 shrink-0 text-success" strokeWidth={1.5} />
                {/if}
                <span>{feedback.message}</span>
            </p>
        </div>
    {/if}

    {#if isDayOff}
        <div class="rounded-2xl border border-border bg-card p-4 text-xs leading-5 text-muted-foreground">
            Hari ini adalah hari libur. Jika Anda melakukan Clock-In di hari libur, kunjungan tetap tercatat dan menunggu verifikasi HR.
        </div>
    {/if}

    {#if !activeVisit && !hasApprovedTimeOff}
        <section class="rounded-2xl border border-border bg-card p-4">
            <div class="flex items-center justify-between gap-2">
                <h3 class="text-base font-medium text-foreground">Pilih toko</h3>
                <button
                    type="button"
                    class="inline-flex h-9 cursor-pointer items-center gap-1 rounded-[10px] border border-border bg-background px-3 text-xs font-medium text-foreground transition-colors hover:bg-muted"
                    onclick={() => {
                        nooOpen = true;
                        nooNearby = null;
                        feedback = null;
                    }}
                >
                    <Plus class="size-3.5" strokeWidth={1.5} />
                    Toko baru
                </button>
            </div>
            <button
                type="button"
                class="mt-2 inline-flex h-10 w-full cursor-pointer items-center justify-center gap-1 rounded-[10px] border border-dashed border-border bg-background px-3 text-xs font-medium text-foreground transition-colors hover:bg-muted"
                onclick={() => {
                    freeOpen = true;
                    feedback = null;
                }}
            >
                <Plus class="size-3.5" strokeWidth={1.5} />
                Tempat lain (perusahaan, kantor, tidak terdaftar)
            </button>

            <div class="mt-3 flex gap-2">
                <Input
                    class="h-11 rounded-[10px] bg-background"
                    bind:value={searchQuery}
                    maxlength={100}
                    placeholder="Cari nama, kode, atau alamat toko"
                    onkeydown={(event) => {
                        if (event.key === 'Enter') {
                            event.preventDefault();
                            void loadOutlets();
                        }
                    }}
                />
                <Button
                    type="button"
                    variant="outline"
                    class="h-11 shrink-0 cursor-pointer rounded-[10px]"
                    disabled={outletsLoading}
                    onclick={loadOutlets}
                >
                    {outletsLoading ? 'Memuat…' : 'Cari'}
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    size="icon"
                    class="size-11 shrink-0 cursor-pointer rounded-[10px]"
                    aria-label="Muat ulang GPS dan jarak toko"
                    disabled={refreshingGps || outletsLoading}
                    onclick={refreshGpsAndOutlets}
                >
                    <RefreshCw
                        class="size-4 {refreshingGps ? 'animate-spin' : ''}"
                        strokeWidth={1.5}
                    />
                </Button>
            </div>

            {#if recentOutlets.length > 0}
                <div class="mt-3">
                    <p class="mb-2 text-xs text-muted-foreground">
                        Toko terakhir dikunjungi
                    </p>
                    <div class="flex gap-2 overflow-x-auto pb-1">
                        {#each recentOutlets.slice(0, 5) as outlet (outlet.id)}
                            {@const isSelected = selectedOutlet?.id === outlet.id}
                            <button
                                type="button"
                                class="shrink-0 cursor-pointer rounded-full border px-3 py-1.5 text-xs font-medium transition-colors {isSelected
                                    ? 'border-primary bg-primary text-primary-foreground'
                                    : 'border-border bg-background text-foreground hover:bg-muted'}"
                                onclick={() => {
                                    selectedOutlet =
                                        searchResults.find((o) => o.id === outlet.id) ?? {
                                            id: outlet.id,
                                            code: outlet.code,
                                            name: outlet.name,
                                            address: '',
                                            radius_m: 100,
                                            status: 'ACTIVE',
                                            distance_m: null,
                                        };
                                    pendingVisitInKey = null;
                                }}
                            >
                                {outlet.name}
                            </button>
                        {/each}
                    </div>
                </div>
            {/if}

            <div class="mt-3">
                {#if outletsLoading && searchResults.length === 0}
                    <p class="py-4 text-center text-xs text-muted-foreground">
                        Memuat daftar toko terdekat…
                    </p>
                {:else if searchResults.length === 0}
                    <p class="py-4 text-center text-xs text-muted-foreground">
                        Toko tidak ditemukan. Cek kata kunci atau ajukan toko baru.
                    </p>
                {:else}
                    <div class="max-h-64 space-y-2 overflow-y-auto">
                        {#each searchResults as outlet (outlet.id)}
                            {@const isSelected = selectedOutlet?.id === outlet.id}
                            {@const within =
                                outlet.distance_m !== null
                                    ? outlet.distance_m <= outlet.radius_m
                                    : null}
                            {@const codeText = outletCodeLabel(outlet.code, outlet.status)}
                            <button
                                type="button"
                                class="w-full cursor-pointer rounded-xl border p-3 text-left transition-colors {isSelected
                                    ? 'border-primary bg-primary/5'
                                    : 'border-border bg-card hover:bg-muted/50'}"
                                onclick={() => {
                                    selectedOutlet = outlet;
                                    pendingVisitInKey = null;
                                }}
                            >
                                <div class="flex items-start justify-between gap-2">
                                    <p class="text-sm font-medium text-foreground">
                                        {outlet.name}
                                    </p>
                                    {#if outlet.distance_m !== null}
                                        <div class="flex shrink-0 items-center gap-1.5">
                                            {#if within !== null}
                                                <span
                                                    class="{badgeBase} {within ? toneSuccess : toneWarning}"
                                                >
                                                    {within ? 'Di dalam radius' : 'Di luar radius'}
                                                </span>
                                            {/if}
                                            <span class="text-xs font-medium tabular-nums {isSelected ? 'text-primary dark:text-[#e8b882]' : 'text-muted-foreground'}">
                                                ±{Math.round(outlet.distance_m)} m
                                            </span>
                                        </div>
                                    {/if}
                                </div>
                                <p class="mt-0.5 text-xs text-muted-foreground">
                                    {#if codeText}{codeText}, {/if}radius
                                    <span class="tabular-nums">{outlet.radius_m} m</span>,
                                    {outletStatusLabel(outlet.status)}
                                </p>
                                <p class="mt-0.5 text-xs text-muted-foreground">
                                    {outlet.address}
                                </p>
                            </button>
                        {/each}
                    </div>
                {/if}
            </div>
        </section>
    {/if}

    <section class="rounded-2xl border border-border bg-card p-4">
        <div class="flex items-center justify-between gap-2">
            <h3 class="text-base font-medium text-foreground">Kunjungan hari ini</h3>
            <span class="text-xs tabular-nums text-muted-foreground">
                {todayVisits.length} catatan
            </span>
        </div>
        {#if todayVisits.length === 0}
            <p class="mt-3 text-xs text-muted-foreground">
                Belum ada kunjungan hari ini.
            </p>
        {:else}
            <div class="mt-3 divide-y divide-border">
                {#each todayVisits as visit (visit.id)}
                    {@const statusMeta = visitStatusMeta(visit.visit_status)}
                    {@const verifMeta = verificationMeta(visit.verification_status)}
                    <div class="py-3 first:pt-0 last:pb-0">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span class={statusMeta.className}>{statusMeta.label}</span>
                            {#if verifMeta}
                                <span class={verifMeta.className}>{verifMeta.label}</span>
                            {/if}
                            <span
                                class="{badgeBase} {visit.is_within_radius ? toneSuccess : toneWarning}"
                            >
                                {visit.radius_label}
                            </span>
                        </div>
                        <p class="mt-1.5 text-sm font-medium text-foreground">
                            {visit.outlet_name}
                        </p>
                        {#if visit.outlet_code}
                            <p class="mt-0.5 text-xs text-muted-foreground">
                                {visit.outlet_code}
                            </p>
                        {/if}
                        <p class="mt-1 text-xs font-medium tabular-nums text-foreground">
                            In {visit.visit_in_at ?? '-'}
                            <span class="mx-1 text-muted-foreground">&rarr;</span>
                            Out {visit.visit_out_at ?? '-'}
                        </p>
                    </div>
                {/each}
            </div>
        {/if}
    </section>

    <Sheet bind:open={visitInSheetOpen}>
        <SheetContent
            side="bottom"
            class="max-h-[92dvh] overflow-y-auto rounded-t-[20px] bg-card p-5 pb-[calc(1.25rem_+_env(safe-area-inset-bottom))]"
        >
            <div class="flex flex-col gap-4">
                <div class="pr-8">
                    <h2 class="text-base font-medium text-foreground">Visit In</h2>
                    {#if selectedOutlet}
                        <div class="mt-1 flex flex-wrap items-center gap-1.5">
                            <p class="text-sm font-medium text-primary dark:text-[#e8b882]">
                                {selectedOutlet.name}
                            </p>
                            {#if selectedOutletWithinRadius !== null}
                                <span
                                    class="{badgeBase} {selectedOutletWithinRadius ? toneSuccess : toneWarning}"
                                >
                                    {selectedOutletWithinRadius ? 'Di dalam radius' : 'Di luar radius'}
                                </span>
                            {/if}
                        </div>
                        {#if selectedOutlet.address}
                            <p class="text-xs text-muted-foreground">
                                {[
                                    outletCodeLabel(
                                        selectedOutlet.code,
                                        selectedOutlet.status,
                                    ),
                                    selectedOutlet.address,
                                ]
                                    .filter(Boolean)
                                    .join(', ')}
                            </p>
                        {/if}
                    {/if}
                </div>

                {@render gpsBox(
                    selectedOutlet?.radius_m ?? null,
                    selectedOutlet?.distance_m ?? null,
                    outletLocationMeta,
                )}

                <div>
                    <div class="mb-2 flex items-center justify-between gap-2">
                        <p class="text-xs font-medium text-foreground">
                            Foto selfie
                            <span class="font-normal text-muted-foreground">(wajib kamera langsung)</span>
                        </p>
                        {#if capturedPhoto !== null}
                            <span class="animate-pop-in inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-medium tabular-nums text-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300">
                                <CircleCheck class="animate-check-pop size-3" strokeWidth={1.5} />
                                {Math.round(capturedPhoto.blob.size / 1024)} KB
                            </span>
                        {/if}
                    </div>
                    {#key cameraKey}
                        <LiveCameraCapture
                            facingMode="user"
                            autoStart
                            disabled={submitting}
                            onCapture={(payload) => {
                                capturedPhoto = payload;
                                pendingVisitInKey = null;
                                feedback = null;
                            }}
                        />
                    {/key}
                </div>

                <div>
                    <div class="flex items-center justify-between gap-2">
                        <label for="visit-in-notes" class="text-xs font-medium text-foreground">
                            {isFreeVisit ? 'Tujuan kunjungan' : 'Catatan Visit In'}
                        </label>
                        <span class="text-xs text-muted-foreground">{isFreeVisit ? 'Wajib' : 'Opsional'}</span>
                    </div>
                    <textarea
                        id="visit-in-notes"
                        bind:value={visitInNotes}
                        rows="2"
                        maxlength="500"
                        placeholder="Tulis catatan tambahan (opsional)"
                        class="mt-1.5 w-full rounded-[10px] border border-input bg-background p-3 text-sm leading-5 text-foreground placeholder:text-muted-foreground focus:border-primary focus:ring-2 focus:ring-primary/20 focus:outline-none"
                    ></textarea>
                </div>

                {#if freeNearby !== null && freeNearby.length > 0}
                    <div class="rounded-xl border border-amber-200 bg-amber-50 p-3.5 text-xs text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-200">
                        <p class="font-medium">Ada toko terdaftar dalam 150 m. Apakah tujuan Anda salah satunya?</p>
                        <div class="mt-2 flex flex-col gap-1.5">
                            {#each freeNearby as near (near.id)}
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    class="h-10 w-full cursor-pointer justify-start rounded-[10px] bg-card"
                                    onclick={() => {
                                        selectedOutlet = near;
                                        freeNearby = null;
                                        confirmFreeNearby = false;
                                    }}
                                >
                                    Pilih {near.name}
                                </Button>
                            {/each}
                            <Button
                                type="button"
                                size="sm"
                                class="h-10 w-full cursor-pointer rounded-[10px]"
                                onclick={() => {
                                    confirmFreeNearby = true;
                                    freeNearby = null;
                                    void submitVisitIn();
                                }}
                            >
                                Bukan, tetap kunjungan bebas
                            </Button>
                        </div>
                    </div>
                {/if}

                {#if feedback?.type === 'error'}
                    <p role="alert" class="rounded-xl border border-red-200 bg-red-50 p-3 text-xs text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300">
                        {feedback.message}
                    </p>
                {/if}

                <Button
                    type="button"
                    class="h-14 w-full cursor-pointer rounded-[10px] bg-primary text-base font-medium text-primary-foreground transition-colors hover:bg-[#4E2E17] dark:hover:bg-primary/90 active:scale-[0.98]"
                    disabled={selectedOutlet === null || submitting || refreshingGps || visitActionBlocked}
                    onclick={submitVisitIn}
                >
                    {#if submitting}
                        Memproses…
                    {:else if refreshingGps}
                        Memuat GPS…
                    {:else if selectedOutlet !== null}
                        Kirim Visit In
                    {:else}
                        Pilih toko dulu
                    {/if}
                </Button>
            </div>
        </SheetContent>
    </Sheet>

    <Sheet bind:open={freeOpen}>
        <SheetContent
            side="bottom"
            class="max-h-[92dvh] overflow-y-auto rounded-t-[20px] bg-card p-5 pb-[calc(1.25rem_+_env(safe-area-inset-bottom))]"
        >
            <div class="flex flex-col gap-4">
                <div class="pr-8">
                    <h2 class="text-base font-medium text-foreground">Kunjungan ke tempat lain</h2>
                    <p class="mt-0.5 text-xs text-muted-foreground">
                        Untuk perusahaan, kantor, atau tempat yang tidak terdaftar sebagai toko. Posisi dikunci dari GPS (akurasi wajib 50 m atau lebih baik), maksimal 3 kali per hari.
                    </p>
                </div>
                <div class="flex flex-col gap-3">
                    <div class="grid gap-1.5">
                        <label for="free-kind" class="text-xs font-medium text-foreground">Jenis tempat</label>
                        <select
                            id="free-kind"
                            bind:value={freeKind}
                            class="h-12 rounded-[10px] border border-input bg-background px-3 text-sm text-foreground"
                        >
                            {#each Object.entries(FREE_KIND_LABELS) as [value, label] (value)}
                                <option {value}>{label}</option>
                            {/each}
                        </select>
                    </div>
                    <div class="grid gap-1.5">
                        <label for="free-name" class="text-xs font-medium text-foreground">Nama tempat</label>
                        <Input
                            id="free-name"
                            class="h-12 rounded-[10px] bg-background"
                            bind:value={freeName}
                            maxlength={150}
                            placeholder="Contoh: PT Maju Jaya"
                        />
                    </div>
                </div>
                <Button
                    type="button"
                    class="h-12 w-full cursor-pointer rounded-[10px]"
                    onclick={applyFreePlace}
                >
                    Lanjut ke Visit In
                </Button>
            </div>
        </SheetContent>
    </Sheet>

    <Sheet bind:open={nooOpen}>
        <SheetContent
            side="bottom"
            class="max-h-[92dvh] overflow-y-auto rounded-t-[20px] bg-card p-5 pb-[calc(1.25rem_+_env(safe-area-inset-bottom))]"
        >
            <div class="flex flex-col gap-4">
                <div class="pr-8">
                    <h2 class="text-base font-medium text-foreground">Ajukan toko baru</h2>
                    <p class="mt-0.5 text-xs text-muted-foreground">
                        Lokasi toko dikunci dari GPS saat kirim (akurasi wajib 50 m atau lebih baik).
                    </p>
                </div>

                <div class="flex flex-col gap-3">
                    <div class="grid gap-1.5">
                        <label for="noo-name" class="text-xs font-medium text-foreground">Nama toko</label>
                        <Input
                            id="noo-name"
                            class="h-12 rounded-[10px] bg-background"
                            bind:value={nooName}
                            maxlength={150}
                            placeholder="Contoh: Toko Sumber Makmur"
                        />
                    </div>
                    <div class="grid gap-1.5">
                        <label for="noo-address" class="text-xs font-medium text-foreground">Alamat toko</label>
                        <textarea
                            id="noo-address"
                            bind:value={nooAddress}
                            rows="2"
                            maxlength="500"
                            placeholder="Tulis alamat lengkap toko"
                            class="w-full rounded-[10px] border border-input bg-background p-3 text-sm leading-5 text-foreground placeholder:text-muted-foreground focus:border-primary focus:ring-2 focus:ring-primary/20 focus:outline-none"
                        ></textarea>
                    </div>
                    <div class="grid gap-1.5">
                        <label for="noo-timezone" class="text-xs font-medium text-foreground">Zona waktu</label>
                        <select
                            id="noo-timezone"
                            bind:value={nooTimezone}
                            class="h-12 rounded-[10px] border border-input bg-background px-3 text-sm text-foreground"
                        >
                            <option value="Asia/Jakarta">WIB</option>
                            <option value="Asia/Makassar">WITA</option>
                        </select>
                    </div>
                </div>

                {#if gps !== null && gps.accuracyM !== null && gps.accuracyM <= 50}
                    <p class="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-xs text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300">
                        Akurasi GPS
                        <span class="font-medium tabular-nums">±{Math.round(gps.accuracyM)} m</span>,
                        siap kunci lokasi.
                    </p>
                {:else}
                    <div class="flex flex-col gap-2.5 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-200">
                        <p>
                            {#if gps?.accuracyM != null}
                                Akurasi GPS saat ini
                                <span class="font-medium tabular-nums">±{Math.round(gps.accuracyM)} m</span>
                                (lebih dari 50 m). Pindah ke area terbuka lalu muat ulang GPS.
                            {:else}
                                Lokasi GPS belum siap. Aktifkan GPS lalu muat ulang.
                            {/if}
                        </p>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            class="h-11 w-full cursor-pointer rounded-[10px] bg-card"
                            disabled={refreshingGps || submitting}
                            onclick={onRefreshGps}
                        >
                            {refreshingGps ? 'Memuat…' : 'Muat ulang GPS'}
                        </Button>
                    </div>
                {/if}

                {#if nooNearby !== null && nooNearby.length > 0}
                    <div class="rounded-xl border border-amber-200 bg-amber-50 p-3.5 text-xs text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-200">
                        <p class="font-medium">Ada toko lain dalam radius 100 m:</p>
                        <ul class="mt-1.5 list-disc space-y-1 pl-4">
                            {#each nooNearby as near (near.id)}
                                <li><span class="font-medium">{near.name}</span>: {near.address}</li>
                            {/each}
                        </ul>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            class="mt-3 h-11 w-full cursor-pointer rounded-[10px] bg-card"
                            disabled={submitting || inAppWarning}
                            onclick={() => submitNoo(true)}
                        >
                            Tetap ajukan toko baru
                        </Button>
                    </div>
                {/if}

                {#if feedback?.type === 'error'}
                    <p role="alert" class="rounded-xl border border-red-200 bg-red-50 p-3 text-xs text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300">
                        {feedback.message}
                    </p>
                {/if}

                <Button
                    type="button"
                    class="h-14 w-full cursor-pointer rounded-[10px] bg-primary text-base font-medium text-primary-foreground transition-colors hover:bg-[#4E2E17] dark:hover:bg-primary/90"
                    disabled={submitting || inAppWarning}
                    onclick={() => submitNoo(false)}
                >
                    {submitting ? 'Memproses…' : 'Kirim pengajuan toko baru'}
                </Button>
            </div>
        </SheetContent>
    </Sheet>

    {#if activeVisit}
        <Sheet bind:open={visitOutSheetOpen}>
            <SheetContent
                side="bottom"
                class="max-h-[92dvh] overflow-y-auto rounded-t-[20px] bg-card p-5 pb-[calc(1.25rem_+_env(safe-area-inset-bottom))]"
            >
                <div class="flex flex-col gap-4">
                    <div class="pr-8">
                        <h2 class="text-base font-medium text-foreground">Visit Out</h2>
                        <p class="mt-0.5 text-sm font-medium text-primary dark:text-[#e8b882]">
                            {activeVisit.outlet_location?.name ?? 'Toko'}
                        </p>
                        {#if activeVisit.outlet_location?.address}
                            <p class="text-xs text-muted-foreground">
                                {[
                                    outletCodeLabel(
                                        activeVisit.outlet_location.code,
                                        activeVisit.outlet_location.status,
                                    ),
                                    activeVisit.outlet_location.address,
                                ]
                                    .filter(Boolean)
                                    .join(', ')}
                            </p>
                        {/if}
                    </div>

                    <div class="grid grid-cols-2 gap-2.5">
                        <div class="rounded-xl border border-border bg-background p-3">
                            <p class="text-[11px] text-muted-foreground">Visit In</p>
                            <p class="mt-0.5 text-sm font-medium tabular-nums text-foreground">
                                {activeVisitInTimeLabel} {timezoneLabel(activeOutletTimezone)}
                            </p>
                        </div>
                        <div class="rounded-xl border border-border bg-background p-3">
                            <p class="text-[11px] text-muted-foreground">Durasi</p>
                            <p class="mt-0.5 text-sm font-medium tabular-nums text-foreground">
                                {elapsedLabel}
                            </p>
                        </div>
                    </div>

                    {@render gpsBox(
                        activeOutletRadius,
                        null,
                        refreshingGps
                            ? { label: 'Memuat ulang lokasi & sesi GPS…', className: 'text-muted-foreground' }
                            : gpsUnavailable
                              ? { label: 'GPS tidak tersedia. Aktifkan GPS lalu muat ulang.', className: 'font-medium text-red-700 dark:text-red-400' }
                              : isGpsTokenMissing || isGpsTokenExpired
                                ? { label: 'Sesi GPS kedaluwarsa atau belum siap. Tekan Muat ulang GPS.', className: 'font-medium text-amber-800 dark:text-amber-300' }
                                : visitOutPoorAccuracy
                                  ? { label: 'Sinyal GPS lemah. Wajib isi catatan minimal 10 karakter.', className: 'font-medium text-amber-800 dark:text-amber-300' }
                                  : { label: 'Sinyal GPS siap. Jika di luar radius toko, catatan wajib minimal 10 karakter.', className: 'font-medium text-emerald-700 dark:text-emerald-400' },
                    )}

                    <div>
                        <div class="flex items-center justify-between gap-2">
                            <p class="text-xs font-medium text-foreground">
                                Kategori aktivitas
                            </p>
                            {#if selectedCategoryIds.length > 0}
                                <span class="text-[11px] font-medium tabular-nums text-primary dark:text-[#e8b882]">
                                    {selectedCategoryIds.length} dipilih
                                </span>
                            {/if}
                        </div>
                        {#if categories.length === 0}
                            <p class="mt-1.5 text-xs text-muted-foreground">
                                Belum ada kategori aktivitas aktif.
                            </p>
                        {:else}
                            <div class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2">
                                {#each categories as cat (cat.id)}
                                    {@const checked = selectedCategoryIds.includes(cat.id)}
                                    <label
                                        class="flex min-h-10 cursor-pointer items-center gap-2.5 rounded-[10px] border px-3 py-2 text-xs transition-colors {checked
                                            ? 'border-primary bg-primary/10 font-medium text-foreground'
                                            : 'border-input bg-background text-foreground hover:bg-muted/50'}"
                                    >
                                        <input
                                            type="checkbox"
                                            class="size-4 accent-primary"
                                            {checked}
                                            onchange={() => toggleCategory(cat.id)}
                                        />
                                        <span>{cat.name}</span>
                                    </label>
                                {/each}
                            </div>
                        {/if}
                        <p class="mt-1.5 text-[11px] text-muted-foreground">
                            Wajib pilih minimal 1 aktivitas atau isi catatan kunjungan.
                        </p>
                    </div>

                    <div>
                        <div class="flex items-center justify-between gap-2">
                            <label for="visit-out-notes" class="text-xs font-medium text-foreground">
                                Ringkasan hasil kunjungan
                            </label>
                            {#if visitOutPoorAccuracy}
                                <span
                                    class="text-xs font-medium tabular-nums {visitOutNotes.trim().length >= 10
                                        ? 'text-emerald-700 dark:text-emerald-400'
                                        : 'text-amber-800 dark:text-amber-300'}"
                                >
                                    Wajib ({visitOutNotes.trim().length}/10 karakter)
                                </span>
                            {:else}
                                <span class="text-[11px] text-muted-foreground">
                                    Wajib ≥10 karakter jika luar radius / GPS lemah
                                </span>
                            {/if}
                        </div>
                        <textarea
                            id="visit-out-notes"
                            bind:value={visitOutNotes}
                            oninput={() => {
                                pendingVisitOutKey = null;
                                visitOutNotesError = null;
                            }}
                            rows="3"
                            maxlength="1000"
                            placeholder={visitOutPoorAccuracy
                                ? 'Sinyal GPS lemah / di luar radius: tulis catatan minimal 10 karakter'
                                : 'Tulis ringkasan hasil kunjungan…'}
                            class="mt-1.5 w-full rounded-[10px] border bg-background p-3 text-sm leading-5 text-foreground placeholder:text-muted-foreground focus:border-primary focus:ring-2 focus:ring-primary/20 focus:outline-none {visitOutNotesError
                                ? 'border-red-500 dark:border-red-500'
                                : 'border-input'}"
                        ></textarea>
                        {#if visitOutNotesError}
                            <p
                                role="alert"
                                class="mt-1.5 text-xs font-medium text-red-700 dark:text-red-400"
                            >
                                {visitOutNotesError}
                            </p>
                        {/if}
                        <p class="mt-1.5 rounded-xl border border-amber-200/80 bg-amber-50/70 px-3 py-2 text-[11px] leading-4 text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/40 dark:text-amber-200">
                            Jika di luar radius toko atau sinyal GPS lemah, isi catatan minimal 10 karakter (draf tersimpan otomatis).
                        </p>
                    </div>

                    {#if feedback?.type === 'error'}
                        <div
                            role="alert"
                            class="animate-nudge-x flex items-start gap-2 rounded-xl border border-red-200 bg-red-50 p-3 text-xs leading-5 text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                        >
                            <AlertTriangle class="mt-0.5 size-4 shrink-0" strokeWidth={1.5} />
                            <span>{feedback.message}</span>
                        </div>
                    {/if}

                    <div class="flex flex-col gap-2.5">
                        <Button
                            type="button"
                            class="h-14 w-full cursor-pointer rounded-[10px] bg-primary text-base font-medium text-primary-foreground transition-colors hover:bg-[#4E2E17] dark:hover:bg-primary/90 active:scale-[0.98]"
                            disabled={submitting || refreshingGps || visitActionBlocked || !hasVisitOutInput}
                            onclick={submitVisitOut}
                        >
                            {#if submitting}
                                Memproses…
                            {:else if refreshingGps}
                                Memuat GPS…
                            {:else}
                                Simpan Visit Out
                            {/if}
                        </Button>

                        {#if canCancelNow}
                            <Button
                                type="button"
                                variant="outline"
                                class="h-12 w-full cursor-pointer rounded-[10px]"
                                disabled={submitting}
                                onclick={openCancelSheet}
                            >
                                Batalkan Visit In
                            </Button>
                        {/if}
                    </div>
                </div>
            </SheetContent>
        </Sheet>

        <Sheet bind:open={cancelSheetOpen}>
            <SheetContent
                side="bottom"
                class="max-h-[92dvh] overflow-y-auto rounded-t-[20px] bg-card p-5 pb-[calc(1.25rem_+_env(safe-area-inset-bottom))]"
            >
                <div class="flex flex-col gap-4">
                    <div class="pr-8">
                        <h2 class="text-base font-medium text-foreground">Batalkan Visit In</h2>
                        <p class="mt-0.5 text-sm font-medium text-primary dark:text-[#e8b882]">
                            {activeVisit.outlet_location?.name ?? 'Toko'}
                        </p>
                        <p class="mt-0.5 text-xs text-muted-foreground">
                            Sisa kuota batal hari ini:
                            <span class="font-medium tabular-nums text-foreground">
                                {visitData.cancelQuotaRemaining}
                            </span>
                        </p>
                    </div>

                    <textarea
                        bind:value={cancelReason}
                        rows="3"
                        maxlength="255"
                        placeholder="Alasan pembatalan (min. 10 karakter)"
                        class="w-full rounded-[10px] border border-input bg-background p-3 text-sm leading-5 text-foreground placeholder:text-muted-foreground focus:border-primary focus:ring-2 focus:ring-primary/20 focus:outline-none"
                    ></textarea>

                    {#if feedback?.type === 'error'}
                        <p role="alert" class="rounded-xl border border-red-200 bg-red-50 p-3 text-xs text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300">
                            {feedback.message}
                        </p>
                    {/if}

                    <Button
                        type="button"
                        variant="destructive"
                        class="h-14 w-full cursor-pointer rounded-[10px] text-base font-medium"
                        disabled={submitting}
                        onclick={cancelActiveVisit}
                    >
                        {submitting ? 'Memproses…' : 'Konfirmasi pembatalan'}
                    </Button>
                </div>
            </SheetContent>
        </Sheet>
    {/if}
</div>
