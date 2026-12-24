<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Fixtures;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\WindowSecondsResolver;

final class MutableWindowSecondsResolver implements WindowSecondsResolver
{
    public static int $seconds = 60;

    public static int $calls = 0;

    public function resolve(Request $request): int
    {
        self::$calls++;

        return self::$seconds;
    }
}
