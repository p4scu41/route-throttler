<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Fixtures;

use Illuminate\Support\ServiceProvider;

final class BootResolverBindingProvider extends ServiceProvider
{
    public const string BINDING = 'route-throttler.test.boot-binding';

    public function boot(): void
    {
        $this->app->bind(self::BINDING, TracksCallsKeyResolver::class);
    }
}
