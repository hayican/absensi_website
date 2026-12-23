<script lang="ts">
    import Pencil from '@lucide/svelte/icons/pencil';
    import Plus from '@lucide/svelte/icons/plus';
    import Power from '@lucide/svelte/icons/power';
    import Trash2 from '@lucide/svelte/icons/trash-2';
    import RowActionMenu, { type RowActionItem } from '@/components/admin/RowActionMenu.svelte';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import ConfirmDeleteModal from './ConfirmDeleteModal.svelte';
    import { activeBadge, type DivisionItem, type SendJsonFn } from './shared';

    let {
        divisions,
        busy,
        sendJson,
    }: {
        divisions: DivisionItem[];
        busy: boolean;
        sendJson: SendJsonFn;
    } = $props();

    let modalOpen = $state(false);
    let modalError = $state<string | null>(null);
    let actionError = $state<string | null>(null);
    let editingDivision = $state<DivisionItem | null>(null);
    let divName = $state('');
    let deleteDivisionTarget = $state<DivisionItem | null>(null);
    let deleteError = $state<string | null>(null);

    function openModal(division: DivisionItem | null) {
        editingDivision = division;
        divName = division?.name ?? '';
        modalError = null;
        actionError = null;
        modalOpen = true;
    }

    async function submitDivision() {
        modalError = null;
        const trimmed = divName.trim();
        if (!trimmed) {
            modalError = 'Nama divisi wajib diisi.';
            return;
        }

        const payload = { name: trimmed };
        const onErr = (msg: string) => {
            modalError = msg;
        };

        const ok = editingDivision
            ? await sendJson(
                  `/admin/divisions/${editingDivision.id}`,
                  'PATCH',
                  payload,
                  'Nama divisi berhasil diperbarui.',
                  onErr,
              )
            : await sendJson(
                  '/admin/divisions',
                  'POST',
                  payload,
                  'Divisi baru berhasil ditambahkan.',
                  onErr,
              );

        if (ok) {
            modalOpen = false;
        }
    }

    async function deactivate(division: DivisionItem) {
        actionError = null;
        await sendJson(
            `/admin/divisions/${division.id}/deactivate`,
            'POST',
            {},
            `Divisi ${division.name} dinonaktifkan.`,
            (msg) => {
                actionError = msg;
            },
        );
    }

    async function activate(division: DivisionItem) {
        actionError = null;
        await sendJson(
            `/admin/divisions/${division.id}`,
            'PATCH',
            { is_active: true },
            `Divisi ${division.name} diaktifkan kembali.`,
            (msg) => {
                actionError = msg;
            },
        );
    }

    function buildDivisionActions(division: DivisionItem, isActive: boolean): RowActionItem[] {
        const isInactive = !isActive;
        return [
            {
                label: 'Ubah Nama',
                icon: Pencil,
                onclick: () => openModal(division),
            },
            isActive
                ? {
                      label: 'Nonaktifkan',
                      icon: Power,
                      variant: 'warning',
                      disabled: busy,
                      onclick: () => void deactivate(division),
                  }
                : {
                      label: 'Aktifkan',
                      icon: Power,
                      variant: 'success',
                      disabled: busy,
                      onclick: () => void activate(division),
                  },
            {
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
                    deleteDivisionTarget = division;
                },
            },
        ];
    }

    async function confirmDeleteDivision() {
        if (!deleteDivisionTarget) return;
        const target = deleteDivisionTarget;
        deleteError = null;
        const ok = await sendJson(
            `/admin/divisions/${target.id}`,
            'DELETE',
            {},
            `Divisi ${target.name} berhasil dihapus permanen.`,
            (msg) => {
                deleteError = msg;
            },
        );
        if (ok) deleteDivisionTarget = null;
    }
</script>

<section class="rounded-2xl border border-border bg-card">
    <div class="flex items-center justify-between border-b border-border p-3">
        <h2 class="text-sm font-semibold">Divisi Karyawan</h2>
        <Button
            size="sm"
            class="h-8 cursor-pointer bg-primary text-xs text-primary-foreground hover:bg-[#4E2E17] dark:hover:bg-primary/90"
            onclick={() => openModal(null)}
        >
            <Plus class="mr-1 size-3.5" /> Tambah Divisi
        </Button>
    </div>

    {#if actionError}
        <div
            role="alert"
            class="mx-3 mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
        >
            {actionError}
        </div>
    {/if}

    <div class="overflow-x-auto">
        <table class="w-full text-left text-[13px]">
            <thead class="h-10 bg-background text-xs font-medium text-muted-foreground">
                <tr>
                    <th class="px-3">Nama Divisi</th>
                    <th class="px-3">Status</th>
                    <th class="px-3 text-right">Aksi</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                {#if divisions.length === 0}
                    <tr>
                        <td colspan="3" class="px-3 py-6 text-center text-xs text-muted-foreground">
                            Belum ada data divisi.
                        </td>
                    </tr>
                {:else}
                    {#each divisions as division (division.id)}
                        {@const isActive = division.is_active !== false}
                        <tr class="hover:bg-muted/40">
                            <td class="px-3 py-2 font-medium text-foreground">
                                {division.name}
                            </td>
                            <td class="px-3 py-2">
                                <span class={activeBadge(isActive)}>
                                    {isActive ? 'Aktif' : 'Nonaktif'}
                                </span>
                            </td>
                            <td class="px-3 py-2 text-right whitespace-nowrap">
                                <RowActionMenu items={buildDivisionActions(division, isActive)} />
                            </td>
                        </tr>
                    {/each}
                {/if}
            </tbody>
        </table>
    </div>
</section>

{#if modalOpen}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
    >
        <div class="w-full max-w-sm rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">
                {editingDivision ? 'Ubah Nama Divisi' : 'Tambah Divisi Baru'}
            </h3>
            <div class="mt-3 space-y-2.5 text-xs">
                <label class="block">
                    <span class="mb-1 block font-medium">Nama Divisi</span>
                    <Input
                        bind:value={divName}
                        maxlength={100}
                        placeholder="Contoh: Operasional, Sales, Finance"
                        class="h-8 text-xs"
                    />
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
                        modalOpen = false;
                        modalError = null;
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy}
                    class="bg-primary text-primary-foreground hover:bg-[#4E2E17] dark:hover:bg-primary/90"
                    onclick={submitDivision}
                >
                    Simpan
                </Button>
            </div>
        </div>
    </div>
{/if}

<ConfirmDeleteModal
    open={deleteDivisionTarget !== null}
    title="Hapus Permanen Divisi?"
    itemLabel="Divisi"
    itemName={deleteDivisionTarget?.name ?? ''}
    {busy}
    error={deleteError}
    onCancel={() => {
        deleteDivisionTarget = null;
        deleteError = null;
    }}
    onConfirm={() => void confirmDeleteDivision()}
/>
