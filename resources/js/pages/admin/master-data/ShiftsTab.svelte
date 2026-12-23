<script lang="ts">
    import Pencil from '@lucide/svelte/icons/pencil';
    import Plus from '@lucide/svelte/icons/plus';
    import Power from '@lucide/svelte/icons/power';
    import Trash2 from '@lucide/svelte/icons/trash-2';
    import RowActionMenu, { type RowActionItem } from '@/components/admin/RowActionMenu.svelte';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import ConfirmDeleteModal from './ConfirmDeleteModal.svelte';
    import {
        activeBadge,
        DAY_LABELS,
        type PatternItem,
        type SendJsonFn,
        type ShiftItem,
    } from './shared';

    let {
        shifts,
        patterns,
        activeShifts,
        busy,
        sendJson,
    }: {
        shifts: ShiftItem[];
        patterns: PatternItem[];
        activeShifts: ShiftItem[];
        busy: boolean;
        sendJson: SendJsonFn;
    } = $props();

    function shiftLabel(shiftId: number | null): string {
        if (!shiftId) return 'LIBUR';
        return shifts.find((s) => s.id === shiftId)?.code ?? `#${shiftId}`;
    }

    function buildPatternActions(p: PatternItem): RowActionItem[] {
        const isInactive = !p.is_active;
        const items: RowActionItem[] = [
            {
                label: 'Edit',
                icon: Pencil,
                onclick: () => openPatternModal(p),
            },
        ];
        if (p.is_active) {
            items.push({
                label: 'Nonaktifkan',
                icon: Power,
                variant: 'warning',
                disabled: busy,
                onclick: () =>
                    void sendJson(
                        `/admin/shift-patterns/${p.id}/deactivate`,
                        'POST',
                        {},
                        `Pola ${p.name} dinonaktifkan.`,
                    ),
            });
        } else {
            items.push({
                label: 'Aktifkan',
                icon: Power,
                variant: 'success',
                disabled: busy,
                onclick: () =>
                    void sendJson(
                        `/admin/shift-patterns/${p.id}`,
                        'PATCH',
                        { is_active: true },
                        `Pola ${p.name} diaktifkan kembali.`,
                    ),
            });
        }
        items.push({
            label: 'Hapus Permanen',
            icon: Trash2,
            variant: 'danger',
            disabled: busy || !isInactive,
            disabledReason: !isInactive
                ? 'Nonaktifkan terlebih dahulu sebelum menghapus permanen'
                : undefined,
            separatorBefore: true,
            onclick: () => {
                deleteError = null;
                deletePatternTarget = p;
            },
        });
        return items;
    }

    function buildShiftActions(s: ShiftItem): RowActionItem[] {
        const isInactive = !s.is_active;
        const items: RowActionItem[] = [
            {
                label: 'Edit',
                icon: Pencil,
                onclick: () => openShiftModal(s),
            },
        ];
        if (s.is_active) {
            items.push({
                label: 'Nonaktifkan',
                icon: Power,
                variant: 'warning',
                disabled: busy,
                onclick: () =>
                    void sendJson(
                        `/admin/shifts/${s.id}/deactivate`,
                        'POST',
                        {},
                        `Shift ${s.code} dinonaktifkan.`,
                    ),
            });
        } else {
            items.push({
                label: 'Aktifkan',
                icon: Power,
                variant: 'success',
                disabled: busy,
                onclick: () =>
                    void sendJson(
                        `/admin/shifts/${s.id}`,
                        'PATCH',
                        { is_active: true },
                        `Shift ${s.code} diaktifkan kembali.`,
                    ),
            });
        }
        items.push({
            label: 'Hapus Permanen',
            icon: Trash2,
            variant: 'danger',
            disabled: busy || !isInactive,
            disabledReason: !isInactive
                ? 'Nonaktifkan terlebih dahulu sebelum menghapus permanen'
                : undefined,
            separatorBefore: true,
            onclick: () => {
                deleteError = null;
                deleteShiftTarget = s;
            },
        });
        return items;
    }

    let deleteShiftTarget = $state<ShiftItem | null>(null);
    let deletePatternTarget = $state<PatternItem | null>(null);
    let deleteError = $state<string | null>(null);

    async function confirmDeleteShift() {
        if (!deleteShiftTarget) return;
        const target = deleteShiftTarget;
        deleteError = null;
        const ok = await sendJson(
            `/admin/shifts/${target.id}`,
            'DELETE',
            {},
            `Shift ${target.code} berhasil dihapus permanen.`,
            (msg) => {
                deleteError = msg;
            },
        );
        if (ok) deleteShiftTarget = null;
    }

    async function confirmDeletePattern() {
        if (!deletePatternTarget) return;
        const target = deletePatternTarget;
        deleteError = null;
        const ok = await sendJson(
            `/admin/shift-patterns/${target.id}`,
            'DELETE',
            {},
            `Pola jadwal ${target.name} berhasil dihapus permanen.`,
            (msg) => {
                deleteError = msg;
            },
        );
        if (ok) deletePatternTarget = null;
    }

    // Shift Modal State
    let modalError = $state<string | null>(null);
    let shiftModalOpen = $state(false);
    let editingShift = $state<ShiftItem | null>(null);
    let sCode = $state('');
    let sName = $state('');
    let sStart = $state('08:00');
    let sEnd = $state('16:00');
    let sGrace = $state(10);
    let sAutoClose = $state(5);

    function openShiftModal(s: ShiftItem | null) {
        editingShift = s;
        sCode = s?.code ?? '';
        sName = s?.name ?? '';
        sStart = s ? s.start_time.slice(0, 5) : '08:00';
        sEnd = s ? s.end_time.slice(0, 5) : '16:00';
        sGrace = s?.grace_period_minutes ?? 10;
        sAutoClose = s?.auto_close_hours ?? 5;
        modalError = null;
        shiftModalOpen = true;
    }

    async function submitShift() {
        modalError = null;
        const payload = {
            code: sCode.trim().toUpperCase(),
            name: sName.trim(),
            start_time: sStart,
            end_time: sEnd,
            grace_period_minutes: Number(sGrace),
            auto_close_hours: Number(sAutoClose),
        };
        const onErr = (msg: string) => {
            modalError = msg;
        };
        const ok = editingShift
            ? await sendJson(
                  `/admin/shifts/${editingShift.id}`,
                  'PATCH',
                  payload,
                  `Shift ${payload.code} diperbarui.`,
                  onErr,
              )
            : await sendJson(
                  '/admin/shifts',
                  'POST',
                  payload,
                  `Shift ${payload.code} ditambahkan.`,
                  onErr,
              );
        if (ok) shiftModalOpen = false;
    }

    // Shift Pattern Modal State
    let patternModalOpen = $state(false);
    let editingPattern = $state<PatternItem | null>(null);
    let pName = $state('');
    let pDays = $state<(number | '')[]>(['', '', '', '', '', '', '']);

    function openPatternModal(p: PatternItem | null) {
        editingPattern = p;
        pName = p?.name ?? '';
        pDays = [
            p?.mon_shift_id ?? '',
            p?.tue_shift_id ?? '',
            p?.wed_shift_id ?? '',
            p?.thu_shift_id ?? '',
            p?.fri_shift_id ?? '',
            p?.sat_shift_id ?? '',
            p?.sun_shift_id ?? '',
        ];
        modalError = null;
        patternModalOpen = true;
    }

    async function submitPattern() {
        modalError = null;
        const toId = (v: number | '') => (v === '' ? null : Number(v));
        const payload = {
            name: pName.trim(),
            mon_shift_id: toId(pDays[0]),
            tue_shift_id: toId(pDays[1]),
            wed_shift_id: toId(pDays[2]),
            thu_shift_id: toId(pDays[3]),
            fri_shift_id: toId(pDays[4]),
            sat_shift_id: toId(pDays[5]),
            sun_shift_id: toId(pDays[6]),
        };
        const onErr = (msg: string) => {
            modalError = msg;
        };
        const ok = editingPattern
            ? await sendJson(
                  `/admin/shift-patterns/${editingPattern.id}`,
                  'PATCH',
                  payload,
                  'Pola jadwal diperbarui & jadwal 90 hari karyawan terkait disinkronkan.',
                  onErr,
              )
            : await sendJson(
                  '/admin/shift-patterns',
                  'POST',
                  payload,
                  'Pola jadwal baru berhasil ditambahkan.',
                  onErr,
              );
        if (ok) patternModalOpen = false;
    }
