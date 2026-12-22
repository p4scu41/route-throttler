<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

final readonly class ThrottlerDefinition
{
    /**
     * @param  list<ThrottlerEntry>  $entries
     */
    public function __construct(
        public string $name,
        public array $entries,
    ) {}
}
