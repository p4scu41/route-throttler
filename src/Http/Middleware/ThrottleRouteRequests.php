<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use InvalidArgumentException;
use P4scu41\RouteThrottler\Support\BucketKey;
use P4scu41\RouteThrottler\Support\DefinitionResolver;
use P4scu41\RouteThrottler\Support\EffectiveLimitEntry;
use P4scu41\RouteThrottler\Support\LimitValueResolver;
use P4scu41\RouteThrottler\Support\MaxAttempts;
use P4scu41\RouteThrottler\Support\RateLimitKey;
use P4scu41\RouteThrottler\Support\RateLimitSelector;
use P4scu41\RouteThrottler\Support\RequestHost;
use P4scu41\RouteThrottler\Support\RouteIdentity;
use P4scu41\RouteThrottler\Support\RouteOverrideResolver;
use Symfony\Component\HttpFoundation\Response;

final class ThrottleRouteRequests
{
    private const string THROTTLER_NAME_PATTERN = '/^[A-Za-z0-9_-]+\z/';

    public function __construct(
        private readonly DefinitionResolver $definitions,
        private readonly RateLimiter $limiter,
        private readonly Container $container,
        private readonly RouteOverrideResolver $overrides,
        private readonly RateLimitSelector $selector,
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
        $resolvers = LimitValueResolver::forRequest($this->container, $request);
        $effectiveEntries = $this->overrides->resolve($definition, $request, $resolvers);

        $buckets = [];
        $routeIdentity = null;

        foreach ($effectiveEntries as $entry) {
            if ($entry->response !== null) {
                throw new InvalidArgumentException("Throttler [{$throttlerName}] entry {$entry->bucketIndex} response is not supported in this release unit.");
            }

            $maxAttempts = $this->resolveMaxAttempts($entry, $request, $resolvers);

            if ($maxAttempts instanceof MaxAttempts) {
                continue;
            }

            $windowSeconds = is_int($entry->windowSeconds)
                ? $entry->windowSeconds
                : $resolvers->windowSeconds($entry->windowSeconds, $request);

            $strategy = RateLimitKey::strategy($entry->key);
            $identifier = RateLimitKey::isBuiltIn($entry->key)
                ? RateLimitKey::identifier($entry->key, $request)
                : $resolvers->key($entry->key, $request);

            if ($entry->isOverride) {
                $routeIdentity ??= RouteIdentity::fromRequest($request);

                $bucketKey = BucketKey::routeOverride(
                    throttler: $definition->name,
                    bucketIndex: $entry->bucketIndex,
                    host: $host,
                    routeIdentity: $routeIdentity,
                    keyStrategy: $strategy,
                    identifier: $identifier,
                );
            } else {
                $bucketKey = BucketKey::base(
                    throttler: $definition->name,
                    bucketIndex: $entry->bucketIndex,
                    host: $host,
                    keyStrategy: $strategy,
                    identifier: $identifier,
                );
            }

            $buckets[] = [
                'key' => $bucketKey,
                'maxAttempts' => $maxAttempts,
                'windowSeconds' => $windowSeconds,
            ];
        }

        $exceededBuckets = [];

        foreach ($buckets as $bucket) {
            if ($this->limiter->tooManyAttempts($bucket['key'], $bucket['maxAttempts'])) {
                $exceededBuckets[] = $bucket;
            }
        }

        if ($exceededBuckets !== []) {
            $selection = $this->selector->select($exceededBuckets, $this->limiter);

            throw new ThrottleRequestsException('Too Many Attempts.', null, [
                'X-RateLimit-Limit' => (string) $selection->maxAttempts,
                'X-RateLimit-Remaining' => '0',
                'Retry-After' => (string) $selection->retryAfter,
                'X-RateLimit-Reset' => (string) $selection->resetAt,
            ]);
        }

        foreach ($buckets as $bucket) {
            $this->limiter->hit($bucket['key'], $bucket['windowSeconds']);
        }

        $response = $next($request);

        if ($buckets !== []) {
            $this->applyAllowedRateLimitHeaders($response, $buckets);
        }

        return $response;
    }

    /**
     * @param  non-empty-list<array{key: string, maxAttempts: int, windowSeconds: int}>  $buckets
     */
    private function applyAllowedRateLimitHeaders(Response $response, array $buckets): void
    {
        $first = $buckets[0];
        $maxAttempts = $first['maxAttempts'];
        $remaining = $this->limiter->remaining($first['key'], $maxAttempts);

        foreach (array_slice($buckets, 1) as $bucket) {
            $candidateRemaining = $this->limiter->remaining($bucket['key'], $bucket['maxAttempts']);

            if ($candidateRemaining < $remaining) {
                $remaining = $candidateRemaining;
                $maxAttempts = $bucket['maxAttempts'];
            }
        }

        $headers = $response->headers;

        if (
            $headers->has('X-RateLimit-Limit')
            && $headers->has('X-RateLimit-Remaining')
            && $headers->has('X-RateLimit-Reset')
        ) {
            $upstreamRemaining = $headers->get('X-RateLimit-Remaining');

            if (
                is_string($upstreamRemaining)
                && preg_match('/^[0-9]+\z/', $upstreamRemaining) === 1
                && (int) $upstreamRemaining < $remaining
            ) {
                return;
            }
        }

        $headers->set('X-RateLimit-Limit', (string) $maxAttempts);
        $headers->set('X-RateLimit-Remaining', (string) $remaining);
    }

    private function resolveMaxAttempts(EffectiveLimitEntry $entry, Request $request, LimitValueResolver $resolvers): int|MaxAttempts
    {
        if (is_int($entry->maxAttempts) || $entry->maxAttempts instanceof MaxAttempts) {
            return $entry->maxAttempts;
        }

        return $resolvers->maxAttempts($entry->maxAttempts, $request);
    }
}
