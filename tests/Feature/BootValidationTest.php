<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;
use P4scu41\RouteThrottler\Http\Middleware\ThrottleRouteRequests;
use P4scu41\RouteThrottler\Support\ConfigurationValidator;
use P4scu41\RouteThrottler\Support\MaxAttempts;
use P4scu41\RouteThrottler\Support\SanctumKey;
use P4scu41\RouteThrottler\Tests\Fixtures\AbstractKeyResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\BootResolverBindingProvider;
use P4scu41\RouteThrottler\Tests\Fixtures\FakeSanctumKey;
use P4scu41\RouteThrottler\Tests\Fixtures\NeedsDependencyKeyResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\NotAKeyResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\OtherKeyResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\PrivateConstructorKeyResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\RegisterResolverBindingProvider;
use P4scu41\RouteThrottler\Tests\Fixtures\TracksCallsKeyResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\TracksCallsMaxAttemptsResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\TracksCallsRateLimitResponse;
use P4scu41\RouteThrottler\Tests\Fixtures\TracksCallsRoutesResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\TracksCallsWindowSecondsResolver;
use P4scu41\RouteThrottler\Tests\Support\TestApplication;

/**
 * @param  array<string, mixed>  $config
 * @param  array<string, mixed>  $instances
 * @param  array<string, Closure|string>  $bindings
 * @param  list<class-string>  $providers
 */
function bootRouteThrottlerApp(
    array $config = [],
    array $instances = [],
    array $bindings = [],
    array $providers = [],
): Application {
    return TestApplication::boot($config, $instances, $bindings, $providers);
}

function resetTrackedResolvers(): void
{
    TracksCallsKeyResolver::$calls = 0;
    TracksCallsKeyResolver::$constructed = 0;
    TracksCallsMaxAttemptsResolver::$calls = 0;
    TracksCallsMaxAttemptsResolver::$constructed = 0;
    TracksCallsWindowSecondsResolver::$calls = 0;
    TracksCallsWindowSecondsResolver::$constructed = 0;
    TracksCallsRoutesResolver::$calls = 0;
    TracksCallsRoutesResolver::$constructed = 0;
    TracksCallsRateLimitResponse::$calls = 0;
    TracksCallsRateLimitResponse::$constructed = 0;
}

it('boots valid static configuration and registers the middleware alias', function () {
    resetTrackedResolvers();

    $app = bootRouteThrottlerApp([
        'defaults' => [
            'key' => TracksCallsKeyResolver::class,
            'max_attempts' => '10',
            'window_seconds' => '20',
            'response' => TracksCallsRateLimitResponse::class,
        ],
        'throttlers' => [
            'single' => [
                'max_attempts' => MaxAttempts::Unlimited,
            ],
            'multi' => [
                [
                    'routes' => [
                        'users/{user}' => [
                            ['max_attempts' => '5'],
                        ],
                        'other-host.example:never.registered' => [
                            ['max_attempts' => '2'],
                        ],
                        '[::1]:GET_never/registered/{item?}' => [
                            [],
                        ],
                    ],
                ],
                [
                    'routes' => null,
                ],
            ],
        ],
    ]);

    expect($app['config']->get('route-throttler.defaults.max_attempts'))->toBe('10')
        ->and($app['config']->get('route-throttler.defaults.window_seconds'))->toBe('20')
        ->and($app->make(Router::class)->getMiddleware())->toMatchArray([
            'route-throttler' => ThrottleRouteRequests::class,
        ])
        ->and(TracksCallsKeyResolver::$constructed)->toBe(0)
        ->and(TracksCallsMaxAttemptsResolver::$constructed)->toBe(0)
        ->and(TracksCallsWindowSecondsResolver::$constructed)->toBe(0)
        ->and(TracksCallsRoutesResolver::$constructed)->toBe(0)
        ->and(TracksCallsRateLimitResponse::$constructed)->toBe(0);
});

it('rejects non-array top-level configuration', function () {
    $app = bootRouteThrottlerApp();

    expect(fn () => $app->make(ConfigurationValidator::class)->validate('not-an-array'))
        ->toThrow(InvalidArgumentException::class, 'route-throttler');
});

