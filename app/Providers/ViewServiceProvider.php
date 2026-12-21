<?php

namespace App\Providers;

use App\Models\AccountDeletionRequest;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class ViewServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        // Share pending deletion count with admin sidebar
        View::composer('admin.partials.sidebar', function ($view) {
            $pendingDeletionCount = AccountDeletionRequest::pending()->count();
            $view->with('pendingDeletionCount', $pendingDeletionCount);
        });

        // You can also add it globally if needed
        View::composer('*', function ($view) {
            if (auth()->guard('admin')->check()) {
                $pendingDeletionCount = AccountDeletionRequest::pending()->count();
                $view->with('pendingDeletionCount', $pendingDeletionCount);
            }
        });
    }
}
