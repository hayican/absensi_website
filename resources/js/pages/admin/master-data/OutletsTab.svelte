<script lang="ts">
    import { router } from '@inertiajs/svelte';
    import Download from '@lucide/svelte/icons/download';
    import Pencil from '@lucide/svelte/icons/pencil';
    import Plus from '@lucide/svelte/icons/plus';
    import Power from '@lucide/svelte/icons/power';
    import ShieldCheck from '@lucide/svelte/icons/shield-check';
    import Trash2 from '@lucide/svelte/icons/trash-2';
    import Upload from '@lucide/svelte/icons/upload';
    import RowActionMenu, { type RowActionItem } from '@/components/admin/RowActionMenu.svelte';
    import InfoTooltip from '@/components/InfoTooltip.svelte';
    import { Button } from '@/components/ui/button';
    import FileDropzone from '@/components/ui/FileDropzone.svelte';
    import { Input } from '@/components/ui/input';
    import { readXsrfToken } from '@/lib/gpsClient';
    import { getStatusHint } from '@/lib/statusHints';
    import { timezoneLabel } from '@/lib/timezone';
    import ConfirmDeleteModal from './ConfirmDeleteModal.svelte';
    import LocationModal from './LocationModal.svelte';
    import {
        locStatusBadge,
        locStatusLabel,
        type LocationItem,
        type SendJsonFn,
    } from './shared';

    let {
        outlets,
        busy,
        sendJson,
        onImportSuccess,
        search = $bindable(''),
    }: {
        outlets: LocationItem[];
        busy: boolean;
        sendJson: SendJsonFn;
        onImportSuccess?: (message: string) => void;
        search?: string;
    } = $props();

    let outletStatusFilter = $state('');
    let locModal = $state<ReturnType<typeof LocationModal>>();

    const filteredOutlets = $derived(
        outlets.filter((o) => {
            if (outletStatusFilter && o.status !== outletStatusFilter)
                return false;
            if (search.trim()) {
                const q = search.trim().toLowerCase();
                if (
                    !(o.code ?? '').toLowerCase().includes(q) &&
                    !o.name.toLowerCase().includes(q) &&
                    !o.address.toLowerCase().includes(q)
                ) {
                    return false;
                }
            }
            return true;
        }),
    );

    // Pengajuan Toko Baru Verification Modal & Row Action Menu
    let modalError = $state<string | null>(null);
    let newOutletTarget = $state<LocationItem | null>(null);
    let newOutletCode = $state('');
    let newOutletRadius = $state(100);
    let newOutletTimezone = $state('Asia/Jakarta');
    let newOutletRejectReason = $state('');
    let deleteOutletTarget = $state<LocationItem | null>(null);

    function buildOutletActions(loc: LocationItem): RowActionItem[] {
        const items: RowActionItem[] = [
            {
                label: 'Edit',
                icon: Pencil,
                onclick: () => locModal?.open('OUTLET', loc),
            },
        ];
        if (loc.status !== 'INACTIVE') {
            items.push({
                label: 'Nonaktifkan',
                icon: Power,
                variant: 'warning',
                disabled: busy,
                onclick: () =>
                    void sendJson(
                        `/admin/locations/${loc.id}/deactivate`,
                        'POST',
                        {},
                        `Toko ${loc.name} dinonaktifkan.`,
                    ),
            });
        } else {
            items.push({
                label: 'Aktifkan',
                icon: Power,
                variant: 'success',
                disabled: busy,
                onclick: () =>
                    void sendJson(
                        `/admin/locations/${loc.id}`,
                        'PATCH',
                        { status: 'ACTIVE' },
                        `Toko ${loc.name} diaktifkan kembali.`,
                    ),
            });
        }
        const isInactive = loc.status === 'INACTIVE';
        items.push({
            label: 'Hapus Permanen',
            icon: Trash2,
            variant: 'danger',
            disabled: busy || !isInactive,
            disabledReason: !isInactive
                ? 'Nonaktifkan terlebih dahulu sebelum menghapus permanen'
                : undefined,
            separatorBefore: true,
            onclick: () => {
                modalError = null;
                deleteOutletTarget = loc;
            },
        });
        return items;
    }

    function openVerifyModal(loc: LocationItem) {
        newOutletTarget = loc;
        newOutletCode =
            loc.code && !loc.code.toUpperCase().startsWith('NOO-')
                ? loc.code
                : '';
        newOutletRadius = loc.radius_m;
        newOutletTimezone = loc.timezone;
        newOutletRejectReason = '';
        modalError = null;
    }

    async function submitVerifyNewOutlet(status: 'ACTIVE' | 'INACTIVE') {
        if (!newOutletTarget) return;
        modalError = null;
        const ok = await sendJson(
            `/admin/locations/${newOutletTarget.id}/verify-noo`,
            'POST',
            {
                status,
                code: newOutletCode.trim() || null,
                radius_m: Number(newOutletRadius),
                timezone: newOutletTimezone,
                reject_reason:
                    status === 'INACTIVE' ? newOutletRejectReason.trim() : null,
            },
            status === 'ACTIVE'
                ? `Toko baru ${newOutletTarget.name} disetujui dan aktif.`
                : `Pengajuan toko baru ${newOutletTarget.name} ditolak.`,
            (msg) => {
                modalError = msg;
            },
        );
        if (ok) newOutletTarget = null;
    }

    // Outlet Excel Import Modal
    let importOutletOpen = $state(false);
    let importOutletFiles = $state<File[]>([]);
    let importFileError = $state<string | null>(null);
    let importRowErrors = $state<string[]>([]);
    let importBusy = $state(false);

    function openImportModal(): void {
        modalError = null;
        importOutletFiles = [];
        importFileError = null;
        importRowErrors = [];
        importOutletOpen = true;
    }

    function closeImportModal(): void {
        if (importBusy) return;
        importOutletOpen = false;
        modalError = null;
        importFileError = null;
        importRowErrors = [];
    }

    async function submitOutletExcelImport(): Promise<void> {
        const file = importOutletFiles[0];
        if (!file || importBusy) return;

        importBusy = true;
        modalError = null;
        importRowErrors = [];

        const formData = new FormData();
        formData.append('file', file);

        try {
            const res = await fetch('/admin/locations/outlets/import', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: formData,
            });
            const data = (await res.json().catch(() => ({}))) as {
                message?: string;
                errors?: Record<string, string | string[]> | string[];
            };

            if (!res.ok) {
                const rawList = Array.isArray(data.errors)
                    ? data.errors
                    : data.errors
                      ? Object.values(data.errors).flat()
                      : [];
                const uniqueList = Array.from(
                    new Set(rawList.map((item) => String(item).trim()).filter(Boolean)),
                );
                importRowErrors = uniqueList;
                modalError =
                    data.message ??
                    uniqueList[0] ??
                    'Gagal mengimpor file Excel toko.';
                return;
            }

            importOutletOpen = false;
            importOutletFiles = [];
            onImportSuccess?.(
                data.message ?? 'Daftar toko berhasil diimpor dari Excel.',
            );
            router.reload();
        } catch {
            modalError = 'Koneksi bermasalah. Gagal mengimpor file Excel toko.';
        } finally {
            importBusy = false;
        }
    }
