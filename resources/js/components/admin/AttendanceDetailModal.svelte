<script module lang="ts">
    export type AttendanceDetailItem = {
        kind: 'attendance' | 'visit';
        id: number;
        phase: 'clock_in' | 'clock_out' | 'visit';
        user_id: number;
        nik: string;
        name: string;
        date: string;
        location_name: string;
        target_lat: number | null;
        target_lng: number | null;
        radius_m: number;
        user_lat: number | null;
        user_lng: number | null;
        accuracy_m: number | null;
        flags: string[];
        notes: string | null;
        photo_url: string | null;
        reference_photo_url: string | null;
        bulk_eligible?: boolean;
        review_locked?: boolean;
        visit_status?: 'IN_PROGRESS' | 'COMPLETED' | 'AUTO_CLOSED' | 'CANCELLED';
        default_out_time?: string | null;
        is_collective_leave_date?: boolean;
        shared_device_peers?: { nik: string; name: string; time: string | null }[];
    };

    export type RecapDetailResult =
        | { status: 'found'; item: AttendanceDetailItem }
        | { status: 'not_found'; message: string }
        | { status: 'error'; message: string };

    const BADGE_BASE =
        'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-medium border whitespace-nowrap';

    const CRITICAL_FLAGS = [
        'SHARED_DEVICE',
        'IMPOSSIBLE_TRAVEL',
        'REPEATED_COORDS',
        'CONSTANT_ACCURACY',
        'EXACT_CENTER_COORDS',
        'STALE_TIMESTAMP',
    ];

    const FLAG_LABELS: Record<string, string> = {
        OUT_OF_RADIUS: 'Di luar radius',
        OUT_OF_RADIUS_VISIT_OUT: 'Visit Out di luar radius',
        UNCERTAIN_ACCURACY: 'Akurasi GPS meragukan',
        LOW_ACCURACY: 'Sinyal GPS lemah',
        SHARED_DEVICE: 'Perangkat dipakai bersama',
        IMPOSSIBLE_TRAVEL: 'Perpindahan lokasi terlalu cepat',
        REPEATED_COORDS: 'Titik GPS berulang',
        CONSTANT_ACCURACY: 'Akurasi GPS selalu sama',
        EXACT_CENTER_COORDS: 'Titik GPS persis di pusat lokasi',
        STALE_TIMESTAMP: 'Data GPS kedaluwarsa',
        EARLY_LEAVE: 'Pulang lebih awal',
        LATE_PERMISSION: 'Izin masuk siang',
        MISSED_CLOCK_OUT: 'Belum Clock-Out',
        MISSED_VISIT_OUT: 'Belum Visit Out',
        OFF_DAY_ATTENDANCE: 'Hadir di hari libur',
        UNVERIFIED_OUTLET: 'Toko baru belum diverifikasi',
        SHORT_DURATION: 'Kunjungan terlalu singkat',
        FREE_PLACE: 'Kunjungan bebas (tempat tidak terdaftar)',
    };

    const VERIFICATION_LABELS: Record<string, string> = {
        AUTO_APPROVED: 'Otomatis disetujui',
        APPROVED: 'Disetujui',
        PENDING_REVIEW: 'Perlu dicek',
        REJECTED: 'Ditolak',
    };

    const PHASE_LABELS: Record<string, string> = {
        clock_in: 'Masuk',
        clock_out: 'Pulang',
        visit: 'Kunjungan',
    };

    export function flagBadgeClass(flag: string): string {
        if (CRITICAL_FLAGS.includes(flag)) {
            return `${BADGE_BASE} text-rose-800 bg-rose-50 border-rose-300 dark:text-rose-300 dark:bg-rose-950/50 dark:border-rose-800/60`;
        }
        return `${BADGE_BASE} text-amber-800 bg-amber-50 border-amber-300 dark:text-amber-300 dark:bg-amber-950/50 dark:border-amber-800/60`;
    }

    export function flagLabel(flag: string): string {
        return FLAG_LABELS[flag] ?? flag;
    }

    export function verificationLabel(status: string): string {
        return VERIFICATION_LABELS[status] ?? status;
    }

    export function phaseLabel(phase: string): string {
        return PHASE_LABELS[phase] ?? phase;
    }

    type RecapDetailPayload = {
        found?: boolean;
        message?: string;
        detail?: AttendanceDetailItem;
        item?: AttendanceDetailItem;
        data?: AttendanceDetailItem;
        attendance?: AttendanceDetailItem;
    } & Partial<AttendanceDetailItem>;

    export async function fetchRecapDetail(
        userId: number,
        date: string,
        signal?: AbortSignal,
    ): Promise<RecapDetailResult> {
        const params = new URLSearchParams({
            user_id: String(userId),
            date,
        });
        const res = await fetch(`/admin/recap/detail?${params.toString()}`, {
            method: 'GET',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
            },
            signal,
        });
        const payload = (await res
            .json()
            .catch(() => ({}))) as RecapDetailPayload;

        if (res.status === 404 || (res.ok && payload.found === false)) {
            return {
                status: 'not_found',
                message:
                    payload.message ??
                    'Karyawan belum absen pada tanggal tersebut.',
            };
        }

        if (!res.ok) {
            return {
                status: 'error',
                message: payload.message ?? 'Gagal memuat detail absensi.',
            };
        }

        const resolved =
            payload.detail ??
            payload.item ??
            payload.data ??
            payload.attendance ??
            (payload.user_id !== undefined
                ? (payload as AttendanceDetailItem)
                : null);

        if (!resolved) {
            return {
                status: 'not_found',
                message:
                    payload.message ??
                    'Karyawan belum absen pada tanggal tersebut.',
            };
        }

        return { status: 'found', item: resolved };
    }
