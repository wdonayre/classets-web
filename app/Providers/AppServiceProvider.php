<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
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
        if ($proxies = config('classets.trusted_proxies')) {
            TrustProxies::at($proxies);
        }

        // Each limit counts on its own. A plain `throttle:N,1` shares one counter per IP across
        // every route, so a device polling for approval used up the sign-in allowance for
        // everyone behind the same address.
        RateLimiter::for('sign-in', fn (Request $r) => Limit::perMinute(10)
            ->by('sign-in|'.mb_strtolower((string) $r->input('email')).'|'.$r->ip()));
        RateLimiter::for('sign-up', fn (Request $r) => Limit::perMinute(10)->by('sign-up|'.$r->ip()));
        RateLimiter::for('pair-start', fn (Request $r) => Limit::perMinute(30)->by('pair-start|'.$r->ip()));
        RateLimiter::for('pair-poll', fn (Request $r) => Limit::perMinute(120)->by('pair-poll|'.$r->ip()));
        RateLimiter::for('device', fn (Request $r) => Limit::perMinute(600)
            ->by('device|'.($r->header('X-Classets-Device') ?: $r->ip())));
    }
}
