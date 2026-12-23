<script lang="ts">
    import { router } from '@inertiajs/svelte';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import { readXsrfToken } from '@/lib/gpsClient';

    let {
        email,
        phone,
        embedded = false,
    }: {
        email: string;
        phone: string | null;
        embedded?: boolean;
    } = $props();

    let emailValue = $state('');
    let phoneValue = $state('');
    let currentPassword = $state('');
    let busy = $state(false);
    let errors = $state<Record<string, string>>({});
    let success = $state<string | null>(null);

    $effect(() => {
        emailValue = email;
        phoneValue = phone ?? '';
    });

    const emailChanged = $derived(emailValue.trim().toLowerCase() !== email.toLowerCase());

    async function submit(event: SubmitEvent): Promise<void> {
        event.preventDefault();
        busy = true;
        errors = {};
        success = null;
        try {
            const res = await fetch('/settings/contact', {
                method: 'PATCH',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify({
                    email: emailValue,
                    phone: phoneValue,
                    current_password: emailChanged ? currentPassword : null,
                }),
            });
            const data = (await res.json().catch(() => ({}))) as {
                message?: string;
                errors?: Record<string, string[]>;
            };
            if (!res.ok) {
                errors = Object.fromEntries(
                    Object.entries(data.errors ?? {}).map(([key, list]) => [key, list[0] ?? '']),
                );
                if (Object.keys(errors).length === 0) errors = { form: data.message ?? 'Gagal menyimpan kontak.' };
                return;
            }
            success = data.message ?? 'Kontak berhasil diperbarui.';
            currentPassword = '';
            router.reload();
        } catch {
            errors = { form: 'Koneksi gagal. Coba lagi.' };
        } finally {
            busy = false;
        }
    }
</script>

{#snippet contactForm()}
    <form class="grid gap-3 {embedded ? '' : 'px-4 py-3.5'}" onsubmit={submit}>
        <label class="grid gap-1 text-xs font-medium">
            Email
            <Input type="email" bind:value={emailValue} required maxlength={255} autocomplete="email" class="h-9 text-xs" />
            {#if errors.email}<span role="alert" class="text-red-600 dark:text-red-400">{errors.email}</span>{/if}
        </label>
        <label class="grid gap-1 text-xs font-medium">
            No. HP
            <Input type="tel" inputmode="numeric" bind:value={phoneValue} required placeholder="08xxxxxxxxxx" autocomplete="tel" class="h-9 text-xs" />
            {#if errors.phone}<span role="alert" class="text-red-600 dark:text-red-400">{errors.phone}</span>{/if}
        </label>
        {#if emailChanged}
            <label class="grid gap-1 text-xs font-medium">
                Password saat ini (wajib untuk mengubah email)
                <Input type="password" bind:value={currentPassword} required autocomplete="current-password" class="h-9 text-xs" />
                {#if errors.current_password}<span role="alert" class="text-red-600 dark:text-red-400">{errors.current_password}</span>{/if}
            </label>
        {/if}
        {#if errors.form}
            <div role="alert" class="rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300">{errors.form}</div>
        {/if}
        {#if success}
            <div role="status" class="rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300">{success}</div>
        {/if}
        <div>
            <Button type="submit" size="sm" disabled={busy}>{busy ? 'Menyimpan…' : 'Simpan'}</Button>
        </div>
    </form>
{/snippet}

{#if embedded}
    {@render contactForm()}
{:else}
    <section class="overflow-hidden rounded-2xl border border-border bg-card" aria-labelledby="contact-edit-title">
        <div class="border-b border-border px-4 py-3">
            <h2 id="contact-edit-title" class="text-base font-medium text-foreground">Edit kontak</h2>
            <p class="mt-0.5 text-xs text-muted-foreground">Anda dapat mengubah email dan nomor HP sendiri.</p>
        </div>
        {@render contactForm()}
    </section>
{/if}
