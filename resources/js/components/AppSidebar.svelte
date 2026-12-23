<script lang="ts">
    import { Link, page, router } from '@inertiajs/svelte';
    import CalendarCheck from '@lucide/svelte/icons/calendar-check';
    import ClipboardList from '@lucide/svelte/icons/clipboard-list';
    import Clock from '@lucide/svelte/icons/clock';
    import Database from '@lucide/svelte/icons/database';
    import FileCheck from '@lucide/svelte/icons/file-check';
    import LayoutDashboard from '@lucide/svelte/icons/layout-dashboard';
    import LogOut from '@lucide/svelte/icons/log-out';
    import MapPin from '@lucide/svelte/icons/map-pin';
    import Table2 from '@lucide/svelte/icons/table-2';
    import Users from '@lucide/svelte/icons/users';
    import X from '@lucide/svelte/icons/x';
    import type { Snippet } from 'svelte';
    import AppLogoIcon from '@/components/AppLogoIcon.svelte';
    import { Sidebar, useSidebar } from '@/components/ui/sidebar';
    import { currentUrlState } from '@/lib/currentUrl.svelte';
    import { toUrl } from '@/lib/utils';
    import { dashboard } from '@/routes';

    let { children }: { children?: Snippet } = $props();

    const url = currentUrlState();
    const { state: sidebarState, isMobile, setOpenMobile } = useSidebar();
    const isCollapsed = $derived($sidebarState === 'collapsed' && !$isMobile);

    function isItemActive(href: string): boolean {
        return url.isCurrentUrl(href, url.currentUrl);
    }

    type HrSidebarCounts = {
        pending_reviews?: number;
        pending_requests?: number;
        pending_outlets?: number;
    };

    const hrCounts = $derived(
        (page.props.hrSidebarCounts as HrSidebarCounts | null | undefined) ??
            null,
    );

    function badgeCountFor(href: string): number {
        if (!hrCounts) return 0;
        if (href === '/admin/dashboard') return hrCounts.pending_reviews ?? 0;
        if (href === '/admin/leaves') return hrCounts.pending_requests ?? 0;
        if (href === '/admin/master-data') return hrCounts.pending_outlets ?? 0;
        return 0;
    }

    function formatBadgeCount(count: number): string {
        return count > 99 ? '99+' : String(count);
    }

    const sections = [
        {
            title: 'Monitoring',
            items: [
                { title: 'Dashboard Rekap', href: '/admin/dashboard', icon: LayoutDashboard },
                { title: 'Rekap Harian', href: '/admin/rekap-harian', icon: Table2 },
                { title: 'Pengajuan', href: '/admin/leaves', icon: CalendarCheck },
            ],
        },
        {
            title: 'Master Data',
            items: [
                { title: 'Profil Karyawan', href: '/admin/employees', icon: Users },
                { title: 'Data Master', href: '/admin/master-data', icon: Database },
                { title: 'Mapping Kode', href: '/admin/export-mapping', icon: FileCheck },
            ],
        },
        {
            title: 'Pribadi',
            items: [
                { title: 'Absen Saya', href: '/admin/absen-saya', icon: MapPin },
                { title: 'Riwayat Absensi', href: '/attendance/history', icon: Clock },
                { title: 'Pengajuan Saya', href: '/admin/pengajuan-saya', icon: ClipboardList },
            ],
        },
    ];

    function handleLogout() {
        router.post('/logout');
    }
</script>

<Sidebar
    collapsible="icon"
    variant="sidebar"
    class="bg-transparent [&_[data-sidebar=sidebar]]:overflow-x-hidden [&_[data-sidebar=sidebar]]:overflow-y-auto [&_[data-sidebar=sidebar]]:rounded-r-[28px] [&_[data-sidebar=sidebar]]:bg-[#8B5A2B] dark:[&_[data-sidebar=sidebar]]:bg-sidebar"
