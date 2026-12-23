<script module lang="ts">
    export const layout = {
        title: 'Persetujuan data pribadi',
        description:
            'Tinjau data yang dipakai untuk pencatatan kehadiran Anda di PT. Nusantara Demo.',
    };
</script>

<script lang="ts">
    import { Link, router } from '@inertiajs/svelte';
    import ArrowLeft from '@lucide/svelte/icons/arrow-left';
    import Camera from '@lucide/svelte/icons/camera';
    import CheckCircle2 from '@lucide/svelte/icons/check-circle-2';
    import FileText from '@lucide/svelte/icons/file-text';
    import MapPin from '@lucide/svelte/icons/map-pin';
    import AppHead from '@/components/AppHead.svelte';
    import { Button } from '@/components/ui/button';
    import { Spinner } from '@/components/ui/spinner';

    let {
        readOnly = false,
        consentedAt = null,
    }: {
        readOnly?: boolean;
        consentedAt?: string | null;
    } = $props();

    const formattedConsentedAt = $derived.by(() => {
        if (!consentedAt) return null;
        const parsed = new Date(consentedAt);
        if (Number.isNaN(parsed.getTime())) return consentedAt;
        return new Intl.DateTimeFormat('id-ID', {
            dateStyle: 'long',
            timeStyle: 'short',
        }).format(parsed);
    });

    let processingAction = $state<'accept' | 'decline' | null>(null);
    const processing = $derived(processingAction !== null);

    const consentItems = [
        {
            icon: MapPin,
            title: 'Lokasi GPS',
            detail: 'Dipakai saat absen kantor atau kunjungan toko.',
        },
        {
            icon: Camera,
            title: 'Foto kamera langsung',
            detail: 'Diambil langsung sebagai bukti kehadiran.',
        },
        {
            icon: FileText,
            title: 'Surat dokter (SKD)',
            detail: 'Hanya saat Anda mengajukan izin sakit.',
        },
    ];

    function acceptConsent() {
        processingAction = 'accept';
        router.post(
            '/consent/accept',
            {},
            {
                onFinish: () => {
                    processingAction = null;
                },
            },
        );
    }

    function declineConsent() {
        processingAction = 'decline';
        router.post(
            '/consent/decline',
            {},
            {
                onFinish: () => {
                    processingAction = null;
                },
            },
        );
    }
</script>

<AppHead title="Persetujuan UU PDP" />

<div class="flex flex-col gap-6">
    {#if readOnly}
        <div
            class="flex items-start gap-3 rounded-2xl border border-emerald-200 bg-emerald-50 p-4 text-emerald-900 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-200"
        >
            <CheckCircle2 class="mt-0.5 size-5 shrink-0 text-emerald-600 dark:text-emerald-400" strokeWidth={1.75} />
            <div class="min-w-0">
                <p class="text-sm font-semibold">Persetujuan sudah aktif</p>
                <p class="mt-0.5 text-xs leading-5 text-emerald-800/90 dark:text-emerald-300/90">
                    {#if formattedConsentedAt}
                        Anda telah menyetujui kebijakan akses kamera, lokasi GPS, dan data kehadiran pada <span class="font-medium">{formattedConsentedAt}</span>.
                    {:else}
                        Anda telah menyetujui kebijakan akses kamera, lokasi GPS, dan data kehadiran.
                    {/if}
                </p>
            </div>
        </div>
    {/if}

    <ul
        class="divide-y divide-border rounded-2xl border border-border bg-card"
    >
        {#each consentItems as item (item.title)}
            <li class="flex items-start gap-3 p-4">
                <span
                    class="flex size-9 shrink-0 items-center justify-center rounded-[10px] bg-muted text-muted-foreground"
                >
                    <item.icon class="size-[18px]" strokeWidth={1.5} />
                </span>
                <div class="min-w-0">
                    <p class="text-sm leading-5 font-medium text-foreground">
                        {item.title}
                    </p>
                    <p class="mt-0.5 text-xs leading-5 text-muted-foreground">
                        {item.detail}
                    </p>
                </div>
            </li>
        {/each}
    </ul>

    <p class="text-xs leading-5 text-muted-foreground">
        Data dikelola sesuai UU PDP dan hanya digunakan untuk keperluan absensi
        serta administrasi HR PT. Nusantara Demo.
    </p>

    {#if readOnly}
        <Link
            href="/dashboard"
            class="inline-flex h-12 w-full items-center justify-center gap-2 rounded-[10px] bg-primary px-4 text-sm font-medium text-primary-foreground transition-colors hover:bg-[#4E2E17] dark:hover:bg-primary/90"
        >
            <ArrowLeft class="size-4" strokeWidth={1.75} />
            <span>Kembali</span>
        </Link>
    {:else}
        <div class="flex flex-col gap-3">
            <Button
                type="button"
                class="h-14 w-full rounded-[10px] bg-primary text-base font-medium text-primary-foreground transition-colors hover:bg-[#4E2E17] dark:hover:bg-primary/90"
                disabled={processing}
                onclick={acceptConsent}
            >
                {#if processingAction === 'accept'}<Spinner />{/if}
                Setuju &amp; Lanjutkan
            </Button>

            <Button
                type="button"
                variant="outline"
                class="h-12 w-full rounded-[10px] border-border bg-transparent text-sm font-medium text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                disabled={processing}
                onclick={declineConsent}
            >
                {#if processingAction === 'decline'}<Spinner />{/if}
                Tolak &amp; Keluar
            </Button>
        </div>
    {/if}
</div>
