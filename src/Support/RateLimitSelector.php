<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Carbon;

final class RateLimitSelector
{
    /**
     * @param  non-empty-list<array{key: string, maxAttempts: int, windowSeconds: int, response: ?string}>  $exceededBuckets
     */
    public function select(array $exceededBuckets, RateLimiter $limiter): RateLimitSelection
    {
        $blocking = $exceededBuckets[0];
        $blockingAvailableIn = $limiter->availableIn($blocking['key']);
        $resetAt = Carbon::now()->getTimestamp() + $blockingAvailableIn;
        $retryAfter = max(1, $blockingAvailableIn);

        foreach (array_slice($exceededBuckets, 1) as $bucket) {
            $retryAfter = max($retryAfter, $limiter->availableIn($bucket['key']));
        }

        return new RateLimitSelection(
            blockingKey: $blocking['key'],
            maxAttempts: $blocking['maxAttempts'],
            blockingRetryAfter: max(1, $blockingAvailableIn),
            retryAfter: $retryAfter,
            resetAt: $resetAt,
            response: $blocking['response'],
        );
    }
}
