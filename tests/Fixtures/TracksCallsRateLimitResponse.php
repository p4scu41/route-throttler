<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Fixtures;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\RateLimitResponse;
use P4scu41\RouteThrottler\Support\RateLimitContext;
use Symfony\Component\HttpFoundation\Response;

final class TracksCallsRateLimitResponse implements RateLimitResponse
{
    public static int $calls = 0;

    public static int $constructed = 0;

    public function __construct()
    {
        self::$constructed++;
    }

    public function toResponse(Request $request, RateLimitContext $context): Response
    {
        self::$calls++;

        return new Response('', 429);
    }
}
