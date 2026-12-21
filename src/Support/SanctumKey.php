<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

use Laravel\Sanctum\Sanctum;

class SanctumKey
{
    public function isAvailable(): bool
    {
        return class_exists(Sanctum::class);
    }
}
