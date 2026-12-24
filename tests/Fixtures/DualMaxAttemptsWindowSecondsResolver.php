<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Fixtures;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\MaxAttemptsResolver;
use P4scu41\RouteThrottler\Contracts\WindowSecondsResolver;

final class DualMaxAttemptsWindowSecondsResolver implements MaxAttemptsResolver, WindowSecondsResolver
{
    public static int $calls = 0;

    public static int $constructed = 0;

    public function __construct()
    {
        self::$constructed++;
    }

    public function resolve(Request $request): int
    {
        self::$calls++;

        return 1;
    }
}