</script>

<section class="rounded-2xl border border-border bg-card">
    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-border p-3">
        <div class="flex flex-wrap items-center gap-2">
            <Input
                bind:value={search}
                placeholder="Cari kode/nama toko..."
                class="h-8 w-48 border-input text-xs"
            />
            <select
                bind:value={outletStatusFilter}
                class="h-8 rounded-md border border-input bg-background px-2 text-xs text-foreground"
            >
                <option value="">Semua Status</option>
                <option value="PENDING_VERIFICATION">Menunggu Verifikasi (Toko Baru)</option>
                <option value="ACTIVE">Aktif</option>
                <option value="INACTIVE">Nonaktif</option>
            </select>
        </div>
        <div class="flex flex-wrap gap-2">
            <Button
                size="sm"
                variant="outline"
                class="h-8 cursor-pointer text-xs"
                onclick={openImportModal}
            >
                <Upload class="mr-1 size-3.5" /> Impor Excel Toko
            </Button>
            <Button
                size="sm"
                class="h-8 cursor-pointer bg-primary text-xs text-primary-foreground hover:bg-[#4E2E17]"
                onclick={() => locModal?.open('OUTLET', null)}
            >
                <Plus class="mr-1 size-3.5" /> Tambah Toko
            </Button>
        </div>
    </div>

    <div class="overflow-x-auto">
        <table class="w-full text-left text-[13px]">
            <thead class="h-10 bg-background text-xs font-medium text-muted-foreground">
                <tr>
                    <th class="px-2.5">Kode</th>
                    <th class="px-2.5">Nama &amp; Alamat Toko</th>
                    <th class="px-2.5">Koordinat / Radius</th>
                    <th class="px-2.5">Zona Waktu</th>
                    <th class="px-2.5">Status</th>
                    <th class="px-2.5 text-right">Aksi</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                {#if filteredOutlets.length === 0}
                    <tr>
                        <td colspan="6" class="p-4 text-center text-xs text-muted-foreground">
                            Belum ada data toko yang cocok.
                        </td>
                    </tr>
                {:else}
                    {#each filteredOutlets as loc (loc.id)}
                        {@const statusHint = getStatusHint(loc.status)}
                        <tr class="hover:bg-muted/40">
                            <td class="px-2.5 py-2 font-mono text-xs font-semibold tabular-nums">
                                {loc.code?.trim()
                                    ? loc.code
                                    : loc.status === 'PENDING_VERIFICATION'
                                      ? 'Toko Baru'
                                      : '-'}
                            </td>
                            <td class="px-2.5 py-2">
                                <p class="font-medium">{loc.name}</p>
                                <p class="text-[11px] text-muted-foreground">{loc.address}</p>
                                {#if loc.reject_reason}
                                    <p class="text-[11px] text-red-700 dark:text-red-400">Alasan tolak: {loc.reject_reason}</p>
                                {/if}
                            </td>
                            <td class="px-2.5 py-2 font-mono text-xs tabular-nums">
                                {loc.latitude}, {loc.longitude} (radius {loc.radius_m} m)
                            </td>
                            <td class="px-2.5 py-2 font-mono text-xs">{timezoneLabel(loc.timezone)}</td>
                            <td class="px-2.5 py-2">
                                <div class="inline-flex items-center gap-1">
                                    <span class={locStatusBadge(loc.status)}>{locStatusLabel(loc.status)}</span>
                                    {#if statusHint}
                                        <InfoTooltip text={statusHint} label="Info {locStatusLabel(loc.status)}" />
                                    {/if}
                                </div>
                            </td>
                            <td class="px-2.5 py-2 text-right whitespace-nowrap">
                                <div class="inline-flex items-center justify-end gap-1.5">
                                    {#if loc.status === 'PENDING_VERIFICATION'}
                                        <Button
                                            type="button"
                                            size="sm"
                                            disabled={busy}
                                            class="h-7 cursor-pointer bg-emerald-700 px-2.5 text-xs text-white hover:bg-emerald-800"
                                            onclick={() => openVerifyModal(loc)}
                                        >
                                            <ShieldCheck class="mr-1 size-3.5" />
                                            Verifikasi
                                        </Button>
                                    {/if}
                                    <RowActionMenu items={buildOutletActions(loc)} />
                                </div>
                            </td>
                        </tr>
                    {/each}
                {/if}
            </tbody>
        </table>
    </div>
</section>

<LocationModal bind:this={locModal} {busy} {sendJson} />

{#if newOutletTarget}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="w-full max-w-md rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">Verifikasi Pengajuan Toko Baru: {newOutletTarget.name}</h3>
            <p class="mt-1 text-xs text-muted-foreground">{newOutletTarget.address} ({newOutletTarget.latitude}, {newOutletTarget.longitude})</p>
            <div class="mt-3 space-y-2 text-xs">
                <div class="grid grid-cols-2 gap-2">
                    <label class="block">
                        <span class="mb-1 block font-medium">Kode Toko</span>
                        <Input
                            bind:value={newOutletCode}
                            placeholder="Otomatis OUT-XXXXX"
                            class="h-8 text-xs uppercase"
                        />
                    </label>
                    <label class="block">
                        <span class="mb-1 block font-medium">Radius (m)</span>
                        <Input bind:value={newOutletRadius} type="number" class="h-8 text-xs font-mono" />
                    </label>
                </div>
                <label class="block">
                    <span class="mb-1 block font-medium">Zona Waktu</span>
                    <select bind:value={newOutletTimezone} class="h-8 w-full rounded-md border border-input bg-background px-2 text-xs text-foreground">
                        <option value="Asia/Jakarta">WIB</option>
                        <option value="Asia/Makassar">WITA</option>
                    </select>
                </label>
                <label class="block">
                    <span class="mb-1 block font-medium">Alasan Penolakan (wajib jika ditolak)</span>
                    <Input bind:value={newOutletRejectReason} placeholder="Contoh: Duplikat toko yang sudah ada" class="h-8 text-xs" />
                </label>
            </div>
            {#if modalError}
                <div
                    role="alert"
                    class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {modalError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    onclick={() => {
                        newOutletTarget = null;
                        modalError = null;
                    }}
                >
                    Batal
                </Button>
                <Button size="sm" disabled={busy} class="bg-red-700 text-white hover:bg-red-800" onclick={() => submitVerifyNewOutlet('INACTIVE')}>
                    Tolak Pengajuan
                </Button>
                <Button size="sm" disabled={busy} class="bg-green-700 text-white hover:bg-green-800" onclick={() => submitVerifyNewOutlet('ACTIVE')}>
                    Setujui &amp; Aktifkan
                </Button>
            </div>
        </div>
    </div>
{/if}

<ConfirmDeleteModal
    open={deleteOutletTarget !== null}
    title="Hapus Permanen Data Toko?"
    itemLabel="Toko"
    itemName={deleteOutletTarget?.name ?? ''}
    {busy}
    error={modalError}
    onCancel={() => {
        deleteOutletTarget = null;
        modalError = null;
    }}
    onConfirm={async () => {
        if (!deleteOutletTarget) return;
        modalError = null;
        const ok = await sendJson(
            `/admin/locations/${deleteOutletTarget.id}`,
            'DELETE',
            {},
            `Toko ${deleteOutletTarget.name} berhasil dihapus permanen.`,
            (msg) => {
                modalError = msg;
            },
        );
        if (ok) deleteOutletTarget = null;
    }}
/>

{#if importOutletOpen}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">Impor Excel Daftar Toko (.xlsx)</h3>
            <p class="mt-1 text-xs text-muted-foreground">
                Unggah file Excel (.xlsx) berisi daftar toko. Jika ada satu baris yang tidak valid, seluruh impor dibatalkan.
            </p>
            <div class="mt-3 flex flex-wrap gap-2">
                <a
                    href="/admin/locations/outlets/import-template"
                    download
                    class="inline-flex h-8 items-center rounded-md border border-input bg-background px-3 text-xs font-medium text-foreground transition-colors hover:bg-muted"
                >
                    <Download class="mr-1.5 size-3.5" />
                    Unduh Template (.xlsx)
                </a>
                <a
                    href="/admin/locations/outlets/import-guide"
                    download
                    class="inline-flex h-8 items-center rounded-md border border-input bg-background px-3 text-xs font-medium text-foreground transition-colors hover:bg-muted"
                >
                    <Download class="mr-1.5 size-3.5" />
                    Unduh Panduan (.xlsx)
                </a>
            </div>
            <div class="mt-3 space-y-2 text-xs">
                <FileDropzone
                    compact
                    accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                    allowedExtensions={['.xlsx']}
                    files={importOutletFiles}
                    error={importFileError}
                    hint="Format .xlsx, maksimal 2 MB"
                    placeholder="Pilih file Excel (.xlsx) atau tarik ke sini"
                    onFilesChange={(next, err) => {
                        importOutletFiles = next;
                        importFileError = err;
                        modalError = null;
                        importRowErrors = [];
                    }}
                />
            </div>
            {#if modalError || importRowErrors.length > 0}
                <div
                    role="alert"
                    class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {#if modalError}
                        <p class="font-medium">{modalError}</p>
                    {/if}
                    {#if importRowErrors.length > 0}
                        <ul class="mt-1.5 max-h-40 list-disc space-y-0.5 overflow-y-auto pl-4">
                            {#each importRowErrors as errMsg, idx (idx)}
                                <li>{errMsg}</li>
                            {/each}
                        </ul>
                    {/if}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    disabled={importBusy}
                    onclick={closeImportModal}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy || importBusy || importOutletFiles.length === 0 || importFileError !== null}
                    class="bg-primary text-primary-foreground hover:bg-[#4E2E17]"
                    onclick={() => void submitOutletExcelImport()}
                >
                    {importBusy ? 'Mengimpor…' : 'Proses Impor'}
                </Button>
            </div>
        </div>
    </div>
{/if}
