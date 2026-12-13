<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @see \P4scu41\RouteThrottler\RouteThrottler
 */
class RouteThrottler extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \P4scu41\RouteThrottler\RouteThrottler::class;
    }
}
