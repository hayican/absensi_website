<script lang="ts">
    import { cn } from '@/lib/utils';

    let {
        class: className = '',
        ...rest
    }: {
        class?: string;
        [key: string]: unknown;
    } = $props();
</script>

<img
    src="/images/logo-absensi-web.svg"
    alt="Absensi Web"
    class={cn('object-contain', className)}
    {...rest}
/>