it('rejects invalid static configuration during boot', function (array $config, string $message) {
    expect(fn () => bootRouteThrottlerApp($config))
        ->toThrow(InvalidArgumentException::class, $message);
})->with([
    'defaults not array' => [['defaults' => 'bad'], 'route-throttler.defaults'],
    'defaults null' => [['defaults' => null], 'route-throttler.defaults'],
    'defaults unknown option' => [['defaults' => ['unknown' => true]], 'route-throttler.defaults.unknown'],
    'defaults routes null' => [['defaults' => ['routes' => null]], 'route-throttler.defaults.routes'],
    'defaults routes map' => [['defaults' => ['routes' => ['users' => [['max_attempts' => 1]]]]], 'route-throttler.defaults.routes'],
    'throttlers not array' => [['throttlers' => 'bad'], 'route-throttler.throttlers'],
    'throttlers null' => [['throttlers' => null], 'route-throttler.throttlers'],
    'throttler definition scalar' => [['throttlers' => ['bad' => 'bad']], 'route-throttler.throttlers.bad'],
    'throttler list contains scalar' => [['throttlers' => ['bad' => [['max_attempts' => 1], 'bad']]], 'route-throttler.throttlers.bad.1'],
    'throttler unknown option' => [['throttlers' => ['custom' => ['unknown' => true]]], 'route-throttler.throttlers.custom.unknown'],
    'throttler list unknown option' => [['throttlers' => ['custom' => [['max_attempts' => 1], ['unknown' => true]]]], 'route-throttler.throttlers.custom.1.unknown'],
    'override nested routes null' => [['throttlers' => ['custom' => ['routes' => ['users' => [['routes' => null]]]]]], 'route-throttler.throttlers.custom.routes.users.0.routes'],
    'override nested routes map' => [['throttlers' => ['custom' => ['routes' => ['users' => [['routes' => ['x' => [['max_attempts' => 1]]]]]]]]], 'route-throttler.throttlers.custom.routes.users.0.routes'],
    'override unknown option' => [['throttlers' => ['custom' => ['routes' => ['users' => [['unknown' => true]]]]]], 'route-throttler.throttlers.custom.routes.users.0.unknown'],
    'invalid route override key' => [['throttlers' => ['custom' => ['routes' => ['users /' => [['max_attempts' => 1]]]]]], 'Invalid route override key'],
    'override list empty' => [['throttlers' => ['custom' => ['routes' => ['users' => []]]]], 'route-throttler.throttlers.custom.routes.users'],
    'single override entry unknown option' => [['throttlers' => ['custom' => ['routes' => ['users' => ['unknown' => true]]]]], 'route-throttler.throttlers.custom.routes.users.0.unknown'],
    'override list scalar' => [['throttlers' => ['custom' => ['routes' => ['users' => 'bad']]]], 'route-throttler.throttlers.custom.routes.users'],
    'override list contains scalar' => [['throttlers' => ['custom' => ['routes' => ['users' => ['bad']]]]], 'route-throttler.throttlers.custom.routes.users.0'],
    'invalid key built in' => [['throttlers' => ['custom' => ['key' => 'unknown']]], 'route-throttler.throttlers.custom.key'],
    'invalid max attempts zero' => [['throttlers' => ['custom' => ['max_attempts' => 0]]], 'route-throttler.throttlers.custom.max_attempts'],
    'invalid max attempts numeric string' => [['throttlers' => ['custom' => ['max_attempts' => '01']]], 'route-throttler.throttlers.custom.max_attempts'],
    'invalid window seconds zero' => [['throttlers' => ['custom' => ['window_seconds' => 0]]], 'route-throttler.throttlers.custom.window_seconds'],
    'invalid window seconds decimal' => [['throttlers' => ['custom' => ['window_seconds' => '1.5']]], 'route-throttler.throttlers.custom.window_seconds'],
    'invalid response class' => [['throttlers' => ['custom' => ['response' => 'Missing\\Response']]], 'route-throttler.throttlers.custom.response'],
    'invalid routes value' => [['throttlers' => ['custom' => ['routes' => 'Missing\\Routes']]], 'route-throttler.throttlers.custom.routes'],
    'unlimited string on window' => [['throttlers' => ['custom' => ['window_seconds' => 'unlimited']]], 'route-throttler.throttlers.custom.window_seconds'],
    'unlimited enum on response' => [['throttlers' => ['custom' => ['response' => MaxAttempts::Unlimited]]], 'route-throttler.throttlers.custom.response'],
    'unlimited string on key' => [['throttlers' => ['custom' => ['key' => 'unlimited']]], 'route-throttler.throttlers.custom.key'],
]);

