<?php

namespace App\Providers;

use App\Models\AttendanceLog;
use App\Models\SalesVisit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($proxies = config('app.trusted_proxies')) {
            TrustProxies::at($proxies);
        }

        $this->configureDefaults();

        // PRD v8 stores ganti-hari sources polymorphically; keep DB values stable and model-rename safe.
        Relation::enforceMorphMap([
            'USER' => User::class,
            'ATTENDANCE_LOG' => AttendanceLog::class,
            'SALES_VISIT' => SalesVisit::class,
        ]);

        RateLimiter::for('exports', function (Request $request): Limit {
            $key = $request->user() !== null ? $request->user()->id : $request->ip();

            if ($request->boolean('preview')) {
                return Limit::perMinute(60)->by('export-preview:'.$key);
            }

            return Limit::perMinute(10)->by('export-download:'.$key);
        });

        RateLimiter::for('current-password', function (Request $request): Limit {
            $key = $request->user() !== null ? $request->user()->id : $request->ip();

            return Limit::perMinute(6)->by('current-password:'.$key);
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(function (): ?Password {
            if (app()->runningUnitTests()) {
                return null;
            }

            $rule = Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols();

            return app()->isProduction() ? $rule->uncompromised() : $rule;
        });
    }
}
