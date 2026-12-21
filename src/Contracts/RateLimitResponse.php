<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Contracts;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Support\RateLimitContext;
use Symfony\Component\HttpFoundation\Response;

interface RateLimitResponse
{
    public function toResponse(Request $request, RateLimitContext $context): Response;
}
