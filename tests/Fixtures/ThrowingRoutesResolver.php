<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Fixtures;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\RoutesResolver;
use RuntimeException;

final class ThrowingRoutesResolver implements RoutesResolver
{
    public static ?RuntimeException $failure = null;

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    public function resolve(Request $request): array
    {
        throw self::$failure ?? new RuntimeException('routes resolver failed');
    }
}
