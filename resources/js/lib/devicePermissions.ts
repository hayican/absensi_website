export type DevicePermissionState =
    | 'granted'
    | 'prompt'
    | 'denied'
    | 'unsupported';

export type DevicePermissionsSnapshot = {
    geolocation: DevicePermissionState;
    camera: DevicePermissionState;
};

export const PERMISSIONS_GRANTED_EVENT = 'app:permissions-granted';

const STORAGE_PREFIX = 'app_perm_granted_';

function readMarker(key: 'geolocation' | 'camera'): boolean {
    if (typeof window === 'undefined') {
        return false;
    }

    try {
        return window.localStorage.getItem(`${STORAGE_PREFIX}${key}`) === '1';
    } catch {
        return false;
    }
}

function writeMarker(key: 'geolocation' | 'camera', granted: boolean): void {
    if (typeof window === 'undefined') {
        return;
    }

    try {
        if (granted) {
            window.localStorage.setItem(`${STORAGE_PREFIX}${key}`, '1');
        } else {
            window.localStorage.removeItem(`${STORAGE_PREFIX}${key}`);
        }
    } catch {
        // Ignore storage restrictions in private browsing modes.
    }
}

async function queryBrowserPermission(
    name: 'geolocation' | 'camera',
): Promise<DevicePermissionState | null> {
    if (typeof navigator === 'undefined' || !navigator.permissions?.query) {
        return null;
    }

    try {
        const status = await navigator.permissions.query({
            name: name as PermissionName,
        });

        if (status.state === 'granted') {
            writeMarker(name, true);
            return 'granted';
        }

        if (status.state === 'denied') {
            writeMarker(name, false);
            return 'denied';
        }

        writeMarker(name, false);
        return 'prompt';
    } catch {
        return null;
    }
}

export async function checkDevicePermissions(): Promise<DevicePermissionsSnapshot> {
    if (typeof navigator === 'undefined') {
        return { geolocation: 'unsupported', camera: 'unsupported' };
    }

    let geolocation: DevicePermissionState;
    if (!navigator.geolocation) {
        geolocation = 'unsupported';
    } else {
        const queried = await queryBrowserPermission('geolocation');
        geolocation =
            queried ?? (readMarker('geolocation') ? 'granted' : 'prompt');
    }

    let camera: DevicePermissionState;
    if (!navigator.mediaDevices?.getUserMedia) {
        camera = 'unsupported';
    } else {
        const queried = await queryBrowserPermission('camera');
        camera = queried ?? (readMarker('camera') ? 'granted' : 'prompt');
    }

    return { geolocation, camera };
}

export async function requestLocationPermission(): Promise<DevicePermissionState> {
    if (typeof navigator === 'undefined' || !navigator.geolocation) {
        return 'unsupported';
    }

    try {
        await new Promise<GeolocationPosition>((resolve, reject) => {
            navigator.geolocation.getCurrentPosition(resolve, reject, {
                enableHighAccuracy: true,
                maximumAge: 60_000,
                timeout: 15_000,
            });
        });
        writeMarker('geolocation', true);
        return 'granted';
    } catch (error) {
        const geoError = error as GeolocationPositionError | undefined;
        if (geoError && geoError.code === 1) {
            writeMarker('geolocation', false);
            return 'denied';
        }

        return (await queryBrowserPermission('geolocation')) ?? 'prompt';
    }
}

export async function requestCameraPermission(): Promise<DevicePermissionState> {
    if (
        typeof navigator === 'undefined' ||
        !navigator.mediaDevices?.getUserMedia
    ) {
        return 'unsupported';
    }

    try {
        const stream = await navigator.mediaDevices.getUserMedia({
            video: { facingMode: 'user' },
            audio: false,
        });

        for (const track of stream.getTracks()) {
            track.stop();
        }

        writeMarker('camera', true);
        return 'granted';
    } catch (error) {
        const errName = error instanceof Error ? error.name : '';

        if (
            errName === 'NotAllowedError' ||
            errName === 'PermissionDeniedError'
        ) {
            writeMarker('camera', false);
            return 'denied';
        }

        if (errName === 'NotFoundError' || errName === 'DevicesNotFoundError') {
            return 'unsupported';
        }

        return (await queryBrowserPermission('camera')) ?? 'prompt';
    }
}
