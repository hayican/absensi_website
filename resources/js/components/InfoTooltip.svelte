<script module lang="ts">
    let closeCurrentlyOpen: (() => void) | null = null;
</script>

<script lang="ts">
    import Info from '@lucide/svelte/icons/info';
    import { tick } from 'svelte';

    let {
        text,
        label = 'Informasi status',
    }: {
        text: string;
        label?: string;
    } = $props();

    let open = $state(false);
    let pinned = $state(false);
    let triggerEl = $state<HTMLButtonElement | null>(null);
    let popoverEl = $state<HTMLDivElement | null>(null);
    let coords = $state<{ top: number; left: number }>({
        top: 0,
        left: 0,
    });

    function close(): void {
        if (!open && !pinned) return;
        open = false;
        pinned = false;
        if (closeCurrentlyOpen === close) {
            closeCurrentlyOpen = null;
        }
    }

    async function updatePosition(): Promise<void> {
        if (!triggerEl) return;
        const rect = triggerEl.getBoundingClientRect();
        const margin = 8;
        const gap = 6;

        // Rough initial placement before DOM measurement so there's zero flicker
        const maxW = Math.min(256, window.innerWidth - margin * 2);
        const estW = popoverEl?.offsetWidth ?? maxW;
        const estH = popoverEl?.offsetHeight ?? 68;

        const spaceAbove = rect.top;
        const spaceBelow = window.innerHeight - rect.bottom;
        const placeAbove = spaceAbove >= estH + gap || spaceAbove > spaceBelow;

        const rawTop = placeAbove ? rect.top - estH - gap : rect.bottom + gap;
        const top = Math.max(
            margin,
            Math.min(rawTop, window.innerHeight - estH - margin),
        );

        const centerX = rect.left + rect.width / 2;
        const rawLeft = centerX - estW / 2;
        const left = Math.max(
            margin,
            Math.min(rawLeft, window.innerWidth - estW - margin),
        );

        coords = { top, left };
    }

    async function openTooltip(): Promise<void> {
        if (closeCurrentlyOpen && closeCurrentlyOpen !== close) {
            closeCurrentlyOpen();
        }
        open = true;
        closeCurrentlyOpen = close;
        await updatePosition();
        await tick();
        if (open) {
            await updatePosition();
        }
    }

    function handleMouseEnter(): void {
        if (pinned) return;
        void openTooltip();
    }

    function handleMouseLeave(): void {
        if (pinned) return;
        close();
    }

    function handleFocus(): void {
        if (open) return;
        void openTooltip();
    }

    function handleBlur(): void {
        if (pinned) return;
        close();
    }

    function handleClick(event: MouseEvent): void {
        event.stopPropagation();
        if (open && pinned) {
            close();
        } else {
            pinned = true;
            void openTooltip();
        }
    }

    $effect(() => {
        if (!open) return;

        const onWindowClick = (event: MouseEvent) => {
            const target = event.target;
            if (target instanceof Node) {
                if (triggerEl?.contains(target) || popoverEl?.contains(target)) {
                    return;
                }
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

        window.addEventListener('click', onWindowClick, true);
        window.addEventListener('keydown', onWindowKeydown);
        window.addEventListener('scroll', onScrollOrResize, true);
        window.addEventListener('resize', onScrollOrResize);

        return () => {
            window.removeEventListener('click', onWindowClick, true);
            window.removeEventListener('keydown', onWindowKeydown);
            window.removeEventListener('scroll', onScrollOrResize, true);
            window.removeEventListener('resize', onScrollOrResize);
            if (closeCurrentlyOpen === close) {
                closeCurrentlyOpen = null;
            }
        };
    });
</script>

<span class="inline-flex shrink-0 items-center align-middle">
    <button
        bind:this={triggerEl}
        type="button"
        aria-label={label}
        aria-expanded={open}
        onmouseenter={handleMouseEnter}
        onmouseleave={handleMouseLeave}
        onfocus={handleFocus}
        onblur={handleBlur}
        onclick={handleClick}
        class="inline-flex cursor-help items-center justify-center rounded-full p-0.5 text-muted-foreground/80 transition-colors hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none dark:text-muted-foreground"
    >
        <Info class="size-3.5" strokeWidth={1.75} />
    </button>

    {#if open}
        <div
            bind:this={popoverEl}
            role="tooltip"
            style="top: {coords.top}px; left: {coords.left}px;"
            class="fixed z-[60] w-max max-w-64 rounded-lg border border-border bg-popover px-2.5 py-1.5 text-left text-[11px] leading-relaxed font-normal whitespace-normal text-popover-foreground shadow-md"
        >
            {text}
        </div>
    {/if}
</span>
