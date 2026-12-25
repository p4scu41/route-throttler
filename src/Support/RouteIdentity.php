<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;

final class RouteIdentity
{
    public static function fromRequest(Request $request): string
    {
        $route = $request->route();
        $method = strtoupper($request->getMethod());

        if ($method === 'HEAD') {
            $method = 'GET';
        }

        if ($route instanceof Route) {
            $name = self::stableName($route);

            if ($name !== null) {
                return $name;
            }

            return $method.'|'.$route->uri();
        }

        return $method.'|'.$request->path();
    }

    public static function stableName(Route $route): ?string
    {
        $name = $route->getName();

        if (
            ! is_string($name)
            || $name === ''
            || str_contains($name, 'generated::')
            || str_ends_with($name, '.')
        ) {
            return null;
        }

        return $name;
    }
}
