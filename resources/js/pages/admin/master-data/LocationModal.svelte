<script lang="ts">
    import MapPin from '@lucide/svelte/icons/map-pin';
    import LocationMapPicker from '@/components/admin/LocationMapPicker.svelte';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import { requestFreshGps } from '@/lib/gpsClient';
    import {
        DAY_LABELS,
        type LocationItem,
        type PatternItem,
        type SendJsonFn,
    } from './shared';

    let {
        patterns = [],
        busy,
        sendJson,
    }: {
        patterns?: PatternItem[];
        busy: boolean;
        sendJson: SendJsonFn;
    } = $props();

    let locModalOpen = $state(false);
    let modalError = $state<string | null>(null);
    let editingLoc = $state<LocationItem | null>(null);
    let lType = $state<'OFFICE' | 'OUTLET'>('OFFICE');
    let lCode = $state('');
    let lName = $state('');
    let lAddress = $state('');
    let lLat = $state<number | string | null>(-6.2);
    let lLng = $state<number | string | null>(106.8);
    let lRadius = $state(100);
    let lTimezone = $state('Asia/Jakarta');
    let lWorkDays = $state<number[]>([1, 2, 3, 4, 5]);
    let lDefaultShiftPatternId = $state<number | ''>('');
    let locGpsBusy = $state(false);
    let modalGen = 0;

    function parseOptionalCoord(value: number | string | null | undefined): number | null {
        if (value === null || value === undefined || value === '') {
            return null;
        }
        if (typeof value === 'string' && value.trim() === '') {
            return null;
        }
        const n = Number(value);
        return Number.isFinite(n) ? n : null;
    }

    const parsedLat = $derived(parseOptionalCoord(lLat));
    const parsedLng = $derived(parseOptionalCoord(lLng));

    function closeModal() {
        modalGen += 1;
        locModalOpen = false;
        locGpsBusy = false;
        modalError = null;
    }

    export function open(type: 'OFFICE' | 'OUTLET', loc: LocationItem | null) {
        modalGen += 1;
        locGpsBusy = false;
        editingLoc = loc;
        lType = loc?.type ?? type;
        lCode = loc?.code ?? '';
        lName = loc?.name ?? '';
        lAddress = loc?.address ?? '';
        lLat = loc ? parseOptionalCoord(loc.latitude) : -6.2;
        lLng = loc ? parseOptionalCoord(loc.longitude) : 106.8;
        lRadius = loc?.radius_m ?? 100;
        lTimezone = loc?.timezone ?? 'Asia/Jakarta';
        lWorkDays = loc?.work_days ? [...loc.work_days] : [1, 2, 3, 4, 5, 6];
        lDefaultShiftPatternId =
            (loc?.type ?? type) === 'OFFICE'
                ? (loc?.default_shift_pattern_id ?? '')
                : '';
        modalError = null;
        locModalOpen = true;
    }

    async function fillCurrentGpsForLocation() {
        const gen = modalGen;
        locGpsBusy = true;
        modalError = null;
        try {
            const res = await requestFreshGps(Number(lRadius) || 100, {
                issueToken: false,
            });
            if (gen !== modalGen) {
                return;
            }
            if (res.lat !== null && res.lng !== null) {
                lLat = Number(res.lat.toFixed(6));
                lLng = Number(res.lng.toFixed(6));
            } else if (res.message) {
                modalError = res.message;
            }
        } finally {
            if (gen === modalGen) {
                locGpsBusy = false;
            }
        }
    }

    function toggleWorkDay(day: number) {
        lWorkDays = lWorkDays.includes(day)
            ? lWorkDays.filter((d) => d !== day)
            : [...lWorkDays, day].sort((a, b) => a - b);
    }

    async function submitLocation() {
        modalError = null;
        const payload = {
            type: lType,
            code: lCode.trim() || null,
            name: lName.trim(),
            address: lAddress.trim(),
            latitude: parsedLat,
            longitude: parsedLng,
            radius_m: Number(lRadius),
            timezone: lTimezone,
            work_days: lWorkDays,
            default_shift_pattern_id:
                lType === 'OFFICE' && lDefaultShiftPatternId !== ''
                    ? Number(lDefaultShiftPatternId)
                    : null,
        };
        const onErr = (msg: string) => {
            modalError = msg;
        };
        const ok = editingLoc
            ? await sendJson(
                  `/admin/locations/${editingLoc.id}`,
                  'PATCH',
                  payload,
                  `${lType === 'OFFICE' ? 'Kantor' : 'Toko'} berhasil diperbarui.`,
                  onErr,
              )
            : await sendJson(
                  '/admin/locations',
                  'POST',
                  payload,
                  `${lType === 'OFFICE' ? 'Kantor' : 'Toko'} baru berhasil ditambahkan.`,
                  onErr,
              );
        if (ok) closeModal();
    }
