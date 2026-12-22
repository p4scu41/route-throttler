<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Contracts;

use Illuminate\Http\Request;

interface KeyResolver
{
    /**
     * Resolve the rate-limit identity for the request.
     */
    public function resolve(Request $request): string;
}
