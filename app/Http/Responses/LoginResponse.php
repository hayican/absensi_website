<?php

namespace App\Http\Responses;

use App\Enums\UserRole;
use App\Http\Middleware\EnsureSingleSession;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
use Symfony\Component\HttpFoundation\Response;

class LoginResponse implements LoginResponseContract
{
    public function toResponse($request): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        if ($user !== null) {
            $this->recordActiveSession($user);
        }

        if ($request->wantsJson()) {
            return new JsonResponse(['two_factor' => false], 200);
        }

        return new RedirectResponse(self::landingPath($request, $user));
    }

    public static function landingPath(Request $request, ?User $user): string
    {
        if ($user?->role === UserRole::HR_ADMIN) {
            $isMobile = $request->header('Sec-CH-UA-Mobile') === '?1'
                || preg_match('/(Android|webOS|iPhone|iPad|iPod|BlackBerry|IEMobile|Opera Mini|Mobile)/i', (string) $request->userAgent()) === 1;

            return $isMobile ? '/admin/absen-saya' : '/admin/dashboard';
        }

        return '/attendance/office';
    }

    /** PRD v8 single active session: the id must be stored before the client fires the redirect. */
    private function recordActiveSession(User $user): void
    {
        $sessionId = session()->getId();

        Cache::put(
            EnsureSingleSession::key((int) $user->getAuthIdentifier()),
            $sessionId,
            now()->addMinutes((int) config('session.lifetime')),
        );

        if (config('session.driver') === 'database') {
            DB::table((string) config('session.table', 'sessions'))
                ->where('user_id', $user->getAuthIdentifier())
                ->where('id', '!=', $sessionId)
                ->delete();
        }
    }
}
