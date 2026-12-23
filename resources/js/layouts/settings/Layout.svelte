<script lang="ts">
    import type { Snippet } from 'svelte';

    let {
        children,
    }: {
        children?: Snippet;
    } = $props();
</script>

<div class="p-6">
    <section class="mx-auto max-w-3xl space-y-6">
        {@render children?.()}
    </section>
</div>
