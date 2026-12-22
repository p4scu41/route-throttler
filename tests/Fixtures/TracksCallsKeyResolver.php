<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Fixtures;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\KeyResolver;

final class TracksCallsKeyResolver implements KeyResolver
{
    public static int $calls = 0;

    public static int $constructed = 0;

    public function __construct()
    {
        self::$constructed++;
    }

    public function resolve(Request $request): string
    {
        self::$calls++;

        return 'custom-key';
    }
}
