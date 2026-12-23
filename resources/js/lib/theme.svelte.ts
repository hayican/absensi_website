import type { Appearance, ResolvedAppearance } from '@/types';

export type { Appearance, ResolvedAppearance };

export type ThemeState = {
    appearance: {
        value: Appearance;
    };
    resolvedAppearance: () => ResolvedAppearance;
    updateAppearance: (value: Appearance) => void;
};

const appearance = $state<{ value: Appearance }>({ value: 'system' });

const isAppearance = (value: unknown): value is Appearance =>
    value === 'light' || value === 'dark' || value === 'system';

const getMediaQuery = (): MediaQueryList | null => {
    if (
        typeof window === 'undefined' ||
        typeof window.matchMedia !== 'function'
    ) {
        return null;
    }

    return window.matchMedia('(prefers-color-scheme: dark)');
};

const readStoredAppearance = (): Appearance => {
    if (typeof window === 'undefined') {
        return 'system';
    }

    try {
        const stored = window.localStorage.getItem('appearance');
        if (isAppearance(stored)) {
            return stored;
        }
    } catch {
        // Ignore storage errors in restricted WebViews.
    }

    if (typeof document !== 'undefined') {
        const match = document.cookie.match(
            /(?:^|; )appearance=(light|dark|system)(?:;|$)/,
        );
        if (match && isAppearance(match[1])) {
            return match[1];
        }
    }

    return 'system';
};

const getResolvedAppearance = (): ResolvedAppearance => {
    if (appearance.value === 'dark') {
        return 'dark';
    }
    if (appearance.value === 'light') {
        return 'light';
    }
    return getMediaQuery()?.matches ? 'dark' : 'light';
};

const setCookie = (name: string, value: string, days = 365): void => {
    if (typeof document === 'undefined') {
        return;
    }

    const maxAge = days * 24 * 60 * 60;
    document.cookie = `${name}=${value};path=/;max-age=${maxAge};SameSite=Lax`;
};

const persistAppearance = (value: Appearance): void => {
    if (typeof window === 'undefined') {
        return;
    }

    try {
        window.localStorage.setItem('appearance', value);
    } catch {
        // Ignore storage errors in restricted WebViews (SecurityError / QuotaExceededError)
    }
};

const applyTheme = (): void => {
    if (typeof document === 'undefined') {
        return;
    }

    const resolved = getResolvedAppearance();
    document.documentElement.classList.toggle('dark', resolved === 'dark');
    document.documentElement.style.colorScheme = resolved;
};

export function initializeTheme(): () => void {
    if (typeof window === 'undefined') {
        return () => {};
    }

    appearance.value = readStoredAppearance();
    applyTheme();

    const mediaQuery = getMediaQuery();
    if (!mediaQuery) {
        return () => {};
    }

    const handleSystemThemeChange = (): void => {
        if (appearance.value === 'system') {
            applyTheme();
        }
    };

    mediaQuery.addEventListener('change', handleSystemThemeChange);

    return () => {
        mediaQuery.removeEventListener('change', handleSystemThemeChange);
    };
}

export function updateAppearance(value: Appearance): void {
    appearance.value = value;

    persistAppearance(value);
    setCookie('appearance', value);
    applyTheme();
}

export function themeState(): ThemeState {
    return {
        appearance,
        resolvedAppearance: getResolvedAppearance,
        updateAppearance,
    };
}
