<script lang="ts">
    import { Link, router } from '@inertiajs/svelte';
    import ArrowLeft from '@lucide/svelte/icons/arrow-left';
    import Bell from '@lucide/svelte/icons/bell';
    import CalendarCheck from '@lucide/svelte/icons/calendar-check';
    import Camera from '@lucide/svelte/icons/camera';
    import CircleCheck from '@lucide/svelte/icons/circle-check';
    import Clock from '@lucide/svelte/icons/clock';
    import MapPin from '@lucide/svelte/icons/map-pin';
    import ShieldCheck from '@lucide/svelte/icons/shield-check';
    import User from '@lucide/svelte/icons/user';
    import { onMount, type Component, type Snippet } from 'svelte';
    import AppLogoIcon from '@/components/AppLogoIcon.svelte';
    import StatusNotificationHost from '@/components/StatusNotificationHost.svelte';
    import KeyboardShortcuts from '@/components/KeyboardShortcuts.svelte';
    import { Button } from '@/components/ui/button';
    import { Sheet, SheetContent } from '@/components/ui/sheet';
    import { Toaster } from '@/components/ui/sonner';
    import { currentUrlState } from '@/lib/currentUrl.svelte';
    import { isInAppBrowser } from '@/lib/deviceCheck';
    import {
        checkDevicePermissions,
        PERMISSIONS_GRANTED_EVENT,
        requestCameraPermission,
        requestLocationPermission,
        type DevicePermissionsSnapshot,
        type DevicePermissionState,
    } from '@/lib/devicePermissions';
    import { notify } from '@/lib/statusNotify.svelte';
    import {
        formatNotificationTime,
        markAllNotificationsRead,
        markNotificationRead,
        type AppNotification,
    } from '@/lib/notifications';
    import { timezoneLabel as formatTimezoneLabel } from '@/lib/timezone';
    import { toUrl } from '@/lib/utils';
    import {
        history,
        office as attendanceOffice,
    } from '@/routes/attendance';
    import { index as leaveIndex } from '@/routes/leave';
    import { edit as profileEdit } from '@/routes/profile';

    type ShellOffice = {
        name: string;
        timezone: string;
    };

    type NavItem = {
        label: string;
        href: string;
        icon: Component;
    };

    let {
        office = null,
        auth,
        notifications = [],
        unreadNotifications = 0,
        children,
    }: {
        office?: ShellOffice | null;
        auth?: { user?: { role?: string } };
        notifications?: AppNotification[];
        unreadNotifications?: number;
        children?: Snippet;
    } = $props();

    const PERMISSION_DISMISS_KEY = 'app_perm_sheet_dismissed';

    let notificationSheetOpen = $state(false);
    let permissionSheetOpen = $state(false);
    let permissionSheetEverOpened = false;
    let requestingPermissions = $state(false);
    let permissionsReady = $state(false);
    let permissions = $state<DevicePermissionsSnapshot>({
        geolocation: 'prompt',
        camera: 'prompt',
    });
    let permissionCloseTimer: ReturnType<typeof setTimeout> | null = null;

    function isDismissedInSession(): boolean {
        try {
            return (
                window.sessionStorage.getItem(PERMISSION_DISMISS_KEY) === '1'
            );
        } catch {
            return false;
        }
    }

    function markDismissedInSession(): void {
        try {
            window.sessionStorage.setItem(PERMISSION_DISMISS_KEY, '1');
        } catch {
            // Ignore storage restrictions.
        }
    }

    function isPermissionReady(state: DevicePermissionState): boolean {
        return state === 'granted' || state === 'unsupported';
    }

    function permissionStatusMeta(state: DevicePermissionState): {
        label: string;
        className: string;
    } {
        switch (state) {
            case 'granted':
                return {
                    label: 'Aktif',
                    className:
                        'border-emerald-300 bg-emerald-50 text-emerald-700 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300',
                };
            case 'denied':
                return {
                    label: 'Diblokir',
                    className:
                        'border-red-300 bg-red-50 text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300',
                };
            case 'unsupported':
                return {
                    label: 'Tidak didukung',
                    className: 'border-border bg-muted text-muted-foreground',
                };
            default:
                return {
                    label: 'Belum diizinkan',
                    className:
                        'border-amber-300 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300',
                };
        }
    }

    const hasDeniedPermission = $derived(
        permissions.geolocation === 'denied' || permissions.camera === 'denied',
    );
    const allPermissionsGranted = $derived(
        isPermissionReady(permissions.geolocation) &&
            isPermissionReady(permissions.camera),
    );

    function dismissPermissionSheet() {
        markDismissedInSession();
        permissionSheetOpen = false;
    }

    $effect(() => {
        if (permissionSheetOpen) {
            permissionSheetEverOpened = true;
        } else if (permissionSheetEverOpened && !allPermissionsGranted) {
            markDismissedInSession();
        }
    });

    async function handleGrantPermissions() {
        if (requestingPermissions) {
            return;
        }

        requestingPermissions = true;

        try {
            let nextGeo = permissions.geolocation;
            if (!isPermissionReady(nextGeo)) {
                nextGeo = await requestLocationPermission();
                permissions = { ...permissions, geolocation: nextGeo };
            }

            let nextCam = permissions.camera;
            if (!isPermissionReady(nextCam)) {
                nextCam = await requestCameraPermission();
                permissions = { ...permissions, camera: nextCam };
            }

            if (isPermissionReady(nextGeo) && isPermissionReady(nextCam)) {
                permissionsReady = true;
                window.dispatchEvent(
                    new CustomEvent(PERMISSIONS_GRANTED_EVENT, {
                        detail: permissions,
                    }),
                );

                if (permissionCloseTimer) {
                    clearTimeout(permissionCloseTimer);
                }
                permissionCloseTimer = setTimeout(() => {
                    permissionSheetOpen = false;
                    permissionsReady = false;
                    notify.success(
                        'Izin Perangkat Aktif',
                        'Lokasi GPS dan kamera siap digunakan untuk absensi.',
                    );
                }, 450);
            }
        } finally {
            requestingPermissions = false;
        }
    }

    let notifBusy = $state(false);
    let notifError = $state<string | null>(null);

    function openNotifications() {
        notifError = null;
        notificationSheetOpen = true;
    }

    async function handleNotificationClick(
        item: AppNotification,
    ): Promise<void> {
        if (notifBusy) {
            return;
        }

        if (item.read) {
            notifError = null;
            if (item.url) {
                notificationSheetOpen = false;
                router.visit(item.url);
            }
            return;
        }

        notifBusy = true;
        notifError = null;
        try {
            const result = await markNotificationRead(item.id);
            if (!result.ok) {
                notifError =
                    result.message ?? 'Gagal menandai notifikasi dibaca.';
                return;
            }
            if (item.url) {
                notificationSheetOpen = false;
                router.visit(item.url);
            }
        } finally {
            notifBusy = false;
        }
    }

    async function handleMarkAllRead(): Promise<void> {
        if (notifBusy) {
            return;
        }

        notifBusy = true;
        notifError = null;
        try {
            const result = await markAllNotificationsRead();
            if (!result.ok && result.message) {
                notifError = result.message;
            }
        } finally {
            notifBusy = false;
        }
    }

    const url = currentUrlState();
    const role = $derived(auth?.user?.role ?? 'EMPLOYEE');
    const isHrAdmin = $derived(role === 'HR_ADMIN');
    const timezoneLabel = $derived(formatTimezoneLabel(office?.timezone));

    const navItems = $derived<NavItem[]>([
        {
            label: 'Absen',
            href: toUrl(attendanceOffice()),
            icon: MapPin,
        },
        {
            label: 'Pengajuan',
            href: toUrl(leaveIndex()),
            icon: CalendarCheck,
        },
        {
            label: 'Riwayat',
            href: toUrl(history()),
            icon: Clock,
        },
        {
            label: 'Profil',
            href: toUrl(profileEdit()),
            icon: User,
        },
    ]);

    onMount(() => {
        if (!isInAppBrowser() && !isDismissedInSession()) {
            void checkDevicePermissions().then((snapshot) => {
                permissions = snapshot;
                if (
                    !isPermissionReady(snapshot.geolocation) ||
                    !isPermissionReady(snapshot.camera)
                ) {
                    permissionSheetOpen = true;
                }
            });
        }

        return () => {
            if (permissionCloseTimer) {
                clearTimeout(permissionCloseTimer);
            }
        };
    });
