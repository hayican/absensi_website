<script module lang="ts">
    export const layout = {
        title: 'Verifikasi email',
        description:
            'Buka tautan verifikasi yang baru saja kami kirim ke email Anda.',
    };
</script>

<script lang="ts">
    import { Form } from '@inertiajs/svelte';
    import AppHead from '@/components/AppHead.svelte';
    import TextLink from '@/components/TextLink.svelte';
    import { Button } from '@/components/ui/button';
    import { Spinner } from '@/components/ui/spinner';
    import { logout } from '@/routes';

    let {
        status = '',
    }: {
        status?: string;
    } = $props();
</script>

<AppHead title="Verifikasi email" />

{#if status === 'verification-link-sent'}
    <div class="mb-4 text-center text-sm font-medium text-emerald-600 dark:text-emerald-400">
        Tautan verifikasi baru sudah dikirim ke email Anda.
    </div>
{/if}

<Form action="/email/verification-notification" method="post" class="space-y-6 text-center">
    {#snippet children({ processing })}
        <Button type="submit" disabled={processing} variant="secondary">
            {#if processing}<Spinner />{/if}
            Kirim ulang email verifikasi
        </Button>

        <TextLink href={logout()} as="button" class="mx-auto block text-sm">
            Keluar
        </TextLink>
    {/snippet}
</Form>
