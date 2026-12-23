<script lang="ts">
    import { onDestroy, onMount, untrack } from 'svelte';
    import { router } from '@inertiajs/svelte';
    import { Link } from '@inertiajs/svelte';
    import AlertTriangle from '@lucide/svelte/icons/alert-triangle';
    import ArrowRight from '@lucide/svelte/icons/arrow-right';
    import ChevronRight from '@lucide/svelte/icons/chevron-right';
    import CircleCheck from '@lucide/svelte/icons/circle-check';
    import Clock from '@lucide/svelte/icons/clock';
    import LogIn from '@lucide/svelte/icons/log-in';
    import LogOut from '@lucide/svelte/icons/log-out';
    import MapPin from '@lucide/svelte/icons/map-pin';
    import RefreshCw from '@lucide/svelte/icons/refresh-cw';
    import Store from '@lucide/svelte/icons/store';
    import AppHead from '@/components/AppHead.svelte';
    import KunjunganTab, {
        type VisitDataProp,
    } from '@/components/attendance/KunjunganTab.svelte';
    import LiveCameraCapture from '@/components/LiveCameraCapture.svelte';
    import StatusNotificationCard from '@/components/StatusNotificationCard.svelte';
    import { Button } from '@/components/ui/button';
    import { Sheet, SheetContent } from '@/components/ui/sheet';
    import {
        isInAppBrowser,
        recommendedExternalBrowserInstruction,
    } from '@/lib/deviceCheck';
    import {
        checkDevicePermissions,
        PERMISSIONS_GRANTED_EVENT,
        requestLocationPermission,
    } from '@/lib/devicePermissions';
    import {
        type FreshGpsResult,
        haversineDistanceMeters,
        readXsrfToken,
        requestFreshGps,
    } from '@/lib/gpsClient';
    import { notify } from '@/lib/statusNotify.svelte';
    import { timezoneLabel } from '@/lib/timezone';

    type VerificationStatus =
        | 'AUTO_APPROVED'
        | 'PENDING_REVIEW'
        | 'APPROVED'
        | 'REJECTED';

    type AttendanceSummary = {
        id: number;
        attempt_no: number;
        clock_in_at: string | null;
        clock_out_at: string | null;
        clock_in_status: VerificationStatus;
        clock_out_status: VerificationStatus | null;
        clock_in_anomaly_flags: string[];
        clock_out_anomaly_flags: string[];
        clock_in_reject_reason: string | null;
        clock_out_reject_reason: string | null;
        clock_in_notes: string | null;
        clock_out_notes: string | null;
        late_minutes: number;
        early_leave_minutes: number;
        schedule_start_time: string | null;
        schedule_end_time: string | null;
        auto_close_hours: number | null;
    };

    type OfficeProps = {
        office: {
            name: string;
            radius_m: number;
            timezone: string;
            latitude: number;
            longitude: number;
        };
        serverTimeIso: string;
        workDate: string;
        shift: {
            code: string;
            name: string;
            start_time: string;
            end_time: string;
            grace_period_minutes: number;
        } | null;
        isDayOff: boolean;
        isHoliday?: boolean;
        hasApprovedTimeOff: boolean;
        effectiveStartIso: string | null;
        effectiveEndIso: string | null;
        closeDeadlineIso: string | null;
        retryDeadlineIso?: string | null;
        activeLog: AttendanceSummary | null;
        rejectedLog: AttendanceSummary | null;
        canRetryRejected: boolean;
        canRetryClockOut?: boolean;
        recentLogs: {
            id: number;
            date: string;
            attempt_no: number;
            shift: string | null;
            clock_in_at: string | null;
            clock_out_at: string | null;
            clock_in_status: VerificationStatus;
            clock_out_status: VerificationStatus | null;
            clock_in_flags: string[];
            clock_out_flags: string[];
        }[];
        activeTab?: 'absensi' | 'kunjungan';
        visitData?: (VisitDataProp & { hasInProgressVisit?: boolean }) | null;
    };

    let {
        office,
        serverTimeIso,
        workDate,
        shift,
        isDayOff,
        isHoliday = false,
        hasApprovedTimeOff,
        effectiveStartIso,
        effectiveEndIso,
        closeDeadlineIso,
        retryDeadlineIso = null,
        activeLog,
        rejectedLog,
        canRetryRejected,
        canRetryClockOut = false,
        recentLogs,
        activeTab = 'absensi',
        visitData = null,
    }: OfficeProps = $props();

    let currentTab = $derived<'absensi' | 'kunjungan'>(activeTab);

    const badgeBase =
        'inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] font-medium whitespace-nowrap';
    const toneSuccess =
        'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300';
    const toneWarning =
        'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300';
    const toneError =
        'border-red-200 bg-red-50 text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300';
    const toneFraud =
        'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800/60 dark:bg-rose-950/50 dark:text-rose-300';
    const toneInfo = 'border-primary/25 bg-muted text-primary dark:border-[#e8b882]/30 dark:text-[#e8b882]';
    const toneNeutral = 'border-border bg-muted text-muted-foreground';

    const flagLabels: Record<string, string> = {
        OUT_OF_RADIUS: 'Di luar radius',
        UNCERTAIN_ACCURACY: 'Akurasi GPS meragukan',
        LOW_ACCURACY: 'Sinyal GPS lemah',
        SHARED_DEVICE: 'Perangkat dipakai bersama',
        EARLY_LEAVE: 'Pulang lebih awal',
        LATE_PERMISSION: 'Izin masuk siang',
        MISSED_CLOCK_OUT: 'Belum Clock-Out',
        OFF_DAY_ATTENDANCE: 'Hadir di hari libur',
        IMPOSSIBLE_TRAVEL: 'Perpindahan lokasi terlalu cepat',
        REPEATED_COORDS: 'Titik GPS berulang',
        CONSTANT_ACCURACY: 'Akurasi GPS selalu sama',
        EXACT_CENTER_COORDS: 'Titik GPS persis di pusat lokasi',
        STALE_TIMESTAMP: 'Data GPS kedaluwarsa',
    };

    function verificationMeta(status: VerificationStatus | null): {
        label: string;
        className: string;
    } | null {
        switch (status) {
            case 'APPROVED':
                return { label: 'Disetujui', className: `${badgeBase} ${toneSuccess}` };
            case 'PENDING_REVIEW':
                return { label: 'Menunggu cek HR', className: `${badgeBase} ${toneWarning}` };
            case 'REJECTED':
                return { label: 'Ditolak', className: `${badgeBase} ${toneError}` };
            default:
                return null;
        }
    }

    function flagBadge(flag: string): string {
        if (
            ['SHARED_DEVICE', 'IMPOSSIBLE_TRAVEL', 'REPEATED_COORDS', 'CONSTANT_ACCURACY', 'STALE_TIMESTAMP'].includes(
                flag,
            )
        ) {
            return `${badgeBase} ${toneFraud}`;
        }

        if (flag === 'OFF_DAY_ATTENDANCE') {
            return `${badgeBase} ${toneInfo}`;
        }

        if (
            ['OUT_OF_RADIUS', 'UNCERTAIN_ACCURACY', 'LOW_ACCURACY', 'EARLY_LEAVE', 'LATE_PERMISSION', 'MISSED_CLOCK_OUT'].includes(
                flag,
            )
        ) {
            return `${badgeBase} ${toneWarning}`;
        }

        return `${badgeBase} ${toneNeutral}`;
    }

    function flagLabel(flag: string): string {
        return flagLabels[flag] ?? flag.replaceAll('_', ' ');
    }

    function toMs(iso: string | null): number | null {
        if (iso === null) {
            return null;
        }

        const parsed = Date.parse(iso);

        return Number.isNaN(parsed) ? null : parsed;
    }

    function formatTime(iso: string | null): string {
        const ms = toMs(iso);

        if (ms === null) {
            return '-';
        }

        return new Intl.DateTimeFormat('id-ID', {
            timeZone: office.timezone,
            hour: '2-digit',
            minute: '2-digit',
            hourCycle: 'h23',
        }).format(new Date(ms));
    }

    function shortDateParts(value: string): { day: string; month: string } {
        const [, , day = '--'] = value.split('-');
        const month = new Intl.DateTimeFormat('id-ID', {
            timeZone: office.timezone,
            month: 'short',
        }).format(new Date(`${value}T12:00:00Z`));

        return { day, month };
    }

    function recentFlags(log: OfficeProps['recentLogs'][number]): string[] {
        return [...new Set([...log.clock_in_flags, ...log.clock_out_flags])];
    }

    const dateLabel = $derived.by(
        () =>
            new Intl.DateTimeFormat('id-ID', {
                timeZone: office.timezone,
                weekday: 'long',
                day: 'numeric',
                month: 'long',
                year: 'numeric',
            }).format(new Date(`${workDate}T12:00:00Z`)),
    );

    let inAppWarning = $state(false);
    let gps = $state<FreshGpsResult | null>(null);
    let refreshingGps = $state(false);
    let holdingGps = $state(false);
    let gpsRefreshNotice = $state<{
        type: 'success' | 'error';
        text: string;
    } | null>(null);
    let lastGpsUpdatedAt = $state<string | null>(null);
    let gpsNoticeTimer: ReturnType<typeof setTimeout> | null = null;
    let holdTimer: ReturnType<typeof setTimeout> | null = null;
    let holdTriggered = false;
    let destroyed = false;
    let capturedPhoto = $state<{ blob: Blob; cameraToken: string } | null>(
        null,
    );
    let notes = $state('');
    let latePermission = $state(false);
    let submitting = $state(false);
    let pendingIdempotencyKey = $state<string | null>(null);
    let cameraKey = $state(0);
    let sheetOpen = $state(false);
    let wasSheetOpen = false;
    let feedback = $state<{
        type: 'error' | 'success';
        message: string;
    } | null>(null);

    $effect(() => {
        const isOpen = sheetOpen;
        if (wasSheetOpen && !isOpen) {
            untrack(() => {
                if (feedback?.type === 'error') {
                    feedback = null;
                }
            });
        }
        wasSheetOpen = isOpen;
    });
    let clockOffsetMs = 0;
    let clockTickMs = $state(0);
    let localTickMs = $state(Date.now());
    let timer: ReturnType<typeof setInterval> | null = null;

    const nowMs = $derived(
        clockTickMs !== 0
            ? clockTickMs
            : serverTimeIso !== null
              ? Date.parse(serverTimeIso)
              : Date.now(),
    );

    const liveClockText = $derived(
        new Intl.DateTimeFormat('id-ID', {
            timeZone: office.timezone,
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            hourCycle: 'h23',
        }).format(new Date(nowMs)),
    );

    function syncClockTicks() {
        const now = Date.now();
        localTickMs = now;
        clockTickMs = now + clockOffsetMs;
    }

    function handleVisibilityChange() {
        if (document.visibilityState === 'visible') {
            syncClockTicks();
        }
    }

    function handlePermissionsGranted() {
        void refreshGps(true);
    }

    $effect(() => {
        const parsed = serverTimeIso !== null ? Date.parse(serverTimeIso) : NaN;
        if (!Number.isNaN(parsed)) {
            clockOffsetMs = parsed - Date.now();
            syncClockTicks();
        }
    });

    onMount(() => {
        const parsed = serverTimeIso !== null ? Date.parse(serverTimeIso) : NaN;
        clockOffsetMs = Number.isNaN(parsed) ? 0 : parsed - Date.now();
        syncClockTicks();
        timer = setInterval(syncClockTicks, 1000);
        inAppWarning = isInAppBrowser();
        window.addEventListener(
            PERMISSIONS_GRANTED_EVENT,
            handlePermissionsGranted,
        );
        document.addEventListener('visibilitychange', handleVisibilityChange);
        void refreshGps(false);
    });

    onDestroy(() => {
        destroyed = true;
        clearHoldTimer();
        if (timer) {
            clearInterval(timer);
        }
        if (gpsNoticeTimer) {
            clearTimeout(gpsNoticeTimer);
        }
        if (typeof window !== 'undefined') {
            window.removeEventListener(
                PERMISSIONS_GRANTED_EVENT,
                handlePermissionsGranted,
            );
        }
        if (typeof document !== 'undefined') {
            document.removeEventListener(
                'visibilitychange',
                handleVisibilityChange,
            );
        }
    });

    function clearHoldTimer() {
        if (holdTimer !== null) {
            clearTimeout(holdTimer);
            holdTimer = null;
        }
        holdingGps = false;
    }

    function startGpsHold(event: PointerEvent) {
        if (event.button !== 0 || refreshingGps || submitting) {
            return;
        }

        clearHoldTimer();
        holdTriggered = false;
        holdingGps = true;
        holdTimer = setTimeout(() => {
            holdTimer = null;
            holdingGps = false;
            holdTriggered = true;
            void handleHoldGpsPermission();
        }, 3000);
    }

    function handleReloadButtonClick() {
        if (holdTriggered) {
            holdTriggered = false;
            return;
        }

        void refreshGps(true);
    }

    async function handleHoldGpsPermission() {
        const snapshot = await checkDevicePermissions();
        if (destroyed) {
            return;
        }

        if (snapshot.geolocation === 'granted') {
            notify.success(
                'GPS Sudah Diizinkan',
                'Perangkat dan browser ini sudah mengizinkan akses lokasi GPS.',
            );
            if (
                gps === null ||
                gps.status === 'PERMISSION_DENIED' ||
                gps.lat === null
            ) {
                void refreshGps(false);
            }
            return;
        }

        if (snapshot.geolocation === 'unsupported') {
            notify.error(
                'GPS Tidak Didukung',
                'Browser atau perangkat ini tidak mendukung layanan lokasi GPS.',
            );
            return;
        }

        notify.error(
            'Izin GPS Diperlukan',
            snapshot.geolocation === 'denied'
                ? 'Akses lokasi GPS masih diblokir browser. Aktifkan izin lokasi di setelan situs, lalu tekan tombol di bawah.'
                : 'Browser belum mengizinkan akses lokasi GPS. Ketuk tombol di bawah untuk meminta izin lokasi.',
            {
                actionLabel: 'Izinkan GPS',
                onAction: async () => {
                    const next = await requestLocationPermission();
                    if (next === 'granted') {
                        notify.success(
                            'Izin GPS Aktif',
                            'Akses lokasi GPS sudah aktif. Lokasi sedang diperbarui.',
                        );
                        void refreshGps(false);
                        return;
                    }

                    notify.error(
                        'Izin GPS Ditolak',
                        'Izin lokasi belum diberikan. Buka ikon setelan di bilah alamat browser untuk mengaktifkan Lokasi.',
                    );
                },
            },
        );
    }

    function showGpsNotice(type: 'success' | 'error', text: string) {
        gpsRefreshNotice = { type, text };
        if (gpsNoticeTimer) {
            clearTimeout(gpsNoticeTimer);
        }
        gpsNoticeTimer = setTimeout(() => {
            gpsRefreshNotice = null;
        }, 2500);
    }

    async function refreshGps(showNotice = true) {
        if (refreshingGps) {
            return;
        }

        refreshingGps = true;
        if (gps !== null) {
            gps = {
                ...gps,
                gpsSessionToken: null,
                issuedAt: null,
                receivedAtMs: null,
                ttlSeconds: null,
            };
        }
        const startedAt = Date.now();

        try {
            const result = await requestFreshGps(office.radius_m);
            const elapsed = Date.now() - startedAt;

            if (elapsed < 450) {
                await new Promise((resolve) =>
                    setTimeout(resolve, 450 - elapsed),
                );
            }

            if (destroyed) {
                return;
            }

            gps = result;

            if (result.status === 'OK' || result.status === 'POOR_ACCURACY') {
                lastGpsUpdatedAt = new Intl.DateTimeFormat('id-ID', {
                    timeZone: office.timezone,
                    hour: '2-digit',
                    minute: '2-digit',
                    second: '2-digit',
                    hourCycle: 'h23',
                }).format(new Date(Date.now() + clockOffsetMs));

                if (showNotice) {
                    showGpsNotice('success', 'Lokasi diperbarui');
                }
            } else if (showNotice) {
                showGpsNotice(
                    'error',
                    result.status === 'PERMISSION_DENIED'
                        ? 'Izin GPS ditolak'
                        : 'GPS gagal',
                );
            }
        } finally {
            refreshingGps = false;
        }
    }

    const closeDeadlineMs = $derived(toMs(closeDeadlineIso));
    const isClockOutRetry = $derived(
        canRetryClockOut &&
            activeLog !== null &&
            activeLog.clock_out_status === 'REJECTED' &&
            (closeDeadlineMs === null || nowMs <= closeDeadlineMs),
    );
    const isClockOutMode = $derived(
        activeLog !== null && (activeLog.clock_out_at === null || isClockOutRetry),
    );
    const isFinishedToday = $derived(
        activeLog !== null && activeLog.clock_out_at !== null && !isClockOutRetry,
    );
    const isMissedClockOut = $derived(
        activeLog !== null &&
            activeLog.clock_out_at === null &&
            activeLog.clock_out_anomaly_flags.includes('MISSED_CLOCK_OUT'),
    );
    const isClockInRejectedActive = $derived(
        activeLog !== null && activeLog.clock_in_status === 'REJECTED',
    );
    const isClockOutRejected = $derived(
        activeLog?.clock_out_status === 'REJECTED',
    );

    const effectiveStartMs = $derived(toMs(effectiveStartIso));
    const effectiveEndMs = $derived(toMs(effectiveEndIso));
    const effectiveRetryDeadlineIso = $derived(
        retryDeadlineIso ?? effectiveEndIso ?? closeDeadlineIso,
    );
    const lateCutoffMs = $derived(
        effectiveStartMs !== null && shift !== null
            ? effectiveStartMs + shift.grace_period_minutes * 60000
            : null,
    );

    const isLateNow = $derived(
        !isClockOutMode &&
            !isDayOff &&
            lateCutoffMs !== null &&
            nowMs > lateCutoffMs,
    );

    const lateMinutesNow = $derived(
        isLateNow && effectiveStartMs !== null
            ? Math.max(1, Math.floor((nowMs - effectiveStartMs) / 60000))
            : 0,
    );

    const earlyLeaveMinutes = $derived.by(() => {
        if (!isClockOutMode || isDayOff || effectiveEndMs === null) {
            return 0;
        }

        const remaining = effectiveEndMs - nowMs;

        return remaining > 0 ? Math.max(1, Math.floor(remaining / 60000)) : 0;
    });

    const isEarlyLeave = $derived(earlyLeaveMinutes > 0);

    const isRetry = $derived(!isClockOutMode && rejectedLog !== null);

    const isRetryAfterEnd = $derived(
        isRetry && effectiveEndMs !== null && nowMs >= effectiveEndMs,
    );

    const clockOutRetryAfterEnd = $derived.by(() => {
        if (
            !isClockOutMode ||
            activeLog === null ||
            activeLog.attempt_no <= 1 ||
            effectiveEndMs === null
        ) {
            return false;
        }

        const clockInMs = toMs(activeLog.clock_in_at);

        return clockInMs !== null && clockInMs >= effectiveEndMs;
    });

    const distanceM = $derived.by(() => {
        if (gps === null || gps.lat === null || gps.lng === null) {
            return null;
        }

        return haversineDistanceMeters(
            gps.lat,
            gps.lng,
            office.latitude,
            office.longitude,
        );
    });

    const accuracyM = $derived(gps?.accuracyM ?? null);
    const isOutsideRadius = $derived(
        distanceM !== null && distanceM > office.radius_m,
    );
    const isAccuracyPoor = $derived(
        accuracyM !== null &&
            (accuracyM > 100 || accuracyM > office.radius_m),
    );

    const geoRequiresNotes = $derived.by(() => {
        if (distanceM !== null && distanceM > office.radius_m) {
            return true;
        }

        if (accuracyM === null) {
            return false;
        }

        return accuracyM > office.radius_m || accuracyM > 100;
    });

    const gpsMeta = $derived.by<{ label: string; className: string }>(() => {
        if (gps === null) {
            return { label: 'Menunggu lokasi GPS…', className: 'text-muted-foreground' };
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
            return { label: 'Menunggu lokasi GPS…', className: 'text-muted-foreground' };
        }

        if (isOutsideRadius) {
            return {
                label: 'Anda di luar radius kantor. Wajib tulis alasan.',
                className: 'font-medium text-amber-800 dark:text-amber-300',
            };
        }

        if (isAccuracyPoor) {
            return {
                label: 'Sinyal GPS lemah. Wajib tulis alasan minimal 10 karakter.',
                className: 'font-medium text-amber-800 dark:text-amber-300',
            };
        }

        return {
            label: 'Anda di dalam radius kantor.',
            className: 'font-medium text-emerald-700 dark:text-emerald-400',
        };
    });

    const notesReasons = $derived.by<string[]>(() => {
        const reasons: string[] = [];

        if (geoRequiresNotes) {
            reasons.push('Lokasi di luar radius atau sinyal GPS lemah');
        }

        if (isDayOff) {
            reasons.push('Masuk di hari libur');
        }

        if (isEarlyLeave) {
            reasons.push(`Pulang ${earlyLeaveMinutes} menit lebih awal`);
        }

        if (isRetry) {
            reasons.push(
                isRetryAfterEnd
                    ? 'Absen ulang setelah ditolak HR dan jam shift selesai'
                    : 'Absen ulang setelah absensi sebelumnya ditolak HR',
            );
        }

        if (clockOutRetryAfterEnd) {
            reasons.push('Clock-Out dari absen ulang');
        }

        if (latePermission) {
            reasons.push('Izin masuk siang (alasan minimal 10 karakter)');
        }

        return reasons;
    });

    const requiresNotes = $derived(notesReasons.length > 0);

    const notesPlaceholder = $derived.by(() => {
        if (!requiresNotes) {
            return 'Tulis catatan tambahan (opsional)...';
        }

        if (isEarlyLeave) {
            return 'Tulis alasan pulang lebih awal...';
        }

        if (geoRequiresNotes) {
            return 'Tulis alasan lokasi atau sinyal GPS...';
        }

        if (isDayOff) {
            return 'Tulis alasan masuk di hari libur...';
        }

        if (latePermission) {
            return 'Tulis alasan izin masuk siang (minimal 10 karakter)...';
        }

        if (isRetry || clockOutRetryAfterEnd) {
            return 'Tulis alasan absen ulang (minimal 10 karakter)...';
        }

        return 'Tulis catatan tambahan (opsional)...';
    });

    const showForm = $derived(
        !hasApprovedTimeOff &&
            !isFinishedToday &&
            !isMissedClockOut &&
            !isClockInRejectedActive &&
            !(rejectedLog !== null && !canRetryRejected),
    );

    const hasInProgressVisit = $derived(Boolean(visitData?.hasInProgressVisit));
    const canClockIn = $derived(showForm && !isClockOutMode && !inAppWarning);
    const canClockOut = $derived(
        showForm && isClockOutMode && !inAppWarning && !hasInProgressVisit,
    );

    const nextAttemptNo = $derived(
        isClockOutMode
            ? (activeLog?.attempt_no ?? 1)
            : rejectedLog !== null
              ? rejectedLog.attempt_no + 1
              : 1,
    );

    const submitDisabled = $derived(
        submitting ||
            inAppWarning ||
            gps?.status === 'PERMISSION_DENIED' ||
            gps?.status === 'GPS_UNAVAILABLE' ||
            (isClockOutMode && hasInProgressVisit) ||
            (rejectedLog !== null && !canRetryRejected),
    );

    const summaryMeta = $derived.by<{ label: string; className: string }>(() => {
        if (hasApprovedTimeOff) {
            return {
                label: 'Cuti / Izin',
                className: `${badgeBase} ${toneNeutral}`,
            };
        }

        if (isHoliday && activeLog === null) {
            return {
                label: 'Hari libur',
                className: `${badgeBase} ${toneNeutral}`,
            };
        }

        if (rejectedLog !== null) {
            return { label: 'Ditolak', className: `${badgeBase} ${toneError}` };
        }

        if (activeLog === null) {
            return {
                label: 'Belum absen',
                className: `${badgeBase} ${toneWarning}`,
            };
        }

        if (isMissedClockOut) {
            return {
                label: 'Belum Clock-Out',
                className: `${badgeBase} ${toneWarning}`,
            };
        }

        if (isClockOutRetry) {
            return {
                label: 'Clock-Out Ditolak',
                className: `${badgeBase} ${toneError}`,
            };
        }

        const latestStatus = activeLog.clock_out_status ?? activeLog.clock_in_status;
        if (latestStatus === 'PENDING_REVIEW') {
            return {
                label: 'Menunggu cek HR',
                className: `${badgeBase} ${toneWarning}`,
            };
        }
        if (latestStatus === 'REJECTED') {
            return { label: 'Ditolak', className: `${badgeBase} ${toneError}` };
        }

        return {
            label: isFinishedToday ? 'Selesai absen' : 'Sudah Clock-In',
            className: `${badgeBase} ${toneSuccess}`,
        };
    });

    const gpsConsoleState = $derived.by<{ label: string; dotClass: string }>(
        () => {
            if (gps === null || gps.lat === null || gps.lng === null) {
                if (
                    gps?.status === 'PERMISSION_DENIED' ||
                    gps?.status === 'GPS_UNAVAILABLE'
                ) {
                    return {
                        label: 'GPS tidak aktif',
                        dotClass: 'bg-red-400',
                    };
                }

                return {
                    label: 'Mencari sinyal GPS…',
                    dotClass: 'bg-[#E0A44A] animate-pulse',
                };
            }

            if (isOutsideRadius || isAccuracyPoor) {
                return {
                    label: isOutsideRadius
                        ? `Di luar radius (${Math.round(distanceM ?? 0)} m)`
                        : `Akurasi lemah (${Math.round(accuracyM ?? 0)} m)`,
                    dotClass: 'bg-amber-300',
                };
            }

            return {
                label: `Dalam radius (${Math.round(distanceM ?? 0)} m)`,
                dotClass: 'bg-emerald-400',
            };
        },
    );

    const formTitle = $derived(
        isClockOutMode
            ? isClockOutRetry
                ? 'Clock-Out Ulang'
                : 'Clock-Out'
            : rejectedLog !== null
              ? 'Absen Ulang (Clock-In)'
              : 'Clock-In',
    );

    const buttonLabel = $derived(
        isClockOutMode
            ? isClockOutRetry
                ? 'Clock-Out Ulang Sekarang'
                : 'Clock-Out Sekarang'
            : rejectedLog !== null
              ? 'Absen Ulang Sekarang'
              : 'Clock-In Sekarang',
    );

    let lastModeClockOut: boolean | null = null;

    function openAttendance() {
        if (!canClockIn && !canClockOut) {
            return;
        }

        if (lastModeClockOut !== null && lastModeClockOut !== isClockOutMode) {
            pendingIdempotencyKey = null;
        }
        lastModeClockOut = isClockOutMode;
        feedback = null;
        sheetOpen = true;
    }

    async function submitAttendance() {
        if (submitting) {
            return;
        }

        feedback = null;

        if (rejectedLog !== null && !canRetryRejected) {
            feedback = {
                type: 'error',
                message:
                    'Waktu absen ulang sudah habis. Hubungi HR.',
            };
            return;
        }

        submitting = true;

        try {
            // PRD v8: token is issued on the initial fix or manual refresh only, so STALE_TIMESTAMP stays meaningful.
            const fresh = gps;

            if (
                fresh === null ||
                fresh.gpsSessionToken === null ||
                fresh.lat === null ||
                fresh.lng === null
            ) {
                feedback = {
                    type: 'error',
                    message: 'Lokasi GPS belum siap. Tekan Muat Ulang GPS.',
                };
                return;
            }

            if (capturedPhoto === null) {
                feedback = {
                    type: 'error',
                    message: 'Ambil foto selfie dulu pakai kamera.',
                };
                return;
            }

            const freshDistance = haversineDistanceMeters(
                fresh.lat,
                fresh.lng,
                office.latitude,
                office.longitude,
            );
            const freshAccuracy = fresh.accuracyM;

            if (isClockOutMode && hasInProgressVisit) {
                feedback = {
                    type: 'error',
                    message: 'Selesaikan Visit-Out terlebih dahulu sebelum Clock-Out.',
                };
                return;
            }

            const freshGeoNotes =
                freshDistance > office.radius_m ||
                (freshAccuracy !== null &&
                    (freshAccuracy > office.radius_m || freshAccuracy > 100));

            const now = Date.now() + clockOffsetMs;
            const freshEarlyLeave =
                isClockOutMode &&
                !isDayOff &&
                effectiveEndMs !== null &&
                now < effectiveEndMs;
            const freshRetry = !isClockOutMode && rejectedLog !== null;
            const clockInMs = activeLog !== null ? toMs(activeLog.clock_in_at) : null;
            const freshClockOutRetry =
                isClockOutMode &&
                activeLog !== null &&
                activeLog.attempt_no > 1 &&
                effectiveEndMs !== null &&
                clockInMs !== null &&
                clockInMs >= effectiveEndMs;

            const trimmedNotes = notes.trim();
            const freshRequiresNotes =
                freshGeoNotes ||
                isDayOff ||
                freshEarlyLeave ||
                freshRetry ||
                freshClockOutRetry ||
                latePermission;

            if (freshRequiresNotes && trimmedNotes.length < 10) {
                feedback = {
                    type: 'error',
                    message: 'Tulis alasan minimal 10 karakter.',
                };
                return;
            }

            if (pendingIdempotencyKey === null) {
                pendingIdempotencyKey = crypto.randomUUID();
            }

            const form = new FormData();
            form.append('idempotency_key', pendingIdempotencyKey);
            form.append('lat', String(fresh.lat));
            form.append('lng', String(fresh.lng));
            form.append('accuracy_m', String(fresh.accuracyM ?? 0));
            form.append('gps_session_token', fresh.gpsSessionToken);
            form.append('camera_token', capturedPhoto.cameraToken);
            form.append('photo', capturedPhoto.blob, 'selfie.jpg');

            if (trimmedNotes !== '') {
                form.append('notes', trimmedNotes);
            }

            if (latePermission) {
                form.append('is_late_permission', '1');
            }

            const endpoint = isClockOutMode
                ? '/attendance/office/clock-out'
                : '/attendance/office/clock-in';

            const res = await fetch(endpoint, {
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
            };

            if (!res.ok) {
                const firstErr = data.errors
                    ? Object.values(data.errors).flat()[0]
                    : null;
                const errMsg =
                    firstErr ?? data.message ?? 'Gagal menyimpan absensi.';

                if (
                    res.status === 403 ||
                    (res.status === 422 &&
                        (Boolean(data.errors?.gps_session_token) ||
                            /gps|sesi|token/i.test(errMsg)))
                ) {
                    if (gps !== null) {
                        gps = {
                            ...gps,
                            gpsSessionToken: null,
                            issuedAt: null,
                            receivedAtMs: null,
                            ttlSeconds: null,
                        };
                    }
                    void refreshGps(false);
                }

                feedback = {
                    type: 'error',
                    message: errMsg,
                };
                return;
            }

            pendingIdempotencyKey = null;
            capturedPhoto = null;
            notes = '';
            latePermission = false;
            cameraKey += 1;
            sheetOpen = false;
            feedback = null;
            if (gps !== null) {
                gps = {
                    ...gps,
                    gpsSessionToken: null,
                    issuedAt: null,
                    receivedAtMs: null,
                    ttlSeconds: null,
                };
            }
            void refreshGps(false);
            notify.success(
                isClockOutMode ? 'Clock-Out Berhasil' : 'Clock-In Berhasil',
                isClockOutMode
                    ? 'Clock-Out berhasil dicatat.'
                    : 'Clock-In berhasil dicatat.',
            );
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

<AppHead title={currentTab === 'kunjungan' ? 'Kunjungan' : 'Absensi'} />

{#snippet phaseRow(
    label: string,
    at: string | null,
    status: VerificationStatus | null,
    flags: string[],
    durationBadge: string | null = null,
)}
    <div class="space-y-1.5 py-2.5 first:pt-0 last:pb-0">
        <div class="flex items-center justify-between gap-2">
            <span class="text-xs font-medium text-muted-foreground">{label}</span>
            <span class="text-xs font-semibold tabular-nums text-foreground">
                {formatTime(at)}
            </span>
        </div>
        {#if status || durationBadge !== null || flags.length > 0}
            <div class="flex flex-wrap items-center gap-1.5">
                {#if status}
                    {@const meta = verificationMeta(status)}
                    {#if meta}
                        <span class={meta.className}>{meta.label}</span>
                    {/if}
                {/if}
                {#if durationBadge !== null}
                    <span class={`${badgeBase} ${toneWarning}`}>
                        {durationBadge}
                    </span>
                {/if}
                {#each flags as flag (flag)}
                    <span class={flagBadge(flag)}>{flagLabel(flag)}</span>
                {/each}
            </div>
        {/if}
    </div>
{/snippet}

<div class="flex flex-col gap-4">
    {#if visitData !== null}
        <div
            role="tablist"
            aria-label="Pilih mode absensi atau kunjungan"
            class="grid grid-cols-2 gap-1.5 rounded-2xl border border-border bg-card p-1.5"
        >
            <button
                type="button"
                role="tab"
                aria-selected={currentTab === 'absensi'}
                class="flex min-h-10 cursor-pointer items-center justify-center gap-2 rounded-xl px-3 text-xs font-semibold transition-colors {currentTab ===
                'absensi'
                    ? 'bg-primary text-primary-foreground'
                    : 'text-muted-foreground hover:bg-muted hover:text-foreground'}"
                onclick={() => {
                    currentTab = 'absensi';
                }}
            >
                <MapPin class="size-3.5 shrink-0" strokeWidth={1.75} />
                <span>Absensi</span>
            </button>
            <button
                type="button"
                role="tab"
                aria-selected={currentTab === 'kunjungan'}
                class="flex min-h-10 cursor-pointer items-center justify-center gap-2 rounded-xl px-3 text-xs font-semibold transition-colors {currentTab ===
                'kunjungan'
                    ? 'bg-primary text-primary-foreground'
                    : 'text-muted-foreground hover:bg-muted hover:text-foreground'}"
                onclick={() => {
                    currentTab = 'kunjungan';
                }}
            >
                <Store class="size-3.5 shrink-0" strokeWidth={1.75} />
                <span>Kunjungan</span>
                {#if hasInProgressVisit}
                    <span
                        class="inline-flex size-2 rounded-full bg-amber-400"
                        title="Kunjungan sedang berlangsung"
                    ></span>
                {:else if visitData.todayVisits.length > 0}
                    <span
                        class="rounded-full px-1.5 py-0.5 text-[10px] tabular-nums {currentTab ===
                        'kunjungan'
                            ? 'bg-primary-foreground/20 text-primary-foreground'
                            : 'bg-muted text-muted-foreground'}"
                    >
                        {visitData.todayVisits.length}
                    </span>
                {/if}
            </button>
        </div>
    {/if}

    {#if inAppWarning}
        <div
            role="alert"
            class="animate-nudge-x rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
        >
            <p class="flex items-center gap-2 font-medium">
                <AlertTriangle class="size-4 shrink-0" strokeWidth={1.5} />
                Buka di browser utama
            </p>
            <p class="mt-1 text-xs leading-5">
                {recommendedExternalBrowserInstruction()}
            </p>
        </div>
    {/if}

    {#if currentTab === 'kunjungan' && visitData !== null}
        <KunjunganTab
            {visitData}
            homeTimezone={office.timezone}
            todayDate={workDate}
            {isDayOff}
            {hasApprovedTimeOff}
            {inAppWarning}
            {gps}
            {refreshingGps}
            {nowMs}
            localNowMs={localTickMs}
            onRefreshGps={() => refreshGps(true)}
            onInvalidateGpsToken={() => {
                if (gps !== null) {
                    gps = {
                        ...gps,
                        gpsSessionToken: null,
                        issuedAt: null,
                        receivedAtMs: null,
                        ttlSeconds: null,
                    };
                }
            }}
            onSwitchToAbsensi={() => {
                currentTab = 'absensi';
            }}
        />
    {:else}

    <section
        class="relative overflow-hidden rounded-[20px] bg-primary p-5 text-white dark:bg-[#5C3A1B]"
    >
        <div class="relative flex items-start justify-between gap-3">
            <div class="min-w-0">
                <p class="text-xs text-white/80">
                    {dateLabel}
                </p>
                <div class="mt-2 flex items-baseline gap-2.5">
                    <p
                        class="text-[40px] leading-11 font-medium tracking-tight tabular-nums text-white"
                        aria-label="Jam server saat ini"
                    >
                        {liveClockText}
                    </p>
                    <span
                        class="inline-flex items-center gap-1.5 text-xs text-white/80"
                    >
                        <span
                            class="size-2 rounded-full bg-success"
                            aria-hidden="true"
                        ></span>
                        {timezoneLabel(office.timezone)}
                    </span>
                </div>
            </div>
            <span class={summaryMeta.className}>
                {summaryMeta.label}
            </span>
        </div>

        <div class="relative mt-4 rounded-2xl bg-black/15 p-3.5">
            <div class="flex items-center justify-between gap-2 text-xs">
                <span class="flex items-center gap-1.5 font-medium text-white">
                    <Clock class="size-4 text-white/75" strokeWidth={1.5} />
                    {#if isHoliday}
                        Hari Libur
                    {:else if shift}
                        Shift {shift.code}
                    {:else}
                        Fleksibel / Libur
                    {/if}
                </span>
                <span class="text-xs text-white/75">
                    Toleransi
                    {!isHoliday && shift !== null ? `${shift.grace_period_minutes} mnt` : '-'}
                </span>
            </div>

            <div class="mt-3 grid grid-cols-[1fr_auto_1fr] items-center gap-3 rounded-xl bg-white/10 px-3.5 py-2.5">
                <div class="min-w-0">
                    <p class="text-[11px] text-white/70">Jadwal masuk</p>
                    <p class="mt-1 text-lg leading-none font-medium tabular-nums text-white">
                        {isHoliday ? '-' : formatTime(effectiveStartIso)}
                    </p>
                </div>
                <span class="text-sm text-white/45" aria-hidden="true">&rarr;</span>
                <div class="min-w-0 text-right">
                    <p class="text-[11px] text-white/70">Jadwal pulang</p>
                    <p class="mt-1 text-lg leading-none font-medium tabular-nums text-white">
                        {isHoliday ? '-' : formatTime(effectiveEndIso)}
                    </p>
                </div>
            </div>

            {#if activeLog !== null}
                <div class="mt-3 space-y-2 border-t border-white/15 pt-3 text-white">
                    <p class="text-[11px] text-white/75">
                        Catatan hari ini (Percobaan #{activeLog.attempt_no})
                    </p>
                    <div class="rounded-xl bg-card p-3 text-foreground">
                        <div class="divide-y divide-border/70">
                            {@render phaseRow(
                                'Masuk',
                                activeLog.clock_in_at,
                                activeLog.clock_in_status,
                                activeLog.clock_in_anomaly_flags,
                                activeLog.late_minutes > 0
                                    ? `Terlambat ${activeLog.late_minutes} menit`
                                    : null,
                            )}
                            {#if activeLog.clock_out_at !== null || activeLog.clock_out_status !== null}
                                {@render phaseRow(
                                    'Pulang',
                                    activeLog.clock_out_at,
                                    activeLog.clock_out_status,
                                    activeLog.clock_out_anomaly_flags,
                                    activeLog.early_leave_minutes > 0
                                        ? `Pulang awal ${activeLog.early_leave_minutes} menit`
                                        : null,
                                )}
                            {/if}
                        </div>
                    </div>
                </div>
            {:else if rejectedLog !== null}
                <div class="mt-3 border-t border-white/15 pt-3">
                    <div class="rounded-xl bg-card p-3 text-foreground">
                        <div class="divide-y divide-border/70">
                            {@render phaseRow(
                                'Masuk',
                                rejectedLog.clock_in_at,
                                rejectedLog.clock_in_status,
                                rejectedLog.clock_in_anomaly_flags,
                            )}
                            {#if rejectedLog.clock_out_at !== null || rejectedLog.clock_out_status !== null}
                                {@render phaseRow(
                                    'Pulang',
                                    rejectedLog.clock_out_at,
                                    rejectedLog.clock_out_status,
                                    rejectedLog.clock_out_anomaly_flags,
                                )}
                            {/if}
                        </div>
                    </div>
                </div>
            {/if}
        </div>

        <div
            class="relative mt-3 flex items-center justify-between gap-3 rounded-2xl bg-white/10 px-3.5 py-2.5 text-xs"
        >
            <div class="flex min-w-0 items-center gap-2.5">
                {#if refreshingGps}
                    <span
                        class="relative flex size-2.5 shrink-0 items-center justify-center"
                        aria-hidden="true"
                    >
                        <span
                            class="animate-radar-pulse absolute inline-flex size-full rounded-full bg-highlight"
                        ></span>
                        <span
                            class="relative inline-flex size-2 rounded-full bg-highlight"
                        ></span>
                    </span>
                {:else}
                    <span
                        class="size-2 shrink-0 rounded-full {gpsConsoleState.dotClass}"
                        aria-hidden="true"
                    ></span>
                {/if}
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-1.5">
                        <p class="truncate font-medium text-white">
                            {refreshingGps
                                ? 'Memperbarui lokasi GPS…'
                                : gpsConsoleState.label}
                        </p>
                        {#if !refreshingGps && gpsRefreshNotice}
                            <span
                                role="status"
                                class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-medium whitespace-nowrap {gpsRefreshNotice.type ===
                                'success'
                                    ? 'animate-pop-in bg-emerald-400/20 text-emerald-100'
                                    : 'animate-nudge-x bg-red-400/25 text-red-100'}"
                            >
                                {#if gpsRefreshNotice.type === 'success'}
                                    <CircleCheck
                                        class="animate-check-pop size-3"
                                        strokeWidth={1.5}
                                    />
                                {/if}
                                {gpsRefreshNotice.text}
                            </span>
                        {/if}
                    </div>
                    <p class="mt-0.5 text-[11px] tabular-nums text-white/75">
                        Akurasi {accuracyM !== null
                            ? `${Math.round(accuracyM)} m`
                            : '-'} / Radius {office.radius_m} m
                        {#if lastGpsUpdatedAt !== null}
                            , diperbarui {lastGpsUpdatedAt}
                        {/if}
                    </p>
                    {#if !refreshingGps && gps?.status === 'PERMISSION_DENIED'}
                        <p class="mt-1 text-[11px] leading-snug text-red-200">
                            Tahan tombol muat ulang 3 detik untuk cek &amp; atur
                            izin lokasi GPS.
                        </p>
                    {/if}
                </div>
            </div>
            <button
                type="button"
                class="relative flex min-h-11 shrink-0 cursor-pointer items-center justify-center gap-1.5 overflow-hidden rounded-[10px] border border-white/15 bg-white/10 text-xs font-medium text-white select-none touch-manipulation transition-colors hover:bg-white/20 active:scale-95 disabled:opacity-60 {holdingGps
                    ? 'ring-2 ring-highlight/80'
                    : ''} {refreshingGps ? 'px-3' : 'min-w-11'}"
                aria-label={refreshingGps
                    ? 'Memuat… Muat ulang GPS'
                    : 'Muat ulang GPS (tahan 3 detik untuk cek izin)'}
                disabled={refreshingGps || submitting}
                onpointerdown={startGpsHold}
                onpointerup={clearHoldTimer}
                onpointercancel={clearHoldTimer}
                onpointerleave={clearHoldTimer}
                oncontextmenu={(e) => e.preventDefault()}
                onclick={handleReloadButtonClick}
            >
                <RefreshCw
                    class="size-4 {refreshingGps ? 'animate-spin' : ''}"
                    strokeWidth={1.5}
                />
                {#if refreshingGps}
                    <span>Memuat…</span>
                {/if}
                {#if holdingGps}
                    <span
                        class="animate-hold-fill pointer-events-none absolute inset-x-1 bottom-1 h-0.5 origin-left rounded-full bg-highlight"
                        aria-hidden="true"
                    ></span>
                {/if}
            </button>
        </div>

        <div class="relative mt-4 grid grid-cols-2 gap-3">
            <button
                type="button"
                class="flex h-14 cursor-pointer items-center justify-center gap-2 rounded-[10px] px-4 text-sm font-medium transition-[background-color,transform] active:scale-[0.98] disabled:cursor-not-allowed {canClockIn
                    ? 'bg-white text-[#4E2E17] hover:bg-white/90'
                    : 'border border-white/15 bg-white/10 text-white/50'}"
                disabled={!canClockIn}
                onclick={openAttendance}
            >
                <LogIn class="size-4 shrink-0" strokeWidth={1.5} />
                <span>{rejectedLog !== null && !isClockOutMode ? 'Absen ulang' : 'Clock-In'}</span>
            </button>
            <button
                type="button"
                class="flex h-14 cursor-pointer items-center justify-center gap-2 rounded-[10px] px-4 text-sm font-medium transition-[background-color,transform] active:scale-[0.98] disabled:cursor-not-allowed {canClockOut
                    ? 'bg-white text-[#4E2E17] hover:bg-white/90'
                    : 'border border-white/15 bg-white/10 text-white/50'}"
                disabled={!canClockOut}
                onclick={openAttendance}
            >
                <LogOut class="size-4 shrink-0" strokeWidth={1.5} />
                <span>{isClockOutRetry ? 'Clock-Out Ulang' : 'Clock-Out'}</span>
            </button>
        </div>
    </section>

    {#if isClockOutMode && hasInProgressVisit && visitData !== null}
        <section
            class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-xs leading-5 text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-200"
        >
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0 flex-1">
                    <p class="flex items-center gap-1.5 font-semibold">
                        <AlertTriangle class="size-4 shrink-0" strokeWidth={1.5} />
                        Clock-Out dikunci
                    </p>
                    <p class="mt-1">
                        Masih ada kunjungan toko yang belum selesai. Selesaikan Visit-Out dulu
                        sebelum Clock-Out.
                    </p>
                </div>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    class="h-9 shrink-0 cursor-pointer rounded-[10px] border-amber-300 bg-card text-xs font-medium text-foreground hover:bg-muted dark:border-amber-700"
                    onclick={() => {
                        currentTab = 'kunjungan';
                    }}
                >
                    Ke tab Kunjungan
                    <ArrowRight class="size-3.5" strokeWidth={1.5} />
                </Button>
            </div>
        </section>
    {/if}

    {#if feedback && !sheetOpen}
        <StatusNotificationCard
            status={feedback.type}
            title={feedback.type === 'success' ? 'Berhasil' : 'Absensi Gagal'}
            message={feedback.message}
            compact
            onDismiss={() => {
                feedback = null;
            }}
        />
    {/if}

    {#if isDayOff}
        <div
            class="rounded-2xl border border-border bg-card p-4 text-xs leading-5 text-muted-foreground"
        >
            Hari ini adalah hari libur. Anda tetap dapat melakukan Clock-In dan Clock-Out, namun absensi akan masuk ke antrean persetujuan HR (tidak otomatis disetujui).
        </div>
    {/if}

    {#if rejectedLog !== null && !isFinishedToday}
        <section
            class="animate-nudge-x rounded-2xl border border-red-200 bg-red-50 p-4 dark:border-red-800/60 dark:bg-red-950/50"
        >
            <p class="flex items-center gap-2 text-sm font-medium text-red-800 dark:text-red-300">
                <AlertTriangle class="size-4 shrink-0" strokeWidth={1.5} />
                Clock-In ditolak HR
            </p>
            <p class="mt-1 text-xs leading-5 text-red-800 dark:text-red-300">
                Alasan: {rejectedLog.clock_in_reject_reason ?? '-'}
            </p>
            {#if rejectedLog.clock_out_reject_reason !== null}
                <p class="mt-1 text-xs leading-5 text-red-800 dark:text-red-300">
                    Clock-Out: {rejectedLog.clock_out_reject_reason}
                </p>
            {/if}
            <p class="mt-2 text-xs leading-5 text-red-700 dark:text-red-400">
                Percobaan #{rejectedLog.attempt_no}.
                {#if canRetryRejected}
                    Anda bisa absen ulang sampai pukul
                    <span class="font-medium tabular-nums">
                        {formatTime(effectiveRetryDeadlineIso)}
                    </span>.
                {:else}
                    Waktu absen ulang sudah habis. Hubungi HR untuk koreksi.
                {/if}
            </p>
        </section>
    {/if}

    {#if hasApprovedTimeOff}
        <section
            class="rounded-2xl border border-border bg-card p-4 text-sm text-muted-foreground"
        >
            <p class="font-medium text-foreground">Absen dikunci</p>
            <p class="mt-1 text-xs leading-5">
                Anda sedang Cuti, Izin, atau Sakit hari ini, jadi absen tidak
                diperlukan.
            </p>
        </section>
    {:else if isMissedClockOut}
        <section
            class="rounded-2xl border p-4 {isClockOutRejected
                ? 'animate-nudge-x border-red-200 bg-red-50 dark:border-red-800/60 dark:bg-red-950/50'
                : 'border-amber-200 bg-amber-50 dark:border-amber-800/60 dark:bg-amber-950/50'}"
        >
            <p
                class="flex items-center gap-2 text-sm font-medium {isClockOutRejected
                    ? 'text-red-800 dark:text-red-300'
                    : 'text-amber-900 dark:text-amber-200'}"
            >
                <AlertTriangle class="size-4 shrink-0" strokeWidth={1.5} />
                Sesi ditutup otomatis
            </p>
            <p
                class="mt-1 text-xs leading-5 {isClockOutRejected
                    ? 'text-red-800 dark:text-red-300'
                    : 'text-amber-800 dark:text-amber-300'}"
            >
                Anda belum Clock-Out sampai batas
                <span class="font-medium tabular-nums">
                    {formatTime(closeDeadlineIso)}
                </span>. HR akan menetapkan jam pulang Anda.
            </p>
            {#if isClockOutRejected}
                <p class="mt-1 text-xs font-medium leading-5 text-red-800 dark:text-red-300">
                    Clock-Out ditolak: {activeLog?.clock_out_reject_reason ?? '-'}
                </p>
            {/if}
        </section>
    {:else if isClockOutRetry || (isFinishedToday && isClockOutRejected)}
        <section
            class="animate-nudge-x rounded-2xl border border-red-200 bg-red-50 p-4 text-xs leading-5 text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
        >
            <p class="flex items-center gap-2 text-sm font-medium">
                <AlertTriangle class="size-4 shrink-0" strokeWidth={1.5} />
                Clock-Out ditolak HR
            </p>
            <p class="mt-1">
                Alasan: {activeLog?.clock_out_reject_reason ?? '-'}.
            </p>
            <p class="mt-1">
                {#if isClockOutRetry}
                    Silakan lakukan Clock-Out ulang sebelum pukul
                    <span class="font-medium tabular-nums">
                        {formatTime(closeDeadlineIso)}
                    </span>.
                {:else}
                    Batas waktu Clock-Out ulang sudah terlewati. Hubungi HR untuk koreksi.
                {/if}
            </p>
        </section>
    {:else if isFinishedToday}
        <section
            class="animate-pop-in rounded-2xl border border-emerald-200 bg-emerald-50 p-4 text-xs leading-5 text-emerald-900 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-200"
        >
            <p class="flex items-center gap-2 text-sm font-medium">
                <CircleCheck
                    class="animate-check-pop size-4 shrink-0 text-success"
                    strokeWidth={1.5}
                />
                Absensi hari ini sudah tercatat
            </p>
            <p class="mt-1 text-xs tabular-nums">
                Masuk {formatTime(activeLog?.clock_in_at ?? null)} &rarr;
                Pulang {formatTime(activeLog?.clock_out_at ?? null)}
            </p>
        </section>
    {:else if isClockInRejectedActive}
        <section
            class="animate-nudge-x rounded-2xl border border-red-200 bg-red-50 p-4 text-xs leading-5 text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
        >
            <p class="flex items-center gap-2 text-sm font-medium">
                <AlertTriangle class="size-4 shrink-0" strokeWidth={1.5} />
                Clock-In ditolak HR
            </p>
            <p class="mt-1">
                Alasan: {activeLog?.clock_in_reject_reason ?? '-'}. Hubungi HR
                untuk koreksi.
            </p>
        </section>
    {:else if rejectedLog !== null && !canRetryRejected}
        <p
            class="rounded-2xl border border-border bg-card p-4 text-xs leading-5 text-muted-foreground"
        >
            Waktu absen ulang sudah habis. Hubungi HR untuk koreksi.
        </p>
    {/if}

    <section class="rounded-2xl border border-border bg-card p-4">
        <div class="flex items-center justify-between gap-2">
            <h2 class="text-base font-medium text-foreground">
                Riwayat 7 hari terakhir
            </h2>
            <span class="text-xs tabular-nums text-muted-foreground">
                {recentLogs.length} catatan
            </span>
        </div>

        {#if recentLogs.length === 0}
            <p class="mt-3 text-xs text-muted-foreground">
                Belum ada absensi dalam 7 hari terakhir.
            </p>
        {:else}
            <div class="mt-3 divide-y divide-border">
                {#each recentLogs as log (log.id)}
                    {@const inMeta = verificationMeta(log.clock_in_status)}
                    {@const outMeta =
                        log.clock_out_status !== null
                            ? verificationMeta(log.clock_out_status)
                            : null}
                    {@const dateParts = shortDateParts(log.date)}
                    <div class="flex items-start gap-3 py-3 first:pt-0 last:pb-0">
                        <div
                            class="w-12 shrink-0 rounded-xl bg-muted py-2 text-center"
                        >
                            <p
                                class="text-sm leading-none font-medium tabular-nums text-foreground"
                            >
                                {dateParts.day}
                            </p>
                            <p class="mt-1 text-[11px] text-muted-foreground">
                                {dateParts.month}
                            </p>
                        </div>

                        <div class="min-w-0 flex-1">
                            <div class="flex items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <p
                                        class="text-sm font-medium tabular-nums text-foreground"
                                    >
                                        {log.clock_in_at ?? '--:--'}
                                        <span class="mx-1 text-muted-foreground">&rarr;</span>
                                        {log.clock_out_at ?? '--:--'}
                                    </p>
                                    <p class="mt-0.5 text-xs text-muted-foreground">
                                        {log.shift ? `Shift ${log.shift}` : 'Hari libur'}
                                        {#if log.attempt_no > 1}
                                            (Percobaan #{log.attempt_no})
                                        {/if}
                                    </p>
                                </div>
                                {#if inMeta || outMeta}
                                    <div class="flex flex-wrap justify-end gap-1">
                                        {#if inMeta}
                                            <span class={inMeta.className}>
                                                {inMeta.label}
                                            </span>
                                        {/if}
                                        {#if outMeta}
                                            <span class={outMeta.className}>
                                                {outMeta.label}
                                            </span>
                                        {/if}
                                    </div>
                                {/if}
                            </div>
                            {#if recentFlags(log).length > 0}
                                <div class="mt-2 flex flex-wrap gap-1">
                                    {#each recentFlags(log) as flag (flag)}
                                        <span class={flagBadge(flag)}>
                                            {flagLabel(flag)}
                                        </span>
                                    {/each}
                                </div>
                            {/if}
                        </div>
                    </div>
                {/each}
            </div>
        {/if}

        <Link
            href="/attendance/history"
            class="mt-4 flex h-12 items-center justify-center gap-1.5 rounded-[10px] border border-border bg-muted/60 text-sm font-medium text-foreground transition-colors hover:bg-muted active:scale-[0.99]"
        >
            <span>Lihat semua riwayat</span>
            <ChevronRight class="size-4 text-muted-foreground" strokeWidth={1.5} />
        </Link>
    </section>

    <Sheet bind:open={sheetOpen}>
        <SheetContent
            side="bottom"
            class="max-h-[92dvh] overflow-y-auto rounded-t-[20px] bg-card p-5 pb-[calc(1.25rem_+_env(safe-area-inset-bottom))]"
        >
            {#if showForm}
                <div class="flex flex-col gap-4">
                    <div class="flex items-center justify-between gap-2 pr-8">
                        <h2 class="text-base font-medium text-foreground">
                            {formTitle}
                        </h2>
                        <span class="text-xs tabular-nums text-muted-foreground">
                            Percobaan #{nextAttemptNo}
                        </span>
                    </div>

                    <div class="rounded-2xl border border-border bg-background p-3.5">
                        <div class="flex items-center justify-between gap-2">
                            <p
                                class="flex items-center gap-1.5 text-xs font-medium text-foreground"
                            >
                                <MapPin class="size-4 text-primary dark:text-[#e8b882]" strokeWidth={1.5} />
                                Lokasi GPS
                            </p>
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                class="h-11 cursor-pointer rounded-[10px] bg-card active:scale-95"
                                disabled={refreshingGps || submitting}
                                onclick={() => void refreshGps(true)}
                            >
                                <RefreshCw
                                    class="size-3.5 {refreshingGps
                                        ? 'animate-spin'
                                        : ''}"
                                    strokeWidth={1.5}
                                />
                                Muat ulang
                            </Button>
                        </div>

                        <div class="mt-3 grid grid-cols-3 gap-2 text-center">
                            <div class="rounded-xl bg-card p-2.5">
                                <p class="text-[11px] text-muted-foreground">Jarak</p>
                                <p class="mt-0.5 text-sm font-medium tabular-nums text-foreground">
                                    {distanceM !== null
                                        ? `${Math.round(distanceM)} m`
                                        : '-'}
                                </p>
                            </div>
                            <div class="rounded-xl bg-card p-2.5">
                                <p class="text-[11px] text-muted-foreground">Akurasi</p>
                                <p class="mt-0.5 text-sm font-medium tabular-nums text-foreground">
                                    {accuracyM !== null
                                        ? `${Math.round(accuracyM)} m`
                                        : '-'}
                                </p>
                            </div>
                            <div class="rounded-xl bg-card p-2.5">
                                <p class="text-[11px] text-muted-foreground">Radius</p>
                                <p class="mt-0.5 text-sm font-medium tabular-nums text-foreground">
                                    {office.radius_m} m
                                </p>
                            </div>
                        </div>

                        <p class="mt-2.5 text-xs leading-5 {gpsMeta.className}">
                            {gpsMeta.label}
                        </p>

                        {#if gps?.message && gps.status === 'POOR_ACCURACY'}
                            <p class="mt-1 text-xs leading-5 text-amber-800 dark:text-amber-300">
                                {gps.message}
                            </p>
                        {/if}
                    </div>

                    <div>
                        <div class="mb-2 flex items-center justify-between gap-2">
                            <p class="text-xs font-medium text-foreground">
                                Foto selfie
                                <span class="font-normal text-muted-foreground">
                                    (kamera langsung)
                                </span>
                            </p>
                            {#if capturedPhoto !== null}
                                <span
                                    class="animate-pop-in inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-medium tabular-nums text-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300"
                                >
                                    <CircleCheck
                                        class="animate-check-pop size-3"
                                        strokeWidth={1.5}
                                    />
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
                                    pendingIdempotencyKey = null;
                                    feedback = null;
                                }}
                            />
                        {/key}
                    </div>

                    {#if isLateNow}
                        <label
                            class="flex items-start gap-2.5 rounded-2xl border border-amber-200 bg-amber-50 p-3.5 text-xs leading-5 text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-200"
                        >
                            <input
                                type="checkbox"
                                bind:checked={latePermission}
                                class="mt-0.5 size-4"
                            />
                            <span>
                                <span class="font-medium">Izin masuk siang</span>
                                (terlambat {lateMinutesNow} menit). Tulis alasan minimal
                                10 karakter agar dicek HR.
                            </span>
                        </label>
                    {/if}

                    <div>
                        <div class="flex items-center justify-between gap-2">
                            <label
                                for="attendance-notes"
                                class="text-xs font-medium text-foreground"
                            >
                                Catatan
                            </label>
                            {#if requiresNotes}
                                <span
                                    class="text-xs font-medium tabular-nums {notes.trim().length >= 10
                                        ? 'text-emerald-700 dark:text-emerald-400'
                                        : 'text-red-600 dark:text-red-400'}"
                                >
                                    Wajib (minimal 10 karakter) · {notes.trim().length}/10
                                </span>
                            {:else}
                                <span class="text-xs text-muted-foreground">Opsional</span>
                            {/if}
                        </div>
                        <textarea
                            id="attendance-notes"
                            bind:value={notes}
                            rows="2"
                            maxlength="500"
                            aria-invalid={requiresNotes && notes.trim().length > 0 && notes.trim().length < 10}
                            placeholder={notesPlaceholder}
                            class="mt-1.5 w-full rounded-[10px] border bg-background p-3 text-sm leading-5 text-foreground placeholder:text-muted-foreground focus:border-primary focus:ring-2 focus:ring-primary/20 focus:outline-none {requiresNotes && notes.trim().length > 0 && notes.trim().length < 10
                                ? 'border-red-500 dark:border-red-500'
                                : 'border-input'}"
                        ></textarea>
                        {#if requiresNotes && notes.trim().length > 0 && notes.trim().length < 10}
                            <p role="alert" class="mt-1 text-xs font-medium text-red-600 dark:text-red-400">
                                Catatan wajib diisi minimal 10 karakter sebelum mengirim absensi.
                            </p>
                        {/if}
                        {#if notesReasons.length > 0}
                            <ul
                                class="mt-1.5 list-disc space-y-0.5 pl-4 text-xs leading-5 text-amber-800 dark:text-amber-300"
                            >
                                {#each notesReasons as reason (reason)}
                                    <li>{reason}</li>
                                {/each}
                            </ul>
                        {/if}
                    </div>

                    {#if feedback?.type === 'error'}
                        <StatusNotificationCard
                            status="error"
                            title="Absensi Gagal"
                            message={feedback.message}
                            compact
                        />
                    {/if}

                    <div>
                        <Button
                            type="button"
                            class="h-14 w-full cursor-pointer rounded-[10px] bg-primary text-base font-medium text-primary-foreground transition-colors hover:bg-[#4E2E17] dark:hover:bg-primary/90 active:scale-[0.98]"
                            disabled={submitDisabled}
                            onclick={submitAttendance}
                        >
                            {submitting ? 'Memproses…' : buttonLabel}
                        </Button>
                        <p class="mt-2 text-center text-[11px] text-muted-foreground">
                            Waktu mengikuti jam server {timezoneLabel(office.timezone)},
                            {office.name}
                        </p>
                    </div>
                </div>
            {/if}
        </SheetContent>
    </Sheet>
    {/if}
</div>
