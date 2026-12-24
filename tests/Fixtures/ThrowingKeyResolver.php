<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Fixtures;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\KeyResolver;
use RuntimeException;

final class ThrowingKeyResolver implements KeyResolver
{
    public static ?RuntimeException $failure = null;

    public function resolve(Request $request): string
    {
        throw self::$failure ?? new RuntimeException('key resolver failed');
    }
}
