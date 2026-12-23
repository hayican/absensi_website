<script lang="ts">
    import Check from '@lucide/svelte/icons/check';
    import X from '@lucide/svelte/icons/x';
    import { Button } from '@/components/ui/button';
    import type { StatusNotificationVariant } from '@/lib/statusNotify.svelte';

    let {
        status,
        title,
        message,
        actionLabel,
        actionBusy = false,
        compact = false,
        onAction,
        onDismiss,
    }: {
        status: StatusNotificationVariant;
        title: string;
        message: string;
        actionLabel?: string;
        actionBusy?: boolean;
        compact?: boolean;
        onAction?: () => void;
        onDismiss?: () => void;
    } = $props();

    const isSuccess = $derived(status === 'success');
</script>

<div
    class="animate-pop-in relative w-full pt-7"
    role={isSuccess ? 'status' : 'alert'}
    aria-live={isSuccess ? 'polite' : 'assertive'}
>
    <div
        class="absolute top-0 left-1/2 z-10 flex size-14 -translate-x-1/2 items-center justify-center rounded-full border-4 border-card shadow-md {isSuccess
            ? 'animate-check-pop bg-[var(--notif-success)] text-white'
            : 'animate-cross-pop bg-[var(--notif-error)] text-white'}"
        aria-hidden="true"
    >
        {#if isSuccess}
            <Check class="size-7 stroke-[2.75]" />
        {:else}
            <X class="size-7 stroke-[2.75]" />
        {/if}
    </div>

    <div
        class="rounded-2xl border bg-card text-center shadow-lg {compact
            ? 'px-3.5 pt-9 pb-3.5'
            : 'px-4 pt-9 pb-4'} {isSuccess
            ? 'border-[var(--notif-success-border)]'
            : 'border-[var(--notif-error-border)]'}"
    >
        <p class="text-sm font-semibold text-foreground">
            {title}
        </p>
        <p class="mt-1 text-xs leading-relaxed text-muted-foreground">
            {message}
        </p>

        {#if (actionLabel && onAction) || onDismiss}
            <div class="mt-3.5 flex flex-col gap-2">
                {#if actionLabel && onAction}
                    <Button
                        type="button"
                        class="min-h-11 w-full cursor-pointer rounded-xl active:scale-[0.98]"
                        disabled={actionBusy}
                        onclick={onAction}
                    >
                        {actionBusy ? 'Memproses…' : actionLabel}
                    </Button>
                {/if}
                {#if onDismiss}
                    <Button
                        type="button"
                        variant="outline"
                        class="min-h-11 w-full cursor-pointer rounded-xl"
                        disabled={actionBusy}
                        onclick={onDismiss}
                    >
                        Tutup
                    </Button>
                {/if}
            </div>
        {/if}
    </div>
</div>
