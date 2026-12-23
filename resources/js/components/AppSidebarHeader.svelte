<script lang="ts">
    import { Link, page, router } from '@inertiajs/svelte';
    import Bell from '@lucide/svelte/icons/bell';
    import CalendarCheck from '@lucide/svelte/icons/calendar-check';
    import CalendarDays from '@lucide/svelte/icons/calendar-days';
    import Camera from '@lucide/svelte/icons/camera';
    import CheckCircle2 from '@lucide/svelte/icons/check-circle-2';
    import ChevronDown from '@lucide/svelte/icons/chevron-down';
    import Clock from '@lucide/svelte/icons/clock';
    import Compass from '@lucide/svelte/icons/compass';
    import CornerDownLeft from '@lucide/svelte/icons/corner-down-left';
    import FileCheck from '@lucide/svelte/icons/file-check';
    import FileText from '@lucide/svelte/icons/file-text';
    import LoaderCircle from '@lucide/svelte/icons/loader-circle';
    import LogOut from '@lucide/svelte/icons/log-out';
    import MapPin from '@lucide/svelte/icons/map-pin';
    import Palette from '@lucide/svelte/icons/palette';
    import Search from '@lucide/svelte/icons/search';
    import ShieldCheck from '@lucide/svelte/icons/shield-check';
    import Tag from '@lucide/svelte/icons/tag';
    import User from '@lucide/svelte/icons/user';
    import Users from '@lucide/svelte/icons/users';
    import X from '@lucide/svelte/icons/x';
    import Breadcrumbs from '@/components/Breadcrumbs.svelte';
    import {
        Avatar,
        AvatarFallback,
        AvatarImage,
    } from '@/components/ui/avatar';
    import { SidebarTrigger } from '@/components/ui/sidebar';
    import { currentUrlState } from '@/lib/currentUrl.svelte';
    import { getInitials } from '@/lib/initials';
    import {
        formatNotificationTime,
        markAllNotificationsRead,
        markNotificationRead,
        type AppNotification,
    } from '@/lib/notifications';
    import { toUrl } from '@/lib/utils';
    import { edit as editProfile } from '@/routes/profile';
    import type { BreadcrumbItem } from '@/types';

    let {
        breadcrumbs = [],
    }: {
        breadcrumbs?: BreadcrumbItem[];
    } = $props();

    const url = currentUrlState();
    const profileHref = toUrl(editProfile());
    const authUser = $derived(page.props.auth?.user);
    const profilePhotoUrl = $derived(
        (page.props.profilePhotoUrl as string | null | undefined) ??
            authUser?.avatar ??
            null,
    );
    const userName = $derived(authUser?.name ?? 'HR Admin');
    const userInitials = $derived(getInitials(userName));
    const onProfilePage = $derived(url.currentUrl.startsWith('/settings/'));
    const notifications = $derived(
        (page.props.notifications as AppNotification[] | undefined) ?? [],
    );
    const unreadNotifications = $derived(
        (page.props.unreadNotifications as number | undefined) ?? 0,
    );

    let notifOpen = $state(false);
    let notifContainerEl = $state<HTMLDivElement | null>(null);
    let notifBusy = $state(false);
    let notifError = $state<string | null>(null);
    let profileMenuOpen = $state(false);
    let profileMenuContainerEl = $state<HTMLDivElement | null>(null);
    let consentModalOpen = $state(false);

    const consentAcceptedAt = $derived(
        (authUser as { consent_accepted_at?: string | null } | null | undefined)
            ?.consent_accepted_at ?? null,
    );

    const formattedConsentDate = $derived.by(() => {
        if (!consentAcceptedAt) {
            return null;
        }
        const parsed = new Date(consentAcceptedAt);
        if (Number.isNaN(parsed.getTime())) {
            return null;
        }
        return new Intl.DateTimeFormat('id-ID', {
            dateStyle: 'long',
            timeStyle: 'short',
        }).format(parsed);
    });

    function openConsentModal(): void {
        profileMenuOpen = false;
        consentModalOpen = true;
    }

    function toggleNotifications(): void {
        profileMenuOpen = false;
        notifOpen = !notifOpen;
        if (notifOpen) {
            notifError = null;
        }
    }

    function toggleProfileMenu(): void {
        notifOpen = false;
        profileMenuOpen = !profileMenuOpen;
    }

    function handleLogout(): void {
        profileMenuOpen = false;
        router.post('/logout');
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
                notifOpen = false;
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
                notifOpen = false;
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

    type BadgeTone = 'neutral' | 'primary' | 'success' | 'warning' | 'danger';

    type ResultBadge = {
        label: string;
        tone?: BadgeTone;
        mono?: boolean;
    };

    type SearchGroupKey =
        | 'menus'
        | 'users'
        | 'locations'
        | 'shifts'
        | 'holidays'
        | 'categories'
        | 'leaves';

    type SearchResultItem = {
        id: string;
        group: SearchGroupKey;
        title: string;
        subtitle?: string;
        badges: ResultBadge[];
        href: string;
    };

    type StaticMenuItem = {
        id: string;
        title: string;
        section: 'Monitoring' | 'Master Data' | 'Pribadi & Audit';
        href: string;
        keywords: string;
    };

    type RawSearchItem = {
        id?: number | string;
        href?: string;
        title?: string;
        label?: string;
        name?: string;
        description?: string;
        subtitle?: string;
        badge?: string;
        nik?: string;
        user_nik?: string;
        user_name?: string;
        employee_name?: string;
        email?: string;
        role?: string;
        organization?: string | null;
        job_position?: string | null;
        code?: string | null;
        type?: string;
        leave_type?: string;
        holiday_type?: string;
        kind?: string;
        address?: string | null;
        start_time?: string | null;
        end_time?: string | null;
        holiday_date?: string;
        date?: string;
        start_date?: string;
        end_date?: string;
        date_range?: string;
        location_name?: string | null;
        status?: string;
        is_active?: boolean;
        exempt_short_duration?: boolean;
    };

    type SearchApiResponse = {
        query?: string;
        results?: {
            users?: RawSearchItem[];
            locations?: RawSearchItem[];
            shifts?: RawSearchItem[];
            holidays?: RawSearchItem[];
            categories?: RawSearchItem[];
            leaves?: RawSearchItem[];
        };
    };

    const STATIC_HR_MENUS: readonly StaticMenuItem[] = [
        // Monitoring
        {
            id: 'menu-dashboard',
            title: 'Dashboard Rekap',
            section: 'Monitoring',
            href: '/admin/dashboard',
            keywords: 'dashboard rekap kehadiran monitoring laporan export ekspor',
        },
        {
            id: 'menu-leaves',
            title: 'Persetujuan Cuti & Izin',
            section: 'Monitoring',
            href: '/admin/leaves',
            keywords: 'persetujuan cuti izin leave approval pengajuan sakit',
        },
        // Master Data
        {
            id: 'menu-master-users',
            title: 'Profil Karyawan',
            section: 'Master Data',
            href: '/admin/employees',
            keywords: 'profil data karyawan user pegawai nik akun saldo cuti staff',
        },
        {
            id: 'menu-master-shifts',
            title: 'Master Shift & Pola',
            section: 'Master Data',
            href: '/admin/master-data?tab=shifts',
            keywords: 'master shift pola jadwal jam kerja pattern',
        },
        {
            id: 'menu-master-offices',
            title: 'Lokasi Kantor',
            section: 'Master Data',
            href: '/admin/master-data?tab=offices',
            keywords: 'lokasi kantor office geofence gps cabang',
        },
        {
            id: 'menu-master-outlets',
            title: 'Daftar Toko',
            section: 'Master Data',
            href: '/admin/master-data?tab=outlets',
            keywords: 'daftar toko outlet toko baru sales kunjungan verifikasi',
        },
        {
            id: 'menu-master-categories',
            title: 'Kategori Aktivitas',
            section: 'Master Data',
            href: '/admin/master-data?tab=categories',
            keywords: 'kategori aktivitas sales kunjungan',
        },
        {
            id: 'menu-master-holidays',
            title: 'Hari Libur & Cuti Bersama',
            section: 'Master Data',
            href: '/admin/master-data?tab=holidays',
            keywords: 'hari libur holiday cuti bersama tanggal merah nasional',
        },
        {
            id: 'menu-export-mapping',
            title: 'Mapping Kode Ekspor',
            section: 'Master Data',
            href: '/admin/export-mapping',
            keywords: 'mapping kode ekspor export payroll',
        },
        // Pribadi & Audit
        {
            id: 'menu-absen-saya',
            title: 'Absen Saya',
            section: 'Pribadi & Audit',
            href: '/admin/absen-saya',
            keywords: 'absen saya clock in clock out kehadiran pribadi',
        },
        {
            id: 'menu-riwayat-absensi',
            title: 'Riwayat Absensi',
            section: 'Pribadi & Audit',
            href: '/attendance/history',
            keywords: 'riwayat absensi history log kehadiran catatan',
        },
        {
            id: 'menu-pengajuan-saya',
            title: 'Pengajuan Saya',
            section: 'Pribadi & Audit',
            href: '/admin/pengajuan-saya',
            keywords: 'pengajuan saya cuti izin pribadi',
        },
        {
            id: 'menu-audit-logs',
            title: 'Riwayat Audit',
            section: 'Pribadi & Audit',
            href: '/admin/audit-logs',
            keywords: 'riwayat audit log aktivitas sistem jejak',
        },
        {
            id: 'menu-profil-saya',
            title: 'Profil Saya',
            section: 'Pribadi & Audit',
            href: profileHref,
            keywords: 'profil saya profile pengaturan akun nama email',
        },
        {
            id: 'menu-keamanan-akun',
            title: 'Keamanan Akun',
            section: 'Pribadi & Audit',
            href: '/settings/security',
            keywords: 'keamanan akun security password kata sandi sandi',
        },
    ];

    const GROUP_META: Record<SearchGroupKey, { label: string; icon: typeof Compass }> = {
        menus: { label: 'Menu HR', icon: Compass },
        users: { label: 'Karyawan', icon: Users },
        locations: { label: 'Kantor & toko', icon: MapPin },
        shifts: { label: 'Shift & pola', icon: Clock },
        holidays: { label: 'Hari libur', icon: CalendarDays },
        categories: { label: 'Kategori aktivitas', icon: Tag },
        leaves: { label: 'Pengajuan cuti/izin', icon: CalendarCheck },
    };

    const GROUP_ORDER: readonly SearchGroupKey[] = [
        'menus',
        'users',
        'locations',
        'shifts',
        'holidays',
        'categories',
        'leaves',
    ];

    const LISTBOX_ID = 'hr-global-search-listbox';

    let searchQuery = $state('');
    let isOpen = $state(false);
    let isLoading = $state(false);
    let activeIndex = $state(0);
    let liveResults = $state<Record<Exclude<SearchGroupKey, 'menus'>, SearchResultItem[]>>({
        users: [],
        locations: [],
        shifts: [],
        holidays: [],
        categories: [],
        leaves: [],
    });

    let containerEl = $state<HTMLDivElement | null>(null);
    let inputEl = $state<HTMLInputElement | null>(null);
    let listboxEl = $state<HTMLDivElement | null>(null);

    function formatRoleBadge(role: string): ResultBadge {
        switch (role.toUpperCase()) {
            case 'HR_ADMIN':
                return { label: 'HR Admin', tone: 'primary' };
            case 'EMPLOYEE':
                return { label: 'Karyawan', tone: 'primary' };
            default:
                return { label: role, tone: 'neutral' };
        }
    }

    function formatStatusBadge(status: string): ResultBadge {
        switch (status.toUpperCase()) {
            case 'ACTIVE':
            case 'APPROVED':
                return {
                    label: status.toUpperCase() === 'APPROVED' ? 'Disetujui' : 'Aktif',
                    tone: 'success',
                };
            case 'PENDING':
            case 'PENDING_VERIFICATION':
                return {
                    label:
                        status.toUpperCase() === 'PENDING_VERIFICATION'
                            ? 'Menunggu Verifikasi'
                            : 'Menunggu',
                    tone: 'warning',
                };
            case 'REJECTED':
            case 'CANCELLED':
            case 'INACTIVE':
                return {
                    label:
                        status.toUpperCase() === 'REJECTED'
                            ? 'Ditolak'
                            : status.toUpperCase() === 'CANCELLED'
                              ? 'Dibatalkan'
                              : 'Nonaktif',
                    tone: 'danger',
                };
            default:
                return { label: status, tone: 'neutral' };
        }
    }

    function formatActiveBadge(isActive: boolean): ResultBadge {
        return isActive
            ? { label: 'Aktif', tone: 'success' }
            : { label: 'Nonaktif', tone: 'danger' };
    }

    function normalizeUsers(items: RawSearchItem[] | undefined): SearchResultItem[] {
        return (items ?? [])
            .filter((item): item is RawSearchItem & { href: string } => Boolean(item.href))
            .map((item, idx) => {
                const badges: ResultBadge[] = [];
                if (item.nik) {
                    badges.push({ label: item.nik, tone: 'neutral', mono: true });
                }
                if (item.role) {
                    badges.push(formatRoleBadge(item.role));
                }
                if (item.status) {
                    badges.push(formatStatusBadge(item.status));
                } else if (typeof item.is_active === 'boolean') {
                    badges.push(formatActiveBadge(item.is_active));
                } else if (item.badge) {
                    badges.push({ label: item.badge, tone: 'neutral' });
                }

                const subtitleParts = [item.subtitle, item.organization, item.job_position, item.email]
                    .filter((part): part is string => Boolean(part && part.trim() !== ''))
                    .filter((part, i, arr) => arr.indexOf(part) === i);

                return {
                    id: `user-${item.id ?? idx}`,
                    group: 'users',
                    title: item.name ?? item.title ?? item.label ?? 'Karyawan',
                    subtitle: subtitleParts.slice(0, 2).join(' · ') || undefined,
                    badges,
                    href: item.href,
                };
            });
    }

    function normalizeLocations(items: RawSearchItem[] | undefined): SearchResultItem[] {
        return (items ?? [])
            .filter((item): item is RawSearchItem & { href: string } => Boolean(item.href))
            .map((item, idx) => {
                const badges: ResultBadge[] = [];
                if (item.code) {
                    badges.push({ label: item.code, tone: 'neutral', mono: true });
                }
                if (item.type) {
                    const upper = item.type.toUpperCase();
                    badges.push({
                        label: upper === 'OFFICE' ? 'Kantor' : upper === 'OUTLET' ? 'Toko' : item.type,
                        tone: upper === 'OFFICE' ? 'primary' : 'neutral',
                    });
                }
                if (item.status) {
                    badges.push(formatStatusBadge(item.status));
                } else if (item.badge) {
                    badges.push({ label: item.badge, tone: 'neutral' });
                }

                return {
                    id: `location-${item.id ?? idx}`,
                    group: 'locations',
                    title: item.name ?? item.title ?? item.label ?? 'Lokasi',
                    subtitle: item.subtitle ?? item.address ?? undefined,
                    badges,
                    href: item.href,
                };
            });
    }

    function normalizeShifts(items: RawSearchItem[] | undefined): SearchResultItem[] {
        return (items ?? [])
            .filter((item): item is RawSearchItem & { href: string } => Boolean(item.href))
            .map((item, idx) => {
                const badges: ResultBadge[] = [];
                if (item.code) {
                    badges.push({ label: item.code, tone: 'neutral', mono: true });
                }
                const kind = item.kind ?? item.type;
                if (kind) {
                    badges.push({
                        label: kind.toLowerCase() === 'pattern' ? 'Pola' : kind,
                        tone: 'primary',
                    });
                }
                if (item.status) {
                    badges.push(formatStatusBadge(item.status));
                } else if (typeof item.is_active === 'boolean') {
                    badges.push(formatActiveBadge(item.is_active));
                } else if (item.badge) {
                    badges.push({ label: item.badge, tone: 'neutral' });
                }

                const timeRange =
                    item.start_time && item.end_time
                        ? `${item.start_time.slice(0, 5)}–${item.end_time.slice(0, 5)}`
                        : undefined;

                return {
                    id: `shift-${item.id ?? idx}`,
                    group: 'shifts',
                    title: item.name ?? item.title ?? item.label ?? 'Shift',
                    subtitle: item.subtitle ?? timeRange,
                    badges,
                    href: item.href,
                };
            });
    }

    function normalizeHolidays(items: RawSearchItem[] | undefined): SearchResultItem[] {
        return (items ?? [])
            .filter((item): item is RawSearchItem & { href: string } => Boolean(item.href))
            .map((item, idx) => {
                const badges: ResultBadge[] = [];
                const dateLabel = item.holiday_date ?? item.date;
                if (dateLabel) {
                    badges.push({ label: dateLabel, tone: 'neutral', mono: true });
                }
                const hType = item.holiday_type ?? item.type;
                if (hType) {
                    const upper = hType.toUpperCase();
                    badges.push({
                        label:
                            upper === 'NATIONAL'
                                ? 'Nasional'
                                : upper === 'COLLECTIVE_LEAVE'
                                  ? 'Cuti Bersama'
                                  : upper === 'LOCAL'
                                    ? 'Lokal'
                                    : hType,
                        tone: upper === 'COLLECTIVE_LEAVE' ? 'warning' : 'primary',
                    });
                } else if (item.badge) {
                    badges.push({ label: item.badge, tone: 'neutral' });
                }

                return {
                    id: `holiday-${item.id ?? idx}`,
                    group: 'holidays',
                    title: item.description ?? item.name ?? item.title ?? item.label ?? 'Hari Libur',
                    subtitle: item.subtitle ?? item.location_name ?? undefined,
                    badges,
                    href: item.href,
                };
            });
    }

    function normalizeCategories(items: RawSearchItem[] | undefined): SearchResultItem[] {
        return (items ?? [])
            .filter((item): item is RawSearchItem & { href: string } => Boolean(item.href))
            .map((item, idx) => {
                const badges: ResultBadge[] = [];
                if (item.exempt_short_duration) {
                    badges.push({ label: 'Bebas Durasi Singkat', tone: 'primary' });
                }
                if (item.status) {
                    badges.push(formatStatusBadge(item.status));
                } else if (typeof item.is_active === 'boolean') {
                    badges.push(formatActiveBadge(item.is_active));
                } else if (item.badge) {
                    badges.push({ label: item.badge, tone: 'neutral' });
                }

                return {
                    id: `category-${item.id ?? idx}`,
                    group: 'categories',
                    title: item.name ?? item.title ?? item.label ?? 'Kategori',
                    subtitle: item.subtitle ?? undefined,
                    badges,
                    href: item.href,
                };
            });
    }

    function normalizeLeaves(items: RawSearchItem[] | undefined): SearchResultItem[] {
        return (items ?? [])
            .filter((item): item is RawSearchItem & { href: string } => Boolean(item.href))
            .map((item, idx) => {
                const badges: ResultBadge[] = [];
                const nik = item.user_nik ?? item.nik;
                if (nik) {
                    badges.push({ label: nik, tone: 'neutral', mono: true });
                }
                const lType = item.leave_type ?? item.type;
                if (lType) {
                    badges.push({ label: lType, tone: 'primary' });
                }
                if (item.status) {
                    badges.push(formatStatusBadge(item.status));
                } else if (item.badge) {
                    badges.push({ label: item.badge, tone: 'neutral' });
                }

                const dateRange =
                    item.date_range ??
                    (item.start_date && item.end_date
                        ? item.start_date === item.end_date
                            ? item.start_date
                            : `${item.start_date} s/d ${item.end_date}`
                        : item.start_date);

                return {
                    id: `leave-${item.id ?? idx}`,
                    group: 'leaves',
                    title:
                        item.title ??
                        item.user_name ??
                        item.employee_name ??
                        item.name ??
                        item.label ??
                        'Pengajuan Cuti/Izin',
                    subtitle: item.subtitle ?? dateRange ?? undefined,
                    badges,
                    href: item.href,
                };
            });
    }

    const trimmedQuery = $derived(searchQuery.trim());

    const filteredMenus = $derived.by<SearchResultItem[]>(() => {
        const q = trimmedQuery.toLowerCase();
        const matched = q
            ? STATIC_HR_MENUS.filter(
                  (menu) =>
                      menu.title.toLowerCase().includes(q) ||
                      menu.section.toLowerCase().includes(q) ||
                      menu.keywords.includes(q) ||
                      menu.href.toLowerCase().includes(q),
              )
            : STATIC_HR_MENUS;

        return matched.map((menu) => ({
            id: menu.id,
            group: 'menus',
            title: menu.title,
            subtitle: menu.section,
            badges: [],
            href: menu.href,
        }));
    });

    const groupedResults = $derived.by(() => {
        const byGroup: Record<SearchGroupKey, SearchResultItem[]> = {
            menus: filteredMenus,
            users: liveResults.users,
            locations: liveResults.locations,
            shifts: liveResults.shifts,
            holidays: liveResults.holidays,
            categories: liveResults.categories,
            leaves: liveResults.leaves,
        };

        let runningIndex = 0;
        return GROUP_ORDER.map((key) => {
            const items = byGroup[key].map((item) => ({
                item,
                flatIndex: runningIndex++,
            }));
            return {
                key,
                label: GROUP_META[key].label,
                icon: GROUP_META[key].icon,
                items,
            };
        }).filter((group) => group.items.length > 0);
    });

    const flatItems = $derived(
        groupedResults.flatMap((group) => group.items.map((entry) => entry.item)),
    );

    const activeOptionId = $derived(
        isOpen && flatItems[activeIndex] ? `hr-search-opt-${flatItems[activeIndex].id}` : undefined,
    );

    // Reset active highlight when result set changes
    $effect(() => {
        const count = flatItems.length;
        if (count === 0) {
            activeIndex = -1;
        } else if (activeIndex < 0 || activeIndex >= count) {
            activeIndex = 0;
        }
    });

    // Keep keyboard-selected item scrolled into view
    $effect(() => {
        if (!isOpen || activeIndex < 0 || !listboxEl) {
            return;
        }
        const activeEl = listboxEl.querySelector<HTMLElement>(`[data-flat-index="${activeIndex}"]`);
        activeEl?.scrollIntoView({ block: 'nearest' });
    });

    // Debounced (~200ms) live search to GET /admin/search?q=<encoded>
    $effect(() => {
        const q = trimmedQuery;
        if (q.length < 2) {
            liveResults = {
                users: [],
                locations: [],
                shifts: [],
                holidays: [],
                categories: [],
                leaves: [],
            };
            isLoading = false;
            return;
        }

        const controller = new AbortController();
        isLoading = true;

        const timer = setTimeout(async () => {
            try {
                const response = await fetch(`/admin/search?q=${encodeURIComponent(q)}`, {
                    method: 'GET',
                    headers: {
                        Accept: 'application/json',
                    },
                    credentials: 'same-origin',
                    signal: controller.signal,
                });

                if (!response.ok) {
                    if (!controller.signal.aborted) {
                        liveResults = {
                            users: [],
                            locations: [],
                            shifts: [],
                            holidays: [],
                            categories: [],
                            leaves: [],
                        };
                    }
                    return;
                }

                const data = (await response.json()) as SearchApiResponse;
                if (controller.signal.aborted) {
                    return;
                }

                liveResults = {
                    users: normalizeUsers(data.results?.users),
                    locations: normalizeLocations(data.results?.locations),
                    shifts: normalizeShifts(data.results?.shifts),
                    holidays: normalizeHolidays(data.results?.holidays),
                    categories: normalizeCategories(data.results?.categories),
                    leaves: normalizeLeaves(data.results?.leaves),
                };
                activeIndex = 0;
            } catch (error) {
                if (error instanceof DOMException && error.name === 'AbortError') {
                    return;
                }
                liveResults = {
                    users: [],
                    locations: [],
                    shifts: [],
                    holidays: [],
                    categories: [],
                    leaves: [],
                };
            } finally {
                if (!controller.signal.aborted) {
                    isLoading = false;
                }
            }
        }, 200);

        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    });

    function navigateTo(href: string): void {
        isOpen = false;
        searchQuery = '';
        inputEl?.blur();
        router.visit(href);
    }

    function handleInputKeydown(event: KeyboardEvent): void {
        if (event.key === 'Escape') {
            event.preventDefault();
            isOpen = false;
            inputEl?.blur();
            return;
        }

        if (event.key === 'ArrowDown') {
            event.preventDefault();
            if (!isOpen) {
                isOpen = true;
                activeIndex = flatItems.length > 0 ? 0 : -1;
                return;
            }
            if (flatItems.length > 0) {
                activeIndex = (activeIndex + 1) % flatItems.length;
            }
            return;
        }

        if (event.key === 'ArrowUp') {
            event.preventDefault();
            if (!isOpen) {
                isOpen = true;
                activeIndex = flatItems.length > 0 ? flatItems.length - 1 : -1;
                return;
            }
            if (flatItems.length > 0) {
                activeIndex = (activeIndex - 1 + flatItems.length) % flatItems.length;
            }
            return;
        }

        if (event.key === 'Enter' && isOpen && activeIndex >= 0 && flatItems[activeIndex]) {
            event.preventDefault();
            navigateTo(flatItems[activeIndex].href);
        }
    }

    function handleWindowKeydown(event: KeyboardEvent): void {
        if (event.key === 'Escape') {
            if (notifOpen) {
                notifOpen = false;
            }
            if (profileMenuOpen) {
                profileMenuOpen = false;
            }
            if (consentModalOpen) {
                consentModalOpen = false;
            }
        }
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
            event.preventDefault();
            notifOpen = false;
            profileMenuOpen = false;
            consentModalOpen = false;
            inputEl?.focus();
            inputEl?.select();
            isOpen = true;
        }
    }

    function handleWindowClick(event: MouseEvent): void {
        if (
            notifOpen &&
            notifContainerEl &&
            event.target instanceof Node &&
            !notifContainerEl.contains(event.target)
        ) {
            notifOpen = false;
        }
        if (
            profileMenuOpen &&
            profileMenuContainerEl &&
            event.target instanceof Node &&
            !profileMenuContainerEl.contains(event.target)
        ) {
            profileMenuOpen = false;
        }
        if (!isOpen || !containerEl) {
            return;
        }
        if (event.target instanceof Node && !containerEl.contains(event.target)) {
            isOpen = false;
        }
    }

    function badgeClasses(badge: ResultBadge, active: boolean): string {
        if (badge.mono) {
            return active
                ? 'shrink-0 text-xs font-normal tabular-nums text-primary-foreground/80'
                : 'shrink-0 text-xs font-normal tabular-nums text-muted-foreground';
        }

        const base =
            'inline-flex shrink-0 items-center rounded-full border px-2 py-0.5 text-[11px] font-medium leading-none';

        if (active) {
            return `${base} border-primary-foreground/25 bg-primary-foreground/15 text-primary-foreground`;
        }

        const toneMap: Record<BadgeTone, string> = {
            neutral: 'border-border bg-muted text-muted-foreground',
            primary: 'border-primary/25 bg-muted text-primary dark:border-[#e8b882]/30 dark:text-[#e8b882]',
            success: 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300',
            warning: 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300',
            danger: 'border-red-200 bg-red-50 text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300',
        };
        return `${base} ${toneMap[badge.tone ?? 'neutral']}`;
    }
