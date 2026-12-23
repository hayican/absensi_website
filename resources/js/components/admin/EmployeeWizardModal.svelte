<script lang="ts">
    import { router } from '@inertiajs/svelte';
    import { untrack } from 'svelte';
    import Check from '@lucide/svelte/icons/check';
    import Copy from '@lucide/svelte/icons/copy';
    import Eye from '@lucide/svelte/icons/eye';
    import EyeOff from '@lucide/svelte/icons/eye-off';
    import KeyRound from '@lucide/svelte/icons/key-round';
    import Sparkles from '@lucide/svelte/icons/sparkles';
    import X from '@lucide/svelte/icons/x';
    import PasswordInput from '@/components/PasswordInput.svelte';
    import PasswordRequirements from '@/components/PasswordRequirements.svelte';
    import { Button } from '@/components/ui/button';
    import FileDropzone from '@/components/ui/FileDropzone.svelte';
    import { Input } from '@/components/ui/input';
    import { readXsrfToken } from '@/lib/gpsClient';
    import { todayIsoDate } from '@/lib/timezone';
    import { notify } from '@/lib/statusNotify.svelte';
    import {
        applySanitizedPaste,
        BANK_ACCOUNT_VALIDATION_MESSAGE,
        DEFAULT_EMPLOYEE_OPTIONS,
        employmentStatusLabel,
        extractApiError,
        generateStrongPassword,
        isValidBankAccountNumber,
        isValidIndonesianPhone,
        maritalStatusLabel,
        PHONE_VALIDATION_MESSAGE,
        religionLabel,
        sanitizeDigits,
        sanitizeIndonesianPhone,
        type EmployeeDivisionRef,
        type EmployeeLocationRef,
        type EmployeeOptions,
        type EmployeeRole,
    } from './employeeProfileHelpers';

    let {
        open = $bindable(false),
        offices,
        divisions = [],
        options,
        onCreated,
    }: {
        open: boolean;
        offices: EmployeeLocationRef[];
        divisions?: EmployeeDivisionRef[];
        options?: EmployeeOptions;
        onCreated?: () => void;
    } = $props();

    const resolvedOptions = $derived({
        employment_status:
            options?.employment_status ?? DEFAULT_EMPLOYEE_OPTIONS.employment_status,
        marital_status:
            options?.marital_status ?? DEFAULT_EMPLOYEE_OPTIONS.marital_status,
        religion: options?.religion ?? DEFAULT_EMPLOYEE_OPTIONS.religion,
        banks: options?.banks ?? DEFAULT_EMPLOYEE_OPTIONS.banks,
    });

    let step = $state<1 | 2 | 3>(1);
    let busy = $state(false);
    let formError = $state<string | null>(null);
    let showPassword = $state(false);
    let copied = $state(false);

    // Step 1: Data Karyawan
    let name = $state('');
    let email = $state('');
    let phone = $state('');
    let nikKtp = $state('');
    let birthDate = $state('');
    let maritalStatus = $state('BELUM_MENIKAH');
    let religion = $state('ISLAM');
    let ktpAddress = $state('');
    let currentAddress = $state('');
    let sameAsKtp = $state(false);
    let photoFile = $state<File | null>(null);

    // Step 2: Status Kerja
    let nik = $state('');
    let role = $state<EmployeeRole>('EMPLOYEE');
    let officeLocationId = $state<number>(0);
    let joinDate = $state('');
    let employmentStatus = $state('KONTRAK');
    let contractEndDate = $state('');
    let bankName = $state('');
    let bankAccountNumber = $state('');
    let divisionId = $state<number | ''>('');
    let jobPosition = $state('');

    const selectedOffice = $derived(
        offices.find((o) => o.id === officeLocationId) ?? null,
    );

    // Step 3: Password
    let password = $state('');
    let passwordConfirmation = $state('');
    let actorPassword = $state('');
    let fieldErrors = $state<{
        password?: string;
        password_confirmation?: string;
        actor_password?: string;
    }>({});

    let wasOpen = false;

    function resetWizard() {
        step = 1;
        busy = false;
        formError = null;
        showPassword = false;
        copied = false;

        name = '';
        email = '';
        phone = '';
        nikKtp = '';
        birthDate = '';
        maritalStatus = resolvedOptions.marital_status[0] ?? 'BELUM_MENIKAH';
        religion = resolvedOptions.religion[0] ?? 'ISLAM';
        ktpAddress = '';
        currentAddress = '';
        sameAsKtp = false;
        photoFile = null;

        nik = '';
        role = 'EMPLOYEE';
        officeLocationId = offices[0]?.id ?? 0;
        joinDate = todayIsoDate();
        employmentStatus = resolvedOptions.employment_status[0] ?? 'KONTRAK';
        contractEndDate = '';
        bankName = '';
        bankAccountNumber = '';
        divisionId = '';
        jobPosition = '';

        password = '';
        passwordConfirmation = '';
        actorPassword = '';
        fieldErrors = {};
    }

    $effect(() => {
        const isOpen = open;
        if (isOpen && !wasOpen) {
            untrack(() => resetWizard());
        } else if (!isOpen && wasOpen) {
            untrack(() => {
                formError = null;
                actorPassword = '';
                fieldErrors = {};
            });
        }
        wasOpen = isOpen;
    });

    $effect(() => {
        if (role !== 'HR_ADMIN') {
            untrack(() => {
                actorPassword = '';
                if (fieldErrors.actor_password) {
                    fieldErrors = { ...fieldErrors, actor_password: undefined };
                }
            });
        }
    });

    $effect(() => {
        if (sameAsKtp) {
            currentAddress = ktpAddress;
        }
    });

    $effect(() => {
        if (employmentStatus !== 'KONTRAK' && contractEndDate !== '') {
            contractEndDate = '';
        }
    });

    function validateStep1(): string | null {
        if (!name.trim()) return 'Nama lengkap wajib diisi.';
        if (!email.trim() || !email.includes('@')) return 'Format email tidak valid.';
        const cleanedPhone = phone.trim();
        if (!cleanedPhone) return 'Nomor HP wajib diisi.';
        if (!isValidIndonesianPhone(cleanedPhone)) {
            return PHONE_VALIDATION_MESSAGE;
        }
        if (!/^\d{16}$/.test(nikKtp.trim())) {
            return 'NIK KTP wajib tepat 16 digit angka.';
        }
        if (!birthDate) return 'Tanggal lahir wajib diisi.';
        const todayStr = todayIsoDate();
        if (birthDate >= todayStr) return 'Tanggal lahir harus sebelum hari ini.';
        if (!maritalStatus) return 'Status pernikahan wajib dipilih.';
        if (!religion) return 'Agama wajib dipilih.';
        if (!ktpAddress.trim()) return 'Alamat KTP wajib diisi.';
        const resolvedCurrent = sameAsKtp ? ktpAddress.trim() : currentAddress.trim();
        if (!resolvedCurrent) return 'Alamat domisili saat ini wajib diisi.';
        return null;
    }

    function validateStep2(): string | null {
        if (!nik.trim()) return 'ID Karyawan wajib diisi.';
        if (!officeLocationId) return 'Kantor cabang (homebase) wajib dipilih.';
        if (!joinDate) return 'Tanggal bergabung wajib diisi.';
        if (!employmentStatus) return 'Status kerja wajib dipilih.';
        if (employmentStatus === 'KONTRAK') {
            if (!contractEndDate) {
                return 'Tanggal berakhir kontrak wajib diisi untuk status KONTRAK.';
            }
            if (contractEndDate < joinDate) {
                return 'Tanggal berakhir kontrak tidak boleh sebelum tanggal masuk.';
            }
        }
        const cleanedBankAccount = bankAccountNumber.trim();
        if (!cleanedBankAccount) return 'Nomor rekening bank wajib diisi.';
        if (!isValidBankAccountNumber(cleanedBankAccount)) {
            return BANK_ACCOUNT_VALIDATION_MESSAGE;
        }
        return null;
    }

    function validateStep3(): string | null {
        if (password.length < 12) {
            const msg = 'Password awal minimal 12 karakter.';
            fieldErrors = { password: msg };
            return msg;
        }
        if (!/[A-Z]/.test(password)) {
            const msg = 'Password awal harus mengandung minimal 1 huruf besar (A–Z).';
            fieldErrors = { password: msg };
            return msg;
        }
        if (!/[a-z]/.test(password)) {
            const msg = 'Password awal harus mengandung minimal 1 huruf kecil (a–z).';
            fieldErrors = { password: msg };
            return msg;
        }
        if (!/[0-9]/.test(password)) {
            const msg = 'Password awal harus mengandung minimal 1 angka (0–9).';
            fieldErrors = { password: msg };
            return msg;
        }
        if (!/[^A-Za-z0-9\s]/.test(password)) {
            const msg = 'Password awal harus mengandung minimal 1 simbol (mis. !@#$%).';
            fieldErrors = { password: msg };
            return msg;
        }
        if (password !== passwordConfirmation) {
            const msg = 'Konfirmasi password tidak sama.';
            fieldErrors = { password_confirmation: msg };
            return msg;
        }
        if (role === 'HR_ADMIN' && !actorPassword.trim()) {
            const msg = 'Password Anda (HR Admin) wajib diisi untuk membuat akun HR Admin.';
            fieldErrors = { actor_password: msg };
            return msg;
        }
        return null;
    }

    function nextStep() {
        formError = null;
        if (step === 1) {
            const err = validateStep1();
            if (err) {
                formError = err;
                return;
            }
            step = 2;
            return;
        }
        if (step === 2) {
            const err = validateStep2();
            if (err) {
                formError = err;
                return;
            }
            step = 3;
        }
    }

    function prevStep() {
        formError = null;
        if (step === 3) step = 2;
        else if (step === 2) step = 1;
    }

    async function handleGenerateAndCopy() {
        const generated = generateStrongPassword(12);
        password = generated;
        passwordConfirmation = generated;
        showPassword = true;
        copied = false;
        if (fieldErrors.password || fieldErrors.password_confirmation) {
            fieldErrors = {
                ...fieldErrors,
                password: undefined,
                password_confirmation: undefined,
            };
        }

        try {
            await navigator.clipboard.writeText(generated);
            copied = true;
            setTimeout(() => {
                copied = false;
            }, 2500);
        } catch {
            // Clipboard may be unavailable in insecure contexts; password is still filled cleanly.
        }
    }

    async function submitWizard() {
        fieldErrors = {};
        const err = validateStep1() ?? validateStep2() ?? validateStep3();
        if (err) {
            formError = err;
            return;
        }

        busy = true;
        formError = null;

        try {
            const fd = new FormData();
            fd.append('nik', nik.trim().toUpperCase());
            fd.append('email', email.trim().toLowerCase());
            fd.append('name', name.trim());
            fd.append('phone', phone.trim());
            fd.append('nik_ktp', nikKtp.trim());
            fd.append('birth_date', birthDate);
            fd.append('marital_status', maritalStatus);
            fd.append('religion', religion);
            fd.append('ktp_address', ktpAddress.trim());
            fd.append(
                'current_address',
                (sameAsKtp ? ktpAddress : currentAddress).trim(),
            );
            fd.append('password', password);
            fd.append('password_confirmation', passwordConfirmation);
            fd.append('role', role);
            if (role === 'HR_ADMIN') {
                fd.append('actor_password', actorPassword);
            }
            fd.append('office_location_id', String(officeLocationId));
            fd.append('join_date', joinDate);
            fd.append('employment_status', employmentStatus);
            if (employmentStatus === 'KONTRAK' && contractEndDate) {
                fd.append('contract_end_date', contractEndDate);
            }
            fd.append('bank_account_number', bankAccountNumber.trim());
            if (bankName.trim()) fd.append('bank_name', bankName.trim());
            if (divisionId !== '') fd.append('division_id', String(divisionId));
            if (jobPosition.trim()) fd.append('job_position', jobPosition.trim());
            if (photoFile) fd.append('reference_photo', photoFile);

            const res = await fetch('/admin/users', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: fd,
            });

            const data = (await res.json().catch(() => ({}))) as {
                message?: string;
                errors?: Record<string, string[]>;
            };

            if (!res.ok) {
                fieldErrors = {
                    password: data.errors?.password?.[0],
                    password_confirmation:
                        data.errors?.password_confirmation?.[0],
                    actor_password: data.errors?.actor_password?.[0],
                };
                formError = extractApiError(data, 'Gagal membuat akun karyawan.');
                return;
            }

            open = false;
            notify.success(
                'Karyawan Ditambahkan',
                'Akun berhasil dibuat, saldo cuti & jadwal 90 hari disiapkan.',
            );
            router.reload();
            onCreated?.();
        } catch {
            formError = 'Koneksi bermasalah. Gagal menyimpan data karyawan.';
        } finally {
            busy = false;
        }
    }
