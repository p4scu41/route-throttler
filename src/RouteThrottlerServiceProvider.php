<?php

declare(strict_types=1);

namespace RouteThrottler\RouteThrottler;

use Illuminate\Support\ServiceProvider;

class RouteThrottlerServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/route-throttler.php', 'route-throttler');

        $this->app->singleton(RouteThrottler::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/route-throttler.php' => config_path('route-throttler.php'),
        ], ['route-throttler', 'route-throttler-config']);
    }
}
