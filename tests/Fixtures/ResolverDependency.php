<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Fixtures;

final class ResolverDependency
{
    public function __construct(
        public readonly string $identifier,
    ) {}
}
