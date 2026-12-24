<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

final readonly class EffectiveLimitEntry
{
    public function __construct(
        public int|string $bucketIndex,
        public bool $isOverride,
        public string $key,
        public int|MaxAttempts|string $maxAttempts,
        public int|string $windowSeconds,
        public ?string $response,
    ) {}

    public static function fromBase(ThrottlerEntry $entry): self
    {
        return new self(
            bucketIndex: $entry->position,
            isOverride: false,
            key: $entry->key,
            maxAttempts: $entry->maxAttempts,
            windowSeconds: $entry->windowSeconds,
            response: $entry->response,
        );
    }
}
