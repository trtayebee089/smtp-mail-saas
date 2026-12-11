<?php

namespace App\Providers;

use App\Support\Vault;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Vault::class, fn () => Vault::fromConfig());
    }

    public function boot(): void
    {
        // Same limits as @fastify/rate-limit in apps/api: 600/min per IP overall, 10/min per IP for login.
        RateLimiter::for('global', fn (Request $r) => Limit::perMinute(600)->by($r->ip()));
        RateLimiter::for('login', fn (Request $r) => Limit::perMinute(10)->by($r->ip()));
    }
}
