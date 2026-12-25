<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

final class ThrottlerName
{
    private const string PATTERN = '/^[A-Za-z0-9_-]+\z/';

    public static function isValid(string $name): bool
    {
        return preg_match(self::PATTERN, $name) === 1;
    }
}