>
    <div class="flex min-h-full w-full text-white">
        <!-- Left lighter cassava icon rail -->
        <div
            class="flex shrink-0 flex-col items-center bg-[#9E6B3B] dark:bg-sidebar-accent py-5 {isCollapsed
                ? 'w-full rounded-r-[24px]'
                : 'w-14 rounded-r-[24px]'}"
        >
            {#if isCollapsed}
                <Link
                    href={toUrl(dashboard())}
                    class="flex size-10 items-center justify-center transition-opacity hover:opacity-90"
                    title="Absensi Web"
                    aria-label="Absensi Web"
                    onclick={() => setOpenMobile(false)}
                >
                    <AppLogoIcon class="h-9 w-9 object-contain brightness-0 invert" />
                </Link>
            {:else}
                <div class="h-28 shrink-0" aria-hidden="true"></div>
            {/if}

            <nav
                class="{isCollapsed ? 'mt-5' : 'mt-3'} flex w-full flex-1 flex-col"
                aria-label="Navigasi ikon HR"
            >
                {#each sections as section, idx (section.title)}
                    <div class="flex w-full flex-col gap-1 {idx > 0 ? 'mt-4' : ''}">
                        <div class="flex h-6 items-center justify-center" aria-hidden="true">
                            {#if idx > 0}
                                <span class="h-px w-5 bg-white/20"></span>
                            {/if}
                        </div>
                        {#each section.items as item (item.href)}
                            {@const active = isItemActive(item.href)}
                            {@const count = badgeCountFor(item.href)}
                            <Link
                                href={toUrl(item.href)}
                                title={count > 0
                                    ? `${item.title} (${formatBadgeCount(count)})`
                                    : item.title}
                                aria-current={active ? 'page' : undefined}
                                onclick={() => setOpenMobile(false)}
                                class="relative flex h-10 w-full items-center justify-center transition-colors {active
                                    ? 'text-white'
                                    : 'text-white/70 hover:text-white'}"
                            >
                                {#if active}
                                    <span
                                        class="absolute left-0 h-5 w-1 rounded-r-full bg-white"
                                        aria-hidden="true"
                                    ></span>
                                {/if}
                                <item.icon class="size-[18px]" strokeWidth={active ? 2 : 1.5} />
                                {#if isCollapsed && count > 0}
                                    <span
                                        class="absolute top-2 right-2.5 size-2 rounded-full bg-amber-400 ring-2 ring-[#9E6B3B] dark:ring-sidebar-accent"
                                        aria-hidden="true"
                                    ></span>
                                {/if}
                            </Link>
                        {/each}
                    </div>
                {/each}
            </nav>

            {#if isCollapsed}
                <button
                    type="button"
                    title="Keluar"
                    class="mt-auto flex size-10 cursor-pointer items-center justify-center rounded-xl text-white/75 transition-colors hover:bg-white/10 hover:text-white"
                    onclick={handleLogout}
                >
                    <LogOut class="size-[18px]" strokeWidth={1.5} />
                </button>
            {/if}
        </div>

        <!-- Right deeper cassava label column with merged concave active tab -->
        {#if !isCollapsed}
            <div class="flex min-w-0 flex-1 flex-col py-5">
                <div class="relative flex h-28 items-center justify-center px-4">
                    <Link
                        href={toUrl(dashboard())}
                        class="flex flex-col items-center justify-center gap-1 transition-opacity hover:opacity-90"
                        title="Absensi Web"
                        aria-label="Absensi Web"
                        onclick={() => setOpenMobile(false)}
                    >
                        <AppLogoIcon class="h-20 w-20 object-contain brightness-0 invert" />
                        <span class="text-[11px] font-medium text-white/75 dark:text-sidebar-foreground/80">
                            Kehadiran HR
                        </span>
                    </Link>
                    {#if $isMobile}
                        <button
                            type="button"
                            aria-label="Tutup menu"
                            onclick={() => setOpenMobile(false)}
                            class="absolute top-0 right-2 flex size-9 shrink-0 cursor-pointer items-center justify-center rounded-xl text-white/80 transition-colors hover:bg-white/10 hover:text-white"
                        >
                            <X class="size-4" strokeWidth={1.75} />
                        </button>
                    {/if}
                </div>

                <nav
                    class="mt-3 flex flex-1 flex-col pl-2"
                    aria-label="Navigasi utama HR"
                >
                    {#each sections as section, idx (section.title)}
                        <div class="flex flex-col gap-1 {idx > 0 ? 'mt-4' : ''}">
                            <p class="flex h-6 items-center px-4 text-[11px] font-medium text-white/55 dark:text-sidebar-foreground/75">
                                {section.title}
                            </p>
                            {#each section.items as item (item.href)}
                                {@const active = url.isCurrentUrl(item.href, url.currentUrl)}
                                {@const count = badgeCountFor(item.href)}
                                <Link
                                    href={toUrl(item.href)}
                                    aria-current={active ? 'page' : undefined}
                                    onclick={() => setOpenMobile(false)}
                                    class="flex h-10 items-center justify-between gap-2 px-4 text-[13px] transition-colors {active
                                        ? 'app-sidebar-active font-semibold'
                                        : 'rounded-l-full font-medium text-white/85 hover:bg-white/10 hover:text-white dark:text-sidebar-foreground/90'}"
                                >
                                    <span class="truncate">{item.title}</span>
                                    {#if count > 0}
                                        <span
                                            class="inline-flex h-5 min-w-5 shrink-0 items-center justify-center rounded-full bg-amber-400 px-1.5 text-[11px] font-semibold tabular-nums text-stone-950"
                                        >
                                            {formatBadgeCount(count)}
                                        </span>
                                    {/if}
                                </Link>
                            {/each}
                        </div>
                    {/each}
                </nav>

                <div class="mt-auto px-4 pt-3">
                    <button
                        type="button"
                        class="flex h-10 w-full cursor-pointer items-center gap-2.5 rounded-xl px-2 text-xs font-medium text-white/80 transition-colors hover:bg-white/10 hover:text-white"
                        onclick={handleLogout}
                    >
                        <LogOut class="size-4 shrink-0" strokeWidth={1.5} />
                        <span>Keluar</span>
                    </button>
                </div>
            </div>
        {/if}
    </div>
</Sidebar>
{@render children?.()}