</script>

<div class="space-y-4">
    <section class="rounded-2xl border border-border bg-card">
        <div class="flex items-center justify-between border-b border-border p-3">
            <div>
                <h2 class="text-sm font-semibold">Pola Jadwal Mingguan</h2>
                <p class="text-[11px] text-muted-foreground">
                    Mengubah pola jadwal otomatis memperbarui jadwal kerja karyawan. Jadwal khusus per tanggal tidak ikut tertimpa.
                </p>
            </div>
            <Button
                size="sm"
                class="h-8 cursor-pointer bg-primary text-xs text-primary-foreground hover:bg-[#4E2E17] dark:hover:bg-primary/90"
                onclick={() => openPatternModal(null)}
            >
                <Plus class="mr-1 size-3.5" /> Tambah Pola
            </Button>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-[13px]">
                <thead class="h-10 bg-background text-xs font-medium text-muted-foreground">
                    <tr>
                        <th class="px-2.5">Nama Pola</th>
                        <th class="px-2.5">Sen</th>
                        <th class="px-2.5">Sel</th>
                        <th class="px-2.5">Rab</th>
                        <th class="px-2.5">Kam</th>
                        <th class="px-2.5">Jum</th>
                        <th class="px-2.5">Sab</th>
                        <th class="px-2.5">Min</th>
                        <th class="px-2.5">Status</th>
                        <th class="px-2.5 text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    {#each patterns as p (p.id)}
                        <tr class="hover:bg-muted/40">
                            <td class="px-2.5 py-2 font-medium">{p.name}</td>
                            {#each [p.mon_shift_id, p.tue_shift_id, p.wed_shift_id, p.thu_shift_id, p.fri_shift_id, p.sat_shift_id, p.sun_shift_id] as sid, i (i)}
                                <td class="px-2 py-2 font-mono text-[11px] tabular-nums">
                                    <span class={sid ? 'text-foreground' : 'text-muted-foreground/60'}>
                                        {shiftLabel(sid)}
                                    </span>
                                </td>
                            {/each}
                            <td class="px-2.5 py-2">
                                <span class={activeBadge(p.is_active)}>
                                    {p.is_active ? 'AKTIF' : 'NONAKTIF'}
                                </span>
                            </td>
                            <td class="px-2.5 py-2 text-right whitespace-nowrap">
                                <RowActionMenu items={buildPatternActions(p)} />
                            </td>
                        </tr>
                    {/each}
                </tbody>
            </table>
        </div>
    </section>

    <section class="rounded-2xl border border-border bg-card">
        <div class="flex items-center justify-between border-b border-border p-3">
            <h2 class="text-sm font-semibold">Master Jam Shift</h2>
            <Button
                size="sm"
                class="h-8 cursor-pointer bg-primary text-xs text-primary-foreground hover:bg-[#4E2E17] dark:hover:bg-primary/90"
                onclick={() => openShiftModal(null)}
            >
                <Plus class="mr-1 size-3.5" /> Tambah Shift
            </Button>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-[13px]">
                <thead class="h-10 bg-background text-xs font-medium text-muted-foreground">
                    <tr>
                        <th class="px-2.5">Kode</th>
                        <th class="px-2.5">Nama Shift</th>
                        <th class="px-2.5">Jam Kerja</th>
                        <th class="px-2.5">Toleransi</th>
                        <th class="px-2.5">Tutup Otomatis</th>
                        <th class="px-2.5">Status</th>
                        <th class="px-2.5 text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    {#each shifts as s (s.id)}
                        <tr class="hover:bg-muted/40">
                            <td class="px-2.5 py-2 font-mono font-semibold tabular-nums">{s.code}</td>
                            <td class="px-2.5 py-2">{s.name}</td>
                            <td class="px-2.5 py-2 font-mono text-xs tabular-nums">
                                {s.start_time.slice(0, 5)} – {s.end_time.slice(0, 5)}
                            </td>
                            <td class="px-2.5 py-2 font-mono text-xs tabular-nums">{s.grace_period_minutes} mnt</td>
                            <td class="px-2.5 py-2 font-mono text-xs tabular-nums">{s.auto_close_hours} jam</td>
                            <td class="px-2.5 py-2">
                                <span class={activeBadge(s.is_active)}>
                                    {s.is_active ? 'AKTIF' : 'NONAKTIF'}
                                </span>
                            </td>
                            <td class="px-2.5 py-2 text-right whitespace-nowrap">
                                <RowActionMenu items={buildShiftActions(s)} />
                            </td>
                        </tr>
                    {/each}
                </tbody>
            </table>
        </div>
    </section>
</div>

{#if shiftModalOpen}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="w-full max-w-md rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">{editingShift ? `Edit Shift ${editingShift.code}` : 'Tambah Shift Baru'}</h3>
            <div class="mt-3 grid gap-2.5 text-xs md:grid-cols-2">
                <label class="block">
                    <span class="mb-1 block font-medium">Kode Shift</span>
                    <Input bind:value={sCode} placeholder="JWD" class="h-8 text-xs uppercase" />
                </label>
                <label class="block">
                    <span class="mb-1 block font-medium">Nama Shift</span>
                    <Input bind:value={sName} placeholder="Jakarta Weekday" class="h-8 text-xs" />
                </label>
                <label class="block">
                    <span class="mb-1 block font-medium">Jam Masuk</span>
                    <Input bind:value={sStart} type="time" class="h-8 text-xs" />
                </label>
                <label class="block">
                    <span class="mb-1 block font-medium">Jam Pulang</span>
                    <Input bind:value={sEnd} type="time" class="h-8 text-xs" />
                </label>
                <label class="block">
                    <span class="mb-1 block font-medium">Toleransi Telat (Menit)</span>
                    <Input bind:value={sGrace} type="number" class="h-8 text-xs" />
                </label>
                <label class="block">
                    <span class="mb-1 block font-medium">Batas Tutup Otomatis (Jam)</span>
                    <Input bind:value={sAutoClose} type="number" class="h-8 text-xs" />
                </label>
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
                        shiftModalOpen = false;
                        modalError = null;
                    }}
                >
                    Batal
                </Button>
                <Button size="sm" disabled={busy} class="bg-primary text-primary-foreground hover:bg-[#4E2E17] dark:hover:bg-primary/90" onclick={submitShift}>
                    Simpan
                </Button>
            </div>
        </div>
    </div>
{/if}

