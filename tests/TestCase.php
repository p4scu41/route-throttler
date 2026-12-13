<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use P4scu41\RouteThrottler\RouteThrottlerServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            RouteThrottlerServiceProvider::class,
        ];
    }
}
