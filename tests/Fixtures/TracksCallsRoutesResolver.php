<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Fixtures;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\RoutesResolver;

final class TracksCallsRoutesResolver implements RoutesResolver
{
    public static int $calls = 0;

    public static int $constructed = 0;

    public function __construct()
    {
        self::$constructed++;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    public function resolve(Request $request): array
    {
        self::$calls++;

        return [];
    }
}
