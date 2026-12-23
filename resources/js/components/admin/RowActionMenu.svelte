<script module lang="ts">
    import type Eye from '@lucide/svelte/icons/eye';

    export type RowActionVariant = 'default' | 'danger' | 'warning' | 'success';

    export type RowActionItem = {
        label: string;
        icon?: typeof Eye;
        onclick: () => void;
        variant?: RowActionVariant;
        disabled?: boolean;
        disabledReason?: string;
        separatorBefore?: boolean;
    };

    let closeCurrentlyOpen: (() => void) | null = null;
</script>

<script lang="ts">
    import MoreVertical from '@lucide/svelte/icons/more-vertical';
    import InfoTooltip from '@/components/InfoTooltip.svelte';

    let {
        items,
        ariaLabel = 'Tindakan',
    }: {
        items: RowActionItem[];
        ariaLabel?: string;
    } = $props();

    let isOpen = $state(false);
    let coords = $state<{ top?: number; bottom?: number; right: number }>({
        top: 0,
        right: 0,
    });
    let containerEl = $state<HTMLDivElement | null>(null);

    function close(): void {
        if (!isOpen) return;
        isOpen = false;
        if (closeCurrentlyOpen === close) {
            closeCurrentlyOpen = null;
        }
    }

    function toggle(event: MouseEvent): void {
        event.stopPropagation();
        if (isOpen) {
            close();
            return;
        }

        if (closeCurrentlyOpen && closeCurrentlyOpen !== close) {
            closeCurrentlyOpen();
        }

        const btn = event.currentTarget as HTMLElement;
        const rect = btn.getBoundingClientRect();
        const separatorCount = items.filter((item) => item.separatorBefore).length;
        const estimatedMenuHeight = Math.min(
            380,
            items.length * 34 + separatorCount * 9 + 16,
        );
        const spaceBelow = window.innerHeight - rect.bottom;
        const spaceAbove = rect.top;
        const right = Math.max(8, window.innerWidth - rect.right);

        if (spaceBelow < estimatedMenuHeight && spaceAbove > spaceBelow) {
            coords = {
                bottom: Math.max(8, window.innerHeight - rect.top + 4),
                right,
            };
        } else {
            coords = {
                top: rect.bottom + 4,
                right,
            };
        }

        isOpen = true;
        closeCurrentlyOpen = close;
    }

    function variantClasses(variant: RowActionVariant = 'default'): string {
        switch (variant) {
            case 'danger':
                return 'text-destructive hover:bg-destructive/10';
            case 'warning':
                return 'text-amber-700 hover:bg-amber-50 dark:text-amber-400 dark:hover:bg-amber-950/50';
            case 'success':
                return 'text-emerald-700 hover:bg-emerald-50 dark:text-emerald-400 dark:hover:bg-emerald-950/50';
            default:
                return 'text-popover-foreground hover:bg-muted';
        }
    }

    function iconClasses(variant: RowActionVariant = 'default'): string {
        return variant === 'default' ? 'text-muted-foreground' : '';
    }

    $effect(() => {
        if (!isOpen) return;

        const onWindowClick = (event: MouseEvent) => {
            if (
                containerEl &&
                event.target instanceof Node &&
                containerEl.contains(event.target)
            ) {
                return;
            }
            close();
        };

        const onWindowKeydown = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                close();
            }
        };

        const onScrollOrResize = () => {
            close();
        };

        window.addEventListener('click', onWindowClick);
        window.addEventListener('keydown', onWindowKeydown);
        window.addEventListener('scroll', onScrollOrResize, true);
        window.addEventListener('resize', onScrollOrResize);

        return () => {
            window.removeEventListener('click', onWindowClick);
            window.removeEventListener('keydown', onWindowKeydown);
            window.removeEventListener('scroll', onScrollOrResize, true);
            window.removeEventListener('resize', onScrollOrResize);
            if (closeCurrentlyOpen === close) {
                closeCurrentlyOpen = null;
            }
        };
    });
</script>

<div bind:this={containerEl} class="inline-flex justify-end">
    <button
        type="button"
        aria-label={ariaLabel}
        aria-haspopup="menu"
        aria-expanded={isOpen}
        onclick={toggle}
        class="inline-flex size-8 cursor-pointer items-center justify-center rounded-lg border border-border bg-background text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
    >
        <MoreVertical class="size-4" />
    </button>

    {#if isOpen}
        <div
            role="menu"
            tabindex="-1"
            style="{coords.top !== undefined ? `top: ${coords.top}px;` : `bottom: ${coords.bottom}px;`} right: {coords.right}px;"
            onclick={(e) => e.stopPropagation()}
            onkeydown={(e) => e.stopPropagation()}
            class="fixed z-50 max-h-[calc(100vh-16px)] w-52 overflow-y-auto rounded-xl border border-border bg-popover p-1.5 text-left text-xs text-popover-foreground shadow-lg"
        >
            {#each items as item (item.label)}
                {#if item.separatorBefore}
                    <div class="my-1 border-t border-border/70"></div>
                {/if}
                <div class="flex items-center gap-1">
                    <button
                        type="button"
                        role="menuitem"
                        disabled={item.disabled}
                        onclick={() => {
                            close();
                            item.onclick();
                        }}
                        class="flex min-w-0 flex-1 cursor-pointer items-center gap-2 rounded-lg px-2.5 py-1.5 font-medium transition-colors disabled:cursor-not-allowed disabled:opacity-50 {variantClasses(item.variant)}"
                    >
                        {#if item.icon}
                            <item.icon class="size-3.5 shrink-0 {iconClasses(item.variant)}" />
                        {/if}
                        <span class="truncate">{item.label}</span>
                    </button>
                    {#if item.disabled && item.disabledReason}
                        <InfoTooltip
                            text={item.disabledReason}
                            label="Alasan {item.label} nonaktif"
                        />
                    {/if}
                </div>
            {/each}
        </div>
    {/if}
</div>
