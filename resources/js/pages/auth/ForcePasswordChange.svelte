<script module lang="ts">
    export const layout = {
        title: 'Buat password baru',
        description:
            'Demi keamanan akun, silakan ganti password awal Anda sebelum melanjutkan.',
    };
</script>

<script lang="ts">
    import { Form, router } from '@inertiajs/svelte';
    import SecurityController from '@/actions/App/Http/Controllers/Settings/SecurityController';
    import AppHead from '@/components/AppHead.svelte';
    import InputError from '@/components/InputError.svelte';
    import PasswordInput from '@/components/PasswordInput.svelte';
    import PasswordRequirements from '@/components/PasswordRequirements.svelte';
    import { Button } from '@/components/ui/button';
    import { Label } from '@/components/ui/label';
    import { Spinner } from '@/components/ui/spinner';
    import { logout } from '@/routes';

    let {
        passwordRules,
        status = '',
    }: {
        passwordRules: string;
        status?: string;
    } = $props();

    let newPassword = $state('');
    let loggingOut = $state(false);
    let requestError = $state<string | null>(null);

    function handleLogout() {
        loggingOut = true;
        router.post(
            logout.url(),
            {},
            {
                onFinish: () => {
                    loggingOut = false;
                },
            },
        );
    }
</script>

<AppHead title="Buat Password Baru" />

{#if status}
    <div
        role="status"
        class="mb-4 rounded-[10px] border border-amber-300 bg-amber-50 px-3.5 py-2.5 text-xs leading-5 font-medium text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-200"
    >
        {status}
    </div>
{/if}

<Form
    {...SecurityController.update.form()}
    class="flex flex-col gap-5"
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
                class="rounded-[10px] border border-red-200 bg-red-50 px-3.5 py-2.5 text-xs leading-5 text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
            >
                {requestError}
            </div>
        {/if}

        <div class="grid gap-5">
            <div class="grid gap-2">
                <Label for="current_password">Password saat ini</Label>
                <PasswordInput
                    id="current_password"
                    class="h-12 rounded-[10px] px-4 text-base"
                    name="current_password"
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
                    class="h-12 rounded-[10px] px-4 text-base"
                    name="password"
                    value={newPassword}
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
                    class="h-12 rounded-[10px] px-4 text-base"
                    name="password_confirmation"
                    required
                    autocomplete="new-password"
                    placeholder="Konfirmasi password"
                    passwordrules={passwordRules}
                    aria-invalid={Boolean(errors.password_confirmation)}
                />
                <InputError message={errors.password_confirmation} />
            </div>

            <div class="mt-2 flex flex-col gap-3">
                <Button
                    type="submit"
                    class="h-14 w-full rounded-[10px] bg-primary text-base font-medium text-primary-foreground transition-colors hover:bg-[#4E2E17] dark:hover:bg-primary/90"
                    disabled={processing || loggingOut}
                    data-test="update-password-button"
                >
                    {#if processing}<Spinner />{/if}
                    Simpan &amp; Lanjutkan
                </Button>

                <Button
                    type="button"
                    variant="outline"
                    class="h-12 w-full rounded-[10px] border-border bg-transparent text-sm font-medium text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                    disabled={processing || loggingOut}
                    onclick={handleLogout}
                    data-test="logout-button"
                >
                    {#if loggingOut}<Spinner />{/if}
                    Keluar
                </Button>
            </div>
        </div>
    {/snippet}
</Form>
