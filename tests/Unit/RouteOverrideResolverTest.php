<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use P4scu41\RouteThrottler\Support\DefinitionResolver;
use P4scu41\RouteThrottler\Support\LimitValueResolver;
use P4scu41\RouteThrottler\Support\RouteOverrideResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\TracksCallsRateLimitResponse;

it('resolves effective entries in place with stable base and override bucket indices', function () {
    $request = Request::create('http://example.test/target', 'GET');
    $route = new Route(['GET'], 'target', static fn () => null);
    $request->setRouteResolver(static fn () => $route);

    $config = [
        'defaults' => [
            'key' => 'user',
            'max_attempts' => 60,
            'window_seconds' => 60,
            'response' => TracksCallsRateLimitResponse::class,
        ],
        'throttlers' => [
            'ordered' => [
                [
                    'max_attempts' => 5,
                    'window_seconds' => 120,
                    'routes' => [
                        'target' => [
                            ['max_attempts' => 1],
                            ['response' => null],
                        ],
                    ],
                ],
                [
                    'max_attempts' => 7,
                    'routes' => [
                        'target' => [
                            ['max_attempts' => 3],
                        ],
                    ],
                ],
                [
                    'max_attempts' => 9,
                    'response' => null,
                ],
            ],
        ],
    ];

    /** @var DefinitionResolver $definitions */
    $definitions = app(DefinitionResolver::class);
    $definition = $definitions->resolve('ordered', $config);
    $entries = app(RouteOverrideResolver::class)->resolve(
        $definition,
        $request,
        LimitValueResolver::forRequest(app(), $request),
    );

    expect(array_map(static fn ($entry): int|string => $entry->bucketIndex, $entries))
        ->toBe(['1.0', '1.1', '2.0', 3])
        ->and(array_map(static fn ($entry): bool => $entry->isOverride, $entries))
        ->toBe([true, true, true, false])
        ->and(array_map(static fn ($entry) => $entry->maxAttempts, $entries))
        ->toBe([1, 5, 3, 9])
        ->and(array_map(static fn ($entry): int|string => $entry->windowSeconds, $entries))
        ->toBe([120, 120, 60, 60])
        ->and(array_map(static fn ($entry): ?string => $entry->response, $entries))
        ->toBe([
            TracksCallsRateLimitResponse::class,
            null,
            TracksCallsRateLimitResponse::class,
            null,
        ])
        ->and(array_map(static fn ($entry): string => $entry->key, $entries))
        ->toBe(['user', 'user', 'user', 'user']);
});
