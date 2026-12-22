<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

final class ThrottleRouteRequests
{
    private const string THROTTLER_NAME_PATTERN = '/^[A-Za-z0-9_-]+\z/';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string ...$parameters): Response
    {
        $throttlerName = $parameters[0] ?? null;

        if ($throttlerName === null || $throttlerName === '') {
            throw new InvalidArgumentException('The route-throttler middleware requires a throttler name.');
        }

        if (count($parameters) > 1) {
            throw new InvalidArgumentException('The route-throttler middleware accepts only one throttler name parameter.');
        }

        if (preg_match(self::THROTTLER_NAME_PATTERN, $throttlerName) !== 1) {
            throw new InvalidArgumentException("Invalid throttler name [{$throttlerName}]: names must match ^[A-Za-z0-9_-]+$.");
        }

        $throttlers = config('route-throttler.throttlers', []);

        if (! is_array($throttlers) || ! array_key_exists($throttlerName, $throttlers)) {
            throw new InvalidArgumentException("Unknown throttler [{$throttlerName}].");
        }

        return $next($request);
    }
}
