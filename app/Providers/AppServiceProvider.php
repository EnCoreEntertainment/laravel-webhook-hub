<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\User;
use App\Services\HostResolver;
use App\Services\SystemHostResolver;
use App\Support\TenantContext;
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
        $this->app->singleton(TenantContext::class);
        $this->app->bind(HostResolver::class, SystemHostResolver::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('api', static function (Request $request): Limit {
            $limit = max(1, (int) config('webhook-hub.api_rate_limit_per_minute', 60));
            $identifier = $request->user()?->getAuthIdentifier();
            $key = $identifier !== null ? 'tenant:'.$identifier : 'ip:'.$request->ip();

            return Limit::perMinute($limit)->by($key);
        });

        Gate::define('viewHorizon', static fn (User $user): bool => $user->is_admin);
    }
}