{#if patternModalOpen}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="w-full max-w-md rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">{editingPattern ? 'Edit Pola Jadwal' : 'Tambah Pola Jadwal'}</h3>
            <div class="mt-3 space-y-2 text-xs">
                <label class="block">
                    <span class="mb-1 block font-medium">Nama Pola</span>
                    <Input bind:value={pName} placeholder="Office Jakarta 5 Hari" class="h-8 text-xs" />
                </label>
                <div class="grid grid-cols-2 gap-2">
                    {#each DAY_LABELS as day, i (day)}
                        <label class="block">
                            <span class="mb-0.5 block font-medium">{day}</span>
                            <select bind:value={pDays[i]} class="h-8 w-full rounded-md border border-input bg-background px-2 text-xs text-foreground">
                                <option value="">LIBUR</option>
                                {#each activeShifts as s (s.id)}
                                    <option value={s.id}>{s.code} ({s.start_time.slice(0, 5)}-{s.end_time.slice(0, 5)})</option>
                                {/each}
                            </select>
                        </label>
                    {/each}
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
                        patternModalOpen = false;
                        modalError = null;
                    }}
                >
                    Batal
                </Button>
                <Button size="sm" disabled={busy} class="bg-primary text-primary-foreground hover:bg-[#4E2E17] dark:hover:bg-primary/90" onclick={submitPattern}>
                    Simpan Pola
                </Button>
            </div>
        </div>
    </div>
{/if}

<ConfirmDeleteModal
    open={deleteShiftTarget !== null}
    title="Hapus Permanen Jam Shift?"
    itemLabel="Jam Shift"
    itemName={deleteShiftTarget ? `${deleteShiftTarget.code} — ${deleteShiftTarget.name}` : ''}
    {busy}
    error={deleteError}
    onCancel={() => {
        deleteShiftTarget = null;
        deleteError = null;
    }}
    onConfirm={() => void confirmDeleteShift()}
/>

<ConfirmDeleteModal
    open={deletePatternTarget !== null}
    title="Hapus Permanen Pola Jadwal?"
    itemLabel="Pola Jadwal"
    itemName={deletePatternTarget?.name ?? ''}
    {busy}
    error={deleteError}
    onCancel={() => {
        deletePatternTarget = null;
        deleteError = null;
    }}
    onConfirm={() => void confirmDeletePattern()}
/>