</script>

<script lang="ts">
    import CalendarX2 from '@lucide/svelte/icons/calendar-x-2';
    import LoaderCircle from '@lucide/svelte/icons/loader-circle';
    import X from '@lucide/svelte/icons/x';
    import VerificationMap from '@/components/VerificationMap.svelte';
    import InfoTooltip from '@/components/InfoTooltip.svelte';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import { getStatusHint } from '@/lib/statusHints';

    let {
        item = null,
        readonly = false,
        loading = false,
        notFoundMessage = null,
        errorMessage = null,
        actionError = null,
        subjectLabel = null,
        currentUserId = 0,
        busy = false,
        rejectReason = $bindable(''),
        manualOutTime = $bindable(''),
        onApprove,
        onReject,
        onClose,
    }: {
        item?: AttendanceDetailItem | null;
        readonly?: boolean;
        loading?: boolean;
        notFoundMessage?: string | null;
        errorMessage?: string | null;
        actionError?: string | null;
        subjectLabel?: string | null;
        currentUserId?: number;
        busy?: boolean;
        rejectReason?: string;
        manualOutTime?: string;
        onApprove?: (item: AttendanceDetailItem) => void;
        onReject?: (item: AttendanceDetailItem) => void;
        onClose: () => void;
    } = $props();

    const isOpen = $derived(
        item !== null ||
            loading ||
            notFoundMessage !== null ||
            errorMessage !== null,
    );
</script>

<svelte:window
    onkeydown={(e) => {
        if (isOpen && e.key === 'Escape') {
            onClose();
        }
    }}
/>

