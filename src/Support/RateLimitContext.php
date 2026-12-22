<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

final readonly class RateLimitContext
{
    public function __construct(
        public string $throttler,
        public int $maxAttempts,
        public int $remaining,
        public int $retryAfter,
        public int $resetAt,
    ) {}
}
