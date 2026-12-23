<script module lang="ts">
    import { edit as editAppearance } from '@/routes/appearance';

    export const layout = {
        breadcrumbs: [
            {
                title: 'Tampilan',
                href: editAppearance(),
            },
        ],
    };
</script>

<script lang="ts">
    import AppearanceTabs from '@/components/AppearanceTabs.svelte';
    import AppHead from '@/components/AppHead.svelte';
    import Heading from '@/components/Heading.svelte';
</script>

<AppHead title="Tampilan" />

<h1 class="sr-only">Tampilan</h1>

<div class="space-y-6">
    <Heading
        variant="small"
        title="Tampilan"
        description="Pilih tema tampilan Terang, Gelap, atau ikuti pengaturan Sistem perangkat Anda."
    />
    <AppearanceTabs />
</div>
