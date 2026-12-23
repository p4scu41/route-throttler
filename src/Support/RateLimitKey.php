<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

use Illuminate\Http\Request;
use InvalidArgumentException;

final class RateLimitKey
{
    /**
     * @var list<string>
     */
    private const array BUILTIN_STRATEGIES = ['ip', 'user', 'sanctum'];

    public static function strategy(string $configuredKey): string
    {
        return in_array($configuredKey, self::BUILTIN_STRATEGIES, true)
            ? $configuredKey
            : 'custom:'.$configuredKey;
    }

    public static function identifier(string $configuredKey, Request $request): string
    {
        if ($configuredKey === 'ip') {
            return (string) $request->ip();
        }

        throw new InvalidArgumentException("The [{$configuredKey}] key strategy is not supported in this release unit.");
    }
}
