<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Fixtures;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\KeyResolver;

final class AuthorizationDependentKeyResolver implements KeyResolver
{
    public function resolve(Request $request): string
    {
        return $request->attributes->get('route_throttler_gate_checked') === true
            ? 'authorized'
            : 'not-authorization-checked';
    }
}
