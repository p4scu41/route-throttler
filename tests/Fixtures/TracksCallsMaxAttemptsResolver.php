<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Fixtures;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\MaxAttemptsResolver;
use P4scu41\RouteThrottler\Support\MaxAttempts;

final class TracksCallsMaxAttemptsResolver implements MaxAttemptsResolver
{
    public static int $calls = 0;

    public static int $constructed = 0;

    public function __construct()
    {
        self::$constructed++;
    }

    public function resolve(Request $request): int|MaxAttempts
    {
        self::$calls++;

        return 10;
    }
}