it('rejects non-canonical numeric strings for max attempts and window seconds during boot', function (string $option, string $value) {
    expect(fn () => bootRouteThrottlerApp([
        'throttlers' => [
            'custom' => [$option => $value],
        ],
    ]))->toThrow(InvalidArgumentException::class, "route-throttler.throttlers.custom.{$option}");
})->with([
    'max attempts decimal' => ['max_attempts', '5.0'],
    'max attempts signed positive' => ['max_attempts', '+5'],
    'max attempts signed negative' => ['max_attempts', '-5'],
    'max attempts leading whitespace' => ['max_attempts', ' 5'],
    'max attempts trailing whitespace' => ['max_attempts', '5 '],
    'max attempts leading zero' => ['max_attempts', '05'],
    'max attempts exponent' => ['max_attempts', '5e2'],
    'window seconds decimal' => ['window_seconds', '5.0'],
    'window seconds signed positive' => ['window_seconds', '+5'],
    'window seconds signed negative' => ['window_seconds', '-5'],
    'window seconds leading whitespace' => ['window_seconds', ' 5'],
    'window seconds trailing whitespace' => ['window_seconds', '5 '],
    'window seconds leading zero' => ['window_seconds', '05'],
    'window seconds exponent' => ['window_seconds', '5e2'],
]);

it('rejects invalid throttler names during boot', function (string $name) {
    expect(fn () => bootRouteThrottlerApp([
        'throttlers' => [
            $name => ['max_attempts' => 1],
        ],
    ]))->toThrow(InvalidArgumentException::class, 'Invalid throttler name');
})->with([
    'contains dot' => 'bad.name',
    'contains colon' => 'bad:name',
    'contains comma' => 'bad,name',
    'contains space' => 'bad name',
    'contains slash' => 'bad/name',
    'contains trailing newline' => "bad\n",
    'empty name' => '',
]);

it('rejects invalid static definitions even when no route references them', function (array $config) {
    expect(fn () => bootRouteThrottlerApp($config))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'invalid unused throttler' => [[
        'throttlers' => [
            'used' => ['max_attempts' => 10],
            'unused' => ['max_attempts' => 0],
        ],
    ]],
    'invalid unused route override' => [[
        'throttlers' => [
            'used' => [
                'max_attempts' => 10,
                'routes' => [
                    'never.registered' => [
                        ['max_attempts' => 'invalid'],
                    ],
                ],
            ],
        ],
    ]],
    'invalid unused route override key' => [[
        'throttlers' => [
            'used' => [
                'max_attempts' => 10,
                'routes' => [
                    'never registered' => [
                        ['max_attempts' => 1],
                    ],
                ],
            ],
        ],
    ]],
]);

it('rejects invalid resolver, routes resolver, and response class contracts during boot', function (string $option, string $class) {
    expect(fn () => bootRouteThrottlerApp([
        'throttlers' => [
            'custom' => [$option => $class],
        ],
    ]))->toThrow(InvalidArgumentException::class);
})->with([
    'key wrong contract' => ['key', NotAKeyResolver::class],
    'max attempts wrong contract' => ['max_attempts', NotAKeyResolver::class],
    'window seconds wrong contract' => ['window_seconds', NotAKeyResolver::class],
    'routes wrong contract' => ['routes', NotAKeyResolver::class],
    'response wrong contract' => ['response', NotAKeyResolver::class],
    'key missing class' => ['key', 'App\\Missing\\KeyResolver'],
    'max attempts missing class' => ['max_attempts', 'App\\Missing\\MaxAttemptsResolver'],
    'window seconds missing class' => ['window_seconds', 'App\\Missing\\WindowSecondsResolver'],
    'routes missing class' => ['routes', 'App\\Missing\\RoutesResolver'],
    'response missing class' => ['response', 'App\\Missing\\RateLimitResponse'],
]);

