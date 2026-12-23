<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use InvalidArgumentException;
use P4scu41\RouteThrottler\Support\BucketKey;
use P4scu41\RouteThrottler\Support\DefinitionResolver;
use P4scu41\RouteThrottler\Support\RateLimitKey;
use P4scu41\RouteThrottler\Support\RequestHost;
use Symfony\Component\HttpFoundation\Response;

final class ThrottleRouteRequests
{
    private const string THROTTLER_NAME_PATTERN = '/^[A-Za-z0-9_-]+\z/';

    public function __construct(
        private readonly DefinitionResolver $definitions,
        private readonly RateLimiter $limiter,
    ) {}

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

        /** @var array<string, mixed> $config */
        $config = config('route-throttler', []);
        $definition = $this->definitions->resolve($throttlerName, $config);
        $host = RequestHost::fromRequest($request);

        $buckets = [];

        foreach ($definition->entries as $entry) {
            if (! empty($entry->routes) || $entry->response !== null) {
                throw new InvalidArgumentException("Throttler [{$throttlerName}] entry {$entry->position} routes and response are not supported in this release unit.");
            }

            if (! is_int($entry->maxAttempts)) {
                throw new InvalidArgumentException("Throttler [{$throttlerName}] entry {$entry->position} max_attempts is not supported in this release unit.");
            }

            if (! is_int($entry->windowSeconds)) {
                throw new InvalidArgumentException("Throttler [{$throttlerName}] entry {$entry->position} window_seconds is not supported in this release unit.");
            }

            $strategy = RateLimitKey::strategy($entry->key);
            $identifier = RateLimitKey::identifier($entry->key, $request);

            $buckets[] = [
                'key' => BucketKey::base(
                    throttler: $definition->name,
                    bucketIndex: $entry->position,
                    host: $host,
                    keyStrategy: $strategy,
                    identifier: $identifier,
                ),
                'maxAttempts' => $entry->maxAttempts,
                'windowSeconds' => $entry->windowSeconds,
            ];
        }

        $exceeded = false;

        foreach ($buckets as $bucket) {
            if ($this->limiter->tooManyAttempts($bucket['key'], $bucket['maxAttempts'])) {
                $exceeded = true;
            }
        }

        if ($exceeded) {
            throw new ThrottleRequestsException('Too Many Attempts.');
        }

        foreach ($buckets as $bucket) {
            $this->limiter->hit($bucket['key'], $bucket['windowSeconds']);
        }

        return $next($request);
    }
}
