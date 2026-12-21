<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

final readonly class RequestContext
{
    public function __construct(
        public string $method,
        public string $path,
        public ?string $routeName,
        public ?string $routeUri,
        public string $domain,
        public ?string $ip,
    ) {}
}
