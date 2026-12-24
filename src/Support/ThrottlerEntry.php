<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

final readonly class ThrottlerEntry
{
    /**
     * @param  array<string, list<array<string, mixed>>>|string|null  $routes
     */
    public function __construct(
        public string $throttler,
        public int $position,
        public string $key,
        public int|MaxAttempts|string $maxAttempts,
        public int|string $windowSeconds,
        public ?string $response,
        public array|string|null $routes = null,
    ) {}
}