it('accepts a class-string resolver with an unresolved constructor dependency during boot', function () {
    $app = bootRouteThrottlerApp([
        'throttlers' => [
            'custom' => ['key' => NeedsDependencyKeyResolver::class],
        ],
    ]);

    expect($app['config']->get('route-throttler.throttlers.custom.key'))->toBe(NeedsDependencyKeyResolver::class);
});

it('rejects abstract and non-instantiable resolver classes during boot', function (string $class) {
    expect(fn () => bootRouteThrottlerApp([
        'throttlers' => [
            'custom' => ['key' => $class],
        ],
    ]))->toThrow(InvalidArgumentException::class);
})->with([
    'abstract class' => AbstractKeyResolver::class,
    'private constructor' => PrivateConstructorKeyResolver::class,
]);

it('uses explicit container bindings before reflection and checks the bound object contract at boot', function () {
    resetTrackedResolvers();

    $app = bootRouteThrottlerApp(
        [
            'throttlers' => [
                'custom' => ['key' => NotAKeyResolver::class],
            ],
        ],
        bindings: [
            NotAKeyResolver::class => TracksCallsKeyResolver::class,
        ],
    );

    expect($app['config']->get('route-throttler.throttlers.custom.key'))->toBe(NotAKeyResolver::class)
        ->and(TracksCallsKeyResolver::$constructed)->toBe(1)
        ->and(TracksCallsKeyResolver::$calls)->toBe(0);

    resetTrackedResolvers();

    expect(fn () => bootRouteThrottlerApp(
        [
            'throttlers' => [
                'custom' => ['key' => OtherKeyResolver::class],
            ],
        ],
        bindings: [
            OtherKeyResolver::class => NotAKeyResolver::class,
        ],
    ))->toThrow(InvalidArgumentException::class);
});

it('rejects broken or wrong-contract container bindings during boot', function (Closure $binding) {
    $app = bootRouteThrottlerApp();

    expect(fn () => TestApplication::boot(
        [
            'throttlers' => [
                'custom' => ['key' => 'custom.binding'],
            ],
        ],
        bindings: ['custom.binding' => $binding],
    ))->toThrow(InvalidArgumentException::class);
})->with([
    'throws while resolving' => [fn (): object => throw new RuntimeException('Unable to build')],
    'wrong contract' => [fn (): object => new NotAKeyResolver],
    'scalar result' => [fn (): string => 'not-an-object'],
]);

it('sees resolver bindings registered by an application provider before boot validation', function () {
    resetTrackedResolvers();

    $app = bootRouteThrottlerApp(
        [
            'throttlers' => [
                'custom' => ['key' => RegisterResolverBindingProvider::BINDING],
            ],
        ],
        providers: [RegisterResolverBindingProvider::class],
    );

    expect($app['config']->get('route-throttler.throttlers.custom.key'))->toBe(RegisterResolverBindingProvider::BINDING)
        ->and(TracksCallsKeyResolver::$constructed)->toBe(1)
        ->and(TracksCallsKeyResolver::$calls)->toBe(0);
});

it('does not see resolver bindings created only in an application provider boot phase', function () {
    expect(fn () => bootRouteThrottlerApp(
        [
            'throttlers' => [
                'custom' => ['key' => BootResolverBindingProvider::BINDING],
            ],
        ],
        providers: [BootResolverBindingProvider::class],
    ))->toThrow(InvalidArgumentException::class, 'route-throttler.throttlers.custom.key');
});

