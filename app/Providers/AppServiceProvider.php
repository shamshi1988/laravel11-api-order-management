<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Sales/inventory reports are admin-only
        Gate::define('view-reports', fn (User $user): bool => $user->isAdmin());
    }
}
