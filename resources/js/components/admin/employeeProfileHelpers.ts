export type ContractAlertStatus = 'EXPIRED' | 'EXPIRING_SOON' | null;

export type EmployeeRole = 'EMPLOYEE' | 'HR_ADMIN';

export type EmployeeOptions = {
    employment_status?: string[];
    marital_status?: string[];
    religion?: string[];
    banks?: string[];
};

export type EmployeeLocationRef = {
    id: number;
    name: string;
    default_shift_pattern_id?: number | null;
    default_shift_pattern_name?: string | null;
};

export type EmployeeDivisionRef = {
    id: number;
    name: string;
};

export type EmployeePatternRef = {
    id: number;
    name: string;
};

export type EmployeeProfileDetail = {
    id: number;
    nik: string;
    email: string;
    name: string;
    phone: string | null;
    nik_ktp: string | null;
    birth_date: string | null;
    marital_status: string | null;
    religion: string | null;
    ktp_address: string | null;
    current_address: string | null;
    role: EmployeeRole;
    office_location_id: number;
    office_location_name: string | null;
    default_shift_pattern_id: number | null;
    default_shift_pattern_name: string | null;
    join_date: string;
    employment_status: string | null;
    contract_end_date: string | null;
    organization: string | null;
    job_position: string | null;
    division_id: number | null;
    division_name: string | null;
    bank_account_number: string | null;
    bank_name: string | null;
    is_active: boolean;
    reference_photo_url: string | null;
};

export const PHONE_VALIDATION_MESSAGE =
    'Nomor HP harus diawali 08 dan terdiri dari 10–13 digit angka.';
export const BANK_ACCOUNT_VALIDATION_MESSAGE =
    'Nomor rekening bank harus terdiri dari 8–20 digit angka.';

const PHONE_REGEX = /^08[0-9]{8,11}$/;
const BANK_ACCOUNT_REGEX = /^[0-9]{8,20}$/;

/** Strip all non-digit characters and cap at maxLength. */
export function sanitizeDigits(raw: string, maxLength: number): string {
    return raw.replace(/\D/g, '').slice(0, maxLength);
}

/** Strip non-digits, normalize leading '+62'/'62' to '0', and cap at 13 digits. */
export function sanitizeIndonesianPhone(raw: string): string {
    let digits = raw.replace(/\D/g, '');
    if (digits.startsWith('62')) {
        digits = `0${digits.slice(2)}`;
    }
    return digits.slice(0, 13);
}

export function isValidIndonesianPhone(value: string): boolean {
    return PHONE_REGEX.test(value);
}

export function isValidBankAccountNumber(value: string): boolean {
    return BANK_ACCOUNT_REGEX.test(value);
}

/** Apply sanitized paste directly against selection so maxlength never truncates formatted input prematurely. */
export function applySanitizedPaste(
    event: ClipboardEvent & { currentTarget: HTMLInputElement },
    sanitizer: (raw: string) => string,
    applyValue: (next: string) => void,
): void {
    const pasted = event.clipboardData?.getData('text') ?? '';
    if (!pasted) return;
    event.preventDefault();
    const input = event.currentTarget;
    const start = input.selectionStart ?? input.value.length;
    const end = input.selectionEnd ?? input.value.length;
    const next = sanitizer(
        input.value.slice(0, start) + pasted + input.value.slice(end),
    );
    input.value = next;
    applyValue(next);
}

export const DEFAULT_EMPLOYEE_OPTIONS: Required<EmployeeOptions> = {
    employment_status: ['KONTRAK', 'TETAP'],
    marital_status: ['BELUM_MENIKAH', 'MENIKAH', 'CERAI_HIDUP', 'CERAI_MATI'],
    religion: [
        'ISLAM',
        'KRISTEN_PROTESTAN',
        'KATOLIK',
        'HINDU',
        'BUDDHA',
        'KHONGHUCU',
    ],
    banks: [],
};

const MARITAL_LABELS: Record<string, string> = {
    BELUM_MENIKAH: 'Belum Menikah',
    MENIKAH: 'Menikah',
    CERAI_HIDUP: 'Cerai Hidup',
    CERAI_MATI: 'Cerai Mati',
};

const RELIGION_LABELS: Record<string, string> = {
    ISLAM: 'Islam',
    KRISTEN_PROTESTAN: 'Kristen Protestan',
    KATOLIK: 'Katolik',
    HINDU: 'Hindu',
    BUDDHA: 'Buddha',
    KHONGHUCU: 'Khonghucu',
};

const EMPLOYMENT_LABELS: Record<string, string> = {
    KONTRAK: 'Kontrak',
    TETAP: 'Tetap',
};

export function maritalStatusLabel(value?: string | null): string {
    if (!value) return '—';
    return MARITAL_LABELS[value] ?? value.replaceAll('_', ' ');
}

export function religionLabel(value?: string | null): string {
    if (!value) return '—';
    return RELIGION_LABELS[value] ?? value.replaceAll('_', ' ');
}

export function employmentStatusLabel(value?: string | null): string {
    if (!value) return '—';
    return EMPLOYMENT_LABELS[value] ?? value;
}

export function roleDisplayLabel(role?: string | null): string {
    return role === 'HR_ADMIN' ? 'HR Admin' : 'Karyawan';
}

export function formatIdDate(value?: string | null): string {
    if (!value) return '—';
    const [year, month, day] = value.slice(0, 10).split('-');
    return year && month && day ? `${day}-${month}-${year}` : value;
}

export function contractAlertMeta(alert?: ContractAlertStatus): {
    label: string;
    className: string;
} | null {
    if (alert === 'EXPIRED') {
        return {
            label: 'Kontrak Berakhir',
            className:
                'border-red-300 bg-red-50 text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300',
        };
    }
    if (alert === 'EXPIRING_SOON') {
        return {
            label: 'Kontrak Segera Berakhir',
            className:
                'border-amber-300 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300',
        };
    }
    return null;
}

export function extractApiError(
    data: { message?: string; errors?: Record<string, string[]> },
    fallback: string,
): string {
    if (data.errors) {
        const first = Object.values(data.errors).flat()[0];
        if (first) return first;
    }
    return data.message ?? fallback;
}

export function generateStrongPassword(length = 12): string {
    const upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    const lower = 'abcdefghijkmnopqrstuvwxyz';
    const digits = '23456789';
    const symbols = '!@#$%^&*';
    const all = upper + lower + digits + symbols;

    const pick = (pool: string): string => {
        const buf = new Uint32Array(1);
        crypto.getRandomValues(buf);
        return pool[buf[0] % pool.length];
    };

    const chars = [pick(upper), pick(lower), pick(digits), pick(symbols)];
    for (let i = chars.length; i < length; i++) {
        chars.push(pick(all));
    }

    for (let i = chars.length - 1; i > 0; i--) {
        const buf = new Uint32Array(1);
        crypto.getRandomValues(buf);
        const j = buf[0] % (i + 1);
        [chars[i], chars[j]] = [chars[j], chars[i]];
    }

    return chars.join('');
}

export async function fetchEmployeeDetail(
    userId: number,
    signal?: AbortSignal,
): Promise<EmployeeProfileDetail> {
    const res = await fetch(`/admin/employees/${userId}`, {
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
        },
        signal,
    });

    const data = (await res
        .json()
        .catch(() => ({}))) as EmployeeProfileDetail & {
        message?: string;
    };

    if (!res.ok) {
        throw new Error(data.message ?? 'Gagal memuat detail profil karyawan.');
    }

    return data;
}
