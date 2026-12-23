<?php

namespace App\Http\Controllers\Settings;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureSingleSession;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class SecurityController extends Controller
{
    /**
     * Show the user's security settings page.
     */
    public function edit(Request $request): Response
    {
        $props = [
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'mustChangePassword' => (bool) $request->user()?->must_change_password,
        ];

        return Inertia::render('settings/Security', $props);
    }

    /**
     * Show the forced first-login / reset-by-HR password change page.
     */
    public function editForce(Request $request): Response|RedirectResponse
    {
        if (! (bool) $request->user()?->must_change_password) {
            return redirect()->to('/dashboard');
        }

        return Inertia::render('auth/ForcePasswordChange', [
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Update the user's password.
     */
    public function update(PasswordUpdateRequest $request, AuditLogger $audit): RedirectResponse
    {
        $user = $request->user();
        $wasForced = (bool) $user?->must_change_password;

        if ($user !== null) {
            $user->forceFill([
                'password' => $request->password,
                'must_change_password' => false,
                'remember_token' => Str::random(60),
            ])->save();

            $audit->log(
                actorId: $user->id,
                entity: 'User',
                recordId: $user->id,
                action: AuditAction::UPDATE,
                oldValues: ['must_change_password' => $wasForced],
                newValues: ['must_change_password' => false],
                reason: $wasForced
                    ? 'Ganti password wajib saat login pertama atau reset oleh HR.'
                    : 'Pengguna mengganti password dari pengaturan keamanan.',
            );
        }

        $request->session()->regenerate();

        if ($user !== null) {
            Cache::put(
                EnsureSingleSession::key((int) $user->id),
                $request->session()->getId(),
                now()->addMinutes((int) config('session.lifetime', 120)),
            );

            if (config('session.driver') === 'database') {
                DB::table((string) config('session.table', 'sessions'))
                    ->where('user_id', $user->id)
                    ->where('id', '!=', $request->session()->getId())
                    ->delete();
            }
        }

        if ($wasForced) {
            return redirect()->to('/dashboard');
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Password berhasil diperbarui.']);

        return back();
    }
}
