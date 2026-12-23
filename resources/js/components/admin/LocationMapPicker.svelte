<script lang="ts">
    import { onDestroy, onMount } from 'svelte';
    import L from 'leaflet';
    import 'leaflet/dist/leaflet.css';
    import MapPin from '@lucide/svelte/icons/map-pin';
    import Search from '@lucide/svelte/icons/search';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';

    type GeocodeResult = {
        display_name: string;
        latitude: number;
        longitude: number;
    };

    let {
        latitude,
        longitude,
        radiusM,
        onCoordinateChange,
        onAddressPicked,
    }: {
        latitude: number | null;
        longitude: number | null;
        radiusM: number;
        onCoordinateChange: (lat: number, lng: number) => void;
        onAddressPicked?: (displayName: string) => void;
    } = $props();

    let container = $state<HTMLDivElement | null>(null);
    let searchQuery = $state('');
    let searchBusy = $state(false);
    let searchError = $state<string | null>(null);
    let searchInfo = $state<string | null>(null);
    let results = $state<GeocodeResult[]>([]);

    let map: L.Map | null = null;
    let marker: L.Marker | null = null;
    let circle: L.Circle | null = null;
    let rafId: number | null = null;
    let searchAbortController: AbortController | null = null;
    let searchSeq = 0;

    function round6(value: number): number {
        return Number(value.toFixed(6));
    }

    function isValidLatLng(lat: number, lng: number): boolean {
        return (
            Number.isFinite(lat) &&
            Number.isFinite(lng) &&
            lat >= -90 &&
            lat <= 90 &&
            lng >= -180 &&
            lng <= 180
        );
    }

    function toValidCoordPair(
        lat: number | null,
        lng: number | null,
    ): [number, number] | null {
        if (lat === null || lng === null) {
            return null;
        }
        const nLat = Number(lat);
        const nLng = Number(lng);
        return isValidLatLng(nLat, nLng) ? [nLat, nLng] : null;
    }

    function safeRadius(value: number): number {
        const n = Number(value);
        if (!Number.isFinite(n) || n < 10) {
            return 10;
        }
        return Math.min(n, 2000);
    }

    function isGoogleMapsShortlink(raw: string): boolean {
        return /^(?:https?:\/\/)?(?:maps\.app\.goo\.gl\/[^\s]+|goo\.gl\/maps\/[^\s]+)$/i.test(
            raw.trim(),
        );
    }

    function normalizeShortlinkUrl(raw: string): string {
        const trimmed = raw.trim();
        if (/^https:\/\//i.test(trimmed)) {
            return trimmed;
        }
        if (/^http:\/\//i.test(trimmed)) {
            return `https://${trimmed.slice(7)}`;
        }
        return `https://${trimmed}`;
    }

    function parseDirectCoordinateOrMapsUrl(
        raw: string,
    ): { lat: number; lng: number } | null {
        const trimmed = raw.trim();

        // Exact place pin inside full Google Maps URLs (!3dLAT!4dLNG)
        const pinMatch = trimmed.match(/!3d([+-]?\d+(?:\.\d+)?)!4d([+-]?\d+(?:\.\d+)?)/);
        if (pinMatch) {
            const lat = Number(pinMatch[1]);
            const lng = Number(pinMatch[2]);
            if (isValidLatLng(lat, lng)) {
                return { lat: round6(lat), lng: round6(lng) };
            }
        }

        // Query param ?q=LAT,LNG / ?q=loc:LAT,LNG / ?query=LAT,LNG / ?ll=LAT,LNG
        const queryMatch = trimmed.match(
            /[?&](?:q|query|ll)=(?:loc:)?\s*([+-]?\d+(?:\.\d+)?)(?:,|%2C)\s*([+-]?\d+(?:\.\d+)?)/i,
        );
        if (queryMatch) {
            const lat = Number(queryMatch[1]);
            const lng = Number(queryMatch[2]);
            if (isValidLatLng(lat, lng)) {
                return { lat: round6(lat), lng: round6(lng) };
            }
        }

        // Viewport center @LAT,LNG only inside Google Maps URLs
        if (/(?:google\.[^/\s]+\/maps|maps\.google)/i.test(trimmed)) {
            const atMatch = trimmed.match(
                /@([+-]?\d+(?:\.\d+)?),\s*([+-]?\d+(?:\.\d+)?)/,
            );
            if (atMatch) {
                const lat = Number(atMatch[1]);
                const lng = Number(atMatch[2]);
                if (isValidLatLng(lat, lng)) {
                    return { lat: round6(lat), lng: round6(lng) };
                }
            }
        }

        // Raw coordinate pair: "-6.2000, 106.8000", "+6.2, +106.8", or "-6.2000 106.8000"
        const coordMatch = trimmed.match(
            /^([+-]?\d+(?:\.\d+)?)\s*[,;\s]\s*([+-]?\d+(?:\.\d+)?)$/,
        );
        if (coordMatch) {
            const lat = Number(coordMatch[1]);
            const lng = Number(coordMatch[2]);
            if (isValidLatLng(lat, lng)) {
                return { lat: round6(lat), lng: round6(lng) };
            }
        }

        return null;
    }

    function moveMapTo(lat: number, lng: number, zoom?: number) {
        if (!map || !marker || !circle || !isValidLatLng(lat, lng)) {
            return;
        }
        marker.setLatLng([lat, lng]);
        circle.setLatLng([lat, lng]);
        if (zoom !== undefined) {
            map.setView([lat, lng], zoom, { animate: true });
        } else {
            map.panTo([lat, lng], { animate: true });
        }
    }

    async function handleSearch() {
        searchAbortController?.abort();
        searchAbortController = null;
        const seq = ++searchSeq;
        searchBusy = false;

        const q = searchQuery.trim();
        searchError = null;
        searchInfo = null;
        results = [];

        if (q.length < 3) {
            searchError = 'Masukkan alamat, koordinat, atau link Google Maps minimal 3 karakter.';
            return;
        }

        const isShortlink = isGoogleMapsShortlink(q);
        const direct = parseDirectCoordinateOrMapsUrl(q);
        if (direct !== null) {
            onCoordinateChange(direct.lat, direct.lng);
            moveMapTo(direct.lat, direct.lng, 17);
            searchInfo = `Titik dipindahkan ke ${direct.lat}, ${direct.lng}.`;
            return;
        }

        const queryParam = isShortlink ? normalizeShortlinkUrl(q) : q;
        const controller = new AbortController();
        searchAbortController = controller;
        searchBusy = true;
        try {
            const res = await fetch(
                `/admin/locations/geocode-search?q=${encodeURIComponent(queryParam)}`,
                {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                    signal: controller.signal,
                },
            );
            if (seq !== searchSeq) {
                return;
            }
            const data = (await res.json().catch(() => ({}))) as {
                results?: GeocodeResult[];
                message?: string;
                errors?: Record<string, string[]>;
            };
            if (seq !== searchSeq) {
                return;
            }

            if (res.status === 429) {
                searchError =
                    'Terlalu banyak pencarian alamat. Tunggu sebentar lalu coba lagi.';
                return;
            }

            if (!res.ok) {
                const firstErr = data.errors
                    ? Object.values(data.errors)[0]?.[0]
                    : null;
                searchError =
                    firstErr ||
                    data.message ||
                    'Gagal mencari alamat. Coba lagi atau klik langsung di peta.';
                return;
            }

            const list = Array.isArray(data.results) ? data.results : [];
            if (list.length === 0) {
                searchError = isShortlink
                    ? 'Koordinat tidak ditemukan dari link Google Maps tersebut. Coba buka link di browser lalu salin URL lengkap atau klik peta langsung.'
                    : 'Alamat tidak ditemukan. Coba kata kunci lebih umum (mis. nama jalan/kecamatan) atau klik langsung di peta.';
                return;
            }

            if (
                isShortlink &&
                list.length === 1 &&
                isValidLatLng(Number(list[0].latitude), Number(list[0].longitude))
            ) {
                pickResult(list[0]);
                return;
            }

            results = list;
        } catch (err) {
            if (
                seq !== searchSeq ||
                (err instanceof Error && err.name === 'AbortError')
            ) {
                return;
            }
            searchError = 'Koneksi terputus saat mencari alamat. Klik langsung di peta untuk memilih titik.';
        } finally {
            if (seq === searchSeq) {
                searchBusy = false;
                if (searchAbortController === controller) {
                    searchAbortController = null;
                }
            }
        }
    }

    function pickResult(item: GeocodeResult) {
        const lat = round6(item.latitude);
        const lng = round6(item.longitude);
        onCoordinateChange(lat, lng);
        onAddressPicked?.(item.display_name);
        moveMapTo(lat, lng, 17);
        results = [];
        searchError = null;
        searchInfo = `Pin dipindahkan ke ${lat}, ${lng}. Geser pin jika perlu penyesuaian.`;
    }

    onMount(() => {
        if (!container) {
            return;
        }

        const initial = toValidCoordPair(latitude, longitude);
        const initialLat = initial?.[0] ?? -6.2;
        const initialLng = initial?.[1] ?? 106.8;

        map = L.map(container).setView([initialLat, initialLng], 16);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            attribution: '&copy; OpenStreetMap',
            maxZoom: 19,
        }).addTo(map);

        const pinIcon = L.divIcon({
            className: 'app-map-pin-wrapper',
            html: '<div style="width:18px;height:18px;border-radius:9999px;background:#8B5A2B;border:3px solid #ffffff;box-shadow:0 2px 6px rgba(0,0,0,0.45);"></div>',
            iconSize: [18, 18],
            iconAnchor: [9, 9],
        });

        circle = L.circle([initialLat, initialLng], {
            radius: safeRadius(radiusM),
            color: '#8B5A2B',
            weight: 2,
            fillColor: '#8B5A2B',
            fillOpacity: 0.15,
        }).addTo(map);

        marker = L.marker([initialLat, initialLng], {
            draggable: true,
            icon: pinIcon,
        }).addTo(map);

        marker.on('drag', () => {
            if (!marker || !circle) {
                return;
            }
            const pos = marker.getLatLng().wrap();
            circle.setLatLng(pos);
        });

        marker.on('dragend', () => {
            if (!marker || !circle) {
                return;
            }
            const pos = marker.getLatLng().wrap();
            const lat = round6(pos.lat);
            const lng = round6(pos.lng);
            if (!isValidLatLng(lat, lng)) {
                return;
            }
            marker.setLatLng([lat, lng]);
            circle.setLatLng([lat, lng]);
            onCoordinateChange(lat, lng);
            searchInfo = null;
        });

        map.on('click', (event: L.LeafletMouseEvent) => {
            const pos = event.latlng.wrap();
            const lat = round6(pos.lat);
            const lng = round6(pos.lng);
            if (!isValidLatLng(lat, lng)) {
                return;
            }
            marker?.setLatLng([lat, lng]);
            circle?.setLatLng([lat, lng]);
            onCoordinateChange(lat, lng);
            searchInfo = null;
        });

        rafId = requestAnimationFrame(() => {
            map?.invalidateSize();
        });
    });

    $effect(() => {
        const coords = toValidCoordPair(latitude, longitude);
        const rad = safeRadius(radiusM);

        if (!map || !marker || !circle) {
            return;
        }

        circle.setRadius(rad);

        if (!coords) {
            return;
        }
        const [lat, lng] = coords;

        const current = marker.getLatLng();
        if (
            Math.abs(current.lat - lat) > 0.000001 ||
            Math.abs(current.lng - lng) > 0.000001
        ) {
            marker.setLatLng([lat, lng]);
            circle.setLatLng([lat, lng]);
            map.panTo([lat, lng], { animate: true });
        }
    });

    onDestroy(() => {
        searchSeq += 1;
        searchAbortController?.abort();
        searchAbortController = null;
        if (rafId !== null) {
            cancelAnimationFrame(rafId);
            rafId = null;
        }
        map?.remove();
        map = null;
        marker = null;
        circle = null;
    });
