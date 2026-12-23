<script module lang="ts">
    export type GantiHariOrigin = { source_date: string; deadline_date: string };
    export type GantiHariItem = {
        id: number;
        source_date: string;
        target_date: string;
        reason: string;
        status: 'PENDING' | 'APPROVED' | 'REJECTED' | 'CANCELLED';
        reject_reason: string | null;
        reviewer_name: string | null;
    };
    export type GantiHariProps = {
        eligible_origins: GantiHariOrigin[];
        eligible_target_dates?: string[];
        requests: GantiHariItem[];
    };
</script>

<script lang="ts">
    import { router } from '@inertiajs/svelte';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import { readXsrfToken } from '@/lib/gpsClient';

    let {
        gantiHari,
    }: {
        gantiHari: GantiHariProps | null;
    } = $props();

    let sourceDate = $state('');
    let targetDate = $state('');
    let reason = $state('');
    let busy = $state(false);
    let error = $state<string | null>(null);
    let success = $state<string | null>(null);

    const statusLabel: Record<GantiHariItem['status'], string> = {
        PENDING: 'Menunggu HR',
        APPROVED: 'Disetujui',
        REJECTED: 'Ditolak',
        CANCELLED: 'Dibatalkan',
    };
    const statusTone: Record<GantiHariItem['status'], string> = {
        PENDING: 'border-amber-200 bg-amber-50 text-amber-800',
        APPROVED: 'border-emerald-200 bg-emerald-50 text-emerald-800',
        REJECTED: 'border-red-200 bg-red-50 text-red-700',
        CANCELLED: 'border-border bg-muted text-muted-foreground',
    };

    async function send(url: string, payload?: Record<string, unknown>): Promise<boolean> {
        busy = true;
        error = null;
        success = null;
        try {
            const res = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify(payload ?? {}),
            });
            if (!res.ok) {
                const data = (await res.json().catch(() => ({}))) as {
                    message?: string;
                    errors?: Record<string, string[]>;
                };
                error = (data.errors ? Object.values(data.errors).flat()[0] : undefined) ?? data.message ?? 'Pengajuan gagal diproses.';
                return false;
            }
            return true;
        } catch {
            error = 'Koneksi gagal. Coba lagi.';
            return false;
        } finally {
            busy = false;
        }
    }

    async function submit(event: SubmitEvent): Promise<void> {
        event.preventDefault();
        const ok = await send('/ganti-hari-requests', {
            source_date: sourceDate,
            target_date: targetDate,
            reason,
        });
        if (!ok) return;
        success = 'Pengajuan ganti hari dikirim. Menunggu persetujuan HR.';
        sourceDate = '';
        targetDate = '';
        reason = '';
        router.reload({ only: ['gantiHari'] });
    }

    async function cancel(id: number): Promise<void> {
        if (await send(`/ganti-hari-requests/${id}/cancel`)) {
            router.reload({ only: ['gantiHari'] });
        }
    }
</script>

{#if gantiHari}
    <section class="space-y-3 rounded-2xl border border-border bg-card p-4" aria-labelledby="ganti-hari-title">
        <div>
            <h2 id="ganti-hari-title" class="text-base font-medium text-foreground">Ganti hari</h2>
            <p class="text-xs text-muted-foreground">
                Pernah masuk di hari libur? Ajukan tanggal libur pengganti untuk disetujui HR.
            </p>
        </div>

        {#if gantiHari.eligible_origins.length > 0}
            <form class="grid gap-2 sm:grid-cols-2" onsubmit={submit}>
                <label class="grid gap-1 text-xs font-medium">
                    Hari libur yang dikerjakan
                    <select
                        bind:value={sourceDate}
                        required
                        class="h-9 rounded-[10px] border border-input bg-card px-3 text-xs"
                    >
                        <option value="" disabled>Pilih tanggal</option>
                        {#each gantiHari.eligible_origins as origin (origin.source_date)}
                            <option value={origin.source_date}>
                                {origin.source_date} (batas pengganti {origin.deadline_date})
                            </option>
                        {/each}
                    </select>
                </label>
                <label class="grid gap-1 text-xs font-medium">
                    Tanggal libur pengganti
                    <Input type="date" bind:value={targetDate} required class="h-9 text-xs" />
                </label>
                <label class="grid gap-1 text-xs font-medium sm:col-span-2">
                    Alasan
                    <Input
                        type="text"
                        bind:value={reason}
                        required
                        minlength={3}
                        maxlength={255}
                        placeholder="Contoh: Ganti hari libur 22 November"
                        class="h-9 text-xs"
                    />
                </label>
                <div class="sm:col-span-2">
                    <Button type="submit" size="sm" disabled={busy}>
                        {busy ? 'Mengirim…' : 'Ajukan ganti hari'}
                    </Button>
                </div>
            </form>
        {:else}
            <p class="rounded-xl bg-muted/50 px-3 py-2 text-xs text-muted-foreground">
                Belum ada jadwal masuk di hari libur yang bisa diganti. Form pengajuan muncul setelah HR menyetujui absensi hari libur Anda.
            </p>
        {/if}

        {#if error}
            <div role="alert" class="rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700">{error}</div>
        {/if}
        {#if success}
            <div role="status" class="rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs text-emerald-800">{success}</div>
        {/if}

        {#if gantiHari.requests.length > 0}
            <ul class="divide-y divide-border text-xs">
                {#each gantiHari.requests as item (item.id)}
                    <li class="flex flex-wrap items-center gap-2 py-2">
                        <span class="font-medium tabular-nums">{item.source_date} → libur {item.target_date}</span>
                        <span class="rounded-full border px-2 py-0.5 text-[11px] font-medium {statusTone[item.status]}">
                            {statusLabel[item.status]}
                        </span>
                        {#if item.status === 'REJECTED' && item.reject_reason}
                            <span class="text-muted-foreground">Alasan HR: {item.reject_reason}</span>
                        {/if}
                        {#if item.status === 'PENDING'}
                            <Button size="sm" variant="outline" class="ml-auto h-7 text-xs" disabled={busy} onclick={() => cancel(item.id)}>
                                Batalkan
                            </Button>
                        {/if}
                    </li>
                {/each}
            </ul>
        {/if}
    </section>
{/if}
