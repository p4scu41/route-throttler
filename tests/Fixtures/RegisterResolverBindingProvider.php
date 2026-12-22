<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Fixtures;

use Illuminate\Support\ServiceProvider;

final class RegisterResolverBindingProvider extends ServiceProvider
{
    public const string BINDING = 'route-throttler.test.register-binding';

    public function register(): void
    {
        $this->app->bind(self::BINDING, TracksCallsKeyResolver::class);
    }
}
