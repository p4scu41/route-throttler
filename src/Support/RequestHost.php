<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

use Illuminate\Http\Request;

final class RequestHost
{
    public static function fromRequest(Request $request): string
    {
        return rtrim(strtolower($request->getHost()), '.');
    }
}
