<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Fixtures;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\WindowSecondsResolver;

final class InvalidWindowSecondsResolver implements WindowSecondsResolver
{
    public function resolve(Request $request): int
    {
        return 0;
    }
}
