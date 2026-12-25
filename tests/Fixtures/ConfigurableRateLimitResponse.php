<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Fixtures;

use Closure;
use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\RateLimitResponse;
use P4scu41\RouteThrottler\Support\RateLimitContext;
use Symfony\Component\HttpFoundation\Response;

final class ConfigurableRateLimitResponse implements RateLimitResponse
{
    public static string $body = 'custom blocked';

    public static int $status = 429;

    /**
     * @var array<string, string>
     */
    public static array $headers = [];

    public static ?Request $request = null;

    public static ?RateLimitContext $context = null;

    public static ?Closure $onResponse = null;

    public static int $calls = 0;

    public static int $constructed = 0;

    public function __construct()
    {
        self::$constructed++;
    }

    public function toResponse(Request $request, RateLimitContext $context): Response
    {
        self::$calls++;
        self::$request = $request;
        self::$context = $context;

        if (self::$onResponse !== null) {
            (self::$onResponse)($request, $context);
        }

        return new Response(self::$body, self::$status, self::$headers);
    }
}
