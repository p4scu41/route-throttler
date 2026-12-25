<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use InvalidArgumentException;
use P4scu41\RouteThrottler\Events\RequestThrottled;
use P4scu41\RouteThrottler\Support\BucketKey;
use P4scu41\RouteThrottler\Support\DefinitionResolver;
use P4scu41\RouteThrottler\Support\EffectiveLimitEntry;
use P4scu41\RouteThrottler\Support\LimitValueResolver;
use P4scu41\RouteThrottler\Support\MaxAttempts;
use P4scu41\RouteThrottler\Support\RateLimitContext;
use P4scu41\RouteThrottler\Support\RateLimitKey;
use P4scu41\RouteThrottler\Support\RateLimitSelector;
use P4scu41\RouteThrottler\Support\RequestContext;
use P4scu41\RouteThrottler\Support\RequestHost;
use P4scu41\RouteThrottler\Support\RouteIdentity;
use P4scu41\RouteThrottler\Support\RouteOverrideResolver;
use Symfony\Component\HttpFoundation\Response;

final class ThrottleRouteRequests
{
    private const string THROTTLER_NAME_PATTERN = '/^[A-Za-z0-9_-]+\z/';

    private const string PROCESSED_ATTRIBUTE = '_route_throttler_processed_throttlers';

    public function __construct(
        private readonly DefinitionResolver $definitions,
        private readonly RateLimiter $limiter,
        private readonly Container $container,
        private readonly RouteOverrideResolver $overrides,
        private readonly RateLimitSelector $selector,
        private readonly Dispatcher $events,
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

        $processedThrottlers = $request->attributes->get(self::PROCESSED_ATTRIBUTE);
        $processedThrottlers = is_array($processedThrottlers) ? $processedThrottlers : [];

        if (in_array($throttlerName, $processedThrottlers, true)) {
            return $next($request);
        }

        $processedThrottlers[] = $throttlerName;
        $request->attributes->set(self::PROCESSED_ATTRIBUTE, $processedThrottlers);

        /** @var array<string, mixed> $config */
        $config = config('route-throttler', []);
        $definition = $this->definitions->resolve($throttlerName, $config);
        $host = RequestHost::fromRequest($request);
        $resolvers = LimitValueResolver::forRequest($this->container, $request);
        $effectiveEntries = $this->overrides->resolve($definition, $request, $resolvers);

        $buckets = [];
        $routeIdentity = null;

        foreach ($effectiveEntries as $entry) {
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
                'response' => $entry->response,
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
            $rateLimitContext = new RateLimitContext(
                throttler: $definition->name,
                maxAttempts: $selection->maxAttempts,
                remaining: 0,
                retryAfter: $selection->blockingRetryAfter,
                resetAt: $selection->resetAt,
            );

            $this->events->dispatch(new RequestThrottled(
                requestContext: $this->requestContext($request),
                context: $rateLimitContext,
            ));

            $headers = [
                'X-RateLimit-Limit' => (string) $selection->maxAttempts,
                'X-RateLimit-Remaining' => '0',
                'Retry-After' => (string) $selection->retryAfter,
                'X-RateLimit-Reset' => (string) $selection->resetAt,
            ];

            if ($selection->response !== null) {
                $response = $resolvers->response($selection->response)->toResponse($request, $rateLimitContext);
                $this->mergeMissingHeaders($response, $headers);

                return $response;
            }

            throw new ThrottleRequestsException('Too Many Attempts.', null, $headers);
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
     * @param  non-empty-list<array{key: string, maxAttempts: int, windowSeconds: int, response: ?string}>  $buckets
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
        $upstreamRemaining = $headers->get('X-RateLimit-Remaining');

        if (
            is_string($upstreamRemaining)
            && preg_match('/^[0-9]+\z/', $upstreamRemaining) === 1
            && (int) $upstreamRemaining < $remaining
        ) {
            return;
        }

        $headers->set('X-RateLimit-Limit', (string) $maxAttempts);
        $headers->set('X-RateLimit-Remaining', (string) $remaining);
    }

    private function requestContext(Request $request): RequestContext
    {
        $route = $request->route();
        $routeName = null;
        $routeUri = null;

        if ($route instanceof Route) {
            $name = $route->getName();
            $routeName = is_string($name)
                && $name !== ''
                && ! str_contains($name, 'generated::')
                && ! str_ends_with($name, '.')
                ? $name
                : null;
            $routeUri = $route->uri();
        }

        return new RequestContext(
            method: $request->getMethod(),
            path: $request->path(),
            routeName: $routeName,
            routeUri: $routeUri,
            domain: RequestHost::fromRequest($request),
            ip: $request->ip(),
        );
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function mergeMissingHeaders(Response $response, array $headers): void
    {
        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }
    }

    private function resolveMaxAttempts(EffectiveLimitEntry $entry, Request $request, LimitValueResolver $resolvers): int|MaxAttempts
    {
        if (is_int($entry->maxAttempts) || $entry->maxAttempts instanceof MaxAttempts) {
            return $entry->maxAttempts;
        }

        return $resolvers->maxAttempts($entry->maxAttempts, $request);
    }
}
