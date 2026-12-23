<script module lang="ts">
    import { edit } from '@/routes/security';

    export const layout = {
        breadcrumbs: [
            {
                title: 'Keamanan Akun',
                href: edit(),
            },
        ],
    };
</script>

<script lang="ts">
    import { Form, Link } from '@inertiajs/svelte';
    import ArrowLeft from '@lucide/svelte/icons/arrow-left';
    import SecurityController from '@/actions/App/Http/Controllers/Settings/SecurityController';
    import AppHead from '@/components/AppHead.svelte';
    import Heading from '@/components/Heading.svelte';
    import InputError from '@/components/InputError.svelte';
    import PasswordInput from '@/components/PasswordInput.svelte';
    import PasswordRequirements from '@/components/PasswordRequirements.svelte';
    import { Button } from '@/components/ui/button';
    import { Label } from '@/components/ui/label';
    import { toUrl } from '@/lib/utils';
    import { edit as editProfile } from '@/routes/profile';

    let {
        passwordRules,
        mustChangePassword = false,
    }: {
        passwordRules: string;
        mustChangePassword?: boolean;
    } = $props();

    let newPassword = $state('');
    let requestError = $state<string | null>(null);
</script>

<AppHead title="Keamanan Akun" />

<h1 class="sr-only">Keamanan Akun</h1>

<div class="space-y-6">
    {#if !mustChangePassword}
        <div>
            <Link
                href={toUrl(editProfile())}
                class="-ml-2 inline-flex min-h-10 items-center gap-1.5 rounded-lg px-2 text-xs font-medium text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
            >
                <ArrowLeft class="size-4" strokeWidth={1.5} />
                Kembali ke Profil
            </Link>
        </div>
    {/if}

    <Heading
        variant="small"
        title="Ubah Password"
        description="Pilih password yang kuat agar akun Anda aman."
    />

    {#if mustChangePassword}
        <div
            role="alert"
            class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-xs text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300"
        >
            Ganti password Anda dulu sebelum masuk ke menu utama.
        </div>
    {/if}

    <Form
        {...SecurityController.update.form()}
        class="space-y-6"
        options={{ preserveScroll: true }}
        resetOnSuccess
        resetOnError={['current_password']}
        onStart={() => {
            requestError = null;
        }}
        onSuccess={() => {
            newPassword = '';
            requestError = null;
        }}
        onHttpException={(response) => {
            if (response.status === 429) {
                requestError =
                    'Terlalu banyak percobaan ubah password. Tunggu sebentar lalu coba lagi.';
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
            {#if requestError}
                <div
                    role="alert"
                    class="rounded-lg border border-red-200 bg-red-50 px-3.5 py-2.5 text-xs leading-5 text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {requestError}
                </div>
            {/if}

            <div class="grid gap-2">
                <Label for="current_password">Password saat ini</Label>
                <PasswordInput
                    id="current_password"
                    name="current_password"
                    class="mt-1 block h-11 w-full"
                    required
                    autocomplete="current-password"
                    placeholder="Password saat ini"
                    aria-invalid={Boolean(errors.current_password)}
                />
                <InputError message={errors.current_password} />
            </div>

            <div class="grid gap-2">
                <Label for="password">Password baru</Label>
                <PasswordInput
                    id="password"
                    name="password"
                    value={newPassword}
                    class="mt-1 block h-11 w-full"
                    required
                    autocomplete="new-password"
                    placeholder="Password baru"
                    passwordrules={passwordRules}
                    aria-invalid={Boolean(errors.password)}
                    oninput={(e: Event & { currentTarget: HTMLInputElement }) => {
                        newPassword = e.currentTarget.value;
                    }}
                />
                <PasswordRequirements password={newPassword} />
                <InputError message={errors.password} />
            </div>

            <div class="grid gap-2">
                <Label for="password_confirmation">Konfirmasi password</Label>
                <PasswordInput
                    id="password_confirmation"
                    name="password_confirmation"
                    class="mt-1 block h-11 w-full"
                    required
                    autocomplete="new-password"
                    placeholder="Konfirmasi password"
                    passwordrules={passwordRules}
                    aria-invalid={Boolean(errors.password_confirmation)}
                />
                <InputError message={errors.password_confirmation} />
            </div>

            <div class="flex items-center gap-4">
                <Button
                    type="submit"
                    disabled={processing}
                    data-test="update-password-button"
                    class="min-h-12 md:min-h-9"
                >
                    Simpan Password
                </Button>
            </div>
        {/snippet}
    </Form>
</div>


