<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Responses\LoginResponse;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class ConsentController extends Controller
{
    public function show(Request $request): Response|RedirectResponse
    {
        /** @var User|null $user */
        $user = $request->user();

        if ($user === null) {
            return redirect()->route('login');
        }

        if ($user->consent_accepted_at !== null) {
            return Inertia::render('auth/Consent', [
                'readOnly' => true,
                'consentedAt' => $user->consent_accepted_at->toIso8601String(),
            ]);
        }

        return Inertia::render('auth/Consent');
    }

    public function accept(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $user->update([
            'consent_accepted_at' => now(),
        ]);

        return redirect()->to(LoginResponse::landingPath($request, $user));
    }

    public function decline(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->withErrors([
            'email' => 'Harap setujui akses kamera dan lokasi GPS jika ingin absen',
        ]);
    }
}
