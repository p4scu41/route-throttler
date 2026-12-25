<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

final readonly class RateLimitSelection
{
    public function __construct(
        public string $blockingKey,
        public int $maxAttempts,
        public int $blockingRetryAfter,
        public int $retryAfter,
        public int $resetAt,
        public ?string $response,
    ) {}
}
