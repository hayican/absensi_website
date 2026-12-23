<script lang="ts">
    import Monitor from '@lucide/svelte/icons/monitor';
    import Moon from '@lucide/svelte/icons/moon';
    import Sun from '@lucide/svelte/icons/sun';
    import { themeState, type Appearance } from '@/lib/theme.svelte';

    let {
        orientation = 'horizontal',
        onSelect,
    }: {
        orientation?: 'horizontal' | 'vertical';
        onSelect?: (value: Appearance) => void;
    } = $props();

    const { appearance, updateAppearance } = themeState();

    const options: ReadonlyArray<{
        value: Appearance;
        label: string;
        description: string;
        icon: typeof Sun;
    }> = [
        {
            value: 'light',
            label: 'Terang',
            description: 'Tampilan cerah standar Absensi Web',
            icon: Sun,
        },
        {
            value: 'dark',
            label: 'Gelap',
            description: 'Nyaman di ruangan redup dan hemat baterai',
            icon: Moon,
        },
        {
            value: 'system',
            label: 'Sistem',
            description: 'Ikuti pengaturan tema perangkat Anda',
            icon: Monitor,
        },
    ];

    function choose(value: Appearance): void {
        updateAppearance(value);
        onSelect?.(value);
    }
</script>

{#if orientation === 'vertical'}
    <div class="flex flex-col gap-2" role="radiogroup" aria-label="Pilih tema tampilan">
        {#each options as option (option.value)}
            {@const active = appearance.value === option.value}
            <button
                type="button"
                role="radio"
                aria-checked={active}
                onclick={() => choose(option.value)}
                class="flex min-h-14 w-full cursor-pointer items-center justify-between gap-3 rounded-xl border px-3.5 py-2.5 text-left transition-colors active:scale-[0.99] {active
                    ? 'border-primary bg-primary/10 text-foreground'
                    : 'border-border bg-card text-foreground hover:bg-muted/70'}"
            >
                <span class="flex min-w-0 items-center gap-3">
                    <span
                        class="flex size-9 shrink-0 items-center justify-center rounded-[10px] {active
                            ? 'bg-primary text-primary-foreground'
                            : 'bg-muted text-muted-foreground'}"
                    >
                        <option.icon class="size-[18px]" strokeWidth={1.75} />
                    </span>
                    <span class="min-w-0">
                        <span class="block text-sm font-medium">{option.label}</span>
                        <span class="block text-xs text-muted-foreground">{option.description}</span>
                    </span>
                </span>
                <span
                    class="flex size-5 shrink-0 items-center justify-center rounded-full border {active
                        ? 'border-primary bg-primary'
                        : 'border-input bg-background'}"
                >
                    {#if active}
                        <span class="size-2 rounded-full bg-primary-foreground"></span>
                    {/if}
                </span>
            </button>
        {/each}
    </div>
{:else}
    <div
        class="inline-flex rounded-xl border border-border bg-muted p-1"
        role="radiogroup"
        aria-label="Pilih tema tampilan"
    >
        {#each options as option (option.value)}
            {@const active = appearance.value === option.value}
            <button
                type="button"
                role="radio"
                aria-checked={active}
                onclick={() => choose(option.value)}
                class="flex cursor-pointer items-center gap-2 rounded-lg px-3.5 py-2 text-sm font-medium transition-colors {active
                    ? 'bg-card text-foreground shadow-xs'
                    : 'text-muted-foreground hover:text-foreground'}"
            >
                <option.icon
                    class="size-4 {active ? 'text-primary dark:text-[#e8b882]' : ''}"
                    strokeWidth={1.75}
                />
                <span>{option.label}</span>
            </button>
        {/each}
    </div>
{/if}
