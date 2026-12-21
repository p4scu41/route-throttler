<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Contracts;

use Illuminate\Http\Request;

interface WindowSecondsResolver
{
    public function resolve(Request $request): int;
}
