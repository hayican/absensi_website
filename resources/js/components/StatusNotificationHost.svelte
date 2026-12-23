<script lang="ts">
    import StatusNotificationCard from '@/components/StatusNotificationCard.svelte';
    import { notify } from '@/lib/statusNotify.svelte';

    const item = $derived(notify.current);
</script>

{#if item}
    <div
        class="fixed inset-0 z-[70] flex items-center justify-center bg-black/30 p-4 backdrop-blur-[1px]"
    >
        <button
            type="button"
            class="fixed inset-0 border-0 bg-transparent"
            aria-label="Tutup notifikasi"
            onclick={notify.dismiss}
        ></button>
        <div class="relative z-10 w-full max-w-sm">
            {#key item.id}
                <StatusNotificationCard
                    status={item.status}
                    title={item.title}
                    message={item.message}
                    actionLabel={item.actionLabel}
                    actionBusy={notify.busy}
                    onAction={item.onAction ? notify.runAction : undefined}
                    onDismiss={notify.dismiss}
                />
            {/key}
        </div>
    </div>
{/if}
