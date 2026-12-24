<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Fixtures;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\MaxAttemptsResolver;
use P4scu41\RouteThrottler\Support\MaxAttempts;
use RuntimeException;

final class ThrowingMaxAttemptsResolver implements MaxAttemptsResolver
{
    public static ?RuntimeException $failure = null;

    public function resolve(Request $request): int|MaxAttempts
    {
        throw self::$failure ?? new RuntimeException('max attempts resolver failed');
    }
}
