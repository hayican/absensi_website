export type StatusNotificationVariant = 'success' | 'error';

export type StatusNotificationOptions = {
    actionLabel?: string;
    onAction?: () => void | Promise<void>;
    durationMs?: number;
};

export type StatusNotificationItem = StatusNotificationOptions & {
    id: number;
    status: StatusNotificationVariant;
    title: string;
    message: string;
};

let nextId = 1;
let currentItem = $state<StatusNotificationItem | null>(null);
let actionBusy = $state(false);
let dismissTimer: ReturnType<typeof setTimeout> | null = null;

function clearDismissTimer(): void {
    if (dismissTimer !== null) {
        clearTimeout(dismissTimer);
        dismissTimer = null;
    }
}

function show(
    status: StatusNotificationVariant,
    title: string,
    message: string,
    options: StatusNotificationOptions = {},
): void {
    clearDismissTimer();
    actionBusy = false;

    const item: StatusNotificationItem = {
        id: nextId++,
        status,
        title,
        message,
        ...options,
    };
    currentItem = item;

    const duration = options.durationMs ?? (options.onAction ? 0 : 3500);
    if (duration > 0 && typeof window !== 'undefined') {
        dismissTimer = setTimeout(() => {
            if (currentItem?.id === item.id) {
                currentItem = null;
            }
        }, duration);
    }
}

function dismiss(): void {
    clearDismissTimer();
    actionBusy = false;
    currentItem = null;
}

async function runAction(): Promise<void> {
    const handler = currentItem?.onAction;
    if (!handler || actionBusy) {
        return;
    }

    actionBusy = true;
    try {
        await handler();
    } finally {
        actionBusy = false;
    }
}

export const notify = {
    get current(): StatusNotificationItem | null {
        return currentItem;
    },
    get busy(): boolean {
        return actionBusy;
    },
    success(
        title: string,
        message: string,
        options?: StatusNotificationOptions,
    ): void {
        show('success', title, message, options);
    },
    error(
        title: string,
        message: string,
        options?: StatusNotificationOptions,
    ): void {
        show('error', title, message, options);
    },
    dismiss,
    runAction,
};