it('does not call resolver resolve or response toResponse during boot validation', function () {
    resetTrackedResolvers();

    bootRouteThrottlerApp([
        'throttlers' => [
            'custom' => [
                'key' => TracksCallsKeyResolver::class,
                'max_attempts' => TracksCallsMaxAttemptsResolver::class,
                'window_seconds' => TracksCallsWindowSecondsResolver::class,
                'response' => TracksCallsRateLimitResponse::class,
                'routes' => TracksCallsRoutesResolver::class,
            ],
        ],
    ]);

    expect(
        TracksCallsKeyResolver::$calls +
        TracksCallsMaxAttemptsResolver::$calls +
        TracksCallsWindowSecondsResolver::$calls +
        TracksCallsRoutesResolver::$calls +
        TracksCallsRateLimitResponse::$calls,
    )->toBe(0)
        ->and(
            TracksCallsKeyResolver::$constructed +
            TracksCallsMaxAttemptsResolver::$constructed +
            TracksCallsWindowSecondsResolver::$constructed +
            TracksCallsRoutesResolver::$constructed +
            TracksCallsRateLimitResponse::$constructed,
        )->toBe(0);
});

it('does not call request-time methods on bound objects during boot validation', function () {
    resetTrackedResolvers();

    bootRouteThrottlerApp(
        [
            'throttlers' => [
                'custom' => [
                    'key' => 'bound.key',
                    'response' => 'bound.response',
                ],
            ],
        ],
        bindings: [
            'bound.key' => fn (): TracksCallsKeyResolver => new TracksCallsKeyResolver,
            'bound.response' => fn (): TracksCallsRateLimitResponse => new TracksCallsRateLimitResponse,
        ],
    );

    expect(TracksCallsKeyResolver::$calls)->toBe(0)
        ->and(TracksCallsRateLimitResponse::$calls)->toBe(0);
});

it('boots without sanctum when no static definition uses the sanctum key strategy', function () {
    $app = bootRouteThrottlerApp(
        [
            'throttlers' => [
                'ip-only' => ['key' => 'ip', 'max_attempts' => 5],
            ],
        ],
        instances: [SanctumKey::class => new FakeSanctumKey(false)],
    );

    expect($app['config']->get('route-throttler.throttlers.ip-only.key'))->toBe('ip');
});

it('rejects static sanctum usage during boot when sanctum is unavailable', function (array $throttlers, string $message) {
    expect(fn () => bootRouteThrottlerApp(
        ['throttlers' => $throttlers],
        instances: [SanctumKey::class => new FakeSanctumKey(false)],
    ))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'base entry' => [[
        'token' => [
            'key' => 'sanctum',
            'max_attempts' => 10,
        ],
    ], 'route-throttler.throttlers.token.key'],
    'unused throttler' => [[
        'never-used' => [
            'key' => 'sanctum',
        ],
    ], 'route-throttler.throttlers.never-used.key'],
    'route override' => [[
        'token' => [
            'key' => 'ip',
            'routes' => [
                'users' => [
                    ['key' => 'sanctum'],
                ],
            ],
        ],
    ], 'route-throttler.throttlers.token.routes.users.0.key'],
]);

it('rejects inherited sanctum from defaults when sanctum is unavailable', function () {
    expect(fn () => bootRouteThrottlerApp(
        [
            'defaults' => ['key' => 'sanctum'],
            'throttlers' => ['token' => ['max_attempts' => 10]],
        ],
        instances: [SanctumKey::class => new FakeSanctumKey(false)],
    ))->toThrow(InvalidArgumentException::class, 'route-throttler.throttlers.token.key');
});

it('accepts static sanctum usage during boot when sanctum is available', function () {
    $app = bootRouteThrottlerApp(
        [
            'throttlers' => [
                'token' => [
                    'key' => 'sanctum',
                    'max_attempts' => 10,
                    'routes' => [
                        'users' => [['key' => 'sanctum']],
                    ],
                ],
            ],
        ],
        instances: [SanctumKey::class => new FakeSanctumKey(true)],
    );

    expect($app['config']->get('route-throttler.throttlers.token.key'))->toBe('sanctum');
});

it('boots when sanctum is available through the installed package', function () {
    $app = bootRouteThrottlerApp([
        'throttlers' => [
            'token' => [
                'key' => 'sanctum',
                'max_attempts' => 10,
            ],
        ],
    ]);

    expect($app->make(SanctumKey::class)->isAvailable())->toBeTrue();
});
