<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Contracts;

use Illuminate\Http\Request;

interface RoutesResolver
{
    /**
     * Resolve the route-keyed override map for the request.
     *
     * Keys use the same route-name, METHOD_uri, URI, and domain-qualified
     * forms as a static routes map. Each value is one override entry or a
     * non-empty list of override entries. An empty array applies no override
     * and keeps the parent base entry.
     *
     * @return array<string, array<string, mixed>|list<array<string, mixed>>>
     */
    public function resolve(Request $request): array;
}
