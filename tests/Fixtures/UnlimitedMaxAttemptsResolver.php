<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Fixtures;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\MaxAttemptsResolver;
use P4scu41\RouteThrottler\Support\MaxAttempts;

final class UnlimitedMaxAttemptsResolver implements MaxAttemptsResolver
{
    public static int $calls = 0;

    public function resolve(Request $request): int|MaxAttempts
    {
        self::$calls++;

        return MaxAttempts::Unlimited;
    }
}
