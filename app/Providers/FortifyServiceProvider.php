<?php

namespace App\Providers;

use App\Models\User;
use App\Services\LoginThrottleService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\LoginResponse;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\ConfirmablePasswordController;

class FortifyServiceProvider extends ServiceProvider
{
    private const string DUMMY_HASH = '$2y$12$qRXxsBdchDmzZeRhqCXwQOlbGUbrvvgXPCGtq757uhUv/nS06vr3m';

    private const string INVALID_CREDENTIALS = 'Kredensial yang dimasukkan tidak cocok dengan catatan kami.';

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(
            LoginResponse::class,
            \App\Http\Responses\LoginResponse::class
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureViews();
        $this->configureRateLimiting();
        $this->configureConfirmPasswordRoute();
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/Login', [
            'status' => $request->session()->get('status'),
        ]));

        if (Features::enabled(Features::emailVerification())) {
            Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/VerifyEmail', [
                'status' => $request->session()->get('status'),
            ]));
        }

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/ConfirmPassword'));

        Fortify::authenticateUsing(function (Request $request) {
            $login = trim((string) $request->input('email'));
            $password = (string) $request->input('password');
            $ip = (string) $request->ip();

            $throttle = app(LoginThrottleService::class);
            $normalized = mb_strtolower($login);
            $user = User::query()
                ->where(function ($query) use ($normalized): void {
                    $query->whereRaw('LOWER(email) = ?', [$normalized])
                        ->orWhereRaw('LOWER(nik) = ?', [$normalized]);
                })
                ->first();

            $lockoutMessage = function () use ($throttle, $login, $ip, $user): string {
                $minutes = max(1, (int) ceil($throttle->remainingLockSeconds($login, $ip, $user?->id) / 60));

                return 'Akun terkunci sementara karena terlalu banyak percobaan login gagal. Coba lagi dalam '.$minutes.' menit atau hubungi HR Admin untuk buka kunci.';
            };

            if ($throttle->isLocked($login, $ip, $user?->id)) {
                throw ValidationException::withMessages([
                    'email' => [$lockoutMessage()],
                ]);
            }

            if ($user === null) {
                Hash::check($password, self::DUMMY_HASH);
                $throttle->recordFailure($login, $ip, null);

                throw ValidationException::withMessages([
                    'email' => [self::INVALID_CREDENTIALS],
                ]);
            }

            if (! $user->is_active) {
                if (Hash::check($password, $user->password)) {
                    throw ValidationException::withMessages([
                        'email' => ['Akun Anda sudah dinonaktifkan. Hubungi HR.'],
                    ]);
                }

                $throttle->recordFailure($login, $ip, $user->id);

                if ($throttle->isLocked($login, $ip, $user->id)) {
                    throw ValidationException::withMessages([
                        'email' => [$lockoutMessage()],
                    ]);
                }

                throw ValidationException::withMessages([
                    'email' => [self::INVALID_CREDENTIALS],
                ]);
            }

            if (! Hash::check($password, $user->password)) {
                $throttle->recordFailure($login, $ip, $user->id);

                if ($throttle->isLocked($login, $ip, $user->id)) {
                    throw ValidationException::withMessages([
                        'email' => [$lockoutMessage()],
                    ]);
                }

                throw ValidationException::withMessages([
                    'email' => [self::INVALID_CREDENTIALS],
                ]);
            }

            $throttle->clearAccountFailures($login, $ip, $user->id);

            return $user;
        });
    }

    /**
     * Fortify registers POST /user/confirm-password unconditionally (only the
     * GET view is feature-gated) with just `auth`. The ConfirmPassword page is
     * in use, so re-register the POST route behind the same gates as the rest
     * of the app plus a tight throttle. Registered here (after the package
     * provider boots) so this definition replaces Fortify's.
     */
    private function configureConfirmPasswordRoute(): void
    {
        Route::post('user/confirm-password', [ConfirmablePasswordController::class, 'store'])
            ->middleware(['web', 'auth', 'active', 'password.changed', 'consent', 'throttle:5,15'])
            ->name('password.confirm.store');
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('login', fn (Request $request): Limit => Limit::none());
    }
}
