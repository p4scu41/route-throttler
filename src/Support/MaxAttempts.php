<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

enum MaxAttempts: string
{
    case Unlimited = 'unlimited';
}
