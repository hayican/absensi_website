<script module lang="ts">
    export const layout = {
        breadcrumbs: [
            {
                title: 'Mapping Kode',
                href: '/admin/export-mapping',
            },
        ],
    };
</script>

<script lang="ts">
    import { Link, router } from '@inertiajs/svelte';
    import Save from '@lucide/svelte/icons/save';
    import AppHead from '@/components/AppHead.svelte';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import { readXsrfToken } from '@/lib/gpsClient';

    type MappingItem = {
        id: number;
        mapping_key: string;
        mapping_value: string;
        description: string | null;
        updated_at: string;
        updater?: { id: number; nik: string; name: string } | null;
    };

    let { mappings }: { mappings: MappingItem[] } = $props();

    let draftValues = $state<Record<number, string>>({});
    let draftDescriptions = $state<Record<number, string>>({});
    let savingId = $state<number | null>(null);
    let errorMsg = $state<string | null>(null);
    let successMsg = $state<string | null>(null);

    $effect(() => {
        const vals: Record<number, string> = {};
        const descs: Record<number, string> = {};
        for (const m of mappings) {
            vals[m.id] = m.mapping_value;
            descs[m.id] = m.description ?? '';
        }
        draftValues = vals;
        draftDescriptions = descs;
    });

    const keyLabels: Record<string, string> = {
        attendance_present: 'Hadir',
        attendance_late: 'Terlambat',
        attendance_absent: 'Alpa',
        attendance_offday: 'Libur',
        attendance_ganti_hari: 'Libur Ganti Hari',
        attendance_overtime_offday: 'Masuk di Hari Libur',
        attendance_not_checked_in: 'Belum Absen',
        timeoff_annual: 'Cuti Tahunan',
        timeoff_collective: 'Cuti Bersama (masa kerja ≥ 1 tahun)',
        timeoff_collective_unpaid: 'Cuti Bersama (< 1 tahun)',
        timeoff_izin: 'Izin',
        timeoff_sakit: 'Sakit',
    };

    const groups = $derived([
        {
            title: 'Kehadiran',
            subtitle: 'Dipakai langsung pada kolom Status Kehadiran (Hadir, Terlambat, Alpa, Libur, Masuk di Hari Libur, Belum Absen).',
            items: mappings.filter(
                (m) =>
                    m.mapping_key.startsWith('attendance_') &&
                    m.mapping_key !== 'attendance_ganti_hari',
            ),
        },
        {
            title: 'Ketidakhadiran',
            subtitle: 'Dipakai langsung pada kolom Status Kehadiran untuk cuti, izin, sakit, dan libur ganti hari.',
            items: mappings.filter(
                (m) =>
                    m.mapping_key.startsWith('timeoff_') ||
                    m.mapping_key === 'attendance_ganti_hari',
            ),
        },
    ]);

    function isDirty(m: MappingItem): boolean {
        return (
            (draftValues[m.id] ?? m.mapping_value) !== m.mapping_value ||
            (draftDescriptions[m.id] ?? (m.description ?? '')) !== (m.description ?? '')
        );
    }

    async function saveMapping(m: MappingItem) {
        savingId = m.id;
        errorMsg = null;
        successMsg = null;
        try {
            const res = await fetch(`/admin/export-mapping/${m.id}`, {
                method: 'PATCH',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify({
                    mapping_value: draftValues[m.id] ?? m.mapping_value,
                    description: draftDescriptions[m.id] ?? m.description,
                }),
            });

            const data = (await res.json().catch(() => ({}))) as {
                message?: string;
                errors?: Record<string, string[]>;
            };

            if (!res.ok) {
                const firstErr = data.errors ? Object.values(data.errors).flat()[0] : null;
                errorMsg = firstErr || data.message || 'Gagal menyimpan mapping kode ekspor.';
                return;
            }

            const label = keyLabels[m.mapping_key] ?? m.mapping_key;
            successMsg = `Pengaturan "${label}" berhasil disimpan dan dicatat ke riwayat audit.`;
            router.reload();
        } catch {
            errorMsg = 'Koneksi bermasalah. Gagal menyimpan mapping kode ekspor.';
        } finally {
            savingId = null;
        }
    }
</script>

<AppHead title="Mapping Kode" />

<div class="space-y-5 p-6 text-foreground">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl leading-8 font-medium text-foreground">
                Mapping kode
            </h1>
            <p class="mt-1 text-xs text-muted-foreground">
                Pengaturan di bawah dipakai langsung pada kolom Status Kehadiran serta Masuk Hari Libur &amp; Pulang Hari Libur (pratinjau maupun unduhan Excel). Semua perubahan tercatat di riwayat audit.
            </p>
        </div>
        <Link
            href="/admin/rekap-harian"
            class="inline-flex h-10 items-center rounded-[10px] border border-border bg-card px-4 text-xs font-medium text-foreground transition-colors hover:bg-muted"
        >
            Rekap harian &amp; ekspor
        </Link>
    </div>

    {#if errorMsg}
        <div class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300">
            {errorMsg}
        </div>
    {/if}
    {#if successMsg}
        <div class="rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300">
            {successMsg}
        </div>
    {/if}

    <div class="space-y-4">
        {#each groups as group (group.title)}
            <section class="rounded-2xl border border-border bg-card">
                <div class="border-b border-border px-5 py-4">
                    <h2 class="text-base font-medium text-foreground">{group.title}</h2>
                    <p class="mt-0.5 text-xs text-muted-foreground">{group.subtitle}</p>
                </div>

                <div class="divide-y divide-border">
                    {#each group.items as m (m.id)}
                        {@const dirty = isDirty(m)}
                        <div class="flex flex-wrap items-center justify-between gap-4 px-5 py-4 text-sm">
                            <div class="min-w-64 flex-1 space-y-2">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-medium text-foreground">
                                        {keyLabels[m.mapping_key] ?? m.mapping_key}
                                    </span>
                                    {#if dirty}
                                        <span class="rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300">
                                            Belum disimpan
                                        </span>
                                    {/if}
                                </div>
                                <Input
                                    bind:value={draftDescriptions[m.id]}
                                    placeholder="Catatan singkat (opsional)"
                                    class="h-9 max-w-md rounded-[10px] bg-background text-xs text-foreground"
                                />
                                {#if m.updater}
                                    <p class="text-[11px] text-muted-foreground">
                                        Diubah oleh <span class="tabular-nums">{m.updater.nik}</span> ({m.updater.name})
                                    </p>
                                {/if}
                            </div>

                            <div class="flex items-center gap-2.5">
                                <Input
                                    aria-label={keyLabels[m.mapping_key] ?? m.mapping_key}
                                    bind:value={draftValues[m.id]}
                                    class="h-9 w-32 rounded-[10px] bg-background text-center text-xs font-medium tabular-nums"
                                />

                                <Button
                                    size="sm"
                                    disabled={savingId !== null || !dirty}
                                    class="h-9 cursor-pointer rounded-[10px] bg-primary px-3.5 text-xs font-medium text-primary-foreground hover:bg-[#4E2E17] dark:hover:bg-primary/90"
                                    onclick={() => saveMapping(m)}
                                >
                                    <Save class="mr-1.5 size-3.5" strokeWidth={1.5} />
                                    {savingId === m.id ? 'Menyimpan…' : 'Simpan'}
                                </Button>
                            </div>
                        </div>
                    {/each}
                </div>
            </section>
        {/each}
    </div>
</div>
