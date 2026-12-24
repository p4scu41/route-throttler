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

        if ($route instanceof Route) {
            $name = $route->getName();

            if (is_string($name) && $name !== '') {
                return $name;
            }

            return $method.'|'.$route->uri();
        }

        return $method.'|'.$request->path();
    }
}
