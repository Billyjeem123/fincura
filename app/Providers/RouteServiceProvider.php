<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            $environment = app()->environment();
            $adminDomain = $this->resolveAdminDomain();
            if ($adminDomain) {
                Route::domain($adminDomain)
                    ->middleware('web')
                    ->group(base_path('routes/admin.php'));
            }

            RateLimiter::for('nomba-api', function (object $job) {
                return Limit::perMinute(10);
            });

            if (in_array($environment, ['staging', 'stagging', 'production', 'local', 'testing'])) {
                Route::middleware('web')
                    ->group(base_path('routes/admin.php'));
            }

            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }


    /**
     * Configure the rate limiters for the application.
     */
    protected function configureRateLimiting(): void
    {

        RateLimiter::for('login', function (Request $request) {
            $email = (string) $request->input('email_or_username');
            return Limit::perMinute(7)->by($email.'|'.$request->ip());
        });
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(120)->by($request->user()?->id ?: $request->ip());
        });
    }

    protected function resolveAdminDomain(): ?string
    {
        return match (app()->environment()) {
            'local' => 'admin.test',
            'staging', 'stagging', 'production' => config('app.admin_domain') !== 'admin.test' ? config('app.admin_domain') : null,
            default => null,
        };
    }
}
