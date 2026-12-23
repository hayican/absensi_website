<script lang="ts">
    import type { Snippet } from 'svelte';
    import AppContent from '@/components/AppContent.svelte';
    import AppShell from '@/components/AppShell.svelte';
    import AppSidebar from '@/components/AppSidebar.svelte';
    import AppSidebarHeader from '@/components/AppSidebarHeader.svelte';
    import StatusNotificationHost from '@/components/StatusNotificationHost.svelte';
    import KeyboardShortcuts from '@/components/KeyboardShortcuts.svelte';
    import { Toaster } from '@/components/ui/sonner';
    import type { BreadcrumbItem } from '@/types';

    let {
        breadcrumbs = [],
        children,
    }: {
        breadcrumbs?: BreadcrumbItem[];
        children?: Snippet;
    } = $props();
</script>

<AppShell variant="sidebar">
    <AppSidebar />
    <AppContent variant="sidebar" class="min-w-0 overflow-x-clip md:pl-4 lg:pl-6">
        <AppSidebarHeader {breadcrumbs} />
        {@render children?.()}
    </AppContent>
    <StatusNotificationHost />
    <KeyboardShortcuts />
    <Toaster />
</AppShell>
