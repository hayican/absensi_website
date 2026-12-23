<script lang="ts">
    import Pencil from '@lucide/svelte/icons/pencil';
    import Plus from '@lucide/svelte/icons/plus';
    import Trash2 from '@lucide/svelte/icons/trash-2';
    import RowActionMenu, { type RowActionItem } from '@/components/admin/RowActionMenu.svelte';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import { todayIsoDate } from '@/lib/timezone';
    import {
        BADGE_BASE,
        type HolidayItem,
        type JsonResponseData,
        type LocationItem,
        type SendJsonFn,
    } from './shared';

    let {
        holidays,
        offices,
        activeOffices,
        busy,
        sendJson,
    }: {
        holidays: HolidayItem[];
        offices: LocationItem[];
        activeOffices: LocationItem[];
        busy: boolean;
        sendJson: SendJsonFn;
    } = $props();

    let holidayYearFilter = $state('');
    let holidayModalOpen = $state(false);
    let modalError = $state<string | null>(null);
    let editingHoliday = $state<HolidayItem | null>(null);
    let deleteHolidayTarget = $state<HolidayItem | null>(null);
    let hDate = $state('');
    let hEndDate = $state('');
    let hType = $state<'NATIONAL' | 'LOCAL' | 'COLLECTIVE_LEAVE'>('NATIONAL');
    let hLocationId = $state<number | ''>('');
    let hDesc = $state('');

    const MAX_RANGE_DAYS = 31;

    function diffDaysInclusive(startIso: string, endIso: string): number | null {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(startIso) || !/^\d{4}-\d{2}-\d{2}$/.test(endIso)) {
            return null;
        }
        const [sy, sm, sd] = startIso.split('-').map(Number);
        const [ey, em, ed] = endIso.split('-').map(Number);
        const startMs = Date.UTC(sy, sm - 1, sd);
        const endMs = Date.UTC(ey, em - 1, ed);
        return Math.floor((endMs - startMs) / 86_400_000) + 1;
    }

    const rangeDays = $derived(
        editingHoliday ? 1 : diffDaysInclusive(hDate, hEndDate || hDate),
    );
    const isRangeTooLong = $derived(
        !editingHoliday && rangeDays !== null && rangeDays > MAX_RANGE_DAYS,
    );
    const isRangeReversed = $derived(
        !editingHoliday && rangeDays !== null && rangeDays < 1,
    );
    const isRangeInvalid = $derived(isRangeTooLong || isRangeReversed);

    function handleStartDateChange() {
        if (hDate && (!hEndDate || hEndDate < hDate)) {
            hEndDate = hDate;
        }
    }

    const holidayYears = $derived(
        Array.from(new Set(holidays.map((h) => h.holiday_date.slice(0, 4)))).sort((a, b) =>
            b.localeCompare(a),
        ),
    );

    const effectiveHolidayYear = $derived(
        holidayYears.includes(holidayYearFilter) ? holidayYearFilter : '',
    );

    const filteredHolidays = $derived(
        effectiveHolidayYear === ''
            ? holidays
            : holidays.filter((h) => h.holiday_date.startsWith(effectiveHolidayYear)),
    );

    function holidayTypeBadge(type: HolidayItem['holiday_type']): string {
        if (type === 'COLLECTIVE_LEAVE') {
            return `${BADGE_BASE} border-primary/30 bg-muted text-primary`;
        }
        if (type === 'LOCAL') {
            return `${BADGE_BASE} border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300`;
        }
        return `${BADGE_BASE} border-border bg-muted text-foreground`;
    }

    function holidayTypeLabel(type: HolidayItem['holiday_type']): string {
        if (type === 'COLLECTIVE_LEAVE') return 'Cuti Bersama';
        if (type === 'LOCAL') return 'Cabang Tertentu';
        return 'Nasional';
    }

    function holidaySuccessText(base: string) {
        return (data: JsonResponseData): string => {
            const count = data.recalculated_leave_request_ids?.length ?? 0;
            return count > 0 ? `${base} ${count} pengajuan cuti/izin dihitung ulang.` : base;
        };
    }

    function openHolidayModal(h: HolidayItem | null) {
        editingHoliday = h;
        hDate = h ? h.holiday_date.slice(0, 10) : todayIsoDate();
        hEndDate = hDate;
        hType = h?.holiday_type ?? 'NATIONAL';
        hLocationId = h?.location_id ?? activeOffices[0]?.id ?? '';
        hDesc = h?.description ?? '';
        modalError = null;
        holidayModalOpen = true;
    }

    async function submitHoliday() {
        if (isRangeInvalid) return;
        modalError = null;
        const basePayload = {
            holiday_date: hDate,
            holiday_type: hType,
            location_id: hType === 'LOCAL' && hLocationId !== '' ? Number(hLocationId) : null,
            description: hDesc.trim(),
        };
        const onErr = (msg: string) => {
            modalError = msg;
        };
        const ok = editingHoliday
            ? await sendJson(
                  `/admin/holidays/${editingHoliday.id}`,
                  'PATCH',
                  basePayload,
                  holidaySuccessText(
                      'Hari libur diperbarui & pengajuan cuti/saldo terkait disinkronkan.',
                  ),
                  onErr,
              )
            : await sendJson(
                  '/admin/holidays',
                  'POST',
                  {
                      ...basePayload,
                      end_date: hEndDate || hDate,
                  },
                  (data: JsonResponseData): string => {
                      const created = data.created_count ?? 1;
                      const base =
                          created > 1
                              ? `${created} hari libur ditambahkan & pengajuan cuti/saldo terkait disinkronkan.`
                              : 'Hari libur ditambahkan & pengajuan cuti/saldo terkait disinkronkan.';
                      const recalc = data.recalculated_leave_request_ids?.length ?? 0;
                      return recalc > 0
                          ? `${base} ${recalc} pengajuan cuti/izin dihitung ulang.`
                          : base;
                  },
                  onErr,
              );
        if (ok) holidayModalOpen = false;
    }

    function buildHolidayActions(h: HolidayItem): RowActionItem[] {
        return [
            {
                label: 'Edit',
                icon: Pencil,
                onclick: () => openHolidayModal(h),
            },
            {
                label: 'Hapus',
                icon: Trash2,
                variant: 'danger',
                disabled: busy,
                separatorBefore: true,
                onclick: () => {
                    modalError = null;
                    deleteHolidayTarget = h;
                },
            },
        ];
    }
