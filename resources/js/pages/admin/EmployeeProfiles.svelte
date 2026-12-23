<script module lang="ts">
    export const layout = {
        breadcrumbs: [
            {
                title: 'Profil Karyawan',
                href: '/admin/employees',
            },
        ],
    };
</script>

<script lang="ts">
    import { page, router } from '@inertiajs/svelte';
    import { onDestroy, untrack } from 'svelte';
    import AlertTriangle from '@lucide/svelte/icons/alert-triangle';
    import CalendarCheck from '@lucide/svelte/icons/calendar-check';
    import CalendarDays from '@lucide/svelte/icons/calendar-days';
    import Check from '@lucide/svelte/icons/check';
    import Copy from '@lucide/svelte/icons/copy';
    import Download from '@lucide/svelte/icons/download';
    import Eye from '@lucide/svelte/icons/eye';
    import KeyRound from '@lucide/svelte/icons/key-round';
    import Lock from '@lucide/svelte/icons/lock';
    import Pencil from '@lucide/svelte/icons/pencil';
    import Plus from '@lucide/svelte/icons/plus';
    import Power from '@lucide/svelte/icons/power';
    import RotateCcw from '@lucide/svelte/icons/rotate-ccw';
    import Search from '@lucide/svelte/icons/search';
    import Trash2 from '@lucide/svelte/icons/trash-2';
    import Unlock from '@lucide/svelte/icons/unlock';
    import Upload from '@lucide/svelte/icons/upload';
    import X from '@lucide/svelte/icons/x';
    import AppHead from '@/components/AppHead.svelte';
    import EmployeeEditModal from '@/components/admin/EmployeeEditModal.svelte';
    import EmployeeWizardModal from '@/components/admin/EmployeeWizardModal.svelte';
    import InfoTooltip from '@/components/InfoTooltip.svelte';
    import PasswordInput from '@/components/PasswordInput.svelte';
    import RowActionMenu, { type RowActionItem } from '@/components/admin/RowActionMenu.svelte';
    import FileDropzone from '@/components/ui/FileDropzone.svelte';
    import {
        contractAlertMeta,
        employmentStatusLabel,
        fetchEmployeeDetail,
        formatIdDate,
        maritalStatusLabel,
        religionLabel,
        roleDisplayLabel,
        type ContractAlertStatus,
        type EmployeeDivisionRef,
        type EmployeeLocationRef,
        type EmployeeOptions,
        type EmployeePatternRef,
        type EmployeeProfileDetail,
        type EmployeeRole,
    } from '@/components/admin/employeeProfileHelpers';
    import {
        Avatar,
        AvatarFallback,
        AvatarImage,
    } from '@/components/ui/avatar';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import { readXsrfToken } from '@/lib/gpsClient';
    import { getInitials } from '@/lib/initials';
    import { todayIsoDate } from '@/lib/timezone';
    import type {
        EligibleGantiHariOrigin,
        LeaveBalanceItem,
        ShiftItem,
        UpcomingGantiHariItem,
        UserItem,
    } from './master-data/shared';

    type DirectoryUser = {
        id: number;
        nik: string;
        name: string;
        email: string;
        phone: string | null;
        nik_ktp_masked: string | null;
        bank_account_number_masked: string | null;
        bank_name: string | null;
        role: EmployeeRole;
        office_location_id: number;
        office_location_name: string | null;
        default_shift_pattern_id: number | null;
        default_shift_pattern_name: string | null;
        division_id: number | null;
        division_name: string | null;
        employment_status: string | null;
        is_active: boolean;
        is_locked?: boolean;
        join_date: string;
        contract_end_date: string | null;
        contract_alert: ContractAlertStatus;
        leave_balances?: LeaveBalanceItem[];
        reference_photo_signed_url?: string | null;
        reference_photo_url?: string | null;
    };

    type DirectoryFilters = {
        office_location_id?: number | string | null;
        employment_status?: string | null;
        division_id?: number | string | null;
        is_active?: boolean | string | number | null;
        search?: string | null;
    };

    let {
        users,
        offices,
        shiftPatterns,
        divisions = [],
        filters,
        options,
        currentYear: propCurrentYear,
        shifts: propShifts = [],
        eligibleGantiHariOrigins: propEligibleOrigins = [],
        upcomingGantiHari: propUpcomingGantiHari = [],
        pendingHrResets = [],
    }: {
        users: DirectoryUser[];
        offices: EmployeeLocationRef[];
        shiftPatterns: EmployeePatternRef[];
        divisions?: EmployeeDivisionRef[];
        filters: DirectoryFilters;
        options: EmployeeOptions;
        currentYear?: number;
        shifts?: ShiftItem[];
        eligibleGantiHariOrigins?: EligibleGantiHariOrigin[];
        upcomingGantiHari?: UpcomingGantiHariItem[];
        pendingHrResets?: {
            user_id: number;
            nik: string;
            name: string;
            requested_by_name: string | null;
            can_approve: boolean;
        }[];
    } = $props();

    const currentUserId = $derived(page.props.auth.user?.id ?? 0);

    let filterOffice = $state('');
    let filterEmployment = $state('');
    let filterDivision = $state('');
    let filterActive = $state('1');
    let searchQuery = $state('');

    $effect(() => {
        const nextOffice = filters.office_location_id
            ? String(filters.office_location_id)
            : '';
        const nextEmployment = filters.employment_status ?? '';
        const nextDivision = filters.division_id ? String(filters.division_id) : '';
        const nextActive =
            filters.is_active === undefined ||
            filters.is_active === null ||
            filters.is_active === ''
                ? '1'
                : filters.is_active === 'all'
                  ? 'all'
                  : filters.is_active === true ||
                      filters.is_active === 1 ||
                      filters.is_active === '1'
                    ? '1'
                    : '0';
        const nextSearch = filters.search ?? '';

        untrack(() => {
            filterOffice = nextOffice;
            filterEmployment = nextEmployment;
            filterDivision = nextDivision;
            filterActive = nextActive;
            searchQuery = nextSearch;
        });
    });

    let wizardOpen = $state(false);
    let editUserId = $state<number | null>(null);

    let actionBusy = $state(false);
    let actionError = $state<string | null>(null);
    let actionSuccess = $state<string | null>(null);

    let resetConfirmTarget = $state<DirectoryUser | null>(null);
    let resetActorPassword = $state('');
    let approvePasswords = $state<Record<number, string>>({});
    let tempPasswordModal = $state<{ user: DirectoryUser; password: string } | null>(null);
    let tempPasswordCopied = $state(false);
    let toggleActiveTarget = $state<DirectoryUser | null>(null);
    let deleteTarget = $state<DirectoryUser | null>(null);
    let deleteConfirmText = $state('');
    let modalError = $state<string | null>(null);

    const isForceDeleteEmployee = $derived(
        deleteTarget !== null && !deleteTarget.is_active && deleteTarget.role === 'EMPLOYEE',
    );

    // Lazy support state from /admin/master-data when not passed directly as props
    let supportLoaded = $state(false);
    let supportLoading = $state(false);
    let supportCurrentYear = $state<number>(new Date().getFullYear());
    let supportShifts = $state<ShiftItem[]>([]);
    let supportAllUsers = $state<
        Array<{
            id: number;
            nik: string;
            name: string;
            join_date: string;
            leave_balances?: LeaveBalanceItem[];
            reference_photo_signed_url?: string | null;
        }>
    >([]);
    let supportEligibleOrigins = $state<EligibleGantiHariOrigin[]>([]);
    let supportUpcomingGantiHari = $state<UpcomingGantiHariItem[]>([]);

    const resolvedCurrentYear = $derived(propCurrentYear ?? supportCurrentYear);
    const resolvedShifts = $derived(
        (propShifts.length > 0 ? propShifts : supportShifts).filter((s) => s.is_active),
    );
    const resolvedEligibleOrigins = $derived(
        propEligibleOrigins.length > 0 ? propEligibleOrigins : supportEligibleOrigins,
    );
    const resolvedUpcomingGantiHari = $derived(
        propUpcomingGantiHari.length > 0 ? propUpcomingGantiHari : supportUpcomingGantiHari,
    );

    // Leave Balance Adjustment Modal
    let balanceTarget = $state<DirectoryUser | null>(null);
    let balYear = $state(new Date().getFullYear());
    let balAdj = $state<number | string>(0);
    let balReason = $state('');

    // Schedule Override & Ganti Hari Modal
    let overrideTarget = $state<DirectoryUser | null>(null);
    let ovDate = $state('');
    let ovDayOff = $state(false);
    let ovShiftId = $state<number | ''>('');
    let ovReplacementDate = $state('');
    let ovNotes = $state('');

    // Excel Employee Import Modal
    let importExcelOpen = $state(false);
    let importExcelFiles = $state<File[]>([]);
    let importExcelFileError = $state<string | null>(null);
    let importExcelRowErrors = $state<string[]>([]);
    let importDefaultPassword = $state('');

    let detailOpen = $state(false);
    let detailLoading = $state(false);
    let detailError = $state<string | null>(null);
    let detailUser = $state<EmployeeProfileDetail | null>(null);
    let detailSubject = $state('');
    let detailController: AbortController | null = null;

    const summary = $derived({
        total: users.length,
        kontrak: users.filter((u) => u.employment_status === 'KONTRAK').length,
        tetap: users.filter((u) => u.employment_status === 'TETAP').length,
        alerts: users.filter((u) => u.contract_alert !== null).length,
    });

    const activeFilterCount = $derived(
        [
            (filters.search ?? '').trim() !== '',
            filterOffice !== '',
            filterEmployment !== '',
            filterDivision !== '',
            filterActive !== '1',
        ].filter(Boolean).length,
    );

    const badgeBase =
        'inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] font-medium whitespace-nowrap';

    function cryptoRandomInt(max: number): number {
        const limit = Math.floor(0x100000000 / max) * max;
        const buf = new Uint32Array(1);
        do {
            crypto.getRandomValues(buf);
        } while (buf[0] >= limit);
        return buf[0] % max;
    }

    function generateTempPassword(): string {
        const upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        const lower = 'abcdefghjkmnpqrstuvwxyz';
        const digits = '23456789';
        const symbols = '!@#$%';
        const all = upper + lower + digits + symbols;
        const pick = (pool: string) => pool[cryptoRandomInt(pool.length)];
        const chars = [pick(upper), pick(lower), pick(digits), pick(symbols)];
        for (let i = 0; i < 8; i++) {
            chars.push(pick(all));
        }
        for (let i = chars.length - 1; i > 0; i--) {
            const j = cryptoRandomInt(i + 1);
            [chars[i], chars[j]] = [chars[j], chars[i]];
        }
        return chars.join('');
    }

    function leaveBalanceForUser(user: DirectoryUser | null): LeaveBalanceItem | undefined {
        if (!user) return undefined;
        if (user.leave_balances && user.leave_balances.length > 0) {
            return user.leave_balances[0];
        }
        const matched = supportAllUsers.find((u) => u.id === user.id);
        return matched?.leave_balances?.[0];
    }

    function parseAdjustmentInput(raw: number | string | null | undefined): number | null {
        if (raw === null || raw === undefined) return null;
        const str = String(raw).trim();
        if (!/^[+-]?\d+$/.test(str)) return null;
        const n = Number(str);
        return Number.isSafeInteger(n) ? n : null;
    }

    function formatBalanceDays(val: number): string {
        if (Math.abs(val - Math.round(val)) < 1e-6) {
            return String(Math.round(val));
        }
        return val.toFixed(1);
    }

    const balYearError = $derived.by(() => {
        const n = Number(balYear);
        if (n !== resolvedCurrentYear && n !== resolvedCurrentYear + 1) {
            return `Pilih tahun ${resolvedCurrentYear} atau ${resolvedCurrentYear + 1}.`;
        }
        return null;
    });

    const parsedBalAdj = $derived(parseAdjustmentInput(balAdj));

    const balAdjError = $derived.by(() => {
        const rawStr = String(balAdj ?? '').trim();
        if (rawStr !== '' && /[.,]/.test(rawStr)) {
            return 'Gunakan bilangan bulat saja (contoh: 1, 2, atau -1).';
        }
        if (parsedBalAdj === null) {
            return 'Isi angka penyesuaian (gunakan 0 untuk kembali normal).';
        }
        if (parsedBalAdj < -30 || parsedBalAdj > 30) {
            return 'Nilai penyesuaian harus antara -30 s/d 30 hari.';
        }
        return null;
    });

    const currentBalanceRemaining = $derived.by(() => {
        const b = leaveBalanceForUser(balanceTarget);
        if (!b) return null;
        return (
            Number(b.base_quota) -
            Number(b.prorated_deduction) -
            Number(b.collective_leave_deduction) -
            Number(b.used_days) -
            Number(b.pending_days) +
            Number(b.adjustment_days)
        );
    });

    const balancePreview = $derived.by(() => {
        const b = leaveBalanceForUser(balanceTarget);
        if (!b || parsedBalAdj === null) return null;
        return (
            Number(b.base_quota) -
            Number(b.prorated_deduction) -
            Number(b.collective_leave_deduction) -
            Number(b.used_days) -
            Number(b.pending_days) +
            parsedBalAdj
        );
    });

    const balanceDelta = $derived.by(() => {
        if (currentBalanceRemaining === null || balancePreview === null) return null;
        return Number((balancePreview - currentBalanceRemaining).toFixed(1));
    });

    const overrideEligibleOrigins = $derived(
        overrideTarget
            ? resolvedEligibleOrigins.filter((o) => o.user_id === overrideTarget?.id)
            : [],
    );

    const overrideUpcomingGantiHari = $derived(
        overrideTarget
            ? resolvedUpcomingGantiHari.filter((g) => g.user_id === overrideTarget?.id)
            : [],
    );

    async function ensureMasterDataSupport(force = false): Promise<void> {
        if (supportLoaded && !force) return;
        supportLoading = true;
        try {
            const headers: Record<string, string> = {
                Accept: 'application/json',
                'X-Inertia': 'true',
            };
            if (page.version) {
                headers['X-Inertia-Version'] = page.version;
            }
            const res = await fetch('/admin/master-data', {
                method: 'GET',
                credentials: 'same-origin',
                headers,
            });
            if (!res.ok) return;
            const payload = (await res.json()) as {
                props?: {
                    currentYear?: number;
                    shifts?: ShiftItem[];
                    users?: UserItem[];
                    eligibleGantiHariOrigins?: EligibleGantiHariOrigin[];
                    upcomingGantiHari?: UpcomingGantiHariItem[];
                };
            };
            const p = payload.props;
            if (!p) return;
            if (typeof p.currentYear === 'number') {
                supportCurrentYear = p.currentYear;
            }
            if (Array.isArray(p.shifts)) {
                supportShifts = p.shifts;
            }
            if (Array.isArray(p.users)) {
                supportAllUsers = p.users.map((u) => ({
                    id: u.id,
                    nik: u.nik,
                    name: u.name,
                    join_date: u.join_date,
                    leave_balances: u.leave_balances,
                    reference_photo_signed_url: u.reference_photo_signed_url ?? null,
                }));
            }
            if (Array.isArray(p.eligibleGantiHariOrigins)) {
                supportEligibleOrigins = p.eligibleGantiHariOrigins;
            }
            if (Array.isArray(p.upcomingGantiHari)) {
                supportUpcomingGantiHari = p.upcomingGantiHari;
            }
            supportLoaded = true;
        } catch {
            // Silently fall back to current props if offline
        } finally {
            supportLoading = false;
        }
    }

    $effect(() => {
        if (
            !supportLoaded &&
            !supportLoading &&
            users.some(
                (u) =>
                    u.reference_photo_signed_url === undefined &&
                    u.reference_photo_url === undefined,
            )
        ) {
            void ensureMasterDataSupport();
        }
    });

    function photoUrlForUser(user: DirectoryUser): string | null {
        if (user.reference_photo_signed_url) return user.reference_photo_signed_url;
        if (user.reference_photo_url) return user.reference_photo_url;
        return (
            supportAllUsers.find((u) => u.id === user.id)
                ?.reference_photo_signed_url ?? null
        );
    }

    async function handleUnlockUser(u: DirectoryUser): Promise<void> {
        const res = await sendUserAction(`/admin/users/${u.id}/unlock`, 'POST', {});
        if (!res.ok) {
            actionError = res.message ?? 'Gagal membuka kunci akun.';
            return;
        }
        actionSuccess = `Kunci akun ${u.name} (${u.nik}) berhasil dibuka.`;
        router.reload({ only: ['users'] });
    }

    async function openBalanceModal(u: DirectoryUser): Promise<void> {
        modalError = null;
        balanceTarget = u;
        await ensureMasterDataSupport();
        balYear = resolvedCurrentYear;
        balAdj = Number(leaveBalanceForUser(u)?.adjustment_days ?? 0);
        balReason = '';
    }

    async function submitBalanceAdjustment(): Promise<void> {
        const trimmedReason = balReason.trim();
        if (
            !balanceTarget ||
            balYearError !== null ||
            parsedBalAdj === null ||
            balAdjError !== null ||
            trimmedReason.length < 3 ||
            trimmedReason.length > 500
        ) {
            return;
        }
        const target = balanceTarget;
        const res = await sendUserAction(
            `/admin/users/${target.id}/leave-balance`,
            'POST',
            {
                year: Number(balYear),
                adjustment_days: parsedBalAdj,
                reason: trimmedReason,
            },
        );
        if (!res.ok) return;
        balanceTarget = null;
        actionSuccess = `Saldo cuti ${target.name} (${target.nik}) berhasil diperbarui.`;
        await ensureMasterDataSupport(true);
        router.reload({ only: ['users'] });
    }

    function openImportExcelModal(): void {
        modalError = null;
        importExcelFiles = [];
        importExcelFileError = null;
        importExcelRowErrors = [];
        importDefaultPassword = '';
        importExcelOpen = true;
    }

    function closeImportExcelModal(): void {
        if (actionBusy) return;
        importExcelOpen = false;
        modalError = null;
        importExcelFileError = null;
        importExcelRowErrors = [];
        importDefaultPassword = '';
    }

    async function submitEmployeeExcelImport(): Promise<void> {
        const file = importExcelFiles[0];
        if (!file || actionBusy) return;

        actionBusy = true;
        actionError = null;
        actionSuccess = null;
        modalError = null;
        importExcelRowErrors = [];

        const formData = new FormData();
        formData.append('file', file);
        if (importDefaultPassword.trim() !== '') {
            formData.append('default_password', importDefaultPassword);
        }

        try {
            const res = await fetch('/admin/users/import', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: formData,
            });
            const data = (await res.json().catch(() => ({}))) as {
                message?: string;
                imported_count?: number;
                errors?: Record<string, string | string[]> | string[];
            };

            if (!res.ok) {
                const rawList = Array.isArray(data.errors)
                    ? data.errors
                    : data.errors
                      ? Object.values(data.errors).flat()
                      : [];
                const uniqueList = Array.from(
                    new Set(rawList.map((item) => String(item).trim()).filter(Boolean)),
                );
                importExcelRowErrors = uniqueList;
                modalError =
                    uniqueList.length > 0
                        ? null
                        : (data.message ?? 'Gagal mengimpor data karyawan.');
                return;
            }

            importExcelOpen = false;
            importExcelFiles = [];
            importDefaultPassword = '';
            actionSuccess =
                typeof data.imported_count === 'number'
                    ? `${data.imported_count} karyawan berhasil diimpor.`
                    : (data.message ?? 'Karyawan berhasil diimpor.');
            router.reload();
        } catch {
            modalError = 'Koneksi bermasalah. Gagal mengimpor file Excel.';
        } finally {
            actionBusy = false;
        }
    }

    async function openOverrideModal(u: DirectoryUser): Promise<void> {
        modalError = null;
        overrideTarget = u;
        ovDate = todayIsoDate();
        ovDayOff = false;
        ovReplacementDate = '';
        ovNotes = '';
        await ensureMasterDataSupport();
        ovShiftId = resolvedShifts[0]?.id ?? '';
    }

    async function submitScheduleOverride(): Promise<void> {
        if (!overrideTarget) return;
        const target = overrideTarget;
        const res = await sendUserAction(
            `/admin/users/${target.id}/schedule-override`,
            'POST',
            {
                work_date: ovDate,
                is_day_off: ovDayOff,
                shift_id: ovDayOff || ovShiftId === '' ? null : Number(ovShiftId),
                replacement_for_date:
                    ovDayOff && ovReplacementDate !== '' ? ovReplacementDate : null,
                notes: ovNotes.trim() || null,
            },
        );
        if (!res.ok) return;
        overrideTarget = null;
        actionSuccess = `Jadwal ${target.name} (${target.nik}) pada ${ovDate} diperbarui.`;
        await ensureMasterDataSupport(true);
    }

    async function cancelScheduleOverride(workDate: string): Promise<void> {
        if (!overrideTarget) return;
        const target = overrideTarget;
        const res = await sendUserAction(
            `/admin/users/${target.id}/schedule-override/cancel`,
            'POST',
            { work_date: workDate },
        );
        if (!res.ok) return;
        actionSuccess = `Ganti hari ${target.nik} pada ${workDate} dibatalkan.`;
        await ensureMasterDataSupport(true);
    }

    async function extendGantiHariDeadline(workDate: string): Promise<void> {
        if (!overrideTarget || overrideTarget.id === currentUserId) return;
        const target = overrideTarget;
        const res = await sendUserAction(
            `/admin/users/${target.id}/schedule-override/extend-deadline`,
            'POST',
            { work_date: workDate },
        );
        if (!res.ok) return;
        actionSuccess =
            typeof res.data.message === 'string' && res.data.message
                ? res.data.message
                : `Batas jadwal ulang ganti hari ${target.nik} (${workDate}) diperpanjang ke tanggal 25 bulan depan.`;
        await ensureMasterDataSupport(true);
        if (propUpcomingGantiHari.length > 0) {
            router.reload({ only: ['upcomingGantiHari'] });
        }
    }

    function buildUserActions(u: DirectoryUser): RowActionItem[] {
        const isInactive = !u.is_active;
        const inactiveReason = 'Aktifkan akun terlebih dahulu';
        const items: RowActionItem[] = [
            {
                label: 'Lihat Detail',
                icon: Eye,
                disabled: isInactive,
                disabledReason: isInactive ? inactiveReason : undefined,
                onclick: () => void openDetail(u),
            },
            {
                label: 'Edit',
                icon: Pencil,
                disabled: isInactive,
                disabledReason: isInactive ? inactiveReason : undefined,
                onclick: () => {
                    editUserId = u.id;
                },
            },
        ];

        if (u.id !== currentUserId) {
            items.push(
                {
                    label: 'Buka Kunci Akun',
                    icon: u.is_locked ? Lock : Unlock,
                    disabled: actionBusy || isInactive || !u.is_locked,
                    disabledReason: isInactive
                        ? inactiveReason
                        : !u.is_locked
                          ? 'Akun tidak sedang terkunci'
                          : undefined,
                    onclick: () => void handleUnlockUser(u),
                },
                {
                    label: 'Sesuaikan Saldo Cuti',
                    icon: CalendarCheck,
                    disabled: isInactive,
                    disabledReason: isInactive ? inactiveReason : undefined,
                    onclick: () => void openBalanceModal(u),
                },
                {
                    label: 'Atur Jadwal / Ganti Hari',
                    icon: CalendarDays,
                    disabled: isInactive,
                    disabledReason: isInactive ? inactiveReason : undefined,
                    onclick: () => void openOverrideModal(u),
                },
                {
                    label: 'Reset Kata Sandi',
                    icon: KeyRound,
                    disabled: isInactive,
                    disabledReason: isInactive ? inactiveReason : undefined,
                    onclick: () => {
                        modalError = null;
                        resetConfirmTarget = u;
                    },
                },
                {
                    label: u.is_active ? 'Nonaktifkan (Resign)' : 'Aktifkan',
                    icon: Power,
                    variant: u.is_active ? 'warning' : 'success',
                    onclick: () => {
                        modalError = null;
                        toggleActiveTarget = u;
                    },
                },
            );

            if (!u.is_active) {
                items.push({
                    label: 'Hapus Akun',
                    icon: Trash2,
                    variant: 'danger',
                    separatorBefore: true,
                    onclick: () => {
                        modalError = null;
                        deleteConfirmText = '';
                        deleteTarget = u;
                    },
                });
            }
        }

        return items;
    }

    async function sendUserAction(
        url: string,
        method: 'POST' | 'PATCH' | 'DELETE',
        payload: Record<string, unknown>,
    ): Promise<{ ok: boolean; status: number; data: Record<string, unknown>; message?: string }> {
        actionBusy = true;
        modalError = null;
        actionError = null;
        actionSuccess = null;
        try {
            const res = await fetch(url, {
                method,
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify(payload),
            });
            const data = (await res.json().catch(() => ({}))) as {
                message?: string;
                errors?: Record<string, string[]>;
            } & Record<string, unknown>;
            if (!res.ok) {
                const firstErr = data.errors
                    ? Object.values(data.errors).flat()[0]
                    : undefined;
                const msg = firstErr || data.message || 'Permintaan gagal diproses.';
                modalError = msg;
                return { ok: false, status: res.status, data, message: msg };
            }
            return { ok: true, status: res.status, data };
        } catch {
            const msg = 'Koneksi bermasalah. Silakan coba lagi.';
            modalError = msg;
            return { ok: false, status: 0, data: {}, message: msg };
        } finally {
            actionBusy = false;
        }
    }

    async function confirmResetPassword(): Promise<void> {
        if (!resetConfirmTarget) return;
        const target = resetConfirmTarget;
        const tempPassword = generateTempPassword();
        const payload: Record<string, unknown> = {
            new_password: tempPassword,
            actor_password: resetActorPassword,
        };
        const res = await sendUserAction(
            `/admin/users/${target.id}/reset-password`,
            'POST',
            payload,
        );
        if (!res.ok) return;
        const returnedPassword =
            typeof res.data.temporary_password === 'string' && res.data.temporary_password
                ? res.data.temporary_password
                : tempPassword;
        resetConfirmTarget = null;
        resetActorPassword = '';
        tempPasswordCopied = false;
        tempPasswordModal = { user: target, password: returnedPassword };
        actionSuccess =
            res.status === 202
                ? `Permintaan reset kata sandi ${target.name} dikirim. Kata sandi di bawah baru aktif setelah HR Admin lain menyetujui.`
                : `Kata sandi ${target.name} berhasil direset.`;
        if (res.status === 202) router.reload({ only: ['pendingHrResets'] });
    }

    async function approveHrReset(userId: number, name: string): Promise<void> {
        const res = await sendUserAction(
            `/admin/users/${userId}/reset-password/approve`,
            'POST',
            { actor_password: approvePasswords[userId] ?? '' },
        );
        if (!res.ok) {
            actionError = res.message ?? 'Persetujuan gagal diproses.';
            return;
        }
        approvePasswords[userId] = '';
        actionSuccess = `Reset kata sandi ${name} disetujui.`;
        router.reload({ only: ['pendingHrResets'] });
    }

    async function confirmToggleActive(): Promise<void> {
        if (!toggleActiveTarget) return;
        const target = toggleActiveTarget;
        const nextActive = !target.is_active;
        const res = await sendUserAction(`/admin/users/${target.id}`, 'PATCH', {
            is_active: nextActive,
        });
        if (!res.ok) return;
        toggleActiveTarget = null;
        actionSuccess = nextActive
            ? `Akun ${target.name} berhasil diaktifkan kembali.`
            : `Akun ${target.name} dinonaktifkan (Resign).`;
        router.reload({ only: ['users'] });
    }

    async function confirmDeleteUser(): Promise<void> {
        if (!deleteTarget) return;
        const target = deleteTarget;
        const forceEmployeeDelete = !target.is_active && target.role === 'EMPLOYEE';
        if (forceEmployeeDelete && deleteConfirmText !== 'HAPUS') {
            modalError = 'Ketik HAPUS persis seperti contoh untuk melanjutkan.';
            return;
        }
        const payload = forceEmployeeDelete
            ? { force: true, confirmation: 'HAPUS' }
            : {};
        const res = await sendUserAction(`/admin/users/${target.id}`, 'DELETE', payload);
        if (!res.ok) {
            if (!forceEmployeeDelete && res.status === 422) {
                modalError = target.is_active
                    ? 'Akun masih aktif atau memiliki riwayat kerja. Silakan Nonaktifkan (Resign) terlebih dahulu sebelum menghapus permanen.'
                    : res.message || 'Akun tidak dapat dihapus langsung. Silakan Nonaktifkan (Resign) terlebih dahulu.';
            }
            return;
        }
        deleteTarget = null;
        deleteConfirmText = '';
        actionSuccess = forceEmployeeDelete
            ? `Akun dan seluruh riwayat ${target.name} berhasil dihapus permanen.`
            : `Akun ${target.name} berhasil dihapus.`;
        router.reload({ only: ['users'] });
    }

    async function copyTempPassword(): Promise<void> {
        if (!tempPasswordModal) return;
        try {
            await navigator.clipboard.writeText(tempPasswordModal.password);
            tempPasswordCopied = true;
        } catch {
            tempPasswordCopied = false;
        }
    }

    function applyFilters() {
        const params: Record<string, string> = {};
        if (filterOffice) params.office_location_id = filterOffice;
        if (filterEmployment) params.employment_status = filterEmployment;
        if (filterDivision) params.division_id = filterDivision;
        if (filterActive) params.is_active = filterActive;
        if (searchQuery.trim()) params.search = searchQuery.trim();

        router.get('/admin/employees', params, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    }

    function resetFilters() {
        filterOffice = '';
        filterEmployment = '';
        filterDivision = '';
        filterActive = '1';
        searchQuery = '';
        router.get(
            '/admin/employees',
            { is_active: '1' },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
            },
        );
    }

    function closeDetail() {
        detailController?.abort();
        detailController = null;
        detailOpen = false;
        detailLoading = false;
        detailError = null;
        detailUser = null;
    }

    async function openDetail(row: DirectoryUser) {
        detailController?.abort();
        const controller = new AbortController();
        detailController = controller;

        detailSubject = `${row.nik} — ${row.name}`;
        detailUser = null;
        detailError = null;
        detailLoading = true;
        detailOpen = true;

        try {
            const data = await fetchEmployeeDetail(row.id, controller.signal);
            if (controller.signal.aborted) return;
            detailUser = data;
        } catch (err) {
            if ((err as { name?: string })?.name === 'AbortError') return;
            detailError =
                err instanceof Error
                    ? err.message
                    : 'Gagal memuat detail karyawan.';
        } finally {
            if (detailController === controller) {
                detailLoading = false;
            }
        }
    }

    function directoryRowFromDetail(detail: EmployeeProfileDetail): DirectoryUser {
        const existing = users.find((u) => u.id === detail.id);
        if (existing) return existing;
        return {
            id: detail.id,
            nik: detail.nik,
            name: detail.name,
            email: detail.email,
            phone: detail.phone,
            nik_ktp_masked: null,
            bank_account_number_masked: null,
            bank_name: detail.bank_name,
            role: detail.role,
            office_location_id: detail.office_location_id,
            office_location_name: detail.office_location_name,
            default_shift_pattern_id: detail.default_shift_pattern_id,
            default_shift_pattern_name: detail.default_shift_pattern_name,
            division_id: detail.division_id,
            division_name: detail.division_name,
            employment_status: detail.employment_status,
            is_active: detail.is_active,
            join_date: detail.join_date,
            contract_end_date: detail.contract_end_date,
            contract_alert: null,
        };
    }

    onDestroy(() => {
        detailController?.abort();
    });
