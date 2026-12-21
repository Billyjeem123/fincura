<?php

namespace App\Providers;

use App\Services\AI\AiNluService;
use App\Services\AI\IntentRegistry;
use Illuminate\Support\ServiceProvider;

class AIServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     *
     * @return void
     */
    public function register(): void
    {
        $this->app->singleton(IntentRegistry::class, function ($app) {
            return new IntentRegistry();
        });

        $this->app->singleton(AiNluService::class, function ($app) {
            return new AiNluService($app->make(IntentRegistry::class));
        });
    }

    /**
     * Bootstrap services.
     *
     * @return void
     */
    public function boot()
    {
        //
    }
}
