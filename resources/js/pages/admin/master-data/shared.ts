export type LeaveBalanceItem = {
    year: number;
    base_quota: string | number;
    prorated_deduction: string | number;
    collective_leave_deduction: string | number;
    used_days: string | number;
    pending_days: string | number;
    adjustment_days: string | number;
};

export type UserItem = {
    id: number;
    nik: string;
    email: string;
    name: string;
    phone?: string | null;
    nik_ktp_masked?: string | null;
    bank_account_number_masked?: string | null;
    bank_name?: string | null;
    role: 'EMPLOYEE' | 'HR_ADMIN';
    office_location_id: number;
    default_shift_pattern_id: number | null;
    join_date: string;
    contract_end_date?: string | null;
    contract_alert?: 'EXPIRED' | 'EXPIRING_SOON' | null;
    is_active: boolean;
    organization?: string | null;
    job_position?: string | null;
    division_id?: number | null;
    division_name?: string | null;
    employment_status?: string | null;
    reference_photo_signed_url?: string | null;
    office_location?: { id: number; name: string; timezone?: string } | null;
    default_shift_pattern?: { id: number; name: string } | null;
    leave_balances?: LeaveBalanceItem[];
};

export type LocationItem = {
    id: number;
    code: string | null;
    name: string;
    type: 'OFFICE' | 'OUTLET';
    address: string;
    latitude: string | number;
    longitude: string | number;
    radius_m: number;
    timezone: string;
    work_days: number[];
    default_shift_pattern_id?: number | null;
    default_shift_pattern_name?: string | null;
    status: 'ACTIVE' | 'PENDING_VERIFICATION' | 'INACTIVE';
    reject_reason?: string | null;
};

export type DivisionItem = {
    id: number;
    name: string;
    is_active?: boolean;
};

export type ShiftItem = {
    id: number;
    code: string;
    name: string;
    start_time: string;
    end_time: string;
    grace_period_minutes: number;
    auto_close_hours: number;
    is_active: boolean;
};

export type PatternItem = {
    id: number;
    name: string;
    mon_shift_id: number | null;
    tue_shift_id: number | null;
    wed_shift_id: number | null;
    thu_shift_id: number | null;
    fri_shift_id: number | null;
    sat_shift_id: number | null;
    sun_shift_id: number | null;
    is_active: boolean;
};

export type HolidayItem = {
    id: number;
    holiday_date: string;
    location_id: number | null;
    description: string;
    holiday_type: 'NATIONAL' | 'LOCAL' | 'COLLECTIVE_LEAVE';
    location?: { id: number; name: string } | null;
};

export type CategoryItem = {
    id: number;
    name: string;
    exempt_short_duration: boolean;
    is_active: boolean;
};

export type EligibleGantiHariOrigin = {
    user_id: number;
    source_date: string;
    source_type: 'ATTENDANCE_LOG' | 'SALES_VISIT';
    source_id: number;
    deadline_date: string;
};

export type UpcomingGantiHariItem = {
    id: number;
    user_id: number;
    work_date: string;
    compensation_source_date: string;
    notes: string | null;
    needs_reschedule?: boolean;
    reschedule_deadline?: string | null;
    effective_deadline?: string | null;
    can_extend_deadline?: boolean;
};

export type MasterDataProps = {
    currentYear: number;
    activeHrCount: number;
    users: UserItem[];
    locations: LocationItem[];
    divisions?: DivisionItem[];
    allDivisions?: DivisionItem[];
    options?: {
        banks?: string[];
    };
    shifts: ShiftItem[];
    patterns: PatternItem[];
    holidays: HolidayItem[];
    categories: CategoryItem[];
    eligibleGantiHariOrigins?: EligibleGantiHariOrigin[];
    upcomingGantiHari?: UpcomingGantiHariItem[];
};

export type TabKey =
    | 'shifts'
    | 'offices'
    | 'outlets'
    | 'divisions'
    | 'categories'
    | 'holidays';

export const VALID_TABS: readonly TabKey[] = [
    'shifts',
    'offices',
    'outlets',
    'divisions',
    'categories',
    'holidays',
];

export const DAY_LABELS = [
    'Senin',
    'Selasa',
    'Rabu',
    'Kamis',
    'Jumat',
    'Sabtu',
    'Minggu',
];

export const BADGE_BASE =
    'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-medium border whitespace-nowrap';

export type JsonResponseData = {
    message?: string;
    errors?: Record<string, string[]>;
    created_count?: number;
    recalculated_leave_request_ids?: number[];
};

export type SendJsonFn = (
    url: string,
    method: 'POST' | 'PATCH' | 'DELETE',
    payload: unknown,
    okText: string | ((data: JsonResponseData) => string),
    onError?: (message: string) => void,
) => Promise<boolean>;

export type SendFormFn = (
    url: string,
    formData: FormData,
    okText: string,
    onError?: (message: string) => void,
) => Promise<boolean>;

export function activeBadge(active: boolean): string {
    return active
        ? `${BADGE_BASE} border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300`
        : `${BADGE_BASE} border-border bg-muted text-muted-foreground`;
}

export function locStatusBadge(status: string): string {
    if (status === 'ACTIVE') {
        return `${BADGE_BASE} border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300`;
    }
    if (status === 'PENDING_VERIFICATION') {
        return `${BADGE_BASE} border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300`;
    }
    return `${BADGE_BASE} border-red-200 bg-red-50 text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300`;
}

export function locStatusLabel(status: LocationItem['status']): string {
    if (status === 'ACTIVE') return 'Aktif';
    if (status === 'PENDING_VERIFICATION') return 'Menunggu verifikasi';
    return 'Nonaktif';
}

export function extractError(
    data: { message?: string; errors?: Record<string, string[]> },
    fallback: string,
): string {
    if (data.errors) {
        const first = Object.values(data.errors).flat()[0];
        if (first) return first;
    }
    return data.message || fallback;
}

export function readCsvFile(e: Event, setter: (content: string) => void): void {
    const input = e.currentTarget as HTMLInputElement;
    const file = input.files?.[0];
    if (!file) return;
    void file.text().then((txt) => setter(txt));
}
