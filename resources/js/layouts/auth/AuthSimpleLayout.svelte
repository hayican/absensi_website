<script lang="ts">
    import { Link } from '@inertiajs/svelte';
    import type { Snippet } from 'svelte';
    import AppLogoIcon from '@/components/AppLogoIcon.svelte';
    import { home } from '@/routes';

    let {
        title = '',
        description = '',
        children,
    }: {
        title?: string;
        description?: string;
        children?: Snippet;
    } = $props();

    const fieldRows = Array.from({ length: 14 }, (_, i) => 60 + i * 56);
    const branches = [
        'Kantor Pusat',
        'Cabang Barat',
        'Cabang Tengah',
        'Cabang Utara',
        'Cabang Timur',
    ];
</script>

<div class="grid min-h-svh bg-background lg:grid-cols-[minmax(0,1.08fr)_minmax(0,1fr)] lg:p-4">
    <aside
        class="relative flex flex-col justify-between overflow-hidden bg-primary px-6 pt-9 pb-14 text-white dark:bg-[#5C3A1B] lg:rounded-3xl lg:p-12"
    >
        <svg
            class="pointer-events-none absolute inset-0 size-full"
            viewBox="0 0 600 800"
            preserveAspectRatio="xMidYMid slice"
            aria-hidden="true"
        >
            {#each fieldRows as y (y)}
                <path
                    d="M-60 {y} C 120 {y - 70}, 300 {y + 70}, 480 {y - 10} S 600 {y + 30}, 680 {y - 20}"
                    fill="none"
                    stroke="white"
                    stroke-opacity="0.09"
                    stroke-width="1.5"
                />
            {/each}
        </svg>

        <div class="relative flex items-center gap-3">
            <Link
                href={home()}
                class="flex items-center gap-2.5 rounded-2xl bg-white px-3 py-2 focus-visible:ring-2 focus-visible:ring-white focus-visible:outline-none"
            >
                <AppLogoIcon class="h-10 w-auto shrink-0" />
                <span class="h-7 w-px shrink-0 bg-border" aria-hidden="true"></span>
                <img
                    src="/images/logo-absensi-web-wordmark.svg"
                    alt="Absensi Web"
                    class="h-9 w-auto shrink-0 object-contain"
                />
                <span class="sr-only">Beranda</span>
            </Link>
            <div class="leading-tight">
                <p class="text-sm font-medium">Absensi Web</p>
                <p class="text-xs text-white/75">Portal Kehadiran PT. Nusantara Demo</p>
            </div>
        </div>

        <div class="relative mt-8 max-w-md lg:my-auto lg:py-12">
            <h2 class="text-2xl leading-8 font-medium text-balance lg:text-4xl lg:leading-12">
                Catat kehadiran dan aktivitas kerja lebih mudah
            </h2>
        </div>

        <div class="relative hidden border-t border-white/15 pt-5 lg:block">
            <p class="text-xs text-white/70">Berlaku untuk 5 cabang PT. Nusantara Demo</p>
            <div class="mt-3 flex flex-wrap gap-2">
                {#each branches as branch (branch)}
                    <span
                        class="rounded-full border border-white/15 bg-white/10 px-3 py-1 text-xs text-white/90"
                    >
                        {branch}
                    </span>
                {/each}
            </div>
        </div>
    </aside>

    <main
        class="relative -mt-6 flex flex-col justify-center rounded-t-3xl bg-card px-6 py-10 lg:mt-0 lg:rounded-none lg:bg-transparent lg:p-12"
    >
        <div class="mx-auto w-full max-w-sm">
            <div class="flex flex-col gap-2">
                <h1 class="text-2xl leading-8 font-medium">{title}</h1>
                <p class="text-sm leading-5 text-muted-foreground">
                    {description}
                </p>
            </div>
            <div class="mt-8">
                {@render children?.()}
            </div>
        </div>
    </main>
</div>
