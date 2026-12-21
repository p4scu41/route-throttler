<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Fixtures;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\KeyResolver;

final class NeedsDependencyKeyResolver implements KeyResolver
{
    public function __construct(private readonly UnboundDependency $dependency) {}

    public function resolve(Request $request): string
    {
        return 'dependency';
    }
}