</script>

<section class="rounded-2xl border border-border bg-card">
    <div class="flex flex-col gap-3 border-b border-border p-3 sm:flex-row sm:items-center sm:justify-between">
        <div class="min-w-0 flex-1">
            <h2 class="text-sm font-semibold text-foreground">
                Kalender Hari Libur &amp; Cuti Bersama
            </h2>
            <p class="mt-0.5 text-[11px] leading-relaxed text-muted-foreground">
                Setiap perubahan otomatis menghitung ulang pengajuan cuti/izin (mulai hari ini). Cuti Bersama hanya memotong saldo karyawan dengan masa kerja &ge; 1 tahun.
            </p>
        </div>
        <div class="flex shrink-0 items-center gap-2">
            <select
                aria-label="Filter tahun hari libur"
                value={effectiveHolidayYear}
                onchange={(e) => (holidayYearFilter = e.currentTarget.value)}
                class="h-8 rounded-md border border-input bg-background px-2.5 text-xs text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
            >
                <option value="">Semua Tahun</option>
                {#each holidayYears as year (year)}
                    <option value={year}>{year}</option>
                {/each}
            </select>
            <Button
                size="sm"
                class="h-8 cursor-pointer rounded-md bg-primary px-3 text-xs text-primary-foreground hover:bg-[#4E2E17] dark:hover:bg-primary/90"
                onclick={() => openHolidayModal(null)}
            >
                <Plus class="mr-1 size-3.5" /> Tambah Hari Libur
            </Button>
        </div>
    </div>
    <div class="overflow-x-auto">
        <table class="w-full text-left text-[13px]">
            <thead class="h-10 bg-background text-xs font-medium text-muted-foreground">
                <tr>
                    <th class="px-2.5">Tanggal</th>
                    <th class="px-2.5">Tipe</th>
                    <th class="px-2.5">Cabang</th>
                    <th class="px-2.5">Keterangan</th>
                    <th class="px-2.5 text-right">Aksi</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                {#if filteredHolidays.length === 0}
                    <tr>
                        <td colspan="5" class="px-3 py-8 text-center text-xs text-muted-foreground">
                            Tidak ada hari libur tercatat untuk filter tahun ini.
                        </td>
                    </tr>
                {/if}
                {#each filteredHolidays as h (h.id)}
                    <tr class="hover:bg-muted/40">
                        <td class="px-2.5 py-2 font-mono text-xs tabular-nums">{h.holiday_date.slice(0, 10)}</td>
                        <td class="px-2.5 py-2">
                            <span class={holidayTypeBadge(h.holiday_type)}>
                                {holidayTypeLabel(h.holiday_type)}
                            </span>
                        </td>
                        <td class="px-2.5 py-2 text-xs text-muted-foreground">{h.location?.name ?? 'Semua Cabang'}</td>
                        <td class="px-2.5 py-2 font-medium text-foreground">{h.description}</td>
                        <td class="px-2.5 py-2 text-right whitespace-nowrap">
                            <RowActionMenu items={buildHolidayActions(h)} />
                        </td>
                    </tr>
                {/each}
            </tbody>
        </table>
    </div>
</section>

{#if holidayModalOpen}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="w-full max-w-md rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">
                {editingHoliday ? 'Edit Hari Libur / Cuti Bersama' : 'Tambah Hari Libur / Cuti Bersama'}
            </h3>
            <div class="mt-3 space-y-2.5 text-xs">
                {#if editingHoliday}
                    <label class="block">
                        <span class="mb-1 block font-medium">Tanggal</span>
                        <Input bind:value={hDate} type="date" class="h-8 text-xs" />
                    </label>
                {:else}
                    <div class="space-y-1.5">
                        <div class="grid grid-cols-2 gap-2.5">
                            <label class="block">
                                <span class="mb-1 block font-medium">Tanggal Mulai</span>
                                <Input
                                    bind:value={hDate}
                                    type="date"
                                    class="h-8 text-xs"
                                    oninput={handleStartDateChange}
                                    onchange={handleStartDateChange}
                                />
                            </label>
                            <label class="block">
                                <span class="mb-1 block font-medium">Tanggal Berakhir</span>
                                <Input
                                    bind:value={hEndDate}
                                    type="date"
                                    min={hDate}
                                    class="h-8 text-xs"
                                />
                            </label>
                        </div>
                        {#if isRangeTooLong}
                            <p class="text-[11px] font-medium text-red-600 dark:text-red-400">
                                Maksimal {MAX_RANGE_DAYS} hari dalam sekali input.
                            </p>
                        {:else if isRangeReversed}
                            <p class="text-[11px] font-medium text-red-600 dark:text-red-400">
                                Tanggal berakhir tidak boleh sebelum tanggal mulai.
                            </p>
                        {:else if rangeDays !== null}
                            <p class="text-[11px] text-muted-foreground">
                                Total: <span class="font-medium text-foreground">{rangeDays} hari</span>
                            </p>
                        {/if}
                    </div>
                {/if}
                <label class="block">
                    <span class="mb-1 block font-medium">Tipe Libur</span>
                    <select
                        bind:value={hType}
                        class="h-8 w-full rounded-md border border-input bg-background px-2.5 text-xs text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    >
                        <option value="NATIONAL">Nasional</option>
                        <option value="COLLECTIVE_LEAVE">Cuti Bersama</option>
                        <option value="LOCAL">Cabang Tertentu</option>
                    </select>
                </label>
                {#if hType === 'LOCAL'}
                    <label class="block">
                        <span class="mb-1 block font-medium">Pilih Cabang</span>
                        <select
                            bind:value={hLocationId}
                            class="h-8 w-full rounded-md border border-input bg-background px-2.5 text-xs text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        >
                            {#each offices as o (o.id)}
                                <option value={o.id}>{o.name}</option>
                            {/each}
                        </select>
                    </label>
                {/if}
                <label class="block">
                    <span class="mb-1 block font-medium">Keterangan</span>
                    <Input bind:value={hDesc} placeholder="Contoh: Cuti Bersama Idul Fitri" class="h-8 text-xs" />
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
                    class="cursor-pointer"
                    onclick={() => {
                        holidayModalOpen = false;
                        modalError = null;
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy || isRangeInvalid}
                    class="cursor-pointer bg-primary text-primary-foreground hover:bg-[#4E2E17] dark:hover:bg-primary/90"
                    onclick={submitHoliday}
                >
                    Simpan
                </Button>
            </div>
        </div>
    </div>
{/if}

{#if deleteHolidayTarget}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="w-full max-w-sm rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">Hapus Hari Libur?</h3>
            <p class="mt-1 text-xs text-muted-foreground">
                Tanggal <span class="font-mono font-semibold tabular-nums">{deleteHolidayTarget.holiday_date.slice(0, 10)}</span>
                ({deleteHolidayTarget.description}) akan dihapus dan pengajuan cuti/saldo terkait akan dihitung ulang.
            </p>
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
                        deleteHolidayTarget = null;
                        modalError = null;
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy}
                    class="bg-red-700 text-white hover:bg-red-800"
                    onclick={async () => {
                        if (!deleteHolidayTarget) return;
                        modalError = null;
                        const ok = await sendJson(
                            `/admin/holidays/${deleteHolidayTarget.id}`,
                            'DELETE',
                            {},
                            holidaySuccessText(
                                'Hari libur dihapus & saldo/cuti disinkronkan.',
                            ),
                            (msg) => {
                                modalError = msg;
                            },
                        );
                        if (ok) deleteHolidayTarget = null;
                    }}
                >
                    Hapus
                </Button>
            </div>
        </div>
    </div>
{/if}
