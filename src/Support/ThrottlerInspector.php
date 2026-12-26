<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

use Illuminate\Cache\RateLimiter;

final class ThrottlerInspector
{
    public function __construct(
        private readonly RateLimiter $limiter,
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
        ?int $maxAttempts = null,
    ): array {
        $key = $this->key($throttler, $bucketIndex, $host, $keyStrategy, $identifier, $routeIdentity);
        $rawAttempts = $this->limiter->attempts($key);
        $attempts = is_numeric($rawAttempts) ? (int) $rawAttempts : 0;

        return [
            'key' => $key,
            'attempts' => $attempts,
            'remaining' => $maxAttempts === null ? null : max(0, $maxAttempts - $attempts),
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
}
