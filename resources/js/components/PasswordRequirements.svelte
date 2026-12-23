<script lang="ts">
    import Check from '@lucide/svelte/icons/check';
    import X from '@lucide/svelte/icons/x';

    let { password }: { password: string } = $props();

    const rules = $derived([
        { label: 'Minimal 12 karakter', met: password.length >= 12 },
        { label: 'Minimal 1 huruf besar (A–Z)', met: /[A-Z]/.test(password) },
        { label: 'Minimal 1 huruf kecil (a–z)', met: /[a-z]/.test(password) },
        { label: 'Minimal 1 angka (0–9)', met: /[0-9]/.test(password) },
        {
            label: 'Minimal 1 simbol (mis. !@#$%)',
            met: /[^A-Za-z0-9\s]/.test(password),
        },
    ]);
</script>

<ul class="mt-1.5 space-y-1 text-xs" aria-label="Syarat kata sandi">
    {#each rules as rule (rule.label)}
        <li
            class="flex items-center gap-1.5 {rule.met
                ? 'text-emerald-600 dark:text-emerald-400'
                : 'text-red-600 dark:text-red-400'}"
        >
            {#if rule.met}
                <Check class="size-3.5 shrink-0" aria-hidden="true" />
            {:else}
                <X class="size-3.5 shrink-0" aria-hidden="true" />
            {/if}
            <span>{rule.label}</span>
        </li>
    {/each}
</ul>