</script>

{#if open}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
        aria-labelledby="wizard-title"
    >
        <div
            class="max-h-[92vh] w-full max-w-2xl overflow-y-auto rounded-2xl border border-border bg-card p-5 text-foreground shadow-xl"
        >
            <div class="mb-4 flex items-start justify-between gap-3">
                <div>
                    <h3 id="wizard-title" class="text-base font-semibold">
                        Tambah Karyawan Baru
                    </h3>
                    <p class="mt-0.5 text-xs text-muted-foreground">
                        Langkah {step} dari 3 —
                        {step === 1
                            ? 'Data Pribadi Karyawan'
                            : step === 2
                              ? 'Status Kerja & Bank'
                              : 'Pembuatan Password'}
                    </p>
                </div>
                <button
                    type="button"
                    aria-label="Tutup modal"
                    class="rounded-md p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                    onclick={() => {
                        open = false;
                    }}
                >
                    <X class="size-4" />
                </button>
            </div>

            <!-- 3-step indicator -->
            <div class="mb-5 grid grid-cols-3 gap-2">
                {#each [
                    { num: 1, label: '1. Data Karyawan' },
                    { num: 2, label: '2. Status Kerja' },
                    { num: 3, label: '3. Password' },
                ] as s (s.num)}
                    <div
                        class="rounded-xl border px-3 py-2 text-center text-xs font-medium transition-colors {step ===
                        s.num
                            ? 'border-primary bg-primary text-primary-foreground'
                            : step > s.num
                              ? 'border-emerald-300 bg-emerald-50 text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/40 dark:text-emerald-300'
                              : 'border-border bg-muted/40 text-muted-foreground'}"
                    >
                        {s.label}
                    </div>
                {/each}
            </div>

            {#if step === 1}
                <div class="grid gap-3 text-xs md:grid-cols-2">
                    <label class="block md:col-span-2">
                        <span class="mb-1 block font-medium">Nama Lengkap *</span>
                        <Input
                            bind:value={name}
                            placeholder="Nama lengkap sesuai KTP"
                            class="h-9 text-xs"
                        />
                    </label>
                    <label class="block">
                        <span class="mb-1 block font-medium">Email *</span>
                        <Input
                            bind:value={email}
                            type="email"
                            placeholder="nama@example.com"
                            class="h-9 text-xs"
                        />
                    </label>
                    <label class="block">
                        <span class="mb-1 block font-medium">No. Telepon / HP *</span>
                        <Input
                            bind:value={phone}
                            type="tel"
                            maxlength={13}
                            inputmode="numeric"
                            placeholder="08xxxxxxxxxx (10–13 digit)"
                            class="h-9 font-mono text-xs tabular-nums"
                            oninput={(e) => {
                                const next = sanitizeIndonesianPhone(e.currentTarget.value);
                                e.currentTarget.value = next;
                                phone = next;
                            }}
                            onpaste={(e) =>
                                applySanitizedPaste(e, sanitizeIndonesianPhone, (next) => {
                                    phone = next;
                                })
                            }
                        />
                        <span class="mt-1 block text-[11px] text-muted-foreground">
                            Awali 08, 10–13 digit angka (+62 otomatis jadi 0).
                        </span>
                    </label>
                    <label class="block">
                        <span class="mb-1 block font-medium">NIK KTP (16 Digit) *</span>
                        <Input
                            bind:value={nikKtp}
                            maxlength={16}
                            inputmode="numeric"
                            placeholder="3578xxxxxxxxxxxx"
                            class="h-9 font-mono text-xs tabular-nums"
                            oninput={(e) => {
                                const next = sanitizeDigits(e.currentTarget.value, 16);
                                e.currentTarget.value = next;
                                nikKtp = next;
                            }}
                            onpaste={(e) =>
                                applySanitizedPaste(
                                    e,
                                    (raw) => sanitizeDigits(raw, 16),
                                    (next) => {
                                        nikKtp = next;
                                    },
                                )
                            }
                        />
                    </label>
                    <label class="block">
                        <span class="mb-1 block font-medium">Tanggal Lahir *</span>
                        <Input bind:value={birthDate} type="date" class="h-9 text-xs" />
                    </label>
                    <label class="block">
                        <span class="mb-1 block font-medium">Status Pernikahan *</span>
                        <select
                            bind:value={maritalStatus}
                            class="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs text-foreground"
                        >
                            {#each resolvedOptions.marital_status as opt (opt)}
                                <option value={opt}>{maritalStatusLabel(opt)}</option>
                            {/each}
                        </select>
                    </label>
                    <label class="block">
                        <span class="mb-1 block font-medium">Agama *</span>
                        <select
                            bind:value={religion}
                            class="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs text-foreground"
                        >
                            {#each resolvedOptions.religion as opt (opt)}
                                <option value={opt}>{religionLabel(opt)}</option>
                            {/each}
                        </select>
                    </label>
                    <label class="block md:col-span-2">
                        <span class="mb-1 block font-medium">Alamat KTP *</span>
                        <textarea
                            bind:value={ktpAddress}
                            rows="2"
                            maxlength="1000"
                            placeholder="Alamat lengkap sesuai KTP…"
                            class="w-full rounded-md border border-input bg-background p-2.5 text-xs text-foreground placeholder:text-muted-foreground focus:border-primary focus:ring-2 focus:ring-primary/20 focus:outline-none"
                        ></textarea>
                    </label>
                    <div class="md:col-span-2">
                        <div class="mb-1 flex items-center justify-between gap-2">
                            <span class="font-medium">Alamat Domisili Saat Ini *</span>
                            <label class="flex cursor-pointer items-center gap-1.5 text-xs text-primary">
                                <input type="checkbox" bind:checked={sameAsKtp} />
                                <span>Sama dengan Alamat KTP</span>
                            </label>
                        </div>
                        <textarea
                            bind:value={currentAddress}
                            rows="2"
                            maxlength="1000"
                            disabled={sameAsKtp}
                            placeholder="Alamat domisili saat ini…"
                            class="w-full rounded-md border border-input bg-background p-2.5 text-xs text-foreground placeholder:text-muted-foreground focus:border-primary focus:ring-2 focus:ring-primary/20 focus:outline-none disabled:bg-muted"
                        ></textarea>
                    </div>
                    <div class="block md:col-span-2">
                        <span class="mb-1.5 block font-medium">
                            Foto Profil Referensi (opsional)
                        </span>
                        <FileDropzone
                            compact
                            accept="image/jpeg,image/png,image/webp"
                            allowedMimeTypes={['image/jpeg', 'image/png', 'image/webp']}
                            files={photoFile ? [photoFile] : []}
                            hint="Maksimal 2 MB"
                            placeholder="Pilih foto atau tarik ke sini"
                            onFilesChange={(next) => {
                                photoFile = next[0] ?? null;
                            }}
                        />
                    </div>
                </div>
            {:else if step === 2}
                <div class="grid gap-3 text-xs md:grid-cols-2">
                    <label class="block">
                        <span class="mb-1 block font-medium">ID Karyawan *</span>
                        <Input
                            bind:value={nik}
                            placeholder="EMP001"
                            class="h-9 font-mono text-xs uppercase"
                        />
                    </label>
                    <label class="block">
                        <span class="mb-1 block font-medium">Peran *</span>
                        <select
                            bind:value={role}
                            class="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs text-foreground"
                        >
                            <option value="EMPLOYEE">Karyawan</option>
                            <option value="HR_ADMIN">HR Admin</option>
                        </select>
                    </label>
                    <label class="block md:col-span-2">
                        <span class="mb-1 block font-medium">Kantor Cabang (Homebase) *</span>
                        <select
                            bind:value={officeLocationId}
                            class="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs text-foreground"
                        >
                            {#each offices as o (o.id)}
                                <option value={o.id}>{o.name}</option>
                            {/each}
                        </select>
                        <p class="mt-1 text-[11px] text-muted-foreground">
                            {#if selectedOffice?.default_shift_pattern_name}
                                Pola shift otomatis mengikuti kantor cabang terpilih ({selectedOffice.default_shift_pattern_name}).
                            {:else}
                                Pola shift otomatis mengikuti kantor cabang yang dipilih.
                            {/if}
                        </p>
                    </label>
                    <label class="block md:col-span-2">
                        <span class="mb-1 block font-medium">Status Kerja *</span>
                        <select
                            bind:value={employmentStatus}
                            class="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs text-foreground"
                        >
                            {#each resolvedOptions.employment_status as opt (opt)}
                                <option value={opt}>{employmentStatusLabel(opt)}</option>
                            {/each}
                        </select>
                    </label>
                    <div class="grid gap-3 md:col-span-2 md:grid-cols-2">
                        <label
                            class={employmentStatus === 'KONTRAK'
                                ? 'block'
                                : 'block md:col-span-2'}
                        >
                            <span class="mb-1 block font-medium">Tanggal Masuk *</span>
                            <Input bind:value={joinDate} type="date" class="h-9 text-xs" />
                        </label>
                        {#if employmentStatus === 'KONTRAK'}
                            <label class="block">
                                <span class="mb-1 block font-medium">
                                    Tanggal Berakhir Kontrak *
                                </span>
                                <Input
                                    bind:value={contractEndDate}
                                    type="date"
                                    min={joinDate || undefined}
                                    class="h-9 text-xs"
                                />
                            </label>
                        {/if}
                    </div>
                    <label class="block">
                        <span class="mb-1 block font-medium">Nama Bank</span>
                        <select
                            bind:value={bankName}
                            class="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs text-foreground"
                        >
                            <option value="">-- Pilih Bank (Opsional) --</option>
                            {#each resolvedOptions.banks as bank (bank)}
                                <option value={bank}>{bank}</option>
                            {/each}
                        </select>
                    </label>
                    <label class="block">
                        <span class="mb-1 block font-medium">Nomor Rekening Bank *</span>
                        <Input
                            bind:value={bankAccountNumber}
                            maxlength={20}
                            inputmode="numeric"
                            placeholder="8–20 digit angka"
                            class="h-9 font-mono text-xs tabular-nums"
                            oninput={(e) => {
                                const next = sanitizeDigits(e.currentTarget.value, 20);
                                e.currentTarget.value = next;
                                bankAccountNumber = next;
                            }}
                            onpaste={(e) =>
                                applySanitizedPaste(
                                    e,
                                    (raw) => sanitizeDigits(raw, 20),
                                    (next) => {
                                        bankAccountNumber = next;
                                    },
                                )
                            }
                        />
                        <span class="mt-1 block text-[11px] text-muted-foreground">
                            Hanya angka, 8–20 digit.
                        </span>
                    </label>
                    <label class="block">
                        <span class="mb-1 block font-medium">Divisi</span>
                        <select
                            bind:value={divisionId}
                            class="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs text-foreground"
                        >
                            <option value="">-- Pilih Divisi (Opsional) --</option>
                            {#each divisions as div (div.id)}
                                <option value={div.id}>{div.name}</option>
                            {/each}
                        </select>
                    </label>
                    <label class="block">
                        <span class="mb-1 block font-medium">Jabatan</span>
                        <Input bind:value={jobPosition} class="h-9 text-xs" />
                    </label>
                </div>
            {:else}
                <div class="space-y-4 text-xs">
                    <div
                        class="flex items-start gap-2.5 rounded-xl border border-primary/25 bg-muted/60 p-3 text-foreground"
                    >
                        <KeyRound class="mt-0.5 size-4 shrink-0 text-primary" />
                        <p class="leading-5">
                            Karyawan wajib mengganti password saat login pertama kali ke aplikasi.
                        </p>
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="font-medium text-foreground">Password Awal Akun</span>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            class="h-8 cursor-pointer text-xs"
                            onclick={handleGenerateAndCopy}
                        >
                            {#if copied}
                                <Check class="mr-1.5 size-3.5 text-emerald-600 dark:text-emerald-400" />
                                Disalin!
                            {:else}
                                <Sparkles class="mr-1.5 size-3.5" />
                                Buat &amp; Salin
                                <Copy class="ml-1.5 size-3 text-muted-foreground" />
                            {/if}
                        </Button>
                    </div>

                    <div class="grid gap-3 md:grid-cols-2">
                        <div>
                            <label for="wizard-new-password" class="mb-1 block font-medium">
                                Password (min 12 karakter) *
                            </label>
                            <div class="relative">
                                <Input
                                    id="wizard-new-password"
                                    bind:value={password}
                                    type={showPassword ? 'text' : 'password'}
                                    placeholder="Minimal 12 karakter"
                                    aria-invalid={Boolean(fieldErrors.password)}
                                    oninput={() => {
                                        if (fieldErrors.password) {
                                            fieldErrors = {
                                                ...fieldErrors,
                                                password: undefined,
                                            };
                                        }
                                    }}
                                    class="h-9 pr-9 text-xs"
                                />
                                <button
                                    type="button"
                                    aria-label={showPassword
                                        ? 'Sembunyikan password'
                                        : 'Lihat password'}
                                    class="absolute top-1/2 right-2 -translate-y-1/2 text-muted-foreground hover:text-foreground"
                                    onclick={() => {
                                        showPassword = !showPassword;
                                    }}
                                >
                                    {#if showPassword}
                                        <EyeOff class="size-4" />
                                    {:else}
                                        <Eye class="size-4" />
                                    {/if}
                                </button>
                            </div>
                            {#if fieldErrors.password}
                                <p role="alert" class="mt-1 text-[11px] font-medium text-red-600 dark:text-red-400">
                                    {fieldErrors.password}
                                </p>
                            {/if}
                            <PasswordRequirements {password} />
                        </div>
                        <div>
                            <label for="wizard-password-confirmation" class="mb-1 block font-medium">
                                Konfirmasi Password *
                            </label>
                            <Input
                                id="wizard-password-confirmation"
                                bind:value={passwordConfirmation}
                                type={showPassword ? 'text' : 'password'}
                                placeholder="Ulangi password"
                                aria-invalid={Boolean(fieldErrors.password_confirmation)}
                                oninput={() => {
                                    if (fieldErrors.password_confirmation) {
                                        fieldErrors = {
                                            ...fieldErrors,
                                            password_confirmation: undefined,
                                        };
                                    }
                                }}
                                class="h-9 text-xs"
                            />
                            {#if fieldErrors.password_confirmation}
                                <p role="alert" class="mt-1 text-[11px] font-medium text-red-600 dark:text-red-400">
                                    {fieldErrors.password_confirmation}
                                </p>
                            {/if}
                        </div>
                    </div>

                    {#if role === 'HR_ADMIN'}
                        <div class="rounded-xl border border-amber-300 bg-amber-50/70 p-3 dark:border-amber-800/60 dark:bg-amber-950/30">
                            <label class="block" for="wizard-actor-password">
                                <span class="mb-1 block font-medium text-foreground">
                                    Password Anda (HR Admin) *
                                </span>
                                <PasswordInput
                                    id="wizard-actor-password"
                                    value={actorPassword}
                                    oninput={(e: Event & { currentTarget: HTMLInputElement }) => {
                                        actorPassword = e.currentTarget.value;
                                        if (fieldErrors.actor_password) {
                                            fieldErrors = {
                                                ...fieldErrors,
                                                actor_password: undefined,
                                            };
                                        }
                                    }}
                                    autocomplete="current-password"
                                    placeholder="Masukkan password akun HR Admin Anda"
                                    class="h-9 text-xs"
                                />
                            </label>
                            <p class="mt-1 text-[11px] text-muted-foreground">
                                Masukkan ulang password Anda untuk membuat akun HR Admin baru.
                            </p>
                            {#if fieldErrors.actor_password}
                                <p role="alert" class="mt-1 text-[11px] font-medium text-red-600 dark:text-red-400">
                                    {fieldErrors.actor_password}
                                </p>
                            {/if}
                        </div>
                    {/if}
                </div>
            {/if}

            {#if formError}
                <div
                    role="alert"
                    class="mt-4 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {formError}
                </div>
            {/if}

            <div class="mt-5 flex items-center justify-between gap-2 border-t border-border pt-3">
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    disabled={busy}
                    onclick={() => {
                        if (step === 1) {
                            open = false;
                        } else {
                            prevStep();
                        }
                    }}
                >
                    {step === 1 ? 'Batal' : 'Sebelumnya'}
                </Button>

                {#if step < 3}
                    <Button
                        type="button"
                        size="sm"
                        class="bg-primary text-primary-foreground hover:bg-[#4E2E17] dark:hover:bg-primary/90"
                        onclick={nextStep}
                    >
                        Selanjutnya
                    </Button>
                {:else}
                    <Button
                        type="button"
                        size="sm"
                        disabled={busy}
                        class="bg-primary text-primary-foreground hover:bg-[#4E2E17] dark:hover:bg-primary/90"
                        onclick={submitWizard}
                    >
                        {busy ? 'Menyimpan…' : 'Buat Akun Karyawan'}
                    </Button>
                {/if}
            </div>
        </div>
    </div>
{/if}
