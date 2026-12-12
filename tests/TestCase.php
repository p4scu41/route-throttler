<?php

declare(strict_types=1);

namespace RouteThrottler\RouteThrottler\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use RouteThrottler\RouteThrottler\RouteThrottlerServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            RouteThrottlerServiceProvider::class,
        ];
    }
}