</script>

<AppHead title="Profil Karyawan" />

<div class="space-y-5 p-6 text-foreground">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-2xl leading-8 font-medium text-foreground">
                Direktori Profil Karyawan
            </h1>
            <p class="mt-0.5 text-xs text-muted-foreground">
                Data karyawan lintas cabang, status kerja kontrak/tetap, dan rekening gaji
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <Button
                size="sm"
                variant="outline"
                class="h-9 cursor-pointer rounded-[10px] px-3 text-xs font-medium"
                onclick={openImportExcelModal}
            >
                <Upload class="mr-1.5 size-4" />
                Impor Excel
            </Button>
            <Button
                size="sm"
                class="h-9 cursor-pointer rounded-[10px] bg-primary px-3.5 text-xs font-medium text-primary-foreground hover:bg-[#4E2E17]"
                onclick={() => {
                    wizardOpen = true;
                }}
            >
                <Plus class="mr-1.5 size-4" />
                Tambah Karyawan
            </Button>
        </div>
    </div>

    <!-- Summary Cards -->
    <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
        <div class="rounded-2xl border border-border bg-card p-4">
            <p class="text-xs text-muted-foreground">Total Ditampilkan</p>
            <p class="mt-1.5 text-2xl font-medium tabular-nums text-foreground">
                {summary.total}
            </p>
        </div>
        <div class="rounded-2xl border border-border bg-card p-4">
            <p class="text-xs text-muted-foreground">Karyawan Tetap</p>
            <p class="mt-1.5 text-2xl font-medium tabular-nums text-emerald-700 dark:text-emerald-400">
                {summary.tetap}
            </p>
        </div>
        <div class="rounded-2xl border border-border bg-card p-4">
            <p class="text-xs text-muted-foreground">Karyawan Kontrak</p>
            <p class="mt-1.5 text-2xl font-medium tabular-nums text-primary dark:text-[#e8b882]">
                {summary.kontrak}
            </p>
        </div>
        <div class="rounded-2xl border border-border bg-card p-4">
            <p class="text-xs text-muted-foreground">Peringatan Kontrak (&le;30 hr)</p>
            <p
                class="mt-1.5 text-2xl font-medium tabular-nums {summary.alerts >
                0
                    ? 'text-amber-700 dark:text-amber-400'
                    : 'text-foreground'}"
            >
                {summary.alerts}
            </p>
        </div>
    </div>

    {#if actionError}
        <div class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300">
            {actionError}
        </div>
    {/if}
    {#each pendingHrResets.filter((r) => r.can_approve) as req (req.user_id)}
        <div class="flex flex-wrap items-center gap-2 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-200">
            <span class="mr-auto">
                Menunggu persetujuan Anda: reset kata sandi <strong>{req.name}</strong> ({req.nik}) diminta oleh {req.requested_by_name ?? 'HR Admin'}.
            </span>
            <Input
                type="password"
                class="h-8 w-48 text-xs"
                placeholder="Password Anda"
                autocomplete="current-password"
                bind:value={approvePasswords[req.user_id]}
            />
            <Button size="sm" disabled={actionBusy} onclick={() => approveHrReset(req.user_id, req.name)}>
                Setujui
            </Button>
        </div>
    {/each}
    {#if actionSuccess}
        <div class="rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300">
            {actionSuccess}
        </div>
    {/if}

    <!-- Filter Toolbar -->
    <form
        class="flex flex-wrap items-center gap-2 rounded-2xl border border-border bg-card p-3"
        onsubmit={(e) => {
            e.preventDefault();
            applyFilters();
        }}
    >
        <div class="relative min-w-52 flex-1">
            <Search class="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground" />
            <Input
                bind:value={searchQuery}
                placeholder="Cari ID, nama, atau email…"
                class="h-8 rounded-lg bg-background pl-8 text-xs text-foreground"
            />
        </div>

        <div class="inline-flex items-center rounded-lg border border-border bg-background p-0.5 text-[11px]">
            {#each [
                { val: '1', label: 'Aktif' },
                { val: '0', label: 'Nonaktif / Arsip' },
                { val: 'all', label: 'Semua' },
            ] as pill (pill.val)}
                <button
                    type="button"
                    onclick={() => {
                        filterActive = pill.val;
                        applyFilters();
                    }}
                    class="cursor-pointer rounded-md px-2.5 py-1 font-medium transition-colors {filterActive === pill.val
                        ? 'bg-primary text-primary-foreground'
                        : 'text-muted-foreground hover:text-foreground'}"
                >
                    {pill.label}
                </button>
            {/each}
        </div>

        <select
            bind:value={filterOffice}
            onchange={applyFilters}
            aria-label="Filter cabang"
            class="h-8 rounded-lg border border-input bg-background px-2.5 text-xs text-foreground"
        >
            <option value="">Semua Cabang</option>
            {#each offices as o (o.id)}
                <option value={String(o.id)}>{o.name}</option>
            {/each}
        </select>

        <select
            bind:value={filterEmployment}
            onchange={applyFilters}
            aria-label="Filter status kerja"
            class="h-8 rounded-lg border border-input bg-background px-2.5 text-xs text-foreground"
        >
            <option value="">Semua Status Kerja</option>
            {#each options.employment_status ?? [] as opt (opt)}
                <option value={opt}>{employmentStatusLabel(opt)}</option>
            {/each}
        </select>

        <select
            bind:value={filterDivision}
            onchange={applyFilters}
            aria-label="Filter divisi"
            class="h-8 rounded-lg border border-input bg-background px-2.5 text-xs text-foreground"
        >
            <option value="">Semua Divisi</option>
            {#each divisions as div (div.id)}
                <option value={String(div.id)}>{div.name}</option>
            {/each}
        </select>

        <div class="ml-auto flex items-center gap-2">
            <Button
                type="button"
                size="sm"
                variant="outline"
                disabled={activeFilterCount === 0 && searchQuery.trim() === ''}
                class="h-8 cursor-pointer rounded-lg px-2.5 text-xs disabled:cursor-not-allowed disabled:opacity-45"
                onclick={resetFilters}
            >
                <RotateCcw class="mr-1 size-3" />
                Reset Filter
            </Button>
            <Button
                type="submit"
                size="sm"
                class="h-8 cursor-pointer rounded-lg bg-primary px-3 text-xs text-primary-foreground hover:bg-[#4E2E17]"
            >
                Terapkan
            </Button>
        </div>
    </form>

    <!-- Directory Table -->
    <section class="overflow-x-auto rounded-2xl border border-border bg-card">
        <div class="border-b border-border px-4 py-3">
            <h2 class="text-base font-medium text-foreground">
                Daftar Karyawan ({users.length})
            </h2>
        </div>

        {#if users.length === 0}
            <p class="px-4 py-8 text-center text-xs text-muted-foreground">
                Tidak ada data karyawan yang sesuai filter.
            </p>
        {:else}
            <table class="w-full text-left text-[13px]">
                <thead>
                    <tr class="h-10 bg-background text-xs font-medium text-muted-foreground">
                        <th class="px-3 font-medium">ID / Nama</th>
                        <th class="px-3 font-medium">Divisi</th>
                        <th class="px-3 font-medium">Cabang &amp; Shift</th>
                        <th class="px-3 font-medium">NIK KTP</th>
                        <th class="px-3 font-medium">Rekening Bank</th>
                        <th class="px-3 font-medium">Status Kerja</th>
                        <th class="px-3 font-medium">Status Akun</th>
                        <th class="px-3 text-right font-medium">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    {#each users as u (u.id)}
                        {@const alertMeta = contractAlertMeta(u.contract_alert)}
                        {@const photoUrl = photoUrlForUser(u)}
                        <tr
                            class="cursor-pointer transition-colors hover:bg-muted/40"
                            onclick={() => openDetail(u)}
                        >
                            <td class="px-3 py-2.5">
                                <div class="flex items-center gap-3">
                                    <Avatar class="size-9 shrink-0 border border-border/60">
                                        {#if photoUrl}
                                            <AvatarImage src={photoUrl} alt={u.name} class="object-cover" />
                                        {/if}
                                        <AvatarFallback class="bg-primary/10 text-xs font-semibold text-primary dark:bg-[#e8b882]/15 dark:text-[#e8b882]">
                                            {getInitials(u.name)}
                                        </AvatarFallback>
                                    </Avatar>
                                    <div class="min-w-0">
                                        <p class="font-medium text-foreground">
                                            <span class="font-mono text-xs tabular-nums text-muted-foreground">
                                                {u.nik}
                                            </span>
                                            — {u.name}
                                        </p>
                                        <p class="text-[11px] text-muted-foreground">
                                            {u.email}{u.phone ? ` · ${u.phone}` : ''}
                                        </p>
                                    </div>
                                </div>
                            </td>
                            <td class="px-3 py-2.5 text-xs text-foreground">
                                {u.division_name ?? '—'}
                            </td>
                            <td class="px-3 py-2.5 text-xs">
                                <p class="font-medium text-foreground">
                                    {u.office_location_name ?? '—'}
                                </p>
                                <p class="text-[11px] text-muted-foreground">
                                    {roleDisplayLabel(u.role)} · {u.default_shift_pattern_name ?? 'Fleksibel'}
                                </p>
                            </td>
                            <td class="px-3 py-2.5 font-mono text-xs tabular-nums text-muted-foreground">
                                {u.nik_ktp_masked ?? '—'}
                            </td>
                            <td class="px-3 py-2.5 text-xs">
                                <p class="text-foreground">{u.bank_name ?? '—'}</p>
                                <p class="font-mono text-[11px] tabular-nums text-muted-foreground">
                                    {u.bank_account_number_masked ?? '—'}
                                </p>
                            </td>
                            <td class="px-3 py-2.5 text-xs">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span class="{badgeBase} border-border bg-muted text-foreground">
                                        {employmentStatusLabel(u.employment_status)}
                                    </span>
                                    {#if alertMeta}
                                        <span class="{badgeBase} {alertMeta.className}">
                                            <AlertTriangle class="size-3" />
                                            {alertMeta.label}
                                        </span>
                                    {/if}
                                </div>
                                {#if u.employment_status === 'KONTRAK' && u.contract_end_date}
                                    <p class="mt-0.5 text-[11px] tabular-nums text-muted-foreground">
                                        Berakhir: {formatIdDate(u.contract_end_date)}
                                    </p>
                                {/if}
                            </td>
                            <td class="px-3 py-2.5">
                                <span
                                    class="{badgeBase} {u.is_active
                                        ? 'border-emerald-300 bg-emerald-50 text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300'
                                        : 'border-border bg-muted text-muted-foreground'}"
                                >
                                    {u.is_active ? 'Aktif' : 'Nonaktif'}
                                </span>
                            </td>
                            <td class="px-3 py-2.5 text-right whitespace-nowrap" onclick={(e: MouseEvent) => e.stopPropagation()}>
                                <RowActionMenu items={buildUserActions(u)} />
                            </td>
                        </tr>
                    {/each}
                </tbody>
            </table>
        {/if}
    </section>
</div>

<!-- Employee Full Detail Modal -->
{#if detailOpen}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
        aria-labelledby="detail-employee-title"
    >
        <div
            class="max-h-[92vh] w-full max-w-2xl overflow-y-auto rounded-2xl border border-border bg-card p-5 text-foreground shadow-xl"
        >
            <div class="mb-4 flex items-start justify-between gap-3 border-b border-border pb-3">
                <div>
                    <h3 id="detail-employee-title" class="text-base font-semibold">
                        Detail Profil Karyawan
                    </h3>
                    <p class="text-xs text-muted-foreground">{detailSubject}</p>
                </div>
                <button
                    type="button"
                    aria-label="Tutup detail"
                    class="rounded-md p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                    onclick={closeDetail}
                >
                    <X class="size-4" />
                </button>
            </div>

            {#if detailLoading}
                <p class="py-8 text-center text-xs text-muted-foreground">
                    Memuat detail karyawan…
                </p>
            {:else if detailError}
                <div
                    role="alert"
                    class="rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {detailError}
                </div>
            {:else if detailUser}
                <div class="space-y-4 text-xs">
                    {#if detailUser.reference_photo_url}
                        <div class="flex items-center gap-3">
                            <img
                                src={detailUser.reference_photo_url}
                                alt={detailUser.name}
                                class="size-16 rounded-xl border border-border object-cover"
                            />
                            <div>
                                <p class="text-sm font-semibold text-foreground">
                                    {detailUser.name}
                                </p>
                                <p class="text-xs text-muted-foreground">
                                    {detailUser.nik} · {roleDisplayLabel(detailUser.role)}
                                </p>
                            </div>
                        </div>
                    {/if}

                    <div>
                        <h4 class="mb-2 text-[11px] font-semibold tracking-wide text-muted-foreground uppercase">
                            Data Pribadi
                        </h4>
                        <dl class="grid grid-cols-1 gap-x-4 gap-y-2.5 rounded-xl border border-border bg-background p-3.5 sm:grid-cols-2">
                            <div>
                                <dt class="text-muted-foreground">Nama Lengkap</dt>
                                <dd class="mt-0.5 font-medium">{detailUser.name}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Email</dt>
                                <dd class="mt-0.5 font-medium break-all">{detailUser.email}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">No. HP / Telepon</dt>
                                <dd class="mt-0.5 font-medium tabular-nums">{detailUser.phone ?? '—'}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">NIK KTP</dt>
                                <dd class="mt-0.5 font-mono font-medium tabular-nums">{detailUser.nik_ktp ?? '—'}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Tanggal Lahir</dt>
                                <dd class="mt-0.5 font-medium tabular-nums">{formatIdDate(detailUser.birth_date)}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Status Pernikahan</dt>
                                <dd class="mt-0.5 font-medium">{maritalStatusLabel(detailUser.marital_status)}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Agama</dt>
                                <dd class="mt-0.5 font-medium">{religionLabel(detailUser.religion)}</dd>
                            </div>
                            <div class="sm:col-span-2">
                                <dt class="text-muted-foreground">Alamat KTP</dt>
                                <dd class="mt-0.5 font-medium">{detailUser.ktp_address ?? '—'}</dd>
                            </div>
                            <div class="sm:col-span-2">
                                <dt class="text-muted-foreground">Alamat Domisili Saat Ini</dt>
                                <dd class="mt-0.5 font-medium">{detailUser.current_address ?? '—'}</dd>
                            </div>
                        </dl>
                    </div>

                    <div>
                        <h4 class="mb-2 text-[11px] font-semibold tracking-wide text-muted-foreground uppercase">
                            Status Kerja
                        </h4>
                        <dl class="grid grid-cols-1 gap-x-4 gap-y-2.5 rounded-xl border border-border bg-background p-3.5 sm:grid-cols-2">
                            <div>
                                <dt class="text-muted-foreground">ID Karyawan</dt>
                                <dd class="mt-0.5 font-mono font-medium">{detailUser.nik}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Peran</dt>
                                <dd class="mt-0.5 font-medium">{roleDisplayLabel(detailUser.role)}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Cabang (Homebase)</dt>
                                <dd class="mt-0.5 font-medium">{detailUser.office_location_name ?? '—'}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Pola Shift Default</dt>
                                <dd class="mt-0.5 font-medium">{detailUser.default_shift_pattern_name ?? 'Fleksibel'}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Tanggal Bergabung</dt>
                                <dd class="mt-0.5 font-medium tabular-nums">{formatIdDate(detailUser.join_date)}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Status Kerja</dt>
                                <dd class="mt-0.5 font-medium">{employmentStatusLabel(detailUser.employment_status)}</dd>
                            </div>
                            {#if detailUser.employment_status === 'KONTRAK' || detailUser.contract_end_date}
                                <div>
                                    <dt class="text-muted-foreground">Berakhir Kontrak</dt>
                                    <dd class="mt-0.5 font-medium tabular-nums">{formatIdDate(detailUser.contract_end_date)}</dd>
                                </div>
                            {/if}
                            <div>
                                <dt class="text-muted-foreground">Status Akun</dt>
                                <dd class="mt-0.5 font-medium">{detailUser.is_active ? 'Aktif' : 'Nonaktif'}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Divisi</dt>
                                <dd class="mt-0.5 font-medium">
                                    {detailUser.division_name ?? detailUser.organization ?? '—'}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Jabatan</dt>
                                <dd class="mt-0.5 font-medium">
                                    {detailUser.job_position ?? '—'}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Nama Bank</dt>
                                <dd class="mt-0.5 font-medium">{detailUser.bank_name ?? '—'}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Nomor Rekening</dt>
                                <dd class="mt-0.5 font-mono font-medium tabular-nums">{detailUser.bank_account_number ?? '—'}</dd>
                            </div>
                        </dl>
                    </div>
                </div>
            {/if}

            <div class="mt-5 flex flex-wrap items-center justify-between gap-2 border-t border-border pt-3">
                {#if detailUser && detailUser.id !== currentUserId}
                    {@const targetRow = directoryRowFromDetail(detailUser)}
                    {@const isLocked = Boolean(targetRow.is_locked)}
                    {@const isInactive = !targetRow.is_active}
                    <div class="flex flex-wrap items-center gap-1.5">
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            disabled={actionBusy || isInactive || !isLocked}
                            title={isInactive
                                ? 'Aktifkan akun terlebih dahulu'
                                : isLocked
                                  ? 'Akun terkunci — klik untuk buka kunci'
                                  : 'Akun tidak sedang terkunci'}
                            onclick={() => {
                                closeDetail();
                                void handleUnlockUser(targetRow);
                            }}
                        >
                            {#if isLocked}
                                <Lock class="mr-1 size-3.5" aria-hidden="true" />
                            {:else}
                                <Unlock class="mr-1 size-3.5" aria-hidden="true" />
                            {/if}
                            Buka Kunci
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            disabled={actionBusy || isInactive}
                            title={isInactive ? 'Aktifkan akun terlebih dahulu' : undefined}
                            onclick={() => {
                                closeDetail();
                                void openBalanceModal(targetRow);
                            }}
                        >
                            <CalendarCheck class="mr-1 size-3.5" />
                            Saldo Cuti
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            disabled={actionBusy || isInactive}
                            title={isInactive ? 'Aktifkan akun terlebih dahulu' : undefined}
                            onclick={() => {
                                closeDetail();
                                void openOverrideModal(targetRow);
                            }}
                        >
                            <CalendarDays class="mr-1 size-3.5" />
                            Jadwal / Ganti Hari
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            disabled={actionBusy || isInactive}
                            title={isInactive ? 'Aktifkan akun terlebih dahulu' : undefined}
                            onclick={() => {
                                closeDetail();
                                modalError = null;
                                resetConfirmTarget = targetRow;
                            }}
                        >
                            <KeyRound class="mr-1 size-3.5" />
                            Reset Sandi
                        </Button>
                    </div>
                {/if}
                <div class="ml-auto flex items-center gap-2">
                    <Button type="button" size="sm" variant="outline" onclick={closeDetail}>
                        Tutup
                    </Button>
                    {#if detailUser}
                        <Button
                            type="button"
                            size="sm"
                            disabled={!detailUser.is_active}
                            title={!detailUser.is_active ? 'Aktifkan akun terlebih dahulu' : undefined}
                            class="bg-primary text-primary-foreground hover:bg-[#4E2E17]"
                            onclick={() => {
                                const id = detailUser?.id ?? null;
                                closeDetail();
                                editUserId = id;
                            }}
                        >
                            <Pencil class="mr-1.5 size-3.5" />
                            Edit Karyawan
                        </Button>
                    {/if}
                </div>
            </div>
        </div>
    </div>
{/if}

<EmployeeWizardModal
    bind:open={wizardOpen}
    {offices}
    {divisions}
    {options}
/>

<EmployeeEditModal
    bind:userId={editUserId}
    {currentUserId}
    {offices}
    patterns={shiftPatterns}
    {divisions}
    {options}
/>

{#if resetConfirmTarget}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="w-full max-w-sm rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">Reset Kata Sandi Karyawan?</h3>
            <p class="mt-1 text-xs text-muted-foreground">
                Kata sandi sementara baru akan dibuat untuk <span class="font-semibold text-foreground">{resetConfirmTarget.name}</span> ({resetConfirmTarget.nik}). Karyawan wajib mengganti kata sandi saat masuk berikutnya.
            </p>
            {#if resetConfirmTarget.role === 'HR_ADMIN'}
                <p class="mt-2 text-xs text-muted-foreground">
                    Reset akun HR Admin butuh 2 langkah: masukkan password Anda, lalu HR Admin lain harus menyetujui.
                </p>
            {:else}
                <p class="mt-2 text-xs text-muted-foreground">
                    Masukkan password akun Anda untuk mengonfirmasi reset kata sandi.
                </p>
            {/if}
            <Input
                type="password"
                aria-label="Password Anda"
                class="mt-2 h-9 text-xs"
                placeholder="Password Anda"
                autocomplete="current-password"
                bind:value={resetActorPassword}
            />
            {#if modalError}
                <div role="alert" class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300">
                    {modalError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button size="sm" variant="outline" onclick={() => { resetConfirmTarget = null; resetActorPassword = ''; modalError = null; }}>
                    Batal
                </Button>
                <Button size="sm" disabled={actionBusy || !resetActorPassword.trim()} class="bg-primary text-primary-foreground hover:bg-[#4E2E17]" onclick={confirmResetPassword}>
                    {actionBusy ? 'Memproses…' : 'Reset Kata Sandi'}
                </Button>
            </div>
        </div>
    </div>
{/if}

{#if tempPasswordModal}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="w-full max-w-sm rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">Kata Sandi Sementara</h3>
            <p class="mt-1 text-xs text-muted-foreground">
                Berikan kata sandi sementara ini kepada <span class="font-semibold text-foreground">{tempPasswordModal.user.name}</span> ({tempPasswordModal.user.nik}).
            </p>
            <div class="mt-3 flex items-center justify-between gap-2 rounded-xl border border-border bg-muted/50 px-3 py-2.5">
                <code class="font-mono text-sm font-semibold tracking-wide text-foreground select-all">
                    {tempPasswordModal.password}
                </code>
                <Button size="sm" variant="outline" class="h-7 px-2 text-xs" onclick={copyTempPassword}>
                    {#if tempPasswordCopied}
                        <Check class="mr-1 size-3 text-emerald-600" /> Disalin
                    {:else}
                        <Copy class="mr-1 size-3" /> Salin
                    {/if}
                </Button>
            </div>
            <div class="mt-4 flex justify-end">
                <Button size="sm" class="bg-primary text-primary-foreground hover:bg-[#4E2E17]" onclick={() => { tempPasswordModal = null; }}>
                    Selesai
                </Button>
            </div>
        </div>
    </div>
{/if}

{#if toggleActiveTarget}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="w-full max-w-sm rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">
                {toggleActiveTarget.is_active ? 'Nonaktifkan Karyawan (Resign)?' : 'Aktifkan Kembali Karyawan?'}
            </h3>
            <p class="mt-1 text-xs text-muted-foreground">
                {#if toggleActiveTarget.is_active}
                    Akun <span class="font-semibold text-foreground">{toggleActiveTarget.name}</span> ({toggleActiveTarget.nik}) akan dinonaktifkan dan tidak dapat masuk ke sistem.
                {:else}
                    Akun <span class="font-semibold text-foreground">{toggleActiveTarget.name}</span> ({toggleActiveTarget.nik}) akan diaktifkan kembali.
                {/if}
            </p>
            {#if modalError}
                <div role="alert" class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300">
                    {modalError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button size="sm" variant="outline" onclick={() => { toggleActiveTarget = null; modalError = null; }}>
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={actionBusy}
                    class={toggleActiveTarget.is_active ? 'bg-amber-700 text-white hover:bg-amber-800' : 'bg-emerald-700 text-white hover:bg-emerald-800'}
                    onclick={confirmToggleActive}
                >
                    {actionBusy ? 'Memproses…' : toggleActiveTarget.is_active ? 'Ya, Nonaktifkan' : 'Ya, Aktifkan'}
                </Button>
            </div>
        </div>
    </div>
{/if}

{#if deleteTarget}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="w-full {isForceDeleteEmployee ? 'max-w-md' : 'max-w-sm'} rounded-2xl border border-border bg-card p-5 shadow-lg">
            {#if isForceDeleteEmployee}
                <h3 class="text-sm font-semibold text-red-700 dark:text-red-400">
                    Hapus Permanen Akun &amp; Riwayat?
                </h3>
                <p class="mt-1 text-xs text-muted-foreground">
                    Karyawan <span class="font-semibold text-foreground">{deleteTarget.name}</span> ({deleteTarget.nik}) berstatus nonaktif/arsip.
                </p>
                <div class="mt-3 rounded-xl border border-red-300 bg-red-50 p-3 text-xs text-red-800 dark:border-red-800/70 dark:bg-red-950/60 dark:text-red-200">
                    <p class="font-semibold">Peringatan Keras: Penghapusan Tidak Dapat Dibatalkan</p>
                    <p class="mt-1 leading-relaxed">
                        Seluruh riwayat absensi, pengajuan cuti/izin, saldo cuti, jadwal, dan kunjungan toko karyawan ini akan ikut terhapus permanen dari sistem. Pastikan seluruh laporan Excel sudah diekspor sebelum melanjutkan.
                    </p>
                </div>
                <label class="mt-3 block text-xs">
                    <span class="mb-1 block font-medium text-foreground">
                        Ketik <code class="rounded bg-muted px-1 py-0.5 font-mono font-semibold">HAPUS</code> (huruf kapital) untuk konfirmasi:
                    </span>
                    <Input
                        bind:value={deleteConfirmText}
                        placeholder="HAPUS"
                        autocomplete="off"
                        class="h-8 font-mono text-xs"
                    />
                </label>
            {:else}
                <h3 class="text-sm font-semibold">Hapus Akun Karyawan?</h3>
                <p class="mt-1 text-xs text-muted-foreground">
                    Akun <span class="font-semibold text-foreground">{deleteTarget.name}</span> ({deleteTarget.nik}) akan dihapus permanen. Tindakan ini tidak dapat dibatalkan.
                </p>
            {/if}
            {#if modalError}
                <div role="alert" class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300">
                    {modalError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    onclick={() => {
                        deleteTarget = null;
                        deleteConfirmText = '';
                        modalError = null;
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={actionBusy || (isForceDeleteEmployee && deleteConfirmText !== 'HAPUS')}
                    class="bg-red-700 text-white hover:bg-red-800 disabled:cursor-not-allowed disabled:opacity-50"
                    onclick={confirmDeleteUser}
                >
                    {#if actionBusy}
                        Menghapus…
                    {:else if isForceDeleteEmployee}
                        Hapus Permanen (+ Riwayat)
                    {:else}
                        Hapus Akun
                    {/if}
                </Button>
            </div>
        </div>
    </div>
{/if}

{#if balanceTarget}
    {@const curBal = leaveBalanceForUser(balanceTarget)}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true" aria-labelledby="leave-balance-modal-title">
        <div class="w-full max-w-md rounded-2xl border border-border bg-card p-5 shadow-lg">
            <div>
                <h3 id="leave-balance-modal-title" class="text-sm font-semibold text-foreground">
                    Sesuaikan Saldo Cuti
                </h3>
                <p class="mt-0.5 text-xs text-muted-foreground">
                    <span class="font-medium text-foreground">{balanceTarget.name}</span>
                    <span class="ml-1 font-mono text-[11px]">({balanceTarget.nik})</span>
                </p>
                <p class="mt-1 text-[11px] leading-relaxed text-muted-foreground">
                    Ubah total penyesuaian manual saldo cuti tahunan (mis. carry-over, migrasi saldo, atau koreksi HR).
                </p>
            </div>

            {#if supportLoading && !curBal}
                <p class="mt-3 text-xs text-muted-foreground">Memuat rincian saldo cuti…</p>
            {:else if curBal}
                <div class="mt-3 rounded-xl border border-border bg-muted/40 p-3">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[11px] font-medium text-muted-foreground">
                            Ringkasan Saldo {resolvedCurrentYear}
                        </span>
                        <InfoTooltip
                            label="Rumus perhitungan sisa cuti"
                            text="Sisa cuti = Jatah − Prorata − Cuti Bersama − Terpakai − Menunggu + Penyesuaian."
                        />
                    </div>

                    <div class="mt-2 grid grid-cols-2 gap-2">
                        <div class="rounded-lg border border-border/70 bg-background px-2.5 py-2">
                            <span class="block text-[10px] text-muted-foreground">Sisa saat ini</span>
                            <span class="mt-0.5 block font-mono text-sm font-semibold tabular-nums text-foreground">
                                {currentBalanceRemaining !== null ? formatBalanceDays(currentBalanceRemaining) : '-'} hari
                            </span>
                        </div>
                        <div class="rounded-lg border border-border/70 bg-background px-2.5 py-2">
                            <div class="flex items-center justify-between gap-1">
                                <span class="text-[10px] text-muted-foreground">Setelah disimpan</span>
                                {#if balanceDelta !== null && balanceDelta !== 0}
                                    <span
                                        class="rounded px-1 py-0.5 font-mono text-[10px] font-medium tabular-nums {balanceDelta > 0
                                            ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-300'
                                            : 'bg-red-50 text-red-700 dark:bg-red-950/60 dark:text-red-300'}"
                                    >
                                        {balanceDelta > 0 ? `+${formatBalanceDays(balanceDelta)}` : formatBalanceDays(balanceDelta)}
                                    </span>
                                {:else if balanceDelta === 0}
                                    <span class="text-[10px] text-muted-foreground">Tetap</span>
                                {/if}
                            </div>
                            <span class="mt-0.5 block font-mono text-sm font-semibold tabular-nums text-foreground">
                                {balancePreview !== null ? `${formatBalanceDays(balancePreview)} hari` : '—'}
                            </span>
                        </div>
                    </div>

                    <div class="mt-2.5 grid grid-cols-3 gap-x-2 gap-y-1 border-t border-border/60 pt-2 font-mono text-[11px] tabular-nums text-muted-foreground">
                        <span>Jatah: <strong class="font-medium text-foreground">{curBal.base_quota}</strong></span>
                        <span>Prorata: <strong class="font-medium text-foreground">{Number(curBal.prorated_deduction) > 0 ? `-${curBal.prorated_deduction}` : '0'}</strong></span>
                        <span>Cuti Bersama: <strong class="font-medium text-foreground">{Number(curBal.collective_leave_deduction) > 0 ? `-${curBal.collective_leave_deduction}` : '0'}</strong></span>
                        <span>Terpakai: <strong class="font-medium text-foreground">{curBal.used_days}</strong></span>
                        <span>Menunggu: <strong class="font-medium text-foreground">{curBal.pending_days}</strong></span>
                        <span>Penyesuaian: <strong class="font-medium text-foreground">{Number(curBal.adjustment_days) > 0 ? `+${curBal.adjustment_days}` : curBal.adjustment_days}</strong></span>
                    </div>
                </div>
                {#if Number(balYear) !== resolvedCurrentYear}
                    <p class="mt-2 text-[11px] text-amber-800 dark:text-amber-300">
                        Rincian di atas adalah saldo tahun {resolvedCurrentYear}; saldo tahun {balYear} akan dihitung ulang setelah disimpan.
                    </p>
                {/if}
            {/if}

            <div class="mt-3 space-y-2.5 text-xs">
                <label class="block">
                    <span class="mb-1 block font-medium">Tahun Saldo</span>
                    <select
                        bind:value={balYear}
                        aria-invalid={balYearError !== null}
                        class="h-8 w-full rounded-md border border-input bg-background px-2.5 text-xs text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    >
                        <option value={resolvedCurrentYear}>{resolvedCurrentYear} (Tahun berjalan)</option>
                        <option value={resolvedCurrentYear + 1}>{resolvedCurrentYear + 1} (Tahun depan)</option>
                    </select>
                    {#if balYearError}
                        <p class="mt-1 text-[11px] text-red-600 dark:text-red-400">{balYearError}</p>
                    {/if}
                </label>
                <div>
                    <div class="mb-1 flex items-center gap-1.5">
                        <label for="bal-adj" class="font-medium">Total Penyesuaian (hari)</label>
                        <InfoTooltip
                            label="Penjelasan total penyesuaian"
                            text="Isi + untuk menambah, - untuk mengurangi, atau 0 untuk normal (bilangan bulat; rentang -30 s/d 30). Nilai ini menggantikan penyesuaian sebelumnya."
                        />
                    </div>
                    <Input
                        id="bal-adj"
                        bind:value={balAdj}
                        type="number"
                        step="1"
                        min={-30}
                        max={30}
                        aria-invalid={balAdjError !== null}
                        placeholder="Contoh: 2 atau -1"
                        class="h-8 text-xs"
                    />
                    {#if balAdjError}
                        <p class="mt-1 text-[11px] text-red-600 dark:text-red-400">{balAdjError}</p>
                    {/if}
                </div>
                <div>
                    <div class="mb-1 flex items-center gap-1.5">
                        <label for="bal-reason" class="font-medium">Alasan Penyesuaian</label>
                        <InfoTooltip
                            label="Penjelasan alasan penyesuaian"
                            text="Wajib diisi (3–500 karakter) — tercatat di Riwayat Audit."
                        />
                    </div>
                    <Input
                        id="bal-reason"
                        bind:value={balReason}
                        maxlength={500}
                        placeholder="Contoh: Carry-over sisa cuti 2025 / koreksi migrasi"
                        class="h-8 text-xs"
                    />
                </div>
            </div>
            {#if modalError}
                <div
                    role="alert"
                    class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {modalError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    onclick={() => {
                        balanceTarget = null;
                        modalError = null;
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={actionBusy || balYearError !== null || balAdjError !== null || balReason.trim().length < 3 || balReason.trim().length > 500}
                    class="bg-primary text-primary-foreground hover:bg-[#4E2E17]"
                    onclick={() => void submitBalanceAdjustment()}
                >
                    {actionBusy ? 'Menyimpan…' : 'Simpan Saldo'}
                </Button>
            </div>
        </div>
    </div>
{/if}

{#if overrideTarget}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="max-h-[90vh] w-full max-w-md overflow-y-auto rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">Atur Jadwal Khusus: {overrideTarget.nik}</h3>
            {#if supportLoading && resolvedShifts.length === 0}
                <p class="mt-2 text-xs text-muted-foreground">Memuat daftar shift dan data ganti hari…</p>
            {/if}
            <div class="mt-3 space-y-2 text-xs">
                <label class="block">
                    <span class="mb-1 block font-medium">Tanggal (&ge; Hari Ini)</span>
                    <Input bind:value={ovDate} type="date" class="h-8 text-xs" />
                </label>
                <label class="flex items-center gap-2">
                    <input type="checkbox" bind:checked={ovDayOff} />
                    <span>Tandai sebagai Hari Libur</span>
                </label>
                {#if ovDayOff}
                    {#if overrideTarget.role === 'EMPLOYEE'}
                        <label class="block">
                            <span class="mb-1 block font-medium">Tanggal Asal Ganti Hari (opsional)</span>
                            <Input bind:value={ovReplacementDate} type="date" class="h-8 text-xs" />
                            <span class="mt-1 block text-[11px] text-muted-foreground">
                                Pilih tanggal hari libur yang kehadirannya sudah disetujui.
                            </span>
                        </label>
                        {#if overrideEligibleOrigins.length > 0}
                            <div class="rounded border border-border bg-muted/40 p-2">
                                <p class="mb-1 text-[11px] font-medium text-foreground">
                                    Kehadiran hari libur yang memenuhi syarat:
                                </p>
                                <div class="flex flex-wrap gap-1.5">
                                    {#each overrideEligibleOrigins as origin (`${origin.source_type}-${origin.source_id}`)}
                                        <button
                                            type="button"
                                            class={`cursor-pointer rounded border px-2 py-1 font-mono text-[11px] tabular-nums transition ${
                                                ovReplacementDate === origin.source_date
                                                    ? 'border-primary bg-primary text-primary-foreground'
                                                    : 'border-border bg-card text-foreground hover:border-primary'
                                            }`}
                                            onclick={() => (ovReplacementDate = origin.source_date)}
                                        >
                                            {origin.source_date} (&le; {origin.deadline_date})
                                        </button>
                                    {/each}
                                </div>
                            </div>
                        {/if}
                    {/if}
                    <label class="block">
                        <span class="mb-1 block font-medium">Catatan / Alasan</span>
                        <Input bind:value={ovNotes} placeholder="Wajib untuk ganti hari" class="h-8 text-xs" />
                    </label>
                {/if}
                {#if !ovDayOff}
                    <label class="block">
                        <span class="mb-1 block font-medium">Shift</span>
                        <select bind:value={ovShiftId} class="h-8 w-full rounded-md border border-input bg-background px-2 text-xs text-foreground">
                            {#each resolvedShifts as s (s.id)}
                                <option value={s.id}>{s.code} - {s.name}</option>
                            {/each}
                        </select>
                    </label>
                {/if}
            </div>
            {#if overrideUpcomingGantiHari.length > 0}
                <div class="mt-3 rounded border border-border bg-muted/40 p-2.5 text-xs">
                    <p class="mb-1.5 font-medium text-foreground">Ganti Hari Mendatang</p>
                    <div class="space-y-1.5">
                        {#each overrideUpcomingGantiHari as item (item.id)}
                            <div
                                class={`rounded border bg-card px-2.5 py-2 ${
                                    item.needs_reschedule
                                        ? 'border-amber-300 dark:border-amber-800/70'
                                        : 'border-border'
                                }`}
                            >
                                <div class="flex items-start justify-between gap-2">
                                    <div class="min-w-0 space-y-1">
                                        <p class="font-mono text-[11px] font-medium text-foreground tabular-nums">
                                            {item.work_date}
                                            <span class="font-normal text-muted-foreground">
                                                &larr; {item.compensation_source_date}
                                            </span>
                                        </p>
                                        {#if item.needs_reschedule}
                                            <div class="flex flex-wrap items-center gap-1.5">
                                                <span
                                                    class="inline-flex items-center gap-1 rounded-full border border-amber-300 bg-amber-50 px-2 py-0.5 text-[10px] font-medium text-amber-900 dark:border-amber-700/80 dark:bg-amber-950/60 dark:text-amber-200"
                                                >
                                                    <AlertTriangle class="size-3 shrink-0" strokeWidth={1.75} aria-hidden="true" />
                                                    Perlu Jadwal Ulang (Tertimpa Libur)
                                                </span>
                                                {#if item.effective_deadline}
                                                    <span class="text-[11px] text-amber-800 dark:text-amber-300">
                                                        Batas efektif:
                                                        <strong class="font-mono font-semibold tabular-nums">
                                                            {item.effective_deadline}
                                                        </strong>
                                                    </span>
                                                {/if}
                                            </div>
                                        {/if}
                                        {#if item.notes}
                                            <p class="truncate text-[11px] text-muted-foreground">{item.notes}</p>
                                        {/if}
                                    </div>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        disabled={actionBusy}
                                        aria-label={`Batalkan ganti hari tanggal ${item.work_date}`}
                                        class="h-6 shrink-0 cursor-pointer border-red-300 px-2 text-[11px] text-red-700 hover:bg-red-50 dark:border-red-800/60 dark:text-red-400 dark:hover:bg-red-950/50"
                                        onclick={() => void cancelScheduleOverride(item.work_date)}
                                    >
                                        Batalkan
                                    </Button>
                                </div>
                                {#if item.needs_reschedule && item.can_extend_deadline && overrideTarget.id !== currentUserId}
                                    <div class="mt-2 flex justify-end border-t border-border/60 pt-1.5">
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            disabled={actionBusy}
                                            aria-label={`Perpanjang batas jadwal ulang ganti hari tanggal ${item.work_date} ke tanggal 25 bulan depan`}
                                            class="h-7 cursor-pointer border-amber-400 bg-amber-50 px-2.5 text-[11px] font-medium text-amber-900 hover:bg-amber-100 dark:border-amber-700 dark:bg-amber-950/60 dark:text-amber-200 dark:hover:bg-amber-900/60"
                                            onclick={() => void extendGantiHariDeadline(item.work_date)}
                                        >
                                            {actionBusy ? 'Memproses…' : 'Perpanjang Batas (Tgl 25 Bln Depan)'}
                                        </Button>
                                    </div>
                                {/if}
                            </div>
                        {/each}
                    </div>
                </div>
            {/if}
            {#if modalError}
                <div
                    role="alert"
                    class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {modalError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    onclick={() => {
                        overrideTarget = null;
                        modalError = null;
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={actionBusy}
                    class="bg-primary text-primary-foreground hover:bg-[#4E2E17]"
                    onclick={() => void submitScheduleOverride()}
                >
                    {actionBusy ? 'Menyimpan…' : 'Simpan Perubahan Jadwal'}
                </Button>
            </div>
        </div>
    </div>
{/if}

{#if importExcelOpen}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">Impor Karyawan (Excel .xlsx)</h3>
            <p class="mt-1 text-xs text-muted-foreground">
                Unggah file Excel (.xlsx) untuk menambahkan data karyawan sekaligus. Jika ada baris yang tidak valid, seluruh impor dibatalkan.
            </p>
            <div class="mt-3 flex flex-wrap gap-2">
                <a
                    href="/admin/users/import-template"
                    download
                    class="inline-flex h-8 items-center rounded-md border border-input bg-background px-3 text-xs font-medium text-foreground transition-colors hover:bg-muted"
                >
                    <Download class="mr-1.5 size-3.5" />
                    Unduh Template (.xlsx)
                </a>
                <a
                    href="/admin/users/import-guide"
                    download
                    class="inline-flex h-8 items-center rounded-md border border-input bg-background px-3 text-xs font-medium text-foreground transition-colors hover:bg-muted"
                >
                    <Download class="mr-1.5 size-3.5" />
                    Unduh Panduan (.xlsx)
                </a>
            </div>
            <div class="mt-3 space-y-3 text-xs">
                <FileDropzone
                    compact
                    accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                    allowedExtensions={['.xlsx']}
                    files={importExcelFiles}
                    error={importExcelFileError}
                    hint="Format .xlsx, maksimal 2 MB"
                    placeholder="Pilih file Excel (.xlsx) atau tarik ke sini"
                    onFilesChange={(next, err) => {
                        importExcelFiles = next;
                        importExcelFileError = err;
                        importDefaultPassword = '';
                        modalError = null;
                        importExcelRowErrors = [];
                    }}
                />
                {#if importExcelFiles.length > 0}
                    <div>
                        <div class="mb-1 flex items-center gap-1">
                            <label for="import-default-password" class="font-medium text-foreground">
                                Password Default (Opsional)
                            </label>
                            <InfoTooltip
                                label="Info Password Default"
                                text="Dipakai sebagai password login awal untuk semua baris Excel yang kolom password-nya dikosongkan. Boleh dikosongkan jika seluruh baris sudah mengisi kolom password. Karyawan tetap wajib mengganti password saat login pertama."
                            />
                        </div>
                        <PasswordInput
                            id="import-default-password"
                            value={importDefaultPassword}
                            autocomplete="new-password"
                            placeholder="Isi jika kolom password di Excel dikosongkan"
                            class="h-8 text-xs"
                            oninput={(e: Event & { currentTarget: HTMLInputElement }) => {
                                importDefaultPassword = e.currentTarget.value;
                            }}
                        />
                    </div>
                {/if}
            </div>
            {#if importExcelRowErrors.length > 0 || modalError}
                <div
                    role="alert"
                    class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {#if importExcelRowErrors.length > 0}
                        <ul class="max-h-44 list-disc space-y-0.5 overflow-y-auto pl-4">
                            {#each importExcelRowErrors as errMsg, idx (idx)}
                                <li>{errMsg}</li>
                            {/each}
                        </ul>
                    {:else if modalError}
                        <p class="font-medium">{modalError}</p>
                    {/if}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    disabled={actionBusy}
                    onclick={closeImportExcelModal}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={actionBusy || importExcelFiles.length === 0 || importExcelFileError !== null}
                    class="bg-primary text-primary-foreground hover:bg-[#4E2E17]"
                    onclick={() => void submitEmployeeExcelImport()}
                >
                    {actionBusy ? 'Mengimpor…' : 'Proses Impor'}
                </Button>
            </div>
        </div>
    </div>
{/if}
