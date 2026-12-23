<script lang="ts">
    import { Button } from '@/components/ui/button';

    let {
        open,
        title,
        itemLabel,
        itemName,
        busy,
        error,
        onCancel,
        onConfirm,
    }: {
        open: boolean;
        title: string;
        itemLabel: string;
        itemName: string;
        busy: boolean;
        error: string | null;
        onCancel: () => void;
        onConfirm: () => void;
    } = $props();
</script>

{#if open}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
    >
        <div class="w-full max-w-sm rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold text-foreground">{title}</h3>
            <p class="mt-1.5 text-xs text-muted-foreground">
                {itemLabel} <span class="font-semibold text-foreground">{itemName}</span> akan dihapus permanen. Tindakan ini tidak dapat dibatalkan.
            </p>
            {#if error}
                <div
                    role="alert"
                    class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {error}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button size="sm" variant="outline" disabled={busy} onclick={onCancel}>
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy}
                    class="bg-red-700 text-white hover:bg-red-800"
                    onclick={onConfirm}
                >
                    {busy ? 'Menghapus…' : 'Hapus Permanen'}
                </Button>
            </div>
        </div>
    </div>
{/if}
