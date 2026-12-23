<script lang="ts">
    import Pencil from '@lucide/svelte/icons/pencil';
    import Plus from '@lucide/svelte/icons/plus';
    import Power from '@lucide/svelte/icons/power';
    import Trash2 from '@lucide/svelte/icons/trash-2';
    import RowActionMenu, { type RowActionItem } from '@/components/admin/RowActionMenu.svelte';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import ConfirmDeleteModal from './ConfirmDeleteModal.svelte';
    import { activeBadge, type CategoryItem, type SendJsonFn } from './shared';

    let {
        categories,
        busy,
        sendJson,
    }: {
        categories: CategoryItem[];
        busy: boolean;
        sendJson: SendJsonFn;
    } = $props();

    let catModalOpen = $state(false);
    let modalError = $state<string | null>(null);
    let editingCat = $state<CategoryItem | null>(null);
    let cName = $state('');
    let cExempt = $state(false);
    let deleteCategoryTarget = $state<CategoryItem | null>(null);
    let deleteError = $state<string | null>(null);

    function openCatModal(c: CategoryItem | null) {
        editingCat = c;
        cName = c?.name ?? '';
        cExempt = c?.exempt_short_duration ?? false;
        modalError = null;
        catModalOpen = true;
    }

    async function submitCategory() {
        modalError = null;
        const payload = { name: cName.trim(), exempt_short_duration: cExempt };
        const onErr = (msg: string) => {
            modalError = msg;
        };
        const ok = editingCat
            ? await sendJson(
                  `/admin/activity-categories/${editingCat.id}`,
                  'PATCH',
                  payload,
                  'Kategori aktivitas diperbarui.',
                  onErr,
              )
            : await sendJson(
                  '/admin/activity-categories',
                  'POST',
                  payload,
                  'Kategori aktivitas ditambahkan.',
                  onErr,
              );
        if (ok) catModalOpen = false;
    }

    function buildCategoryActions(cat: CategoryItem): RowActionItem[] {
        const isInactive = !cat.is_active;
        const items: RowActionItem[] = [
            {
                label: 'Edit',
                icon: Pencil,
                onclick: () => openCatModal(cat),
            },
        ];
        if (cat.is_active) {
            items.push({
                label: 'Nonaktifkan',
                icon: Power,
                variant: 'warning',
                disabled: busy,
                onclick: () =>
                    void sendJson(
                        `/admin/activity-categories/${cat.id}/deactivate`,
                        'POST',
                        {},
                        `Kategori ${cat.name} dinonaktifkan.`,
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
                        `/admin/activity-categories/${cat.id}`,
                        'PATCH',
                        { is_active: true },
                        `Kategori ${cat.name} diaktifkan kembali.`,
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
                deleteCategoryTarget = cat;
            },
        });
        return items;
    }

    async function confirmDeleteCategory() {
        if (!deleteCategoryTarget) return;
        const target = deleteCategoryTarget;
        deleteError = null;
        const ok = await sendJson(
            `/admin/activity-categories/${target.id}`,
            'DELETE',
            {},
            `Kategori ${target.name} berhasil dihapus permanen.`,
            (msg) => {
                deleteError = msg;
            },
        );
        if (ok) deleteCategoryTarget = null;
    }
</script>

<section class="rounded-2xl border border-border bg-card">
    <div class="flex items-center justify-between border-b border-border p-3">
        <h2 class="text-sm font-semibold">Kategori Aktivitas Sales</h2>
        <Button
            size="sm"
            class="h-8 cursor-pointer bg-primary text-xs text-primary-foreground hover:bg-[#4E2E17] dark:hover:bg-primary/90"
            onclick={() => openCatModal(null)}
        >
            <Plus class="mr-1 size-3.5" /> Tambah Kategori
        </Button>
    </div>
    <div class="overflow-x-auto">
        <table class="w-full text-left text-[13px]">
            <thead class="h-10 bg-background text-xs font-medium text-muted-foreground">
                <tr>
                    <th class="px-2.5">Nama Kategori</th>
                    <th class="px-2.5">Bebas Durasi Singkat</th>
                    <th class="px-2.5">Status</th>
                    <th class="px-2.5 text-right">Aksi</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                {#each categories as cat (cat.id)}
                    <tr class="hover:bg-muted/40">
                        <td class="px-2.5 py-2 font-medium">{cat.name}</td>
                        <td class="px-2.5 py-2 text-xs">
                            {cat.exempt_short_duration ? 'Ya (bebas tanda <10 mnt)' : 'Tidak'}
                        </td>
                        <td class="px-2.5 py-2">
                            <span class={activeBadge(cat.is_active)}>
                                {cat.is_active ? 'AKTIF' : 'NONAKTIF'}
                            </span>
                        </td>
                        <td class="px-2.5 py-2 text-right whitespace-nowrap">
                            <RowActionMenu items={buildCategoryActions(cat)} />
                        </td>
                    </tr>
                {/each}
            </tbody>
        </table>
    </div>
</section>

{#if catModalOpen}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="w-full max-w-sm rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">{editingCat ? 'Edit Kategori Aktivitas' : 'Tambah Kategori Aktivitas'}</h3>
            <div class="mt-3 space-y-2.5 text-xs">
                <label class="block">
                    <span class="mb-1 block font-medium">Nama Kategori</span>
                    <Input bind:value={cName} placeholder="Contoh: Kunjungan Rutin" class="h-8 text-xs" />
                </label>
                <label class="flex items-center gap-2">
                    <input type="checkbox" bind:checked={cExempt} />
                    <span>Bebas tanda kunjungan singkat (&lt;10 menit)</span>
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
                        catModalOpen = false;
                        modalError = null;
                    }}
                >
                    Batal
                </Button>
                <Button size="sm" disabled={busy} class="bg-primary text-primary-foreground hover:bg-[#4E2E17] dark:hover:bg-primary/90" onclick={submitCategory}>
                    Simpan
                </Button>
            </div>
        </div>
    </div>
{/if}

<ConfirmDeleteModal
    open={deleteCategoryTarget !== null}
    title="Hapus Permanen Kategori Aktivitas?"
    itemLabel="Kategori"
    itemName={deleteCategoryTarget?.name ?? ''}
    {busy}
    error={deleteError}
    onCancel={() => {
        deleteCategoryTarget = null;
        deleteError = null;
    }}
    onConfirm={() => void confirmDeleteCategory()}
/>
