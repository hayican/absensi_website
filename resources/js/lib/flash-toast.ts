import { router } from '@inertiajs/svelte';
import { notify } from '@/lib/statusNotify.svelte';
import type { FlashToast } from '@/types/ui';

export function initializeFlashToast(): void {
    router.on('flash', (event) => {
        const flash = (event as CustomEvent).detail?.flash;
        const data = flash?.toast as FlashToast | undefined;

        if (!data) {
            return;
        }

        if (data.type === 'error' || data.type === 'warning') {
            notify.error(
                data.type === 'warning' ? 'Perhatian' : 'Gagal',
                data.message,
            );
            return;
        }

        notify.success(
            data.type === 'info' ? 'Informasi' : 'Berhasil',
            data.message,
        );
    });
}
