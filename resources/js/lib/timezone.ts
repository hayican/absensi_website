export function todayIsoDate(timeZone = 'Asia/Jakarta'): string {
    return new Intl.DateTimeFormat('en-CA', {
        timeZone,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).format(new Date());
}

export function timezoneLabel(tz?: string | null, fallback = 'WIB'): string {
    if (tz === 'Asia/Jakarta') {
        return 'WIB';
    }

    if (tz === 'Asia/Makassar') {
        return 'WITA';
    }

    if (tz === 'Asia/Jayapura') {
        return 'WIT';
    }

    return tz && tz.trim() !== '' ? tz : fallback;
}
