<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Fixtures;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\KeyResolver;

final class OtherKeyResolver implements KeyResolver
{
    public function resolve(Request $request): string
    {
        return 'other-key';
    }
}
