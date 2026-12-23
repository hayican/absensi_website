<script lang="ts">
    import { onDestroy, untrack } from 'svelte';
    import { SvelteURLSearchParams } from 'svelte/reactivity';
    import AlertTriangle from '@lucide/svelte/icons/alert-triangle';
    import Download from '@lucide/svelte/icons/download';
    import FileSpreadsheet from '@lucide/svelte/icons/file-spreadsheet';
    import LoaderCircle from '@lucide/svelte/icons/loader-circle';
    import RefreshCw from '@lucide/svelte/icons/refresh-cw';
    import X from '@lucide/svelte/icons/x';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';

    export type ExportFilterOption = {
        id: number;
        name: string;
    };

    export type ExportReportType = 'office' | 'sales';
    export type ExportSortBy = 'date' | 'employee';

    type ExportPreviewData = {
        headers: string[];
        rows: Array<Array<string | number | null>>;
        total_rows: number;
        truncated: boolean;
        warning: string | null;
    };

    let {
        open = $bindable(false),
        defaultType = 'office',
        defaultDate,
        todayDate,
        offices = [],
        divisions = [],
        onExported,
    }: {
        open: boolean;
        defaultType?: ExportReportType;
        defaultDate: string;
        todayDate: string;
        offices?: ExportFilterOption[];
        divisions?: ExportFilterOption[];
        onExported?: (message: string) => void;
    } = $props();

    let reportType = $state<ExportReportType>('office');
    let startDate = $state('');
    let endDate = $state('');
    let officeLocationId = $state('');
    let divisionId = $state('');
    let sortBy = $state<ExportSortBy>('date');
    let includeUnverified = $state(false);

    let busy = $state(false);
    let errorMessage = $state<string | null>(null);
    let pendingConfirm = $state<{ url: string; message: string } | null>(null);
    let wasOpen = false;

    let previewLoading = $state(false);
    let previewError = $state<string | null>(null);
    let previewData = $state<ExportPreviewData | null>(null);
    let previewRetryNonce = $state(0);
    let previewTimer: ReturnType<typeof setTimeout> | null = null;
    let previewController: AbortController | null = null;

    function cancelPendingPreview() {
        if (previewTimer !== null) {
            clearTimeout(previewTimer);
            previewTimer = null;
        }
        previewController?.abort();
        previewController = null;
    }

    $effect(() => {
        const isOpen = open;
        const initType = defaultType;
        const initDate = defaultDate;

        if (isOpen && !wasOpen) {
            untrack(() => {
                reportType = initType;
                startDate = initDate;
                endDate = initDate;
                officeLocationId = '';
                divisionId = '';
                sortBy = 'date';
                includeUnverified = false;
                errorMessage = null;
                pendingConfirm = null;
                previewError = null;
                previewData = null;
            });
        }
        wasOpen = isOpen;
    });

    function buildPreviewUrl(
        type: ExportReportType,
        start: string,
        end: string,
        officeId: string,
        divId: string,
        sort: ExportSortBy,
        includeUnv: boolean,
    ): string {
        const basePath =
            type === 'sales'
                ? '/admin/exports/sales-visits'
                : '/admin/exports/office-attendance';
        const params = new SvelteURLSearchParams({
            start_date: start,
            end_date: end,
            sort_by: sort,
            preview: '1',
        });
        if (officeId !== '') {
            params.set('office_location_id', officeId);
        }
        if (divId !== '') {
            params.set('division_id', divId);
        }
        if (type === 'sales' && includeUnv) {
            params.set('include_unverified', '1');
        }
        return `${basePath}?${params.toString()}`;
    }

    async function fetchPreview(url: string): Promise<void> {
        previewController?.abort();
        const controller = new AbortController();
        previewController = controller;

        previewLoading = true;
        previewError = null;

        try {
            const res = await fetch(url, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            if (controller.signal.aborted) return;

            if (!res.ok) {
                previewData = null;
                previewError = await readErrorMessage(res);
                return;
            }

            const payload = (await res.json().catch(() => ({}))) as Partial<ExportPreviewData>;
            if (controller.signal.aborted) return;

            const headers = Array.isArray(payload.headers)
                ? payload.headers.map((h) => String(h))
                : [];
            const rows = Array.isArray(payload.rows) ? payload.rows : [];
            const totalRows = Number(payload.total_rows ?? rows.length);

            previewData = {
                headers,
                rows,
                total_rows: Number.isFinite(totalRows) ? totalRows : rows.length,
                truncated: Boolean(payload.truncated),
                warning:
                    typeof payload.warning === 'string' &&
                    payload.warning.trim() !== ''
                        ? payload.warning
                        : null,
            };
        } catch (err) {
            if ((err as { name?: string })?.name === 'AbortError') return;
            previewData = null;
            previewError = 'Gagal memuat pratinjau ekspor. Periksa koneksi.';
        } finally {
            if (previewController === controller) {
                previewLoading = false;
            }
        }
    }

    $effect(() => {
        const isOpen = open;
        const type = reportType;
        const start = startDate;
        const end = endDate;
        const officeId = officeLocationId;
        const divId = divisionId;
        const sort = sortBy;
        const includeUnv = includeUnverified;
        const retryNonce = previewRetryNonce;

        cancelPendingPreview();

        if (!isOpen || !start || !end || end < start) {
            untrack(() => {
                previewLoading = false;
                if (!isOpen) {
                    previewData = null;
                    previewError = null;
                }
            });
            return;
        }

        const url = buildPreviewUrl(
            type,
            start,
            end,
            officeId,
            divId,
            sort,
            includeUnv,
        );
        previewLoading = true;
        previewError = null;

        previewTimer = setTimeout(() => {
            previewTimer = null;
            void retryNonce;
            void fetchPreview(url);
        }, 250);
    });

    onDestroy(() => {
        cancelPendingPreview();
    });

    function clearPendingState() {
        errorMessage = null;
        pendingConfirm = null;
    }

    function closeModal() {
        if (busy) return;
        open = false;
    }

    function buildExportUrl(confirmPending = false): string {
        const basePath =
            reportType === 'sales'
                ? '/admin/exports/sales-visits'
                : '/admin/exports/office-attendance';
        const params = new SvelteURLSearchParams({
            start_date: startDate,
            end_date: endDate,
            format: 'xlsx',
            sort_by: sortBy,
        });
        if (officeLocationId !== '') {
            params.set('office_location_id', officeLocationId);
        }
        if (divisionId !== '') {
            params.set('division_id', divisionId);
        }
        if (reportType === 'sales' && includeUnverified) {
            params.set('include_unverified', '1');
        }
        if (confirmPending) {
            params.set('confirm_pending', '1');
        }
        return `${basePath}?${params.toString()}`;
    }

    async function saveDownloadedResponse(res: Response): Promise<void> {
        const disposition = res.headers.get('Content-Disposition') ?? '';
        const filename =
            /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(disposition)?.[1] ??
            `laporan-${reportType}.xlsx`;
        const link = document.createElement('a');
        link.href = URL.createObjectURL(await res.blob());
        link.download = filename;
        link.click();
        URL.revokeObjectURL(link.href);
    }

    async function readErrorMessage(res: Response): Promise<string> {
        const payload = (await res.json().catch(() => ({}))) as {
            message?: string;
            errors?: Record<string, string[]>;
        };
        const firstErr = payload.errors
            ? Object.values(payload.errors).flat()[0]
            : undefined;
        return (
            firstErr ??
            payload.message ??
            'Unduhan gagal. Periksa pengaturan lalu coba lagi.'
        );
    }

    async function submitExport(confirmPending = false) {
        if (busy) return;

        if (!startDate || !endDate) {
            errorMessage = 'Tanggal mulai dan sampai tanggal wajib diisi.';
            return;
        }
        if (endDate < startDate) {
            errorMessage =
                'Sampai tanggal tidak boleh lebih awal dari tanggal mulai.';
            return;
        }

        const url =
            confirmPending && pendingConfirm
                ? `${pendingConfirm.url}&confirm_pending=1`
                : buildExportUrl(false);

        busy = true;
        errorMessage = null;
        if (confirmPending) {
            pendingConfirm = null;
        }

        try {
            const res = await fetch(url, { credentials: 'same-origin' });
            if (res.status === 409 && !confirmPending) {
                const payload = (await res.json().catch(() => ({}))) as {
                    message?: string;
                };
                pendingConfirm = {
                    url,
                    message:
                        payload.message ??
                        'Masih ada data menunggu persetujuan atau periode hari berjalan. Tetap ekspor?',
                };
                return;
            }
            if (!res.ok) {
                errorMessage = await readErrorMessage(res);
                return;
            }

            await saveDownloadedResponse(res);
            const label = reportType === 'sales' ? 'Kunjungan' : 'Absensi';
            open = false;
            onExported?.(`Laporan ${label} Excel (.xlsx) selesai diunduh.`);
        } catch {
            errorMessage = 'Koneksi bermasalah. Gagal mengunduh laporan.';
        } finally {
            busy = false;
        }
    }
</script>

<svelte:window
    onkeydown={(e) => {
        if (open && e.key === 'Escape') {
            closeModal();
        }
    }}
/>

{#if open}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center p-4"
        role="dialog"
        aria-modal="true"
        aria-labelledby="export-report-title"
    >
        <button
            type="button"
            aria-label="Tutup pengaturan ekspor"
            class="fixed inset-0 cursor-default bg-black/50"
            onclick={closeModal}
        ></button>

        <div
            class="relative z-10 flex max-h-[90vh] w-[95vw] max-w-5xl flex-col overflow-hidden rounded-2xl border border-border bg-card text-foreground shadow-xl"
        >
            <div class="flex shrink-0 items-start justify-between gap-3 border-b border-border px-5 pt-4 pb-3">
                <div>
                    <h2 id="export-report-title" class="text-base font-semibold">
                        Pengaturan Ekspor Laporan
                    </h2>
                </div>
                <button
                    type="button"
                    aria-label="Tutup modal ekspor"
                    disabled={busy}
                    class="rounded-md p-1 text-muted-foreground hover:bg-muted hover:text-foreground disabled:opacity-50"
                    onclick={closeModal}
                >
                    <X class="size-4" />
                </button>
            </div>

            <form
                class="flex min-h-0 flex-1 flex-col"
                onsubmit={(e) => {
                    e.preventDefault();
                    void submitExport(false);
                }}
            >
                <div class="flex-1 space-y-4 overflow-y-auto px-5 py-4 text-xs">
                <div>
                    <span class="mb-1.5 block font-medium text-foreground">
                        Jenis Laporan
                    </span>
                    <div
                        role="radiogroup"
                        aria-label="Jenis laporan"
                        class="grid grid-cols-2 gap-2"
                    >
                        {#each [
                            {
                                value: 'office' as const,
                                label: 'Absensi',
                                desc: 'Gabungan kehadiran & audit',
                            },
                            {
                                value: 'sales' as const,
                                label: 'Kunjungan',
                                desc: 'Rekap kunjungan toko',
                            },
                        ] as item (item.value)}
                            <button
                                type="button"
                                role="radio"
                                aria-checked={reportType === item.value}
                                disabled={busy}
                                onclick={() => {
                                    reportType = item.value;
                                    clearPendingState();
                                }}
                                class="cursor-pointer rounded-xl border px-3 py-2 text-left transition-colors {reportType ===
                                item.value
                                    ? 'border-primary bg-primary/10 text-foreground dark:bg-primary/20'
                                    : 'border-border bg-background text-muted-foreground hover:bg-muted/50 hover:text-foreground'}"
                            >
                                <span class="block font-medium text-foreground">
                                    {item.label}
                                </span>
                                <span class="block text-[11px] text-muted-foreground">
                                    {item.desc}
                                </span>
                            </button>
                        {/each}
                    </div>
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label
                            for="export-start-date"
                            class="mb-1 block font-medium text-foreground"
                        >
                            Dari Tanggal
                        </label>
                        <Input
                            id="export-start-date"
                            type="date"
                            bind:value={startDate}
                            disabled={busy}
                            max={endDate || todayDate || undefined}
                            oninput={clearPendingState}
                            class="h-9 rounded-lg bg-background font-mono text-xs tabular-nums"
                        />
                    </div>
                    <div>
                        <label
                            for="export-end-date"
                            class="mb-1 block font-medium text-foreground"
                        >
                            Sampai Tanggal
                        </label>
                        <Input
                            id="export-end-date"
                            type="date"
                            bind:value={endDate}
                            disabled={busy}
                            min={startDate || undefined}
                            max={todayDate || undefined}
                            oninput={clearPendingState}
                            class="h-9 rounded-lg bg-background font-mono text-xs tabular-nums"
                        />
                    </div>
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label
                            for="export-office-id"
                            class="mb-1 block font-medium text-foreground"
                        >
                            Filter Cabang
                        </label>
                        <select
                            id="export-office-id"
                            bind:value={officeLocationId}
                            disabled={busy}
                            onchange={clearPendingState}
                            class="h-9 w-full rounded-lg border border-input bg-background px-2.5 text-xs text-foreground disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            <option value="">Semua Cabang</option>
                            {#each offices as office (office.id)}
                                <option value={String(office.id)}>
                                    {office.name}
                                </option>
                            {/each}
                        </select>
                    </div>
                    <div>
                        <label
                            for="export-division-id"
                            class="mb-1 block font-medium text-foreground"
                        >
                            Filter Divisi
                        </label>
                        <select
                            id="export-division-id"
                            bind:value={divisionId}
                            disabled={busy}
                            onchange={clearPendingState}
                            class="h-9 w-full rounded-lg border border-input bg-background px-2.5 text-xs text-foreground disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            <option value="">Semua Divisi</option>
                            {#each divisions as division (division.id)}
                                <option value={String(division.id)}>
                                    {division.name}
                                </option>
                            {/each}
                        </select>
                    </div>
                </div>

                <div>
                    <label
                        for="export-sort-by"
                        class="mb-1 block font-medium text-foreground"
                    >
                        Urutan Baris
                    </label>
                    <select
                        id="export-sort-by"
                        bind:value={sortBy}
                        disabled={busy}
                        onchange={clearPendingState}
                        class="h-9 w-full rounded-lg border border-input bg-background px-2.5 text-xs text-foreground disabled:cursor-not-allowed disabled:opacity-60"
                    >
                        <option value="date">Tanggal</option>
                        <option value="employee">Karyawan</option>
                    </select>
                    <p class="mt-1 text-[11px] text-muted-foreground">
                        {sortBy === 'employee'
                            ? 'Per ID, lalu tanggal'
                            : 'Hari dulu, lalu karyawan'}
                    </p>
                </div>

                {#if reportType === 'sales'}
                    <label class="flex cursor-pointer items-start gap-2 text-xs text-foreground">
                        <input
                            type="checkbox"
                            bind:checked={includeUnverified}
                            disabled={busy}
                            onchange={clearPendingState}
                            class="mt-0.5 size-4 accent-primary disabled:cursor-not-allowed disabled:opacity-60"
                        />
                        <span>
                            Sertakan kunjungan perlu cek / ditolak
                            <span class="block text-[11px] text-muted-foreground">
                                Tanpa centang ini, hanya kunjungan yang disetujui yang diekspor.
                            </span>
                        </span>
                    </label>
                {/if}

                <div class="space-y-2.5 border-t border-border pt-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex items-center gap-2">
                            <FileSpreadsheet class="size-4 text-primary" />
                            <h3 class="text-sm font-semibold text-foreground">
                                Pratinjau Ekspor
                            </h3>
                        </div>
                        {#if !previewLoading && !previewError && previewData}
                            <span
                                class="inline-flex items-center rounded-full border border-border bg-muted px-2.5 py-0.5 text-[11px] font-medium tabular-nums text-muted-foreground"
                            >
                                {#if previewData.truncated}
                                    Menampilkan {previewData.rows.length} dari {previewData.total_rows} baris
                                {:else}
                                    {previewData.total_rows} baris
                                {/if}
                            </span>
                        {/if}
                    </div>

                    {#if !startDate || !endDate || endDate < startDate}
                        <div
                            class="rounded-xl border border-dashed border-border bg-background p-4 text-center text-xs text-muted-foreground"
                        >
                            Pilih rentang tanggal yang valid untuk melihat pratinjau.
                        </div>
                    {:else if previewLoading}
                        <div
                            class="space-y-2 rounded-xl border border-border bg-background p-4"
                            aria-busy="true"
                            aria-label="Memuat pratinjau ekspor"
                        >
                            <div class="flex items-center gap-2 text-xs text-muted-foreground">
                                <LoaderCircle class="size-4 animate-spin text-primary" />
                                <span>Memuat pratinjau ekspor…</span>
                            </div>
                            <div class="space-y-1.5 pt-1">
                                <div class="h-3 w-full animate-pulse rounded bg-muted"></div>
                                <div class="h-3 w-11/12 animate-pulse rounded bg-muted"></div>
                                <div class="h-3 w-4/5 animate-pulse rounded bg-muted"></div>
                            </div>
                        </div>
                    {:else if previewError}
                        <div
                            role="alert"
                            class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-red-200 bg-red-50 px-3 py-2.5 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                        >
                            <span>{previewError}</span>
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                class="h-7 bg-card px-2.5 text-xs text-foreground"
                                onclick={() => {
                                    previewRetryNonce += 1;
                                }}
                            >
                                Coba lagi
                            </Button>
                        </div>
                    {:else if previewData}
                        {#if previewData.warning}
                            <div
                                role="status"
                                class="flex items-start gap-2 rounded-xl border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-800/70 dark:bg-amber-950/50 dark:text-amber-200"
                            >
                                <AlertTriangle class="mt-0.5 size-3.5 shrink-0 text-amber-700 dark:text-amber-400" />
                                <span>{previewData.warning}</span>
                            </div>
                        {/if}

                        {#if previewData.rows.length === 0}
                            <div
                                class="rounded-xl border border-dashed border-border bg-background p-5 text-center text-xs text-muted-foreground"
                            >
                                Tidak ada data untuk filter ini
                            </div>
                        {:else}
                            <div
                                class="max-h-[34vh] overflow-auto rounded-xl border border-border bg-background"
                            >
                                <table class="min-w-full border-collapse text-left text-[12px]">
                                    <thead
                                        class="sticky top-0 z-10 bg-muted text-[11px] font-medium text-muted-foreground"
                                    >
                                        <tr>
                                            {#each previewData.headers as header, hIdx (hIdx)}
                                                <th
                                                    scope="col"
                                                    class="border-b border-border px-3 py-2 whitespace-nowrap"
                                                >
                                                    {header}
                                                </th>
                                            {/each}
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-border text-foreground">
                                        {#each previewData.rows as row, rIdx (rIdx)}
                                            <tr class="hover:bg-muted/40">
                                                {#each row as cell, cIdx (cIdx)}
                                                    <td class="px-3 py-2 whitespace-nowrap tabular-nums">
                                                        {cell !== null && cell !== '' ? cell : '-'}
                                                    </td>
                                                {/each}
                                            </tr>
                                        {/each}
                                    </tbody>
                                </table>
                            </div>
                        {/if}
                    {/if}
                </div>

                </div>

                <div class="shrink-0 space-y-2.5 border-t border-border bg-card px-5 py-3">
                    {#if errorMessage}
                        <div
                            role="alert"
                            class="rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                        >
                            {errorMessage}
                        </div>
                    {/if}

                    {#if pendingConfirm}
                        <div
                            role="alert"
                            class="flex items-start gap-2 rounded-xl border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-800/70 dark:bg-amber-950/50 dark:text-amber-200"
                        >
                            <AlertTriangle class="mt-0.5 size-4 shrink-0 text-amber-700 dark:text-amber-400" />
                            <div>
                                <p class="font-semibold">Konfirmasi Ekspor Data</p>
                                <p class="mt-0.5 leading-relaxed">
                                    {pendingConfirm.message}
                                </p>
                            </div>
                        </div>
                    {/if}

                    <div class="flex justify-end gap-2">
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            disabled={busy}
                            class="h-9 px-3 text-xs"
                            onclick={() => {
                                if (pendingConfirm) {
                                    pendingConfirm = null;
                                } else {
                                    closeModal();
                                }
                            }}
                        >
                            Batal
                        </Button>
                        {#if pendingConfirm}
                            <Button
                                type="button"
                                size="sm"
                                disabled={busy}
                                class="h-9 bg-primary px-3.5 text-xs font-medium text-primary-foreground hover:bg-[#4E2E17] dark:hover:bg-primary/90"
                                onclick={() => void submitExport(true)}
                            >
                                {#if busy}
                                    <RefreshCw class="mr-1.5 size-3.5 animate-spin" />
                                    Mengunduh…
                                {:else}
                                    <Download class="mr-1.5 size-3.5" />
                                    Tetap Ekspor
                                {/if}
                            </Button>
                        {:else}
                            <Button
                                type="submit"
                                size="sm"
                                disabled={busy}
                                class="h-9 bg-primary px-3.5 text-xs font-medium text-primary-foreground hover:bg-[#4E2E17] dark:hover:bg-primary/90"
                            >
                                {#if busy}
                                    <RefreshCw class="mr-1.5 size-3.5 animate-spin" />
                                    Mengunduh…
                                {:else}
                                    <Download class="mr-1.5 size-3.5" />
                                    Unduh Excel (.xlsx)
                                {/if}
                            </Button>
                        {/if}
                    </div>
                </div>
            </form>
        </div>
    </div>
{/if}
