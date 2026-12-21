<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Contracts;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Support\MaxAttempts;

interface MaxAttemptsResolver
{
    public function resolve(Request $request): int|MaxAttempts;
}
