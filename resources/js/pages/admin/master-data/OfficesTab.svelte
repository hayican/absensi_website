<script lang="ts">
    import Pencil from '@lucide/svelte/icons/pencil';
    import Plus from '@lucide/svelte/icons/plus';
    import Power from '@lucide/svelte/icons/power';
    import Trash2 from '@lucide/svelte/icons/trash-2';
    import RowActionMenu, { type RowActionItem } from '@/components/admin/RowActionMenu.svelte';
    import { Button } from '@/components/ui/button';
    import { timezoneLabel } from '@/lib/timezone';
    import ConfirmDeleteModal from './ConfirmDeleteModal.svelte';
    import LocationModal from './LocationModal.svelte';
    import {
        locStatusBadge,
        locStatusLabel,
        type LocationItem,
        type PatternItem,
        type SendJsonFn,
    } from './shared';

    let {
        offices,
        activePatterns,
        busy,
        sendJson,
    }: {
        offices: LocationItem[];
        activePatterns: PatternItem[];
        busy: boolean;
        sendJson: SendJsonFn;
    } = $props();

    let locModal = $state<ReturnType<typeof LocationModal>>();
    let deleteOfficeTarget = $state<LocationItem | null>(null);
    let deleteError = $state<string | null>(null);

    function buildOfficeActions(loc: LocationItem): RowActionItem[] {
        const isInactive = loc.status === 'INACTIVE';
        const items: RowActionItem[] = [
            {
                label: 'Edit',
                icon: Pencil,
                onclick: () => locModal?.open('OFFICE', loc),
            },
        ];
        if (loc.status === 'ACTIVE') {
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
                        `Kantor ${loc.name} dinonaktifkan.`,
                    ),
            });
        } else if (loc.status === 'INACTIVE') {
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
                        `Kantor ${loc.name} diaktifkan kembali.`,
                    ),
            });
        }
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
                deleteError = null;
                deleteOfficeTarget = loc;
            },
        });
        return items;
    }

    async function confirmDeleteOffice() {
        if (!deleteOfficeTarget) return;
        const target = deleteOfficeTarget;
        deleteError = null;
        const ok = await sendJson(
            `/admin/locations/${target.id}`,
            'DELETE',
            {},
            `Kantor ${target.name} berhasil dihapus permanen.`,
            (msg) => {
                deleteError = msg;
            },
        );
        if (ok) deleteOfficeTarget = null;
    }
</script>

<section class="rounded-2xl border border-border bg-card">
    <div class="flex items-center justify-between border-b border-border p-3">
        <h2 class="text-sm font-semibold">Lokasi Kantor Cabang</h2>
        <Button
            size="sm"
            class="h-8 cursor-pointer bg-primary text-xs text-primary-foreground hover:bg-[#4E2E17] dark:hover:bg-primary/90"
            onclick={() => locModal?.open('OFFICE', null)}
        >
            <Plus class="mr-1 size-3.5" /> Tambah Kantor
        </Button>
    </div>
    <div class="overflow-x-auto">
        <table class="w-full text-left text-[13px]">
            <thead class="h-10 bg-background text-xs font-medium text-muted-foreground">
                <tr>
                    <th class="px-2.5">Kode</th>
                    <th class="px-2.5">Nama &amp; Alamat</th>
                    <th class="px-2.5">Koordinat / Radius</th>
                    <th class="px-2.5">Zona Waktu</th>
                    <th class="px-2.5">Pola Shift Default</th>
                    <th class="px-2.5">Hari Kerja</th>
                    <th class="px-2.5">Status</th>
                    <th class="px-2.5 text-right">Aksi</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                {#each offices as loc (loc.id)}
                    <tr class="hover:bg-muted/40">
                        <td class="px-2.5 py-2 font-mono font-semibold tabular-nums">{loc.code ?? '-'}</td>
                        <td class="px-2.5 py-2">
                            <p class="font-medium">{loc.name}</p>
                            <p class="text-[11px] text-muted-foreground">{loc.address}</p>
                        </td>
                        <td class="px-2.5 py-2 font-mono text-xs tabular-nums">
                            {loc.latitude}, {loc.longitude} (radius {loc.radius_m} m)
                        </td>
                        <td class="px-2.5 py-2 font-mono text-xs">{timezoneLabel(loc.timezone)}</td>
                        <td class="px-2.5 py-2 text-xs">
                            {loc.default_shift_pattern_name ?? '—'}
                        </td>
                        <td class="px-2.5 py-2 font-mono text-xs tabular-nums">{loc.work_days?.join(',')}</td>
                        <td class="px-2.5 py-2">
                            <span class={locStatusBadge(loc.status)}>{locStatusLabel(loc.status)}</span>
                        </td>
                        <td class="px-2.5 py-2 text-right whitespace-nowrap">
                            <RowActionMenu items={buildOfficeActions(loc)} />
                        </td>
                    </tr>
                {/each}
            </tbody>
        </table>
    </div>
</section>

<LocationModal bind:this={locModal} patterns={activePatterns} {busy} {sendJson} />

<ConfirmDeleteModal
    open={deleteOfficeTarget !== null}
    title="Hapus Permanen Kantor Cabang?"
    itemLabel="Kantor"
    itemName={deleteOfficeTarget?.name ?? ''}
    {busy}
    error={deleteError}
    onCancel={() => {
        deleteOfficeTarget = null;
        deleteError = null;
    }}
    onConfirm={() => void confirmDeleteOffice()}
/>
