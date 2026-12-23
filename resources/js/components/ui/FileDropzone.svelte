<script lang="ts">
    import { fade, fly } from 'svelte/transition';
    import Upload from '@lucide/svelte/icons/upload';

    let {
        accept = 'image/jpeg,image/png,application/pdf',
        multiple = false,
        maxFiles = 1,
        maxSizeMb = 2,
        maxTotalSizeMb = null as number | null,
        allowedMimeTypes = [] as string[],
        allowedExtensions = [] as string[],
        files = [] as File[],
        error = null as string | null,
        hint = 'Maksimal 2 MB',
        placeholder = 'Pilih file atau tarik ke sini',
        tone = 'default' as 'default' | 'success' | 'danger',
        compact = false,
        onFilesChange,
    }: {
        accept?: string;
        multiple?: boolean;
        maxFiles?: number;
        maxSizeMb?: number;
        maxTotalSizeMb?: number | null;
        allowedMimeTypes?: string[];
        allowedExtensions?: string[];
        files?: File[];
        error?: string | null;
        hint?: string;
        placeholder?: string;
        tone?: 'default' | 'success' | 'danger';
        compact?: boolean;
        onFilesChange: (nextFiles: File[], err: string | null) => void;
    } = $props();

    let inputEl = $state<HTMLInputElement | null>(null);
    let dragging = $state(false);

    function isValidType(file: File): boolean {
        if (allowedMimeTypes.length === 0 && allowedExtensions.length === 0) {
            return true;
        }
        const mimeOk =
            allowedMimeTypes.length > 0 && allowedMimeTypes.includes(file.type);
        const lowerName = file.name.toLowerCase();
        const extOk =
            allowedExtensions.length > 0 &&
            allowedExtensions.some((ext) => lowerName.endsWith(ext));

        return mimeOk || extOk;
    }

    function applySelected(incoming: FileList | File[] | null) {
        if (!incoming || incoming.length === 0) {
            return;
        }

        const list = Array.from(incoming);
        const maxBytes = maxSizeMb * 1024 * 1024;
        const validIncoming: File[] = [];

        for (const file of list) {
            if (file.size > maxBytes) {
                onFilesChange(files, `Ukuran file maksimal ${maxSizeMb} MB.`);
                if (inputEl) inputEl.value = '';
                return;
            }
            if (!isValidType(file)) {
                onFilesChange(files, 'Format file tidak didukung.');
                if (inputEl) inputEl.value = '';
                return;
            }
            validIncoming.push(file);
        }

        if (!multiple) {
            const single = validIncoming.slice(0, 1);
            if (
                maxTotalSizeMb !== null &&
                single[0] &&
                single[0].size > maxTotalSizeMb * 1024 * 1024
            ) {
                onFilesChange(
                    files,
                    `Total ukuran file maksimal ${maxTotalSizeMb} MB.`,
                );
                if (inputEl) inputEl.value = '';
                return;
            }
            onFilesChange(single, null);
            if (inputEl) inputEl.value = '';
            return;
        }

        const merged = [...files, ...validIncoming];
        if (merged.length > maxFiles) {
            onFilesChange(
                merged.slice(0, maxFiles),
                `Maksimal ${maxFiles} file sekaligus.`,
            );
            if (inputEl) inputEl.value = '';
            return;
        }

        if (maxTotalSizeMb !== null) {
            const totalBytes = merged.reduce((sum, file) => sum + file.size, 0);
            if (totalBytes > maxTotalSizeMb * 1024 * 1024) {
                onFilesChange(
                    files,
                    `Total ukuran file maksimal ${maxTotalSizeMb} MB.`,
                );
                if (inputEl) inputEl.value = '';
                return;
            }
        }

        onFilesChange(merged, null);
        if (inputEl) inputEl.value = '';
    }

    function removeAt(index: number) {
        const next = files.filter((_, i) => i !== index);
        onFilesChange(next, null);
    }

    function handleDrop(event: DragEvent) {
        event.preventDefault();
        dragging = false;
        applySelected(event.dataTransfer?.files ?? null);
    }

    const hintClass = $derived(
        tone === 'success'
            ? 'text-emerald-700 dark:text-emerald-400'
            : tone === 'danger'
              ? 'text-red-700 dark:text-red-400'
              : 'text-muted-foreground',
    );
</script>

<div>
    <label
        ondragenter={(e) => {
            e.preventDefault();
            dragging = true;
        }}
        ondragover={(e) => {
            e.preventDefault();
            dragging = true;
        }}
        ondragleave={() => (dragging = false)}
        ondrop={handleDrop}
        class="flex cursor-pointer flex-col items-center justify-center gap-1.5 rounded-xl border border-dashed px-3 text-center transition-all duration-200 active:scale-[0.99] {compact
            ? 'py-3'
            : 'py-4'} {dragging
            ? 'scale-[1.01] border-primary bg-primary/5 ring-2 ring-primary/20'
            : 'border-border bg-card/70 hover:border-primary/50 hover:bg-card'}"
    >
        <input
            bind:this={inputEl}
            type="file"
            {accept}
            {multiple}
            onchange={(e) => applySelected(e.currentTarget.files)}
            class="sr-only"
        />
        <span
            class="flex size-8 items-center justify-center rounded-full bg-muted text-muted-foreground transition-transform duration-200 {dragging
                ? '-translate-y-1 scale-110 bg-primary/15 text-primary'
                : ''}"
        >
            <Upload class="size-4" strokeWidth={1.75} />
        </span>
        <span class="text-xs font-medium text-foreground">
            {dragging
                ? 'Lepaskan file di sini...'
                : files.length > 0
                  ? multiple
                      ? 'Tambah file lagi'
                      : 'Ganti file'
                  : placeholder}
        </span>
        <span class="text-[11px] {hintClass}">
            {hint}
        </span>
    </label>

    {#if files.length > 0}
        <div class="mt-2 space-y-1.5">
            {#each files as file, idx (`${file.name}-${file.size}-${idx}`)}
                <div
                    in:fly={{ y: 6, duration: 200 }}
                    out:fade={{ duration: 150 }}
                    class="flex items-center justify-between gap-2 rounded-xl border border-emerald-200/80 bg-card px-3 py-2 dark:border-emerald-800/50"
                >
                    <p class="truncate text-xs font-medium text-foreground">
                        {file.name}
                        <span class="tabular-nums text-muted-foreground">
                            ({Math.max(1, Math.round(file.size / 1024))} KB)
                        </span>
                    </p>
                    <button
                        type="button"
                        class="shrink-0 cursor-pointer text-xs font-medium text-red-700 hover:underline dark:text-red-400"
                        onclick={() => removeAt(idx)}
                    >
                        Hapus
                    </button>
                </div>
            {/each}
        </div>
    {/if}

    {#if error}
        <p class="mt-1.5 text-xs font-medium text-red-700 dark:text-red-400">
            {error}
        </p>
    {/if}
</div>
