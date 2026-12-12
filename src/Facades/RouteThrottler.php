<?php

declare(strict_types=1);

namespace RouteThrottler\RouteThrottler\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @see \RouteThrottler\RouteThrottler\RouteThrottler
 */
class RouteThrottler extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \RouteThrottler\RouteThrottler\RouteThrottler::class;
    }
}
