<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Fixtures;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\RateLimitResponse;
use P4scu41\RouteThrottler\Support\RateLimitContext;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final class ThrowingRateLimitResponse implements RateLimitResponse
{
    public static ?RuntimeException $failure = null;

    public function toResponse(Request $request, RateLimitContext $context): Response
    {
        throw self::$failure ?? new RuntimeException('custom response failed');
    }
}
