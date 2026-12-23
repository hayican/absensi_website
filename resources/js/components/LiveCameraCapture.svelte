<script lang="ts">
    import { onDestroy, onMount } from 'svelte';
    import { Button } from '@/components/ui/button';
    import { readXsrfToken } from '@/lib/gpsClient';
    import { compressCanvasToJpeg } from '@/lib/imageCompressor';

    let {
        facingMode = 'user',
        disabled = false,
        autoStart = false,
        onCapture,
    }: {
        facingMode?: 'user' | 'environment';
        disabled?: boolean;
        autoStart?: boolean;
        onCapture: (payload: { blob: Blob; cameraToken: string }) => void;
    } = $props();

    let videoEl = $state<HTMLVideoElement | null>(null);
    let stream = $state<MediaStream | null>(null);
    let cameraToken = $state<string | null>(null);
    let errorMessage = $state<string | null>(null);
    let isStarting = $state(false);
    let isCapturing = $state(false);
    let isVideoReady = $state(false);
    let previewUrl = $state<string | null>(null);
    let capturedSizeKb = $state<number | null>(null);
    let destroyed = false;

    function handleVideoReady() {
        if (
            videoEl &&
            videoEl.readyState >= HTMLMediaElement.HAVE_CURRENT_DATA &&
            videoEl.videoWidth > 0
        ) {
            isVideoReady = true;
        }
    }

    function friendlyCameraError(err: unknown): string {
        if (!(err instanceof Error)) {
            return 'Izin kamera ditolak. Aktifkan izin kamera di pengaturan browser lalu coba lagi.';
        }

        const name = err.name;
        const msg = err.message;

        if (
            name === 'NotAllowedError' ||
            name === 'PermissionDeniedError' ||
            /permission|denied|dismissed|notallowed/i.test(msg)
        ) {
            return 'Izin kamera ditolak. Aktifkan izin kamera di pengaturan browser lalu coba lagi.';
        }

        if (name === 'NotFoundError' || name === 'DevicesNotFoundError') {
            return 'Kamera tidak ditemukan pada perangkat ini.';
        }

        if (name === 'NotReadableError' || name === 'TrackStartError') {
            return 'Kamera sedang digunakan aplikasi lain atau tidak dapat diakses.';
        }

        if (name === 'OverconstrainedError') {
            return 'Kamera tidak mendukung pengaturan yang diminta.';
        }

        if (name === 'AbortError' || name === 'SecurityError') {
            return 'Akses kamera dibatalkan atau diblokir oleh browser.';
        }

        return msg || 'Izin kamera ditolak. Aktifkan izin kamera di pengaturan browser lalu coba lagi.';
    }

    async function startCamera() {
        if (isStarting) {
            return;
        }

        errorMessage = null;
        isStarting = true;
        isVideoReady = false;
        stopStream();

        try {
            if (!navigator.mediaDevices?.getUserMedia) {
                throw new Error(
                    'Browser tidak mendukung akses kamera langsung.',
                );
            }

            const tokenRes = await fetch('/api/tokens/camera', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
            });

            if (!tokenRes.ok) {
                throw new Error('Gagal meminta sesi kamera dari server.');
            }

            const tokenData = (await tokenRes.json()) as { token: string };
            cameraToken = tokenData.token;

            const media = await navigator.mediaDevices.getUserMedia({
                video: { facingMode },
                audio: false,
            });

            if (destroyed) {
                media.getTracks().forEach((track) => track.stop());
                return;
            }

            stream = media;
        } catch (err) {
            cameraToken = null;
            isVideoReady = false;
            errorMessage = friendlyCameraError(err);
            stopStream();
        } finally {
            isStarting = false;
        }
    }

    async function captureFrame() {
        if (
            !videoEl ||
            !cameraToken ||
            !isVideoReady ||
            isCapturing ||
            videoEl.videoWidth === 0 ||
            videoEl.videoHeight === 0
        ) {
            return;
        }

        isCapturing = true;
        errorMessage = null;

        try {
            const canvas = document.createElement('canvas');
            canvas.width = videoEl.videoWidth;
            canvas.height = videoEl.videoHeight;

            const ctx = canvas.getContext('2d');
            if (!ctx) {
                throw new Error('Gagal membaca frame kamera.');
            }

            ctx.drawImage(videoEl, 0, 0, canvas.width, canvas.height);
            const blob = await compressCanvasToJpeg(canvas);

            if (previewUrl) {
                URL.revokeObjectURL(previewUrl);
            }
            previewUrl = URL.createObjectURL(blob);
            capturedSizeKb = Math.max(1, Math.round(blob.size / 1024));
            const tokenToEmit = cameraToken;
            stopStream();
            onCapture({ blob, cameraToken: tokenToEmit });
        } catch (err) {
            errorMessage =
                err instanceof Error ? err.message : 'Gagal mengambil foto.';
        } finally {
            isCapturing = false;
        }
    }

    function stopStream() {
        isVideoReady = false;
        if (stream) {
            for (const track of stream.getTracks()) {
                track.stop();
            }
            stream = null;
        }
    }
    $effect(() => {
        if (videoEl && stream) {
            videoEl.srcObject = stream;
            void videoEl.play().catch(() => {});
        }
    });

    onMount(() => {
        if (autoStart && !disabled) {
            void startCamera();
        }
    });

    onDestroy(() => {
        destroyed = true;
        stopStream();
        if (previewUrl) {
            URL.revokeObjectURL(previewUrl);
        }
    });
</script>

<div class="flex flex-col gap-3">
    {#if errorMessage}
        <p
            class="rounded-md border border-destructive/40 bg-destructive/10 p-3 text-sm text-destructive"
        >
            {errorMessage}
        </p>
    {/if}

    {#if stream}
        <div class="overflow-hidden rounded-lg border bg-black">
            <video
                bind:this={videoEl}
                autoplay
                playsinline
                muted
                onloadeddata={handleVideoReady}
                oncanplay={handleVideoReady}
                class="aspect-3/4 max-h-72 w-full object-cover"
            ></video>
        </div>

        <Button
            type="button"
            class="min-h-12 w-full"
            disabled={!isVideoReady || isCapturing || disabled}
            onclick={captureFrame}
        >
            Ambil Foto Selfie
        </Button>
    {:else}
        {#if previewUrl}
            <div class="space-y-1">
                <img
                    src={previewUrl}
                    alt="Hasil foto kamera"
                    class="aspect-3/4 max-h-72 w-full rounded-lg border object-cover"
                />
                {#if capturedSizeKb !== null}
                    <p
                        class="text-right font-mono text-[11px] tabular-nums {capturedSizeKb < 300
                            ? 'text-emerald-700 dark:text-emerald-400'
                            : 'text-amber-800 dark:text-amber-300'}"
                    >
                        {#if capturedSizeKb < 300}
                            Ukuran foto: {capturedSizeKb} KB (&lt; 300 KB)
                        {:else}
                            Ukuran foto: {capturedSizeKb} KB (≥ 300 KB, mendekati batas maksimal)
                        {/if}
                    </p>
                {/if}
            </div>
        {/if}

        <Button
            type="button"
            variant="secondary"
            class="min-h-12 w-full"
            disabled={isStarting || isCapturing || disabled}
            onclick={startCamera}
        >
            {previewUrl ? 'Ulangi Foto Kamera' : 'Buka Kamera Langsung'}
        </Button>
    {/if}
</div>
