const MAX_BYTES = 300 * 1024;
const MAX_DIMENSION = 1280;
const MIN_DIMENSION = 320;
const DOWNSCALE_FACTOR = 0.75;
const QUALITIES = [0.82, 0.7, 0.55, 0.42, 0.3] as const;

function canvasToJpegBlob(
    source: HTMLCanvasElement,
    quality: number,
): Promise<Blob | null> {
    return new Promise<Blob | null>((resolve) =>
        source.toBlob(resolve, 'image/jpeg', quality),
    );
}

function resizeCanvas(
    source: HTMLCanvasElement,
    width: number,
    height: number,
): HTMLCanvasElement {
    const target = document.createElement('canvas');
    target.width = Math.max(1, width);
    target.height = Math.max(1, height);

    const ctx = target.getContext('2d');
    if (!ctx) {
        throw new Error('Gagal memproses gambar dari kamera.');
    }

    ctx.drawImage(source, 0, 0, target.width, target.height);
    return target;
}

export async function compressCanvasToJpeg(
    canvas: HTMLCanvasElement,
): Promise<Blob> {
    const maxSide = Math.max(canvas.width, canvas.height);
    const scale = maxSide > MAX_DIMENSION ? MAX_DIMENSION / maxSide : 1;

    let current: HTMLCanvasElement =
        scale === 1
            ? canvas
            : resizeCanvas(
                  canvas,
                  Math.round(canvas.width * scale),
                  Math.round(canvas.height * scale),
              );

    let lastBlob: Blob | null = null;

    for (const quality of QUALITIES) {
        const blob = await canvasToJpegBlob(current, quality);
        if (blob) {
            lastBlob = blob;
            if (blob.size <= MAX_BYTES) {
                return blob;
            }
        }
    }

    while (
        lastBlob &&
        lastBlob.size > MAX_BYTES &&
        Math.max(current.width, current.height) > MIN_DIMENSION
    ) {
        const currentMax = Math.max(current.width, current.height);
        const nextScale = Math.max(
            MIN_DIMENSION / currentMax,
            DOWNSCALE_FACTOR,
        );
        const nextWidth = Math.max(1, Math.round(current.width * nextScale));
        const nextHeight = Math.max(1, Math.round(current.height * nextScale));

        if (nextWidth === current.width && nextHeight === current.height) {
            break;
        }

        current = resizeCanvas(current, nextWidth, nextHeight);
        const blob = await canvasToJpegBlob(current, 0.3);
        if (blob) {
            lastBlob = blob;
            if (blob.size <= MAX_BYTES) {
                return blob;
            }
        }
    }

    if (lastBlob) {
        return lastBlob;
    }

    throw new Error('Gagal mengompresi foto kamera.');
}