</script>

{#if locModalOpen}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">
                {editingLoc ? `Edit ${lType === 'OFFICE' ? 'Kantor' : 'Toko'}` : `Tambah ${lType === 'OFFICE' ? 'Kantor' : 'Toko'}`}
            </h3>
            <div class="mt-3 grid gap-2.5 text-xs md:grid-cols-2">
                <label class="block">
                    <span class="mb-1 block font-medium">Kode {lType === 'OFFICE' ? '(Wajib)' : '(Opsional)'}</span>
                    <Input bind:value={lCode} placeholder={lType === 'OFFICE' ? 'JKT' : 'OUT-001'} class="h-8 text-xs uppercase" />
                </label>
                <label class="block">
                    <span class="mb-1 block font-medium">Nama Lokasi</span>
                    <Input bind:value={lName} class="h-8 text-xs" />
                </label>
                <label class="block md:col-span-2">
                    <span class="mb-1 block font-medium">Alamat</span>
                    <Input bind:value={lAddress} class="h-8 text-xs" />
                </label>
                <div class="flex items-center justify-between md:col-span-2">
                    <span class="font-medium text-foreground">Koordinat &amp; Peta Lokasi</span>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        disabled={locGpsBusy}
                        class="h-7 px-2 text-[11px]"
                        onclick={fillCurrentGpsForLocation}
                    >
                        <MapPin class="mr-1 size-3" />
                        {locGpsBusy ? 'Mengambil GPS...' : 'Ambil GPS Saat Ini'}
                    </Button>
                </div>
                <div class="md:col-span-2">
                    <LocationMapPicker
                        latitude={parsedLat}
                        longitude={parsedLng}
                        radiusM={Number(lRadius)}
                        onCoordinateChange={(lat, lng) => {
                            lLat = lat;
                            lLng = lng;
                        }}
                        onAddressPicked={(displayName) => {
                            if (lAddress.trim() === '') {
                                lAddress = displayName;
                            }
                        }}
                    />
                </div>
                <label class="block">
                    <span class="mb-1 block font-medium">Latitude</span>
                    <Input bind:value={lLat} type="number" step="0.000001" min={-90} max={90} class="h-8 text-xs font-mono" />
                </label>
                <label class="block">
                    <span class="mb-1 block font-medium">Longitude</span>
                    <Input bind:value={lLng} type="number" step="0.000001" min={-180} max={180} class="h-8 text-xs font-mono" />
                </label>
                <label class="block">
                    <span class="mb-1 block font-medium">Radius Lokasi (meter)</span>
                    <Input bind:value={lRadius} type="number" class="h-8 text-xs font-mono" />
                </label>
                <label class="block">
                    <span class="mb-1 block font-medium">Zona Waktu</span>
                    <select bind:value={lTimezone} class="h-8 w-full rounded-md border border-input bg-background px-2 text-xs text-foreground">
                        <option value="Asia/Jakarta">WIB</option>
                        <option value="Asia/Makassar">WITA</option>
                    </select>
                </label>
                {#if lType === 'OFFICE'}
                    <label class="block md:col-span-2">
                        <span class="mb-1 block font-medium">Pola Shift Default Cabang (Opsional)</span>
                        <select
                            bind:value={lDefaultShiftPatternId}
                            class="h-8 w-full rounded-md border border-input bg-background px-2 text-xs text-foreground"
                        >
                            <option value="">Ikuti bawaan sistem (tidak diatur)</option>
                            {#each patterns as p (p.id)}
                                <option value={p.id}>{p.name}</option>
                            {/each}
                        </select>
                    </label>
                {/if}
                <div class="md:col-span-2">
                    <p class="mb-1 font-medium">Hari Kerja Cabang</p>
                    <div class="flex flex-wrap gap-2">
                        {#each DAY_LABELS as day, i (day)}
                            <label class="flex items-center gap-1">
                                <input type="checkbox" checked={lWorkDays.includes(i + 1)} onchange={() => toggleWorkDay(i + 1)} />
                                <span>{day.slice(0, 3)}</span>
                            </label>
                        {/each}
                    </div>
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
                    onclick={closeModal}
                >
                    Batal
                </Button>
                <Button size="sm" disabled={busy} class="bg-primary text-primary-foreground hover:bg-[#4E2E17] dark:hover:bg-primary/90" onclick={submitLocation}>
                    Simpan
                </Button>
            </div>
        </div>
    </div>
{/if}
