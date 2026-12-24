<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Fixtures;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\WindowSecondsResolver;
use RuntimeException;

final class ThrowingWindowSecondsResolver implements WindowSecondsResolver
{
    public static ?RuntimeException $failure = null;

    public function resolve(Request $request): int
    {
        throw self::$failure ?? new RuntimeException('window seconds resolver failed');
    }
}