{#if isOpen}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center p-4"
        role="dialog"
        aria-modal="true"
        tabindex="-1"
    >
        <button
            type="button"
            aria-label="Tutup modal"
            class="fixed inset-0 cursor-default bg-black/50"
            onclick={onClose}
        ></button>
        {#if loading}
            <div class="relative z-10 w-full max-w-md rounded-2xl border border-border bg-card p-5 shadow-lg">
                <div class="flex items-center justify-between border-b border-border pb-2">
                    <h3 class="text-sm font-semibold text-foreground">
                        {subjectLabel ?? 'Detail Absensi'}
                    </h3>
                    <button
                        type="button"
                        aria-label="Tutup modal"
                        class="cursor-pointer rounded-md p-1 hover:bg-muted"
                        onclick={onClose}
                    >
                        <X class="size-4 text-muted-foreground" />
                    </button>
                </div>
                <div class="flex items-center gap-3 py-6 text-xs text-muted-foreground">
                    <LoaderCircle class="size-5 shrink-0 animate-spin text-primary" />
                    <span>Memuat detail absensi...</span>
                </div>
            </div>
        {:else if notFoundMessage !== null || errorMessage !== null}
            <div class="relative z-10 w-full max-w-md rounded-2xl border border-border bg-card p-5 shadow-lg">
                <div class="flex items-center justify-between border-b border-border pb-2">
                    <h3 class="text-sm font-semibold text-foreground">
                        {subjectLabel ?? 'Detail Absensi'}
                    </h3>
                    <button
                        type="button"
                        aria-label="Tutup modal"
                        class="cursor-pointer rounded-md p-1 hover:bg-muted"
                        onclick={onClose}
                    >
                        <X class="size-4 text-muted-foreground" />
                    </button>
                </div>
                {#if errorMessage}
                    <div
                        class="mt-4 rounded-xl border border-red-200 bg-red-50 p-3 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                    >
                        {errorMessage}
                    </div>
                {:else}
                    <div
                        class="mt-4 flex items-start gap-2.5 rounded-xl border border-border bg-muted/40 p-3 text-xs text-muted-foreground"
                    >
                        <CalendarX2 class="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                        <span>{notFoundMessage}</span>
                    </div>
                {/if}
                <div class="mt-4 flex justify-end">
                    <Button
                        size="sm"
                        variant="outline"
                        class="h-8 px-3 text-xs"
                        onclick={onClose}
                    >
                        Tutup
                    </Button>
                </div>
            </div>
        {:else if item}
            {@const flags = item.flags ?? []}
            {@const isSelfReview = item.user_id === currentUserId}
            {@const isMissed =
                flags.includes('MISSED_CLOCK_OUT') ||
                flags.includes('MISSED_VISIT_OUT')}
            <div class="relative z-10 max-h-[90vh] w-full max-w-5xl overflow-y-auto rounded-2xl border border-border bg-card p-5 shadow-lg">
                <div class="mb-3 flex items-center justify-between border-b border-border pb-2">
                    <div>
                        <h3 class="text-sm font-semibold text-foreground">
                            {readonly ? 'Detail Absensi:' : 'Verifikasi:'}
                            <span class="font-mono tabular-nums">{item.nik}</span>
                            {item.name}
                        </h3>
                        <p class="text-xs text-muted-foreground">
                            {item.location_name} ({item.date})
                        </p>
                    </div>
                    <button
                        type="button"
                        aria-label="Tutup modal"
                        class="cursor-pointer rounded-md p-1 hover:bg-muted"
                        onclick={onClose}
                    >
                        <X class="size-4 text-muted-foreground" />
                    </button>
                </div>

                <div class="grid gap-4 md:grid-cols-2">
                    <!-- Left Panel: Side-by-side Photos & Metadata -->
                    <div class="space-y-3">
                        <div class="grid grid-cols-2 gap-2">
                            <div class="rounded-md border border-border bg-muted/40 p-1.5">
                                <p class="mb-1 text-[11px] font-medium text-muted-foreground">
                                    Foto Referensi
                                </p>
                                {#if item.reference_photo_url}
                                    <img
                                        src={item.reference_photo_url}
                                        alt="Foto referensi"
                                        class="h-44 w-full rounded object-cover"
                                    />
                                {:else}
                                    <div class="flex h-44 items-center justify-center text-xs text-muted-foreground">
                                        Belum ada foto profil
                                    </div>
                                {/if}
                            </div>
                            <div class="rounded-md border border-border bg-muted/40 p-1.5">
                                <p class="mb-1 text-[11px] font-medium text-muted-foreground">
                                    Foto Bukti ({phaseLabel(item.phase)})
                                </p>
                                {#if item.photo_url}
                                    <img
                                        src={item.photo_url}
                                        alt="Foto bukti"
                                        class="h-44 w-full rounded object-cover"
                                    />
                                {:else}
                                    <div class="flex h-44 items-center justify-center text-xs text-muted-foreground">
                                        Tanpa foto
                                    </div>
                                {/if}
                            </div>
                        </div>

                        <div class="rounded-md border border-border bg-muted/40 p-2.5 text-xs">
                            <p class="font-mono tabular-nums text-foreground">
                                Akurasi: {item.accuracy_m ?? '-'}m | Radius: {item.radius_m}m
                            </p>
                            <p class="mt-1 text-foreground">
                                Catatan: {item.notes ?? '-'}
                            </p>
                            {#if flags.length > 0}
                                <div class="mt-1.5 flex flex-wrap gap-1">
                                    {#each flags as fl (fl)}
                                        {@const hint = getStatusHint(fl)}
                                        <span class={flagBadgeClass(fl)}>
                                            <span>{flagLabel(fl)}</span>
                                            {#if hint}
                                                <InfoTooltip text={hint} label="Info {flagLabel(fl)}" />
                                            {/if}
                                        </span>
                                    {/each}
                                </div>
                            {/if}
                        </div>

                        {#if item.is_collective_leave_date && flags.includes('OFF_DAY_ATTENDANCE')}
                            <div class="rounded-xl border border-primary/25 bg-background px-3 py-2.5 text-xs text-primary">
                                Kehadiran Cuti Bersama: saldo cuti dikembalikan (+1 hari) atau bebas potong gaji.
                            </div>
                        {/if}

                        {#if item.shared_device_peers && item.shared_device_peers.length > 0}
                            <div class="rounded-md border border-rose-300 bg-rose-50 p-2.5 text-xs text-rose-900 dark:border-rose-800/60 dark:bg-rose-950/50 dark:text-rose-200">
                                <p class="font-semibold">Akun lain di perangkat yang sama</p>
                                <ul class="mt-1 list-disc space-y-0.5 pl-4 font-mono text-[11px] tabular-nums">
                                    {#each item.shared_device_peers as peer (`${peer.nik}-${peer.time ?? ''}`)}
                                        <li>
                                            {peer.nik} - {peer.name} ({peer.time ?? '-'})
                                        </li>
                                    {/each}
                                </ul>
                            </div>
                        {/if}

                        {#if !readonly}
                            {#if isMissed}
                                <div>
                                    <label class="text-xs font-medium text-foreground">
                                        Jam Pulang / Selesai (opsional ubah default)
                                        <Input
                                            type="time"
                                            bind:value={manualOutTime}
                                            class="mt-1 h-8 border-input font-mono text-xs"
                                        />
                                    </label>
                                </div>
                            {/if}

                            <div>
                                <label class="text-xs font-medium text-foreground">
                                    Alasan Penolakan (wajib jika ditolak)
                                    <textarea
                                        bind:value={rejectReason}
                                        rows="2"
                                        class="mt-1 w-full rounded-md border border-input bg-background p-2 text-xs text-foreground"
                                        placeholder="Tulis alasan penolakan..."
                                    ></textarea>
                                </label>
                            </div>
                        {/if}
                    </div>

                    <!-- Right Panel: Leaflet Map -->
                    <div>
                        {#if item.target_lat !== null && item.target_lng !== null}
                            {#key `${item.kind}-${item.id}-${item.phase}-${item.target_lat}-${item.target_lng}-${item.user_lat ?? 'null'}-${item.user_lng ?? 'null'}`}
                                <VerificationMap
                                    targetLat={item.target_lat}
                                    targetLng={item.target_lng}
                                    radiusM={item.radius_m}
                                    userLat={item.user_lat}
                                    userLng={item.user_lng}
                                    accuracyM={item.accuracy_m}
                                    label={item.location_name}
                                />
                            {/key}
                        {:else}
                            <div class="flex h-72 w-full items-center justify-center rounded-md border border-border bg-muted/30 text-xs text-muted-foreground">
                                Koordinat lokasi tidak tersedia.
                            </div>
                        {/if}
                    </div>
                </div>

                {#if !readonly && actionError}
                    <div
                        role="alert"
                        class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                    >
                        {actionError}
                    </div>
                {/if}

                <div class="mt-4 flex flex-wrap items-center justify-end gap-2 border-t border-border pt-3">
                    {#if !readonly}
                        {#if isSelfReview}
                            <span class="mr-auto text-xs text-red-700 dark:text-red-400">
                                Anda tidak bisa menyetujui atau menolak absensi sendiri.
                            </span>
                        {:else if item.review_locked && item.kind === 'visit'}
                            <span class="mr-auto text-xs text-amber-700 dark:text-amber-400">
                                Kunjungan masih berlangsung. Tunggu Visit Out sebelum diverifikasi.
                            </span>
                        {/if}
                        <Button
                            size="sm"
                            disabled={busy || isSelfReview || Boolean(item.review_locked)}
                            class="h-8 bg-green-700 px-3 text-xs text-white hover:bg-green-800"
                            onclick={() => onApprove?.(item)}
                        >
                            Setujui
                        </Button>
                        <Button
                            size="sm"
                            disabled={busy || isSelfReview || Boolean(item.review_locked)}
                            class="h-8 bg-red-700 px-3 text-xs text-white hover:bg-red-800"
                            onclick={() => onReject?.(item)}
                        >
                            Tolak
                        </Button>
                    {/if}
                    <Button
                        size="sm"
                        variant="outline"
                        class="h-8 px-3 text-xs"
                        onclick={onClose}
                    >
                        Tutup
                    </Button>
                </div>
            </div>
        {/if}
    </div>
{/if}
