<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Fixtures;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\KeyResolver;

final class PrivateConstructorKeyResolver implements KeyResolver
{
    private function __construct() {}

    public function resolve(Request $request): string
    {
        return 'private';
    }
}
