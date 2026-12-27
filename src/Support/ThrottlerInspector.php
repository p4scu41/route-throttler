<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class ThrottlerInspector
{
    public function __construct(
        private readonly RateLimiter $limiter,
        private readonly DefinitionResolver $definitions,
        private readonly RouteOverrideResolver $overrides,
        private readonly Container $container,
    ) {}

    public function key(
        string $throttler,
        int|string $bucketIndex,
        string $host,
        string $keyStrategy,
        string $identifier,
        ?string $routeIdentity = null,
    ): string {
        $normalizedHost = RequestHost::normalize($host);

        if ($routeIdentity !== null) {
            return BucketKey::routeOverride(
                throttler: $throttler,
                bucketIndex: $bucketIndex,
                host: $normalizedHost,
                routeIdentity: $routeIdentity,
                keyStrategy: $keyStrategy,
                identifier: $identifier,
            );
        }

        return BucketKey::base(
            throttler: $throttler,
            bucketIndex: $bucketIndex,
            host: $normalizedHost,
            keyStrategy: $keyStrategy,
            identifier: $identifier,
        );
    }

    /**
     * @return array{key: string, attempts: int, remaining: ?int, available_in: int}
     */
    public function inspect(
        string $throttler,
        int|string $bucketIndex,
        string $host,
        string $keyStrategy,
        string $identifier,
        ?string $routeIdentity = null,
        ?Request $request = null,
    ): array {
        $key = $this->key($throttler, $bucketIndex, $host, $keyStrategy, $identifier, $routeIdentity);
        $rawAttempts = $this->limiter->attempts($key);
        $attempts = is_numeric($rawAttempts) ? (int) $rawAttempts : 0;
        $maxAttempts = $this->configuredMaxAttempts($throttler, $bucketIndex, $host, $routeIdentity, $request);

        return [
            'key' => $key,
            'attempts' => $attempts,
            'remaining' => $maxAttempts === null || $maxAttempts instanceof MaxAttempts
                ? null
                : max(0, $maxAttempts - $attempts),
            'available_in' => $this->limiter->availableIn($key),
        ];
    }

    public function clear(
        string $throttler,
        int|string $bucketIndex,
        string $host,
        string $keyStrategy,
        string $identifier,
        ?string $routeIdentity = null,
    ): string {
        $key = $this->key($throttler, $bucketIndex, $host, $keyStrategy, $identifier, $routeIdentity);

        $this->limiter->clear($key);

        return $key;
    }

    private function configuredMaxAttempts(
        string $throttler,
        int|string $bucketIndex,
        string $host,
        ?string $routeIdentity,
        ?Request $request,
    ): int|MaxAttempts|null {
        /** @var mixed $config */
        $config = config('route-throttler', []);

        if (! is_array($config)) {
            return null;
        }

        $throttlers = $config['throttlers'] ?? null;

        if (! is_array($throttlers) || ! array_key_exists($throttler, $throttlers)) {
            return null;
        }

        try {
            $definition = $this->definitions->resolve($throttler, $config);
        } catch (InvalidArgumentException) {
            return null;
        }

        if ($request !== null) {
            return $this->maxAttemptsFromRequest($definition, $bucketIndex, $request);
        }

        $parsedIndex = $this->parseBucketIndex($bucketIndex);

        if ($parsedIndex === null) {
            return null;
        }

        [$position, $overrideIndex] = $parsedIndex;
        $entry = null;

        foreach ($definition->entries as $candidate) {
            if ($candidate->position === $position) {
                $entry = $candidate;

                break;
            }
        }

        if ($entry === null) {
            return null;
        }

        if ($overrideIndex === null) {
            return $this->resolveMaxAttemptsValue($entry->maxAttempts, null, null);
        }

        if ($routeIdentity === null || ! is_array($entry->routes)) {
            return null;
        }

        $overrideEntries = $this->matchRouteIdentity($entry->routes, $host, $routeIdentity);
        $override = $overrideEntries[$overrideIndex] ?? null;

        if ($override === null) {
            return null;
        }

        /** @var mixed $configured */
        $configured = array_key_exists('max_attempts', $override)
            ? $override['max_attempts']
            : $entry->maxAttempts;

        if (! is_int($configured) && ! $configured instanceof MaxAttempts && ! is_string($configured)) {
            return null;
        }

        return $this->resolveMaxAttemptsValue($configured, null, null);
    }

    private function maxAttemptsFromRequest(
        ThrottlerDefinition $definition,
        int|string $bucketIndex,
        Request $request,
    ): int|MaxAttempts|null {
        $resolvers = new LimitValueResolver($this->container);
        $entries = $this->overrides->resolve($definition, $request, $resolvers);

        foreach ($entries as $entry) {
            if ((string) $entry->bucketIndex !== (string) $bucketIndex) {
                continue;
            }

            return $this->resolveMaxAttemptsValue($entry->maxAttempts, $request, $resolvers);
        }

        return null;
    }

    private function resolveMaxAttemptsValue(
        int|MaxAttempts|string $configured,
        ?Request $request,
        ?LimitValueResolver $resolvers,
    ): int|MaxAttempts|null {
        if (is_int($configured) || $configured instanceof MaxAttempts) {
            return $configured;
        }

        if ($request === null) {
            return null;
        }

        $resolvers ??= new LimitValueResolver($this->container);

        return $resolvers->maxAttempts($configured, $request);
    }

    /**
     * @return array{0: int, 1: ?int}|null
     */
    private function parseBucketIndex(int|string $bucketIndex): ?array
    {
        if (is_int($bucketIndex)) {
            return $bucketIndex >= 1 ? [$bucketIndex, null] : null;
        }

        if (preg_match('/^([1-9][0-9]*)\z/', $bucketIndex, $matches) === 1) {
            return [(int) $matches[1], null];
        }

        if (preg_match('/^([1-9][0-9]*)\.(0|[1-9][0-9]*)\z/', $bucketIndex, $matches) === 1) {
            return [(int) $matches[1], (int) $matches[2]];
        }

        return null;
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $routes
     * @return list<array<string, mixed>>|null
     */
    private function matchRouteIdentity(array $routes, string $host, string $routeIdentity): ?array
    {
        $host = RequestHost::normalize($host);
        $candidates = [];
        $separator = strpos($routeIdentity, '|');

        if ($separator === false) {
            $candidates[] = $host.':'.$routeIdentity;
            $candidates[] = $routeIdentity;
        } else {
            $method = strtoupper(substr($routeIdentity, 0, $separator));
            $uri = substr($routeIdentity, $separator + 1);
            $methods = $method === 'HEAD' ? ['HEAD', 'GET'] : [$method];

            foreach ($methods as $candidateMethod) {
                $candidates[] = $host.':'.$candidateMethod.'_'.$uri;
            }

            $candidates[] = $host.':'.$uri;

            foreach ($methods as $candidateMethod) {
                $candidates[] = $candidateMethod.'_'.$uri;
            }

            $candidates[] = $uri;
        }

        foreach ($candidates as $candidate) {
            if (array_key_exists($candidate, $routes)) {
                return $routes[$candidate];
            }
        }

        return null;
    }
}
