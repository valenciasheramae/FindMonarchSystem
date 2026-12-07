<?php

namespace App\Providers;

use App\Models\MapVersion;
use App\Policies\MapVersionPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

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
        Gate::policy(MapVersion::class, MapVersionPolicy::class);

        RateLimiter::for('navigation-session', function (Request $request) {
            return Limit::perMinute(30)->by($request->ip() ?: 'kiosk');
        });

        RateLimiter::for('public-api', function (Request $request) {
            return Limit::perMinute(120)->by($request->ip() ?: 'public');
        });
    }
}
