<script lang="ts">
    import { router } from '@inertiajs/svelte';
    import { onDestroy, untrack } from 'svelte';
    import X from '@lucide/svelte/icons/x';
    import PasswordInput from '@/components/PasswordInput.svelte';
    import { Button } from '@/components/ui/button';
    import FileDropzone from '@/components/ui/FileDropzone.svelte';
    import { Input } from '@/components/ui/input';
    import { readXsrfToken } from '@/lib/gpsClient';
    import { notify } from '@/lib/statusNotify.svelte';
    import {
        applySanitizedPaste,
        BANK_ACCOUNT_VALIDATION_MESSAGE,
        DEFAULT_EMPLOYEE_OPTIONS,
        employmentStatusLabel,
        extractApiError,
        fetchEmployeeDetail,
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
        type EmployeePatternRef,
        type EmployeeRole,
    } from './employeeProfileHelpers';

    let {
        userId = $bindable<number | null>(null),
        currentUserId,
        offices,
        patterns,
        divisions = [],
        options,
        onUpdated,
    }: {
        userId: number | null;
        currentUserId: number;
        offices: EmployeeLocationRef[];
        patterns: EmployeePatternRef[];
        divisions?: EmployeeDivisionRef[];
        options?: EmployeeOptions;
        onUpdated?: () => void;
    } = $props();

    const resolvedOptions = $derived({
        employment_status:
            options?.employment_status ?? DEFAULT_EMPLOYEE_OPTIONS.employment_status,
        marital_status:
            options?.marital_status ?? DEFAULT_EMPLOYEE_OPTIONS.marital_status,
        religion: options?.religion ?? DEFAULT_EMPLOYEE_OPTIONS.religion,
        banks: options?.banks ?? DEFAULT_EMPLOYEE_OPTIONS.banks,
    });

    let loading = $state(false);
    let busy = $state(false);
    let modalError = $state<string | null>(null);
    let loadError = $state<string | null>(null);
    let loadedController: AbortController | null = null;

    let nik = $state('');
    let email = $state('');
    let name = $state('');
    let phone = $state('');
    let nikKtp = $state('');
    let birthDate = $state('');
    let maritalStatus = $state('');
    let religion = $state('');
    let ktpAddress = $state('');
    let currentAddress = $state('');
    let sameAsKtp = $state(false);

    let role = $state<EmployeeRole>('EMPLOYEE');
    let initialRole = $state<EmployeeRole>('EMPLOYEE');
    let actorPassword = $state('');
    let fieldErrors = $state<{ nik?: string; actor_password?: string }>({});
    let officeLocationId = $state<number>(0);
    let defaultShiftPatternId = $state<number | ''>('');
    let joinDate = $state('');
    let employmentStatus = $state('TETAP');
    let contractEndDate = $state('');
    let bankName = $state('');
    let bankAccountNumber = $state('');
    let divisionId = $state<number | ''>('');
    let loadedDivisionName = $state<string | null>(null);
    let jobPosition = $state('');
    let isActive = $state(true);
    let photoFile = $state<File | null>(null);

    const bankOptions = $derived(
        bankName && !resolvedOptions.banks.includes(bankName)
            ? [
                  ...resolvedOptions.banks.map((bank) => ({
                      value: bank,
                      label: bank,
                  })),
                  { value: bankName, label: `${bankName} (tersimpan)` },
              ]
            : resolvedOptions.banks.map((bank) => ({
                  value: bank,
                  label: bank,
              })),
    );

    const divisionOptions = $derived(
        divisionId !== '' &&
            !divisions.some((d) => d.id === Number(divisionId))
            ? [
                  ...divisions,
                  {
                      id: Number(divisionId),
                      name: `${loadedDivisionName ?? `Divisi #${divisionId}`} (tersimpan)`,
                  },
              ]
            : divisions,
    );

    const isSelfEdit = $derived(userId !== null && userId === currentUserId);
    const isPromotingToHr = $derived(
        !isSelfEdit && initialRole !== 'HR_ADMIN' && role === 'HR_ADMIN',
    );

    $effect(() => {
        if (!isPromotingToHr) {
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

    $effect(() => {
        const targetId = userId;
        loadedController?.abort();
        loadedController = null;

        if (targetId === null) {
            untrack(() => {
                loading = false;
                modalError = null;
                loadError = null;
                photoFile = null;
                initialRole = 'EMPLOYEE';
                actorPassword = '';
                fieldErrors = {};
            });
            return;
        }

        const controller = new AbortController();
        loadedController = controller;

        untrack(() => {
            loading = true;
            modalError = null;
            loadError = null;
            photoFile = null;
            sameAsKtp = false;
            initialRole = 'EMPLOYEE';
            actorPassword = '';
            fieldErrors = {};
        });

        void (async () => {
            try {
                const detail = await fetchEmployeeDetail(targetId, controller.signal);
                if (controller.signal.aborted) return;

                nik = detail.nik;
                email = detail.email;
                name = detail.name;
                phone = detail.phone ?? '';
                nikKtp = detail.nik_ktp ?? '';
                birthDate = detail.birth_date ? detail.birth_date.slice(0, 10) : '';
                maritalStatus = detail.marital_status ?? '';
                religion = detail.religion ?? '';
                ktpAddress = detail.ktp_address ?? '';
                currentAddress = detail.current_address ?? '';
                sameAsKtp =
                    Boolean(detail.ktp_address) &&
                    detail.ktp_address === detail.current_address;
                initialRole = detail.role;
                role = detail.role;
                officeLocationId = detail.office_location_id;
                defaultShiftPatternId = detail.default_shift_pattern_id ?? '';
                joinDate = detail.join_date.slice(0, 10);
                employmentStatus = detail.employment_status ?? 'TETAP';
                contractEndDate = detail.contract_end_date
                    ? detail.contract_end_date.slice(0, 10)
                    : '';
                bankName = detail.bank_name ?? '';
                bankAccountNumber = detail.bank_account_number ?? '';
                divisionId = detail.division_id ?? '';
                loadedDivisionName = detail.division_name ?? null;
                jobPosition = detail.job_position ?? '';
                isActive = detail.is_active;
            } catch (err) {
                if ((err as { name?: string })?.name === 'AbortError') return;
                loadError =
                    err instanceof Error
                        ? err.message
                        : 'Gagal memuat data karyawan.';
            } finally {
                if (loadedController === controller) {
                    loading = false;
                }
            }
        })();
    });

    onDestroy(() => {
        loadedController?.abort();
    });

    async function submitEdit() {
        if (userId === null || loading || loadError) return;

        modalError = null;
        fieldErrors = {};
        const cleanedNik = nik.trim().toUpperCase();
        if (!cleanedNik) {
            const msg = 'ID Karyawan wajib diisi.';
            fieldErrors = { nik: msg };
            modalError = msg;
            return;
        }
        if (!name.trim()) {
            modalError = 'Nama lengkap wajib diisi.';
            return;
        }
        const cleanedPhone = phone.trim();
        if (cleanedPhone && !isValidIndonesianPhone(cleanedPhone)) {
            modalError = PHONE_VALIDATION_MESSAGE;
            return;
        }
        if (nikKtp.trim() && !/^\d{16}$/.test(nikKtp.trim())) {
            modalError = 'NIK KTP harus tepat 16 digit angka.';
            return;
        }
        const cleanedBankAccount = bankAccountNumber.trim();
        if (cleanedBankAccount && !isValidBankAccountNumber(cleanedBankAccount)) {
            modalError = BANK_ACCOUNT_VALIDATION_MESSAGE;
            return;
        }
        if (employmentStatus === 'KONTRAK') {
            if (!contractEndDate) {
                modalError = 'Tanggal berakhir kontrak wajib diisi untuk status KONTRAK.';
                return;
            }
            if (contractEndDate < joinDate) {
                modalError = 'Tanggal berakhir kontrak tidak boleh sebelum tanggal masuk.';
                return;
            }
        }
        if (isPromotingToHr && !actorPassword.trim()) {
            const msg = 'Password Anda (HR Admin) wajib diisi untuk mempromosikan ke HR Admin.';
            fieldErrors = { actor_password: msg };
            modalError = msg;
            return;
        }

        busy = true;
        try {
            const fd = new FormData();
            fd.append('_method', 'PATCH');
            fd.append('nik', cleanedNik);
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
            fd.append('employment_status', employmentStatus);
            fd.append(
                'contract_end_date',
                employmentStatus === 'KONTRAK' ? contractEndDate : '',
            );
            fd.append('bank_name', bankName.trim());
            fd.append('bank_account_number', bankAccountNumber.trim());
            fd.append('division_id', divisionId !== '' ? String(divisionId) : '');
            fd.append('job_position', jobPosition.trim());

            if (!isSelfEdit) {
                fd.append('role', role);
                if (isPromotingToHr) {
                    fd.append('actor_password', actorPassword);
                }
                fd.append('office_location_id', String(officeLocationId));
                fd.append(
                    'default_shift_pattern_id',
                    defaultShiftPatternId !== '' ? String(defaultShiftPatternId) : '',
                );
                fd.append('join_date', joinDate);
                fd.append('is_active', isActive ? '1' : '0');
                if (photoFile) {
                    fd.append('reference_photo', photoFile);
                }
            }

            const res = await fetch(`/admin/users/${userId}`, {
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
                    nik: data.errors?.nik?.[0],
                    actor_password: data.errors?.actor_password?.[0],
                };
                modalError = extractApiError(data, 'Gagal memperbarui data karyawan.');
                return;
            }

            const updatedNik = cleanedNik;
            userId = null;
            notify.success(
                'Profil Diperbarui',
                `Data karyawan ${updatedNik} berhasil disimpan.`,
            );
            router.reload();
            onUpdated?.();
        } catch {
            modalError = 'Koneksi bermasalah. Gagal memperbarui data karyawan.';
        } finally {
            busy = false;
        }
    }
</script>

{#if userId !== null}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
        aria-labelledby="edit-employee-title"
    >
        <div
            class="max-h-[92vh] w-full max-w-2xl overflow-y-auto rounded-2xl border border-border bg-card p-5 text-foreground shadow-xl"
        >
            <div class="mb-3 flex items-center justify-between gap-2">
                <div>
                    <h3 id="edit-employee-title" class="text-base font-semibold">
                        Edit Profil Karyawan {nik ? `(${nik})` : ''}
                    </h3>
                    {#if email}
                        <p class="text-xs text-muted-foreground">{email}</p>
                    {/if}
                </div>
                <button
                    type="button"
                    aria-label="Tutup modal edit"
                    class="rounded-md p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                    onclick={() => {
                        userId = null;
                    }}
                >
                    <X class="size-4" />
                </button>
            </div>

            {#if loading}
                <p class="py-8 text-center text-xs text-muted-foreground">
                    Memuat detail profil karyawan…
                </p>
            {:else if loadError}
                <div
                    role="alert"
                    class="rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {loadError}
                </div>
            {:else}
                {#if isSelfEdit}
                    <p
                        class="mb-3 rounded-xl border border-amber-300 bg-amber-50 p-2.5 text-xs text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300"
                    >
                        Anda tidak bisa mengubah peran, lokasi kantor, pola shift, tanggal masuk, foto referensi, atau status aktif akun sendiri.
                    </p>
                {/if}

                <div class="grid gap-3 text-xs md:grid-cols-2">
                    <div>
                        <label for="edit-employee-nik" class="mb-1 block font-medium">
                            ID Karyawan *
                        </label>
                        <Input
                            id="edit-employee-nik"
                            bind:value={nik}
                            maxlength={50}
                            required
                            placeholder="EMP001"
                            aria-invalid={Boolean(fieldErrors.nik)}
                            oninput={() => {
                                if (fieldErrors.nik) {
                                    fieldErrors = { ...fieldErrors, nik: undefined };
                                }
                            }}
                            class="h-9 font-mono text-xs uppercase"
                        />
                        {#if fieldErrors.nik}
                            <p role="alert" class="mt-1 text-[11px] font-medium text-red-600 dark:text-red-400">
                                {fieldErrors.nik}
                            </p>
                        {/if}
                    </div>
                    <label class="block">
                        <span class="mb-1 block font-medium">Nama Lengkap *</span>
                        <Input bind:value={name} class="h-9 text-xs" />
                    </label>
                    <label class="block">
                        <span class="mb-1 block font-medium">No. Telepon / HP</span>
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
                        <span class="mb-1 block font-medium">NIK KTP (16 Digit)</span>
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
                        <span class="mb-1 block font-medium">Tanggal Lahir</span>
                        <Input bind:value={birthDate} type="date" class="h-9 text-xs" />
                    </label>
                    <label class="block">
                        <span class="mb-1 block font-medium">Status Pernikahan</span>
                        <select
                            bind:value={maritalStatus}
                            class="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs text-foreground"
                        >
                            <option value="">-- Pilih --</option>
                            {#each resolvedOptions.marital_status as opt (opt)}
                                <option value={opt}>{maritalStatusLabel(opt)}</option>
                            {/each}
                        </select>
                    </label>
                    <label class="block">
                        <span class="mb-1 block font-medium">Agama</span>
                        <select
                            bind:value={religion}
                            class="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs text-foreground"
                        >
                            <option value="">-- Pilih --</option>
                            {#each resolvedOptions.religion as opt (opt)}
                                <option value={opt}>{religionLabel(opt)}</option>
                            {/each}
                        </select>
                    </label>
                    <label class="block">
                        <span class="mb-1 block font-medium">Peran</span>
                        <select
                            bind:value={role}
                            disabled={isSelfEdit}
                            class="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs text-foreground disabled:bg-muted"
                        >
                            <option value="EMPLOYEE">Karyawan</option>
                            <option value="HR_ADMIN">HR Admin</option>
                        </select>
                    </label>
                    {#if isPromotingToHr}
                        <div class="rounded-xl border border-amber-300 bg-amber-50/70 p-3 md:col-span-2 dark:border-amber-800/60 dark:bg-amber-950/30">
                            <label class="block" for="edit-actor-password">
                                <span class="mb-1 block font-medium text-foreground">
                                    Password Anda (HR Admin) *
                                </span>
                                <PasswordInput
                                    id="edit-actor-password"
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
                                Masukkan ulang password Anda untuk mempromosikan akun ini menjadi HR Admin.
                            </p>
                            {#if fieldErrors.actor_password}
                                <p role="alert" class="mt-1 text-[11px] font-medium text-red-600 dark:text-red-400">
                                    {fieldErrors.actor_password}
                                </p>
                            {/if}
                        </div>
                    {/if}
                    <label class="block md:col-span-2">
                        <span class="mb-1 block font-medium">Alamat KTP</span>
                        <textarea
                            bind:value={ktpAddress}
                            rows="2"
                            maxlength="1000"
                            class="w-full rounded-md border border-input bg-background p-2.5 text-xs text-foreground focus:border-primary focus:ring-2 focus:ring-primary/20 focus:outline-none"
                        ></textarea>
                    </label>
                    <div class="md:col-span-2">
                        <div class="mb-1 flex items-center justify-between gap-2">
                            <span class="font-medium">Alamat Domisili Saat Ini</span>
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
                            class="w-full rounded-md border border-input bg-background p-2.5 text-xs text-foreground focus:border-primary focus:ring-2 focus:ring-primary/20 focus:outline-none disabled:bg-muted"
                        ></textarea>
                    </div>
                    <label class="block">
                        <span class="mb-1 block font-medium">Kantor Cabang (Homebase)</span>
                        <select
                            bind:value={officeLocationId}
                            disabled={isSelfEdit}
                            class="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs text-foreground disabled:bg-muted"
                        >
                            {#each offices as o (o.id)}
                                <option value={o.id}>{o.name}</option>
                            {/each}
                        </select>
                    </label>
                    <label class="block">
                        <span class="mb-1 block font-medium">Pola Shift Default</span>
                        <select
                            bind:value={defaultShiftPatternId}
                            disabled={isSelfEdit}
                            class="h-9 w-full rounded-md border border-input bg-background px-2.5 text-xs text-foreground disabled:bg-muted"
                        >
                            <option value="">-- Pilih Pola --</option>
                            {#each patterns as p (p.id)}
                                <option value={p.id}>{p.name}</option>
                            {/each}
                        </select>
                    </label>
                    <label class="block md:col-span-2">
                        <span class="mb-1 block font-medium">Status Kerja</span>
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
                            <span class="mb-1 block font-medium">Tanggal Masuk</span>
                            <Input
                                bind:value={joinDate}
                                type="date"
                                disabled={isSelfEdit}
                                class="h-9 text-xs"
                            />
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
                            {#each bankOptions as bank (bank.value)}
                                <option value={bank.value}>{bank.label}</option>
                            {/each}
                        </select>
                    </label>
                    <label class="block">
                        <span class="mb-1 block font-medium">Nomor Rekening Bank</span>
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
                            {#each divisionOptions as div (div.id)}
                                <option value={div.id}>{div.name}</option>
                            {/each}
                        </select>
                    </label>
                    <label class="block">
                        <span class="mb-1 block font-medium">Jabatan</span>
                        <Input bind:value={jobPosition} class="h-9 text-xs" />
                    </label>
                    <div class="block md:col-span-2">
                        <span class="mb-1.5 block font-medium">
                            Foto Profil Referensi Baru (opsional)
                        </span>
                        {#if isSelfEdit}
                            <p class="rounded-xl border border-dashed border-border bg-muted/50 px-3 py-3 text-center text-xs text-muted-foreground">
                                Tidak dapat mengubah foto profil akun sendiri.
                            </p>
                        {:else}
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
                        {/if}
                    </div>
                    <label class="flex items-center gap-2 md:col-span-2">
                        <input type="checkbox" bind:checked={isActive} disabled={isSelfEdit} />
                        <span>Akun Aktif</span>
                    </label>
                </div>
            {/if}

            {#if modalError}
                <div
                    role="alert"
                    class="mt-4 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {modalError}
                </div>
            {/if}

            <div class="mt-5 flex justify-end gap-2 border-t border-border pt-3">
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    onclick={() => {
                        userId = null;
                    }}
                >
                    Batal
                </Button>
                <Button
                    type="button"
                    size="sm"
                    disabled={busy || loading || Boolean(loadError)}
                    class="bg-primary text-primary-foreground hover:bg-[#4E2E17] dark:hover:bg-primary/90"
                    onclick={submitEdit}
                >
                    {busy ? 'Menyimpan…' : 'Simpan Perubahan'}
                </Button>
            </div>
        </div>
    </div>
{/if}