</script>

<div class="space-y-2">
    <div class="flex gap-1.5">
        <Input
            bind:value={searchQuery}
            placeholder="Cari alamat/tempat, koordinat (-7.25, 112.75), atau link Google Maps"
            class="h-8 flex-1 text-xs"
            aria-label="Cari alamat atau koordinat lokasi"
            onkeydown={(e: KeyboardEvent) => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    void handleSearch();
                }
            }}
        />
        <Button
            type="button"
            size="sm"
            variant="outline"
            class="h-8 shrink-0 px-2.5 text-xs"
            onclick={handleSearch}
        >
            <Search class="mr-1 size-3.5" />
            {searchBusy ? 'Mencari...' : 'Cari'}
        </Button>
    </div>

    {#if searchError}
        <p class="text-[11px] text-red-600 dark:text-red-400" role="alert">
            {searchError}
        </p>
    {/if}

    {#if searchInfo}
        <p class="text-[11px] text-emerald-700 dark:text-emerald-400">
            {searchInfo}
        </p>
    {/if}

    {#if results.length > 0}
        <div
            class="max-h-40 overflow-y-auto rounded-lg border border-border bg-background divide-y divide-border"
            role="listbox"
            aria-label="Hasil pencarian alamat"
        >
            {#each results as item (item.display_name + item.latitude + item.longitude)}
                <button
                    type="button"
                    class="flex w-full items-start gap-2 px-2.5 py-2 text-left text-[11px] transition hover:bg-muted/60"
                    onclick={() => pickResult(item)}
                >
                    <MapPin class="mt-0.5 size-3.5 shrink-0 text-primary" />
                    <span class="min-w-0 flex-1">
                        <span class="block leading-snug text-foreground">{item.display_name}</span>
                        <span class="font-mono text-[10px] text-muted-foreground">
                            {item.latitude.toFixed(6)}, {item.longitude.toFixed(6)}
                        </span>
                    </span>
                </button>
            {/each}
        </div>
    {/if}

    <div
        bind:this={container}
        class="relative z-0 h-56 w-full rounded-lg border border-border"
        aria-label="Peta pemilih titik lokasi"
    ></div>

    <p class="text-[11px] text-muted-foreground">
        Klik pada peta atau geser pin coklat untuk menentukan titik lokasi. Lingkaran menampilkan area radius ({safeRadius(radiusM)} m).
    </p>
</div>