</script>

<svelte:window onkeydown={handleWindowKeydown} onclick={handleWindowClick} />

<header
    class="flex h-16 shrink-0 items-center justify-between gap-2 border-b border-border/70 bg-background px-4 transition-[width,height] ease-linear group-has-data-[collapsible=icon]/sidebar-wrapper:h-12 sm:gap-3 md:px-6"
>
    <div class="flex min-w-0 items-center gap-2">
        <SidebarTrigger class="-ml-1 shrink-0" />
        {#if breadcrumbs && breadcrumbs.length > 0}
            <div class="min-w-0 truncate">
                <Breadcrumbs {breadcrumbs} />
            </div>
        {/if}
    </div>

    <div class="ml-auto flex min-w-0 flex-1 items-center justify-end gap-2 sm:gap-3">
        <div bind:this={containerEl} class="relative w-full max-w-md min-w-0">
        <div
            class="flex h-9 items-center gap-2 rounded-full border border-border bg-card px-3.5 transition-colors focus-within:border-primary/50 focus-within:ring-2 focus-within:ring-primary/15"
        >
            {#if isLoading}
                <LoaderCircle class="size-4 shrink-0 animate-spin text-primary dark:text-[#e8b882]" strokeWidth={1.5} />
            {:else}
                <Search class="size-4 shrink-0 text-muted-foreground" strokeWidth={1.5} />
            {/if}

            <input
                bind:this={inputEl}
                bind:value={searchQuery}
                type="text"
                role="combobox"
                aria-expanded={isOpen}
                aria-controls={LISTBOX_ID}
                aria-activedescendant={activeOptionId}
                aria-autocomplete="list"
                aria-label="Pencarian global HR"
                autocomplete="off"
                placeholder="Cari menu, karyawan, toko, shift, libur…"
                onfocus={() => {
                    notifOpen = false;
                    isOpen = true;
                }}
                oninput={() => {
                    isOpen = true;
                    activeIndex = 0;
                }}
                onkeydown={handleInputKeydown}
                class="h-full w-full min-w-0 bg-transparent text-xs text-foreground placeholder:text-muted-foreground focus:outline-none sm:text-sm"
            />

            {#if searchQuery.length > 0}
                <button
                    type="button"
                    aria-label="Hapus pencarian"
                    onclick={() => {
                        searchQuery = '';
                        activeIndex = 0;
                        inputEl?.focus();
                    }}
                    class="inline-flex size-5 shrink-0 cursor-pointer items-center justify-center rounded-full text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                >
                    <X class="size-3.5" strokeWidth={1.5} />
                </button>
            {:else}
                <kbd
                    class="hidden shrink-0 rounded-md border border-border bg-background px-1.5 py-0.5 text-[10px] font-medium text-muted-foreground sm:inline-block"
                >
                    Ctrl K
                </kbd>
            {/if}
        </div>

        {#if isOpen}
            <div
                id={LISTBOX_ID}
                role="listbox"
                aria-label="Hasil pencarian HR"
                class="animate-pop-in absolute top-[calc(100%+0.5rem)] right-0 z-50 w-[min(92vw,32rem)] overflow-hidden rounded-2xl border border-border bg-popover text-popover-foreground shadow-xl shadow-black/10 dark:shadow-black/40"
            >
                <div
                    bind:this={listboxEl}
                    class="max-h-[min(70vh,28rem)] overflow-y-auto overscroll-contain p-2"
                >
                    {#if groupedResults.length > 0}
                        <div class={isLoading ? 'opacity-60 transition-opacity' : 'transition-opacity'}>
                            {#each groupedResults as group, groupIdx (group.key)}
                                {@const GroupIcon = group.icon}
                                <div class={groupIdx > 0 ? 'mt-2 border-t border-border/70 pt-2' : ''}>
                                    <div
                                        class="flex items-center justify-between px-3 py-1 text-[11px] font-medium text-muted-foreground"
                                    >
                                        <span>{group.label}</span>
                                        <span class="tabular-nums text-[11px] text-muted-foreground/80">
                                            {group.items.length}
                                        </span>
                                    </div>

                                    <div class="mt-0.5 space-y-0.5">
                                        {#each group.items as entry (entry.item.id)}
                                            {@const isActive = entry.flatIndex === activeIndex}
                                            <button
                                                id={`hr-search-opt-${entry.item.id}`}
                                                type="button"
                                                role="option"
                                                aria-selected={isActive}
                                                data-flat-index={entry.flatIndex}
                                                onmousedown={(e) => e.preventDefault()}
                                                onmouseenter={() => {
                                                    activeIndex = entry.flatIndex;
                                                }}
                                                onclick={() => navigateTo(entry.item.href)}
                                                class="flex min-h-11 w-full cursor-pointer items-center justify-between gap-3 rounded-xl px-3 py-2 text-left transition-colors {isActive
                                                    ? 'bg-primary text-primary-foreground'
                                                    : 'text-foreground hover:bg-muted/70'}"
                                            >
                                                <div class="flex min-w-0 flex-1 items-center gap-3">
                                                    <span
                                                        class="flex size-8 shrink-0 items-center justify-center rounded-lg transition-colors {isActive
                                                            ? 'bg-primary-foreground/15 text-primary-foreground'
                                                            : 'bg-muted text-muted-foreground'}"
                                                    >
                                                        <GroupIcon class="size-4" strokeWidth={1.5} />
                                                    </span>

                                                    <div class="min-w-0 flex-1">
                                                        <div class="flex flex-wrap items-center gap-1.5">
                                                            <span
                                                                class="truncate text-sm font-medium {isActive
                                                                    ? 'text-primary-foreground'
                                                                    : 'text-foreground'}"
                                                            >
                                                                {entry.item.title}
                                                            </span>
                                                            {#each entry.item.badges as badge, bIdx (`${entry.item.id}-b-${bIdx}`)}
                                                                <span class={badgeClasses(badge, isActive)}>
                                                                    {badge.label}
                                                                </span>
                                                            {/each}
                                                        </div>
                                                        {#if entry.item.subtitle}
                                                            <p
                                                                class="mt-0.5 truncate text-xs {isActive
                                                                    ? 'text-primary-foreground/80'
                                                                    : 'text-muted-foreground'}"
                                                            >
                                                                {entry.item.subtitle}
                                                            </p>
                                                        {/if}
                                                    </div>
                                                </div>

                                                {#if isActive}
                                                    <CornerDownLeft
                                                        class="size-3.5 shrink-0 text-primary-foreground/85"
                                                        strokeWidth={1.5}
                                                    />
                                                {/if}
                                            </button>
                                        {/each}
                                    </div>
                                </div>
                            {/each}
                        </div>

                        {#if isLoading}
                            <div
                                class="mt-2 flex items-center gap-2 border-t border-border/70 px-3 py-2 text-xs text-muted-foreground"
                            >
                                <LoaderCircle class="size-3.5 animate-spin text-primary dark:text-[#e8b882]" strokeWidth={1.5} />
                                <span>Memperbarui hasil pencarian…</span>
                            </div>
                        {/if}
                    {:else if isLoading}
                        <div class="space-y-2 p-2" aria-busy="true" aria-label="Memuat hasil pencarian">
                            {#each [0, 1, 2] as idx (idx)}
                                <div class="flex items-center gap-3 rounded-xl px-2 py-2 animate-pulse">
                                    <div class="size-8 shrink-0 rounded-lg bg-muted"></div>
                                    <div class="flex-1 space-y-1.5">
                                        <div class="h-3 w-40 rounded bg-muted"></div>
                                        <div class="h-2.5 w-24 rounded bg-muted"></div>
                                    </div>
                                </div>
                            {/each}
                        </div>
                    {:else}
                        <div class="px-4 py-8 text-center">
                            <Search
                                class="mx-auto size-5 text-muted-foreground"
                                strokeWidth={1.5}
                            />
                            <p class="mt-2 text-sm font-medium text-foreground">
                                Tidak ada hasil untuk "{trimmedQuery}"
                            </p>
                            <p class="mt-1 text-xs text-muted-foreground">
                                {#if trimmedQuery.length < 2}
                                    Ketik minimal 2 karakter untuk mencari karyawan, toko, shift, hari libur, atau pengajuan.
                                {:else}
                                    Coba cari dengan NIK, nama karyawan, toko, shift, atau menu.
                                {/if}
                            </p>
                        </div>
                    {/if}
                </div>

                <div
                    class="flex items-center justify-between border-t border-border bg-background px-3.5 py-2 text-[11px] text-muted-foreground"
                >
                    <div class="flex items-center gap-3">
                        <span class="inline-flex items-center gap-1">
                            <kbd class="rounded border border-border bg-card px-1 py-0.5 text-[10px]">↑↓</kbd>
                            <span>Navigasi</span>
                        </span>
                        <span class="inline-flex items-center gap-1">
                            <kbd class="rounded border border-border bg-card px-1 py-0.5 text-[10px]">Enter</kbd>
                            <span>Buka</span>
                        </span>
                        <span class="inline-flex items-center gap-1">
                            <kbd class="rounded border border-border bg-card px-1 py-0.5 text-[10px]">Esc</kbd>
                            <span>Tutup</span>
                        </span>
                    </div>
                    {#if trimmedQuery.length === 1}
                        <span class="text-[11px] text-muted-foreground">Ketik min. 2 karakter untuk mencari data</span>
                    {/if}
                </div>
            </div>
        {/if}
        </div>

        <div bind:this={notifContainerEl} class="relative shrink-0">
            <button
                type="button"
                onclick={toggleNotifications}
                aria-label={unreadNotifications > 0
                    ? `Notifikasi (${unreadNotifications} belum dibaca)`
                    : 'Notifikasi'}
                aria-expanded={notifOpen}
                aria-haspopup="dialog"
                title="Notifikasi"
                class="relative inline-flex size-9 items-center justify-center rounded-full border border-border bg-card text-foreground transition-colors hover:border-primary/40 hover:bg-muted/60 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none {notifOpen
                    ? 'border-primary/50 bg-muted/60'
                    : ''}"
            >
                <Bell class="size-4" aria-hidden="true" />
                {#if unreadNotifications > 0}
                    <span
                        aria-hidden="true"
                        class="absolute -top-0.5 -right-0.5 flex min-w-4 items-center justify-center rounded-full bg-destructive px-1 text-[9px] leading-4 font-semibold text-destructive-foreground ring-2 ring-background"
                    >
                        {unreadNotifications > 99 ? '99+' : unreadNotifications}
                    </span>
                {/if}
            </button>

            {#if notifOpen}
                <div
                    role="dialog"
                    aria-label="Daftar Notifikasi"
                    class="absolute right-0 z-50 mt-2 w-80 overflow-hidden rounded-xl border border-border bg-popover text-popover-foreground shadow-lg sm:w-96"
                >
                    <div
                        class="flex items-center justify-between gap-2 border-b border-border px-3.5 py-2.5"
                    >
                        <div class="flex items-center gap-2">
                            <span class="text-sm font-semibold text-foreground">
                                Notifikasi
                            </span>
                            {#if unreadNotifications > 0}
                                <span
                                    class="rounded-full bg-primary/10 px-2 py-0.5 text-[11px] font-medium text-primary dark:bg-[#e8b882]/15 dark:text-[#e8b882]"
                                >
                                    {unreadNotifications} baru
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
                            class="mx-3.5 mt-2.5 rounded-lg border border-destructive/40 bg-destructive/10 px-3 py-2 text-xs text-destructive"
                        >
                            {notifError}
                        </div>
                    {/if}

                    {#if notifications.length === 0}
                        <div class="p-6 text-center">
                            <Bell
                                class="mx-auto size-5 text-muted-foreground"
                            />
                            <p class="mt-2 text-sm font-medium text-foreground">
                                Belum ada notifikasi
                            </p>
                            <p class="mt-0.5 text-xs text-muted-foreground">
                                Pembaruan absensi dan pengajuan akan muncul di
                                sini.
                            </p>
                        </div>
                    {:else}
                        <div class="max-h-96 divide-y divide-border overflow-y-auto">
                            {#each notifications as item (item.id)}
                                {@const timestamp = formatNotificationTime(
                                    item.created_at,
                                )}
                                <button
                                    type="button"
                                    disabled={notifBusy}
                                    onclick={() =>
                                        handleNotificationClick(item)}
                                    class="flex w-full items-start gap-2.5 px-3.5 py-2.5 text-left text-xs transition hover:bg-muted/50 focus-visible:bg-muted/60 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-70 {!item.read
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
                                            <p
                                                class="text-sm font-medium text-foreground"
                                            >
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
                                        <p
                                            class="mt-0.5 line-clamp-2 text-muted-foreground"
                                        >
                                            {item.message}
                                        </p>
                                    </div>
                                </button>
                            {/each}
                        </div>
                    {/if}
                </div>
            {/if}
        </div>

        <div bind:this={profileMenuContainerEl} class="relative shrink-0">
            <button
                type="button"
                aria-label={`Menu profil ${userName}`}
                aria-haspopup="menu"
                aria-expanded={profileMenuOpen}
                title={userName}
                onclick={toggleProfileMenu}
                class="inline-flex h-9 shrink-0 cursor-pointer items-center gap-2 rounded-full border p-1 pr-1.5 text-xs font-medium text-foreground transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none md:pr-2.5 {onProfilePage || profileMenuOpen
                    ? 'border-primary/50 bg-muted/60'
                    : 'border-border bg-card hover:border-primary/40 hover:bg-muted/60'}"
            >
                <span aria-hidden="true" class="inline-flex shrink-0">
                    <Avatar class="size-7 shrink-0 border border-border/60">
                        {#if profilePhotoUrl}
                            <AvatarImage src={profilePhotoUrl} alt="" class="object-cover" />
                        {/if}
                        <AvatarFallback class="bg-primary/15 text-[11px] font-semibold text-primary dark:bg-[#e8b882]/15 dark:text-[#e8b882]">
                            {userInitials}
                        </AvatarFallback>
                    </Avatar>
                </span>
                <span class="hidden max-w-36 truncate md:inline">{userName}</span>
                <ChevronDown
                    aria-hidden="true"
                    class="hidden size-3.5 text-muted-foreground transition-transform md:inline {profileMenuOpen ? 'rotate-180' : ''}"
                    strokeWidth={1.75}
                />
            </button>

            {#if profileMenuOpen}
                <div
                    role="menu"
                    aria-label="Menu akun pengguna"
                    class="absolute right-0 z-50 mt-2 w-56 overflow-hidden rounded-xl border border-border bg-popover p-1.5 text-popover-foreground shadow-lg"
                >
                    <div class="border-b border-border/70 px-2.5 py-2">
                        <p class="truncate text-xs font-semibold text-foreground">
                            {userName}
                        </p>
                        {#if authUser?.email}
                            <p class="truncate text-[11px] text-muted-foreground">
                                {authUser.email}
                            </p>
                        {/if}
                    </div>

                    <div class="mt-1 space-y-0.5">
                        <Link
                            href={profileHref}
                            role="menuitem"
                            onclick={() => (profileMenuOpen = false)}
                            class="flex items-center gap-2.5 rounded-lg px-2.5 py-2 text-xs font-medium text-foreground transition-colors hover:bg-muted"
                        >
                            <User class="size-4 text-muted-foreground" strokeWidth={1.75} />
                            <span>Profil</span>
                        </Link>
                        <Link
                            href="/settings/security"
                            role="menuitem"
                            onclick={() => (profileMenuOpen = false)}
                            class="flex items-center gap-2.5 rounded-lg px-2.5 py-2 text-xs font-medium text-foreground transition-colors hover:bg-muted"
                        >
                            <ShieldCheck class="size-4 text-muted-foreground" strokeWidth={1.75} />
                            <span>Keamanan</span>
                        </Link>
                        <button
                            type="button"
                            role="menuitem"
                            onclick={openConsentModal}
                            class="flex w-full cursor-pointer items-center gap-2.5 rounded-lg px-2.5 py-2 text-left text-xs font-medium text-foreground transition-colors hover:bg-muted"
                        >
                            <FileCheck class="size-4 text-muted-foreground" strokeWidth={1.75} />
                            <span>Perizinan</span>
                        </button>
                        <Link
                            href="/settings/appearance"
                            role="menuitem"
                            onclick={() => (profileMenuOpen = false)}
                            class="flex items-center gap-2.5 rounded-lg px-2.5 py-2 text-xs font-medium text-foreground transition-colors hover:bg-muted"
                        >
                            <Palette class="size-4 text-muted-foreground" strokeWidth={1.75} />
                            <span>Tampilan</span>
                        </Link>
                    </div>

                    <div class="mt-1 border-t border-border/70 pt-1">
                        <button
                            type="button"
                            role="menuitem"
                            onclick={handleLogout}
                            class="flex w-full cursor-pointer items-center gap-2.5 rounded-lg px-2.5 py-2 text-left text-xs font-medium text-destructive transition-colors hover:bg-destructive/10"
                        >
                            <LogOut class="size-4" strokeWidth={1.75} />
                            <span>Keluar</span>
                        </button>
                    </div>
                </div>
            {/if}
        </div>
    </div>
</header>

{#if consentModalOpen}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4 backdrop-blur-[1px]"
        role="dialog"
        aria-modal="true"
        aria-labelledby="consent-modal-title"
        tabindex="-1"
        onclick={(event) => {
            if (event.target === event.currentTarget) {
                consentModalOpen = false;
            }
        }}
        onkeydown={(event) => {
            if (event.key === 'Escape') {
                consentModalOpen = false;
            }
        }}
    >
        <div
            class="w-full max-w-md overflow-hidden rounded-2xl border border-border bg-card text-card-foreground shadow-xl"
        >
            <div class="flex items-start justify-between gap-3 border-b border-border/70 px-5 py-4">
                <div>
                    <h2 id="consent-modal-title" class="text-base font-semibold text-foreground">
                        Perizinan &amp; Data Pribadi
                    </h2>
                    <p class="mt-0.5 text-xs text-muted-foreground">
                        Ringkasan izin data yang digunakan untuk pencatatan kehadiran PT. Nusantara Demo.
                    </p>
                </div>
                <button
                    type="button"
                    onclick={() => (consentModalOpen = false)}
                    aria-label="Tutup pop-up perizinan"
                    class="inline-flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-lg text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                >
                    <X class="size-4" />
                </button>
            </div>

            <div class="space-y-3.5 px-5 py-4">
                <div
                    class="flex items-start gap-2.5 rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-3.5 py-3 text-xs text-emerald-800 dark:text-emerald-300"
                >
                    <CheckCircle2 class="mt-0.5 size-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                    <div>
                        <p class="font-semibold">Persetujuan sudah aktif</p>
                        <p class="mt-0.5 leading-relaxed opacity-90">
                            {#if formattedConsentDate}
                                Anda sudah menyetujui kebijakan akses kamera, lokasi GPS, dan data kehadiran pada
                                <span class="font-medium">{formattedConsentDate}</span>.
                            {:else}
                                Anda sudah menyetujui kebijakan akses kamera, lokasi GPS, dan data kehadiran.
                            {/if}
                        </p>
                    </div>
                </div>

                <div class="divide-y divide-border/70 rounded-xl border border-border bg-muted/20">
                    <div class="flex items-start gap-3 px-3.5 py-3">
                        <span
                            class="mt-0.5 inline-flex size-8 shrink-0 items-center justify-center rounded-lg bg-muted text-muted-foreground"
                        >
                            <MapPin class="size-4" />
                        </span>
                        <div>
                            <p class="text-xs font-semibold text-foreground">Lokasi GPS</p>
                            <p class="mt-0.5 text-xs text-muted-foreground">
                                Dipakai saat absen kantor atau kunjungan toko.
                            </p>
                        </div>
                    </div>
                    <div class="flex items-start gap-3 px-3.5 py-3">
                        <span
                            class="mt-0.5 inline-flex size-8 shrink-0 items-center justify-center rounded-lg bg-muted text-muted-foreground"
                        >
                            <Camera class="size-4" />
                        </span>
                        <div>
                            <p class="text-xs font-semibold text-foreground">Foto kamera langsung</p>
                            <p class="mt-0.5 text-xs text-muted-foreground">
                                Diambil langsung sebagai bukti kehadiran.
                            </p>
                        </div>
                    </div>
                    <div class="flex items-start gap-3 px-3.5 py-3">
                        <span
                            class="mt-0.5 inline-flex size-8 shrink-0 items-center justify-center rounded-lg bg-muted text-muted-foreground"
                        >
                            <FileText class="size-4" />
                        </span>
                        <div>
                            <p class="text-xs font-semibold text-foreground">Surat dokter (SKD)</p>
                            <p class="mt-0.5 text-xs text-muted-foreground">
                                Hanya saat Anda mengajukan izin sakit.
                            </p>
                        </div>
                    </div>
                </div>

                <p class="text-[11px] leading-relaxed text-muted-foreground">
                    Data dikelola sesuai UU PDP dan hanya digunakan untuk keperluan absensi serta administrasi HR PT. Nusantara Demo.
                </p>
            </div>

            <div class="flex justify-end border-t border-border/70 bg-muted/20 px-5 py-3">
                <button
                    type="button"
                    onclick={() => (consentModalOpen = false)}
                    class="inline-flex h-9 cursor-pointer items-center justify-center rounded-lg bg-primary px-4 text-xs font-semibold text-primary-foreground transition-colors hover:bg-primary/90"
                >
                    Tutup
                </button>
            </div>
        </div>
    </div>
{/if}
