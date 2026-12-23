<script lang="ts">
    import { page, router } from '@inertiajs/svelte';
    import { onMount } from 'svelte';

    const FOCUSABLE =
        'button:not([disabled]), a[href], input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';
    const CANCEL_TEXT = /^(batal|tutup|close|cancel)$/i;
    const CANCEL_LABEL = /^(tutup|close)/i;

    type NavMap = Record<string, { href: string; label: string }>;

    const HR_NAV: NavMap = {
        d: { href: '/admin/dashboard', label: 'Dashboard Rekap' },
        r: { href: '/admin/rekap-harian', label: 'Rekap Harian' },
        p: { href: '/admin/leaves', label: 'Pengajuan' },
        e: { href: '/admin/employees', label: 'Profil Karyawan' },
        m: { href: '/admin/master-data', label: 'Data Master' },
    };
    const EMPLOYEE_NAV: NavMap = {
        a: { href: '/attendance/office', label: 'Absen' },
        p: { href: '/leave', label: 'Pengajuan' },
        h: { href: '/attendance/history', label: 'Riwayat' },
        u: { href: '/settings/profile', label: 'Profil' },
    };

    const role = $derived(page.props.auth?.user?.role ?? 'EMPLOYEE');
    const nav = $derived(role === 'HR_ADMIN' ? HR_NAV : EMPLOYEE_NAV);

    let helpOpen = $state(false);
    let pendingG = false;
    let pendingTimer: ReturnType<typeof setTimeout> | undefined;

    function isVisible(el: Element): boolean {
        return el.getClientRects().length > 0;
    }

    function isTyping(target: EventTarget | null): boolean {
        if (!(target instanceof HTMLElement)) return false;
        if (target.isContentEditable) return true;
        if (target instanceof HTMLTextAreaElement || target instanceof HTMLSelectElement) return true;
        if (target instanceof HTMLInputElement) {
            return !['checkbox', 'radio', 'button', 'submit', 'reset', 'file'].includes(target.type);
        }
        return false;
    }

    function topDialog(): HTMLElement | null {
        const all = Array.from(document.querySelectorAll<HTMLElement>('[role="dialog"][aria-modal="true"]'));
        return all.at(-1) ?? null;
    }

    function dialogScope(dialog: HTMLElement): HTMLElement {
        return dialog.closest<HTMLElement>('.fixed') ?? dialog;
    }

    function isCancelButton(button: HTMLButtonElement): boolean {
        return (
            CANCEL_TEXT.test(button.textContent?.trim() ?? '') ||
            CANCEL_LABEL.test(button.getAttribute('aria-label') ?? '')
        );
    }

    function dialogButtons(dialog: HTMLElement): HTMLButtonElement[] {
        return Array.from(dialogScope(dialog).querySelectorAll<HTMLButtonElement>('button')).filter(isVisible);
    }

    function closeDialog(dialog: HTMLElement): void {
        const buttons = dialogButtons(dialog).filter((b) => !b.disabled);
        const target = buttons.find((b) => CANCEL_LABEL.test(b.getAttribute('aria-label') ?? '')) ?? buttons.find(isCancelButton);
        target?.click();
    }

    function confirmDialog(dialog: HTMLElement): void {
        const buttons = dialogButtons(dialog).filter((b) => !b.disabled && !isCancelButton(b));
        buttons.at(-1)?.click();
    }

    function focusables(root: HTMLElement): HTMLElement[] {
        return Array.from(root.querySelectorAll<HTMLElement>(FOCUSABLE)).filter(isVisible);
    }

    function trapTab(event: KeyboardEvent, dialog: HTMLElement): void {
        const items = focusables(dialog);
        if (items.length === 0) return;
        const first = items[0];
        const last = items[items.length - 1];
        const active = document.activeElement;
        if (!(active instanceof HTMLElement) || !dialog.contains(active)) {
            event.preventDefault();
            (event.shiftKey ? last : first).focus();
        } else if (event.shiftKey && active === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && active === last) {
            event.preventDefault();
            first.focus();
        }
    }

    function activeTabs(): { tabs: HTMLElement[]; index: number } | null {
        const list = Array.from(document.querySelectorAll<HTMLElement>('[role="tablist"]')).find(isVisible);
        if (!list) return null;
        const tabs = Array.from(list.querySelectorAll<HTMLElement>('[role="tab"]')).filter(isVisible);
        if (tabs.length === 0) return null;
        const index = tabs.findIndex((t) => t.getAttribute('aria-selected') === 'true');
        return { tabs, index: index < 0 ? 0 : index };
    }

    function selectTab(tab: HTMLElement | undefined): boolean {
        if (!tab) return false;
        tab.click();
        tab.focus();
        return true;
    }

    function focusSearch(): boolean {
        const inputs = Array.from(document.querySelectorAll<HTMLInputElement>('input[placeholder^="Cari"]')).filter(isVisible);
        const target = inputs.find((i) => !i.closest('header')) ?? inputs[0];
        if (!target) return false;
        target.focus();
        target.select();
        return true;
    }

    function handleKeydown(event: KeyboardEvent): void {
        if (event.defaultPrevented || event.isComposing) return;
        const dialog = topDialog();
        const target = event.target;

        if (dialog) {
            if (event.key === 'Escape') {
                event.preventDefault();
                closeDialog(dialog);
            } else if (event.key === 'Tab') {
                trapTab(event, dialog);
            } else if (event.key === 'Enter' && !event.shiftKey && !event.altKey) {
                const inDialog = target instanceof HTMLElement && dialog.contains(target);
                const singleLine =
                    target instanceof HTMLInputElement &&
                    !['checkbox', 'radio', 'button', 'submit', 'file'].includes(target.type) &&
                    !target.closest('form');
                if (inDialog && (event.ctrlKey || event.metaKey || singleLine)) {
                    event.preventDefault();
                    confirmDialog(dialog);
                }
            }
            return;
        }

        if (target instanceof HTMLElement && target.getAttribute('role') === 'tab' && (event.key === 'ArrowRight' || event.key === 'ArrowLeft')) {
            const ctx = activeTabs();
            if (ctx) {
                const current = ctx.tabs.indexOf(target);
                const step = event.key === 'ArrowRight' ? 1 : -1;
                event.preventDefault();
                selectTab(ctx.tabs[(current + step + ctx.tabs.length) % ctx.tabs.length]);
                return;
            }
        }

        if (event.altKey && !event.ctrlKey && !event.metaKey && /^[1-9]$/.test(event.key)) {
            if (selectTab(activeTabs()?.tabs[Number(event.key) - 1])) event.preventDefault();
            return;
        }

        if (event.ctrlKey || event.metaKey || event.altKey || isTyping(target)) return;

        if (pendingG) {
            pendingG = false;
            clearTimeout(pendingTimer);
            const dest = nav[event.key.toLowerCase()];
            if (dest) {
                event.preventDefault();
                router.visit(dest.href);
            }
            return;
        }

        switch (event.key) {
            case 'g':
                pendingG = true;
                pendingTimer = setTimeout(() => (pendingG = false), 1200);
                break;
            case '?':
                event.preventDefault();
                helpOpen = !helpOpen;
                break;
            case '/':
                if (focusSearch()) event.preventDefault();
                break;
            case ']':
            case '[': {
                const ctx = activeTabs();
                if (ctx) {
                    const step = event.key === ']' ? 1 : -1;
                    event.preventDefault();
                    selectTab(ctx.tabs[(ctx.index + step + ctx.tabs.length) % ctx.tabs.length]);
                }
                break;
            }
        }
    }

    onMount(() => {
        let opener: HTMLElement | null = null;
        let current: HTMLElement | null = null;
        let frame = 0;

        const sync = () => {
            frame = 0;
            const dialog = topDialog();
            if (dialog === current) return;
            if (dialog && !current) {
                opener = document.activeElement instanceof HTMLElement ? document.activeElement : null;
            }
            if (dialog) {
                const items = focusables(dialog);
                if (!(document.activeElement instanceof HTMLElement && dialog.contains(document.activeElement))) {
                    (items.find((i) => i.matches('input, textarea, select')) ?? items.find((i) => !isCancelButton(i as HTMLButtonElement)) ?? items[0])?.focus();
                }
            } else if (opener?.isConnected) {
                opener.focus();
                opener = null;
            }
            current = dialog;
        };

        const observer = new MutationObserver(() => {
            if (frame === 0) frame = requestAnimationFrame(sync);
        });
        observer.observe(document.body, { childList: true, subtree: true });

        return () => {
            observer.disconnect();
            cancelAnimationFrame(frame);
            clearTimeout(pendingTimer);
        };
    });

    const groups = $derived([
        {
            title: 'Umum',
            rows: [
                ['Ctrl K', 'Cari halaman'],
                ['Ctrl B', 'Buka/tutup sidebar'],
                ['/', 'Fokus ke kolom pencarian halaman'],
                ['?', 'Tampilkan/tutup bantuan ini'],
            ],
        },
        {
            title: 'Pindah halaman (tekan g lalu huruf)',
            rows: Object.entries(nav).map(([key, v]) => [`g ${key}`, v.label]),
        },
        {
            title: 'Tab di halaman',
            rows: [
                [']  /  [', 'Tab berikutnya / sebelumnya'],
                ['Alt 1…9', 'Loncat ke tab ke-n'],
                ['←  →', 'Pindah tab saat fokus di tab'],
            ],
        },
        {
            title: 'Dialog',
            rows: [
                ['Esc', 'Tutup dialog'],
                ['Enter', 'Konfirmasi (dari kolom satu baris)'],
                ['Ctrl Enter', 'Konfirmasi dari kolom teks panjang'],
                ['Tab', 'Pindah fokus di dalam dialog'],
            ],
        },
    ]);
