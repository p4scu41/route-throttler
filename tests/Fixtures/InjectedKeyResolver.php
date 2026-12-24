<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Fixtures;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\KeyResolver;

final class InjectedKeyResolver implements KeyResolver
{
    public function __construct(
        private readonly ResolverDependency $dependency,
    ) {}

    public function resolve(Request $request): string
    {
        return $this->dependency->identifier;
    }
}
