<?php

namespace App\Providers;

use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    public function boot(): void
    {
        parent::boot();

        Horizon::auth(function ($request) {
            $admin = \Illuminate\Support\Facades\Auth::guard('admin')->user();
            return $admin && in_array($admin->role, ['super-admin', 'developer'], true);
        });
    }

    protected function gate(): void
    {
        \Illuminate\Support\Facades\Gate::define('viewHorizon', function ($user = null) {
            $admin = \Illuminate\Support\Facades\Auth::guard('admin')->user();
            return $admin && in_array($admin->role, ['super-admin', 'developer'], true);
        });
    }
}
