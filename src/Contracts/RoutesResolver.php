<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Contracts;

use Illuminate\Http\Request;

interface RoutesResolver
{
    /**
     * Resolve the route-specific override entries for the request.
     *
     * @return array<int, array<string, mixed>>
     */
    public function resolve(Request $request): array;
}
