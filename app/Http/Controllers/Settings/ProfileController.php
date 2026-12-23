<?php

namespace App\Http\Controllers\Settings;

use App\Enums\AuditAction;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\ImageEvidenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    public function __construct(
        private readonly ImageEvidenceService $imageEvidence,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $user->loadMissing('division:id,name');

        $component = match ($user->role) {
            UserRole::HR_ADMIN => 'admin/Profil',
            default => 'office/Profil',
        };

        return Inertia::render($component, [
            'status' => $request->session()->get('status'),
            'profilePhotoUrl' => $user->reference_photo_url !== null
                ? $this->imageEvidence->signedUrl($user->reference_photo_url)
                : null,
            'employeeProfile' => [
                'nik' => $user->nik,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'nik_ktp' => $user->nik_ktp,
                'birth_date' => $user->birth_date?->toDateString(),
                'marital_status' => $user->marital_status,
                'religion' => $user->religion,
                'ktp_address' => $user->ktp_address,
                'current_address' => $user->current_address,
                'join_date' => $user->join_date->toDateString(),
                'employment_status' => $user->employment_status,
                'contract_end_date' => $user->contract_end_date?->toDateString(),
                'bank_account_number' => $user->bank_account_number,
                'bank_name' => $user->bank_name,
                'organization' => $user->organization,
                'job_position' => $user->job_position,
                'division_id' => $user->division_id,
                'division_name' => $user->division?->name,
            ],
        ]);
    }

    /**
     * Self-service change of the user's own email and phone number. Changing the email needs the
     * current password because the email is also a login identifier; the phone is plain contact data.
     */
    public function updateContact(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($request->filled('phone')) {
            $request->merge(['phone' => User::normalizePhoneNumber((string) $request->input('phone'))]);
        }
        if ($request->filled('email')) {
            $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        }

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => ['required', 'string', 'regex:/^08[0-9]{8,11}$/'],
            'current_password' => ['nullable', 'string'],
        ], [
            'email.unique' => 'Email sudah dipakai akun lain.',
            'phone.regex' => 'Nomor HP harus diawali 08 dan berisi 10–13 digit.',
        ]);

        $emailChanged = $validated['email'] !== mb_strtolower((string) $user->email);
        if ($emailChanged && ! Hash::check((string) ($validated['current_password'] ?? ''), (string) $user->password)) {
            throw ValidationException::withMessages(['current_password' => ['Password saat ini salah.']]);
        }

        $old = ['email' => $user->email, 'phone' => $user->phone];
        $new = ['email' => $validated['email'], 'phone' => $validated['phone']];

        if ($old === $new) {
            return response()->json(['message' => 'Tidak ada perubahan.', 'email' => $user->email, 'phone' => $user->phone]);
        }

        $user->forceFill($new)->save();

        $this->audit->log(
            actorId: $user->id,
            entity: 'users',
            recordId: $user->id,
            action: AuditAction::UPDATE,
            oldValues: $old,
            newValues: $new,
            reason: 'Ubah kontak mandiri',
        );

        return response()->json(['message' => 'Kontak berhasil diperbarui.', 'email' => $user->email, 'phone' => $user->phone]);
    }
}
