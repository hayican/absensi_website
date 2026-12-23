<script module lang="ts">
    export const layout = {
        title: 'Selamat datang kembali!',
        description: 'Silakan masuk dengan akun kerja Anda.',
    };
</script>

<script lang="ts">
    import { Form } from '@inertiajs/svelte';
    import AlertTriangle from '@lucide/svelte/icons/alert-triangle';
    import Lock from '@lucide/svelte/icons/lock';
    import AppHead from '@/components/AppHead.svelte';
    import InputError from '@/components/InputError.svelte';
    import PasswordInput from '@/components/PasswordInput.svelte';
    import { Button } from '@/components/ui/button';
    import { Checkbox } from '@/components/ui/checkbox';
    import { Input } from '@/components/ui/input';
    import { Label } from '@/components/ui/label';
    import { Spinner } from '@/components/ui/spinner';
    import { store } from '@/routes/login';

    type AccountAlert = {
        kind: 'locked' | 'disabled';
        title: string;
        message: string;
    };

    let {
        status = '',
    }: {
        status?: string;
    } = $props();

    let requestError = $state<string | null>(null);

    function classifyEmailAlert(message?: string): AccountAlert | null {
        if (!message) {
            return null;
        }
        const normalized = message.toLowerCase();
        if (
            normalized.includes('terkunci') ||
            normalized.includes('terlalu banyak percobaan')
        ) {
            return {
                kind: 'locked',
                title: 'Akun Terkunci Sementara',
                message,
            };
        }
        if (normalized.includes('dinonaktifkan')) {
            return {
                kind: 'disabled',
                title: 'Akun Dinonaktifkan',
                message,
            };
        }
        return null;
    }
</script>

<AppHead title="Masuk" />

{#if status}
    <div class="mb-4 text-center text-sm font-medium text-emerald-600 dark:text-emerald-400">
        {status}
    </div>
{/if}


<Form
    {...store.form()}
    resetOnSuccess={['password']}
    class="flex flex-col gap-5"
    onStart={() => {
        requestError = null;
    }}
    onSuccess={() => {
        requestError = null;
    }}
    onHttpException={(response) => {
        if (response.status === 429) {
            requestError =
                'Terlalu banyak percobaan masuk. Tunggu sebentar lalu coba lagi.';
        } else if (response.status === 419) {
            requestError =
                'Sesi berakhir. Silakan muat ulang halaman lalu coba lagi.';
        } else {
            requestError =
                'Terjadi gangguan pada server. Silakan coba lagi beberapa saat.';
        }
        return false;
    }}
    onNetworkError={() => {
        requestError =
            'Koneksi terputus. Periksa jaringan Anda lalu coba lagi.';
        return false;
    }}
>
    {#snippet children({ errors, processing })}
        {@const accountAlert = classifyEmailAlert(errors.email)}

        {#if accountAlert}
            <div
                role="alert"
                class="flex items-start gap-3 rounded-[10px] border p-3.5 text-xs leading-5 {accountAlert.kind ===
                'locked'
                    ? 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-200'
                    : 'border-red-300 bg-red-50 text-red-900 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-200'}"
            >
                {#if accountAlert.kind === 'locked'}
                    <Lock
                        class="mt-0.5 size-4 shrink-0 text-amber-700 dark:text-amber-400"
                        aria-hidden="true"
                    />
                {:else}
                    <AlertTriangle
                        class="mt-0.5 size-4 shrink-0 text-red-700 dark:text-red-400"
                        aria-hidden="true"
                    />
                {/if}
                <div class="min-w-0">
                    <p class="font-semibold">{accountAlert.title}</p>
                    <p class="mt-0.5">{accountAlert.message}</p>
                </div>
            </div>
        {/if}

        {#if requestError}
            <div
                role="alert"
                class="rounded-[10px] border border-red-200 bg-red-50 px-3.5 py-2.5 text-xs leading-5 text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
            >
                {requestError}
            </div>
        {/if}

        <div class="grid gap-5">
            <div class="grid gap-2">
                <Label for="email">ID atau Email</Label>
                <Input
                    id="email"
                    class="h-12 rounded-[10px] px-4 text-base"
                    type="text"
                    name="email"
                    required
                    autocomplete="email"
                    placeholder="ID atau email@example.com"
                    aria-invalid={Boolean(errors.email)}
                />
                <InputError message={accountAlert ? undefined : errors.email} />
            </div>

            <div class="grid gap-2">
                <Label for="password">Password</Label>
                <PasswordInput
                    id="password"
                    class="h-12 rounded-[10px] px-4 text-base"
                    name="password"
                    required
                    autocomplete="current-password"
                    placeholder="Password"
                    aria-invalid={Boolean(errors.password)}
                />
                <InputError message={errors.password} />
                <p class="text-xs text-muted-foreground">
                    Lupa password? Hubungi HR untuk reset.
                </p>
            </div>

            <div class="flex items-center justify-between">
                <Label for="remember" class="flex items-center space-x-3">
                    <Checkbox id="remember" name="remember" />
                    <span>Ingat saya</span>
                </Label>
            </div>

            <Button
                type="submit"
                class="mt-2 h-14 w-full rounded-[10px] bg-primary text-base font-medium text-primary-foreground transition-colors hover:bg-[#4E2E17] dark:hover:bg-primary/90"
                disabled={processing}
                data-test="login-button"
            >
                {#if processing}<Spinner />{/if}
                Masuk
            </Button>
        </div>
    {/snippet}
</Form>