</script>

<svelte:window onkeydown={handleKeydown} />

{#if helpOpen}
    <div class="fixed inset-0 z-[60] flex items-center justify-center p-4" role="dialog" aria-modal="true" aria-label="Pintasan keyboard">
        <button type="button" class="fixed inset-0 bg-black/50" aria-label="Tutup" onclick={() => (helpOpen = false)}></button>
        <div class="relative w-full max-w-lg rounded-lg border border-border bg-card p-4 shadow-lg">
            <div class="flex items-center justify-between border-b border-border pb-2">
                <h2 class="text-sm font-semibold text-foreground">Pintasan keyboard</h2>
                <button type="button" class="cursor-pointer rounded px-2 py-1 text-xs text-muted-foreground hover:bg-muted" onclick={() => (helpOpen = false)}>Tutup</button>
            </div>
            <div class="mt-3 grid max-h-[70vh] gap-4 overflow-y-auto sm:grid-cols-2">
                {#each groups as group (group.title)}
                    <section>
                        <h3 class="mb-1.5 text-xs font-semibold text-foreground">{group.title}</h3>
                        <dl class="space-y-1">
                            {#each group.rows as [keys, label] (keys)}
                                <div class="flex items-center justify-between gap-3 text-xs">
                                    <dt class="text-muted-foreground">{label}</dt>
                                    <dd><kbd class="rounded border border-border bg-muted px-1.5 py-0.5 font-mono text-[11px] whitespace-nowrap text-foreground">{keys}</kbd></dd>
                                </div>
                            {/each}
                        </dl>
                    </section>
                {/each}
            </div>
            <p class="mt-3 text-[11px] text-muted-foreground">Pintasan satu huruf tidak aktif saat mengetik di kolom isian. Ctrl+Tab adalah pintasan browser dan tidak bisa dipakai website.</p>
        </div>
    </div>
{/if}
