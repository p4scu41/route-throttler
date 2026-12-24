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

    public static function isBuiltIn(string $configuredKey): bool
    {
        return in_array($configuredKey, self::BUILTIN_STRATEGIES, true);
    }

    public static function strategy(string $configuredKey): string
    {
        return self::isBuiltIn($configuredKey)
            ? $configuredKey
            : 'custom:'.$configuredKey;
    }

    public static function identifier(string $configuredKey, Request $request): string
    {
        return match ($configuredKey) {
            'ip' => (string) $request->ip(),
            'user' => self::userIdentifier($request),
            'sanctum' => self::sanctumIdentifier($request),
            default => throw new InvalidArgumentException("The [{$configuredKey}] key strategy must be resolved as a custom resolver."),
        };
    }

    private static function userIdentifier(Request $request): string
    {
        $user = $request->user();
        $identifier = $user === null ? null : self::authIdentifier($user);

        return $identifier ?? (string) $request->ip();
    }

    private static function sanctumIdentifier(Request $request): string
    {
        $user = $request->user();

        if ($user === null) {
            return 'ip:'.(string) $request->ip();
        }

        $currentAccessToken = [$user, 'currentAccessToken'];

        if (method_exists($user, 'currentAccessToken') && is_callable($currentAccessToken)) {
            $token = $currentAccessToken();

            if (is_object($token)) {
                $getKey = [$token, 'getKey'];

                if (method_exists($token, 'getKey') && is_callable($getKey)) {
                    $key = $getKey();

                    if ($key !== null && (string) $key !== '') {
                        return 'token:'.(string) $key;
                    }
                }
            }
        }

        $identifier = self::authIdentifier($user);

        if ($identifier === null) {
            return 'ip:'.(string) $request->ip();
        }

        return 'user:'.$identifier;
    }

    private static function authIdentifier(mixed $user): ?string
    {
        if (! is_object($user) || ! is_callable([$user, 'getAuthIdentifier'])) {
            return null;
        }

        $identifier = call_user_func([$user, 'getAuthIdentifier']);

        if ($identifier === null) {
            return null;
        }

        $identifier = (string) $identifier;

        return $identifier === '' ? null : $identifier;
    }
}
