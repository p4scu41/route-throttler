<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

final class BucketKey
{
    public static function base(
        string $throttler,
        int|string $bucketIndex,
        string $host,
        string $keyStrategy,
        string $identifier,
    ): string {
        return self::hash([$throttler, $bucketIndex, $host, $keyStrategy, $identifier]);
    }

    public static function routeOverride(
        string $throttler,
        int|string $bucketIndex,
        string $host,
        string $routeIdentity,
        string $keyStrategy,
        string $identifier,
    ): string {
        return self::hash([$throttler, $bucketIndex, $host, $routeIdentity, $keyStrategy, $identifier]);
    }

    /**
     * @param  list<int|string>  $components
     */
    public static function hash(array $components): string
    {
        return 'route-throttler:'.hash('sha1', self::encode($components));
    }

    /**
     * @param  list<int|string>  $components
     */
    public static function encode(array $components): string
    {
        return json_encode($components, JSON_THROW_ON_ERROR);
    }
}
