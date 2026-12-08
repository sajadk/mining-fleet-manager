<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Limiters are registered in a provider, not in a routes file: with
 * `php artisan route:cache` route files aren't loaded, so a limiter defined
 * there would silently disappear in production.
 */
class RateLimitServiceProvider extends ServiceProvider
{
    public const POOL_UPDATES_PER_MINUTE = 10;

    public function boot(): void
    {
        // Keyed per user (not per IP), so one account can't hammer pool changes
        // from many IPs, and users behind one NAT don't throttle each other.
        RateLimiter::for('pool-updates', fn (Request $request) => Limit::perMinute(self::POOL_UPDATES_PER_MINUTE)
            ->by('pool-updates:'.($request->user()->id ?? $request->ip())));

        RateLimiter::for('avatar-uploads', fn (Request $request) => Limit::perMinute(5)
            ->by('avatar:'.($request->user()->id ?? $request->ip())));
    }
}
