import { router } from '@inertiajs/svelte';
import { readXsrfToken } from '@/lib/gpsClient';

export type AppNotification = {
    id: string;
    title: string;
    message: string;
    read: boolean;
    url: string | null;
    created_at: string | null;
};

export type NotificationActionResult = {
    ok: boolean;
    status: number;
    message?: string;
};

const inFlightEndpoints = new Set<string>();

function notificationErrorMessage(status: number): string {
    if (status === 419) {
        return 'Sesi berakhir. Silakan muat ulang halaman.';
    }
    if (status === 429) {
        return 'Terlalu banyak permintaan. Tunggu sebentar lalu coba lagi.';
    }
    if (status === 404) {
        return 'Notifikasi tidak ditemukan.';
    }
    if (status >= 500) {
        return 'Terjadi kesalahan server. Coba lagi nanti.';
    }
    if (status === 0) {
        return 'Koneksi gagal. Periksa jaringan lalu coba lagi.';
    }
    return `Gagal memproses notifikasi (${status}).`;
}

async function postNotificationAction(
    endpoint: string,
): Promise<NotificationActionResult> {
    if (inFlightEndpoints.has(endpoint)) {
        return { ok: false, status: 0 };
    }

    inFlightEndpoints.add(endpoint);

    try {
        const res = await fetch(endpoint, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-XSRF-TOKEN': readXsrfToken(),
            },
        });

        if (!res.ok) {
            if (res.status === 404) {
                router.reload({
                    only: ['notifications', 'unreadNotifications'],
                });
            }

            return {
                ok: false,
                status: res.status,
                message: notificationErrorMessage(res.status),
            };
        }

        router.reload({ only: ['notifications', 'unreadNotifications'] });
        return { ok: true, status: res.status };
    } catch {
        return {
            ok: false,
            status: 0,
            message: notificationErrorMessage(0),
        };
    } finally {
        inFlightEndpoints.delete(endpoint);
    }
}

export function markNotificationRead(
    id: string,
): Promise<NotificationActionResult> {
    return postNotificationAction(
        `/notifications/${encodeURIComponent(id)}/read`,
    );
}

export function markAllNotificationsRead(): Promise<NotificationActionResult> {
    return postNotificationAction('/notifications/read-all');
}

export function formatNotificationTime(iso: string | null): string {
    if (!iso) {
        return '';
    }

    const parsed = new Date(iso);
    const ms = parsed.getTime();
    if (Number.isNaN(ms)) {
        return '';
    }

    const diffSec = Math.max(0, Math.floor((Date.now() - ms) / 1000));
    if (diffSec < 60) {
        return 'Baru saja';
    }

    const diffMin = Math.floor(diffSec / 60);
    if (diffMin < 60) {
        return `${diffMin} mnt lalu`;
    }

    const diffHours = Math.floor(diffMin / 60);
    if (diffHours < 24) {
        return `${diffHours} jam lalu`;
    }

    return new Intl.DateTimeFormat('id-ID', {
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    }).format(parsed);
}
