<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Fixtures;

use P4scu41\RouteThrottler\Support\SanctumKey;

final class FakeSanctumKey extends SanctumKey
{
    public function __construct(private readonly bool $available) {}

    public function isAvailable(): bool
    {
        return $this->available;
    }
}
