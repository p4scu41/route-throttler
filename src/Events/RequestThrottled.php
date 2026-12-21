<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Events;

use P4scu41\RouteThrottler\Support\RateLimitContext;
use P4scu41\RouteThrottler\Support\RequestContext;

final readonly class RequestThrottled
{
    public function __construct(
        public RequestContext $requestContext,
        public RateLimitContext $context,
    ) {}
}