</script>

<div
    class="flex min-h-dvh flex-col bg-background"
>
    <header
        class="sticky top-0 z-30 h-14 shrink-0 bg-background/90 backdrop-blur"
    >
        <div
            class="mx-auto flex h-full w-full max-w-lg items-center justify-between gap-2 px-3"
        >
            <div class="flex min-w-0 items-center gap-2">
                {#if isHrAdmin}
                    <Link
                        href="/admin/dashboard"
                        class="-ml-1 flex min-h-11 min-w-11 items-center justify-center rounded-lg text-muted-foreground transition hover:bg-muted hover:text-primary dark:hover:text-[#e8b882]"
                        aria-label="Kembali ke dashboard HR"
                    >
                        <ArrowLeft class="size-4" />
                    </Link>
                {:else}
                    <AppLogoIcon class="h-7 w-auto shrink-0" />
                {/if}
                <div class="flex min-w-0 items-center gap-1.5">
                    <p class="truncate text-xs font-semibold text-foreground">
                        {office?.name ?? 'Absensi'}
                    </p>
                    <span
                        class="shrink-0 rounded-md border border-primary/20 bg-muted px-1.5 py-0.5 text-[10px] font-medium text-primary dark:border-[#e8b882]/30 dark:text-[#e8b882]"
                    >
                        {timezoneLabel}
                    </span>
                </div>
            </div>

            <div class="flex items-center gap-1.5">
                <button
                    type="button"
                    class="relative flex min-h-11 min-w-11 cursor-pointer items-center justify-center rounded-lg text-muted-foreground transition hover:bg-muted hover:text-primary dark:hover:text-[#e8b882] active:scale-95"
                    aria-label="Notifikasi"
                    onclick={openNotifications}
                >
                    <Bell
                        class="size-4 {unreadNotifications > 0
                            ? 'animate-bell-wiggle text-primary dark:text-[#e8b882]'
                            : ''}"
                    />
                    {#if unreadNotifications > 0}
                        <span
                            class="animate-pop-in absolute top-1.5 right-1.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-red-600 px-1 text-[9px] leading-4 font-semibold text-white ring-2 ring-background"
                        >
                            {unreadNotifications > 99 ? '99+' : unreadNotifications}
                        </span>
                    {/if}
                </button>
            </div>
        </div>
    </header>

    <Sheet bind:open={notificationSheetOpen}>
        <SheetContent
            side="bottom"
            class="max-h-[80dvh] overflow-y-auto rounded-t-2xl p-4 pb-[calc(1rem_+_env(safe-area-inset-bottom))]"
        >
            <div class="mb-3 flex items-center justify-between gap-2 pr-8">
                <div class="flex items-center gap-2">
                    <h2 class="text-base font-semibold text-foreground">
                        Notifikasi
                    </h2>
                    {#if notifications.length > 0}
                        <span
                            class="rounded-full bg-muted px-2 py-0.5 text-[11px] font-medium text-primary dark:text-[#e8b882]"
                        >
                            {notifications.length} pesan
                        </span>
                    {/if}
                </div>
                {#if unreadNotifications > 0}
                    <button
                        type="button"
                        disabled={notifBusy}
                        onclick={handleMarkAllRead}
                        class="text-xs font-medium text-primary transition hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50 dark:text-[#e8b882]"
                    >
                        Tandai semua dibaca
                    </button>
                {/if}
            </div>
            {#if notifError}
                <div
                    role="alert"
                    class="mb-3 rounded-xl border border-destructive/40 bg-destructive/10 px-3 py-2 text-xs text-destructive"
                >
                    {notifError}
                </div>
            {/if}
            {#if notifications.length === 0}
                <div
                    class="rounded-xl border border-dashed border-border bg-muted/50 p-5 text-center"
                >
                    <Bell class="mx-auto size-5 text-muted-foreground" />
                    <p class="mt-2 text-sm font-medium text-foreground">
                        Belum ada notifikasi
                    </p>
                    <p class="mt-0.5 text-xs text-muted-foreground">
                        Pembaruan status absensi dan pengajuan akan muncul di sini.
                    </p>
                </div>
            {:else}
                <div class="flex flex-col gap-2">
                    {#each notifications as item (item.id)}
                        {@const timestamp = formatNotificationTime(
                            item.created_at,
                        )}
                        <button
                            type="button"
                            disabled={notifBusy}
                            onclick={() => handleNotificationClick(item)}
                            class="animate-pop-in flex w-full items-start gap-2.5 rounded-xl border border-border bg-card p-3 text-left text-xs transition hover:border-primary/40 hover:bg-muted/40 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-70 {!item.read
                                ? 'bg-primary/5'
                                : ''}"
                        >
                            <span
                                class="mt-1.5 size-2 shrink-0 rounded-full {!item.read
                                    ? 'bg-primary'
                                    : 'bg-transparent'}"
                            ></span>
                            <div class="min-w-0 flex-1">
                                <div
                                    class="flex items-start justify-between gap-2"
                                >
                                    <p class="text-sm font-medium text-foreground">
                                        {item.title}
                                    </p>
                                    {#if timestamp}
                                        <span
                                            class="shrink-0 text-[11px] text-muted-foreground"
                                        >
                                            {timestamp}
                                        </span>
                                    {/if}
                                </div>
                                <p class="mt-0.5 text-muted-foreground">
                                    {item.message}
                                </p>
                            </div>
                        </button>
                    {/each}
                </div>
            {/if}
        </SheetContent>
    </Sheet>

    <Sheet bind:open={permissionSheetOpen}>
        <SheetContent
            side="bottom"
            class="max-h-[85dvh] overflow-y-auto rounded-t-2xl p-4 pb-[calc(1rem_+_env(safe-area-inset-bottom))]"
        >
            {@const geoMeta = permissionStatusMeta(permissions.geolocation)}
            {@const camMeta = permissionStatusMeta(permissions.camera)}
            <div class="pr-8">
                <p class="flex items-center gap-1.5 text-base font-semibold text-foreground">
                    <ShieldCheck class="size-4 text-primary dark:text-[#e8b882]" />
                    Izin Lokasi &amp; Kamera
                </p>
                <p class="mt-0.5 text-xs leading-snug text-muted-foreground">
                    Izinkan akses lokasi GPS dan kamera selfie di browser untuk melakukan
                    absensi.
                </p>
            </div>

            <div class="mt-3 space-y-2">
                <div
                    class="flex items-center justify-between gap-2 rounded-xl border border-border bg-muted/60 px-3 py-2.5"
                >
                    <div class="flex min-w-0 items-center gap-2.5">
                        <span
                            class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-card text-primary shadow-2xs dark:text-[#e8b882]"
                        >
                            <MapPin class="size-4" />
                        </span>
                        <div class="min-w-0">
                            <p class="text-xs font-semibold text-foreground">
                                Lokasi GPS
                            </p>
                            <p class="text-[11px] text-muted-foreground">
                                Cek jarak dari kantor saat absen
                            </p>
                        </div>
                    </div>
                    <span
                        class="inline-flex shrink-0 items-center gap-1 rounded border px-1.5 py-0.5 text-[11px] font-medium whitespace-nowrap {geoMeta.className}"
                    >
                        {#if permissions.geolocation === 'granted'}
                            <CircleCheck class="animate-check-pop size-3" />
                        {/if}
                        {geoMeta.label}
                    </span>
                </div>

                <div
                    class="flex items-center justify-between gap-2 rounded-xl border border-border bg-muted/60 px-3 py-2.5"
                >
                    <div class="flex min-w-0 items-center gap-2.5">
                        <span
                            class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-card text-primary shadow-2xs dark:text-[#e8b882]"
                        >
                            <Camera class="size-4" />
                        </span>
                        <div class="min-w-0">
                            <p class="text-xs font-semibold text-foreground">
                                Kamera Selfie
                            </p>
                            <p class="text-[11px] text-muted-foreground">
                                Verifikasi wajah saat Clock-In &amp; Clock-Out
                            </p>
                        </div>
                    </div>
                    <span
                        class="inline-flex shrink-0 items-center gap-1 rounded border px-1.5 py-0.5 text-[11px] font-medium whitespace-nowrap {camMeta.className}"
                    >
                        {#if permissions.camera === 'granted'}
                            <CircleCheck class="animate-check-pop size-3" />
                        {/if}
                        {camMeta.label}
                    </span>
                </div>
            </div>

            {#if permissionsReady}
                <p
                    role="status"
                    class="animate-pop-in mt-3 flex items-center gap-1.5 rounded-xl border border-emerald-300 bg-emerald-50 p-2.5 text-xs font-medium text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300"
                >
                    <CircleCheck class="animate-check-pop size-4 shrink-0 text-emerald-700 dark:text-emerald-400" />
                    Lokasi GPS dan kamera aktif. Siap untuk absen.
                </p>
            {:else if hasDeniedPermission}
                <p
                    role="alert"
                    class="animate-nudge-x mt-3 rounded-xl border border-red-200 bg-red-50 p-2.5 text-xs leading-snug text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    Izin diblokir browser. Ketuk ikon setelan di bilah alamat
                    browser, izinkan Lokasi &amp; Kamera, lalu muat ulang halaman.
                </p>
            {/if}

            <div class="mt-3.5 flex flex-col gap-2">
                <Button
                    type="button"
                    class="min-h-12 w-full cursor-pointer rounded-xl active:scale-[0.98]"
                    disabled={requestingPermissions || permissionsReady}
                    onclick={handleGrantPermissions}
                >
                    {requestingPermissions
                        ? 'Meminta izin browser…'
                        : 'Izinkan Lokasi & Kamera'}
                </Button>
                {#if !permissionsReady}
                    <Button
                        type="button"
                        variant="outline"
                        class="min-h-11 w-full cursor-pointer rounded-xl"
                        disabled={requestingPermissions}
                        onclick={dismissPermissionSheet}
                    >
                        Nanti saja
                    </Button>
                {/if}
            </div>
        </SheetContent>
    </Sheet>

    <main
        class="mx-auto w-full max-w-lg flex-1 px-3 py-3.5 pb-[calc(5rem_+_env(safe-area-inset-bottom))]"
    >
        {@render children?.()}
    </main>

    <nav
        class="fixed inset-x-0 bottom-0 z-30 rounded-t-3xl border-t border-border/60 bg-card pb-[env(safe-area-inset-bottom)] shadow-[0_-4px_16px_rgb(28_25_23/0.08)]"
        aria-label="Navigasi utama"
    >
        <div class="mx-auto grid h-16 w-full max-w-lg grid-cols-4 px-1.5">
            {#each navItems as item (item.href)}
                {@const active = url.isCurrentUrl(item.href, url.currentUrl)}
                <Link
                    href={item.href}
                    class="flex min-h-12 flex-col items-center justify-center gap-0.5 text-[11px] font-medium transition active:scale-95 {active
                        ? 'text-foreground'
                        : 'text-muted-foreground hover:text-foreground'}"
                    aria-current={active ? 'page' : undefined}
                >
                    <span
                        class="flex h-7 w-12 items-center justify-center rounded-full transition-colors {active
                            ? 'bg-primary text-primary-foreground'
                            : 'bg-transparent'}"
                    >
                        <item.icon class="size-[18px]" />
                    </span>
                    <span class={active ? 'font-semibold' : ''}>
                        {item.label}
                    </span>
                </Link>
            {/each}
        </div>
    </nav>

    <StatusNotificationHost />
    <KeyboardShortcuts />
    <Toaster />
</div>
