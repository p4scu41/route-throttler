<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

use JsonException;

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
        try {
            return json_encode($components, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return self::encodeLengthPrefixed($components);
        }
    }

    /**
     * @param  list<int|string>  $components
     */
    private static function encodeLengthPrefixed(array $components): string
    {
        $encoded = 'length-prefixed:';

        foreach ($components as $component) {
            $value = (string) $component;
            $encoded .= (is_int($component) ? 'i' : 's').strlen($value).':'.$value.';';
        }

        return $encoded;
    }
}
