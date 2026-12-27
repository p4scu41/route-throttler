<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiter as RateLimiterInstance;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Route;
use P4scu41\RouteThrottler\Support\BucketKey;
use P4scu41\RouteThrottler\Support\ConfigurationValidator;
use P4scu41\RouteThrottler\Support\DefinitionResolver;
use P4scu41\RouteThrottler\Support\MaxAttempts;
use P4scu41\RouteThrottler\Support\RouteOverrideResolver;
use P4scu41\RouteThrottler\Support\SanctumKey;
use P4scu41\RouteThrottler\Support\ThrottlerDefinitionParser;
use P4scu41\RouteThrottler\Support\ThrottleValueGate;
use P4scu41\RouteThrottler\Tests\Fixtures\ConfigurableRoutesResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\FakeSanctumKey;
use P4scu41\RouteThrottler\Tests\Fixtures\InjectedRoutesResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\NotAKeyResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\ResolverDependency;
use P4scu41\RouteThrottler\Tests\Fixtures\ThrowingRoutesResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\TracksCallsKeyResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\TracksCallsRateLimitResponse;

function setRouteOverrideConfig(array $throttlers, array $defaults = []): void
{
    config()->set('route-throttler', [
        'defaults' => array_merge([
            'key' => 'ip',
            'max_attempts' => 60,
            'window_seconds' => 60,
            'response' => null,
        ], $defaults),
        'throttlers' => $throttlers,
    ]);
}

function routeOverrideBucketKey(
    string $throttler,
    int|string $bucketIndex,
    string $host,
    string $routeIdentity,
    string $strategy,
    string $identifier,
): string {
    return BucketKey::routeOverride(
        throttler: $throttler,
        bucketIndex: $bucketIndex,
        host: $host,
        routeIdentity: $routeIdentity,
        keyStrategy: $strategy,
        identifier: $identifier,
    );
}

beforeEach(function () {
    ConfigurableRoutesResolver::$entries = [];
    ConfigurableRoutesResolver::$calls = 0;
    ConfigurableRoutesResolver::$constructed = 0;
    InjectedRoutesResolver::$calls = 0;
    InjectedRoutesResolver::$constructed = 0;
    ThrowingRoutesResolver::$failure = null;
    TracksCallsKeyResolver::$calls = 0;
    TracksCallsKeyResolver::$constructed = 0;
    TracksCallsRateLimitResponse::$calls = 0;
    TracksCallsRateLimitResponse::$constructed = 0;
});

it('matches a route-name override with precedence and uses a route-specific bucket with inherited values', function () {
    $this->freezeTime();

    setRouteOverrideConfig([
        'named' => [
            'key' => 'user',
            'max_attempts' => 5,
            'window_seconds' => 120,
            'routes' => [
                'users.show' => [
                    ['max_attempts' => 1],
                ],
                'GET_users/{user}' => [
                    ['max_attempts' => 5],
                ],
                'users/{user}' => [
                    ['max_attempts' => 5],
                ],
            ],
        ],
    ]);

    Route::get('/users/{user}', fn () => 'ok')
        ->name('users.show')
        ->middleware('route-throttler:named');

    $user = new User;
    $user->forceFill(['id' => 7]);
    $this->actingAs($user);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10']);

    $url = 'http://example.test/users/42';

    $this->get($url)->assertOk();
    $this->get($url)->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);
    $baseKey = BucketKey::base('named', 1, 'example.test', 'user', '7');
    $overrideKey = routeOverrideBucketKey('named', '1.0', 'example.test', 'users.show', 'user', '7');

    expect($limiter->attempts($baseKey))->toBe(0)
        ->and($limiter->attempts($overrideKey))->toBe(1)
        ->and($limiter->availableIn($overrideKey))->toBe(120);
});

it('matches METHOD_uri over URI-only and uses opaque route identity for unnamed routes', function () {
    setRouteOverrideConfig([
        'method-precedence' => [
            'max_attempts' => 5,
            'routes' => [
                'GET_users/{user}' => [
                    ['max_attempts' => 1],
                ],
                'users/{user}' => [
                    ['max_attempts' => 5],
                ],
            ],
        ],
    ]);

    Route::get('/users/{user}', fn () => 'ok')->middleware('route-throttler:method-precedence');

    $ip = '203.0.113.11';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    $url = 'http://example.test/users/42';

    $this->get($url)->assertOk();
    $this->get($url)->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);
    $key = routeOverrideBucketKey(
        'method-precedence',
        '1.0',
        'example.test',
        'GET|users/{user}',
        'ip',
        $ip,
    );

    expect($limiter->attempts($key))->toBe(1);
});

it('applies GET_ overrides and shares the GET route bucket for HEAD requests', function () {
    setRouteOverrideConfig([
        'head-get-override' => [
            'max_attempts' => 5,
            'routes' => [
                'GET_head-users' => [
                    ['max_attempts' => 1],
                ],
            ],
        ],
    ]);

    Route::get('/head-users', fn () => 'ok')->middleware('route-throttler:head-get-override');

    $ip = '203.0.113.35';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    $url = 'http://example.test/head-users';

    $this->get($url)->assertOk();
    $this->head($url)->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);
    $key = routeOverrideBucketKey(
        'head-get-override',
        '1.0',
        'example.test',
        'GET|head-users',
        'ip',
        $ip,
    );

    expect($limiter->attempts($key))->toBe(1)
        ->and($limiter->attempts(routeOverrideBucketKey(
            'head-get-override',
            '1.0',
            'example.test',
            'HEAD|head-users',
            'ip',
            $ip,
        )))->toBe(0);
});

it('uses HEAD_method overrides before GET_method overrides for HEAD requests', function () {
    setRouteOverrideConfig([
        'head-precedence' => [
            'max_attempts' => 5,
            'routes' => [
                'HEAD_head-precedence' => [
                    ['max_attempts' => 1],
                ],
                'GET_head-precedence' => [
                    ['max_attempts' => 5],
                ],
            ],
        ],
    ]);

    Route::get('/head-precedence', fn () => 'ok')->middleware('route-throttler:head-precedence');

    $ip = '203.0.113.36';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    $url = 'http://example.test/head-precedence';

    $this->head($url)->assertOk();
    $this->head($url)->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);
    $key = routeOverrideBucketKey(
        'head-precedence',
        '1.0',
        'example.test',
        'GET|head-precedence',
        'ip',
        $ip,
    );

    expect($limiter->attempts($key))->toBe(1);
});

it('uses stable route URI identities for cached unnamed routes', function () {
    setRouteOverrideConfig([
        'cached-routes' => [
            'max_attempts' => 5,
            'routes' => [
                'cached-plain' => [
                    ['max_attempts' => 1],
                ],
                'cached-admin' => [
                    ['max_attempts' => 1],
                ],
            ],
        ],
    ]);

    Route::get('/cached-plain', fn () => 'ok')->middleware('route-throttler:cached-routes');
    Route::name('admin.')->group(function () {
        Route::get('/cached-admin', fn () => 'ok')->middleware('route-throttler:cached-routes');
    });

    $router = app('router');
    $router->getRoutes()->refreshNameLookups();
    $router->setCompiledRoutes($router->getRoutes()->compile());

    $ip = '203.0.113.37';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get('http://example.test/cached-plain')->assertOk();
    $this->get('http://example.test/cached-plain')->assertStatus(429);
    $this->get('http://example.test/cached-admin')->assertOk();
    $this->get('http://example.test/cached-admin')->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);

    expect($limiter->attempts(routeOverrideBucketKey(
        'cached-routes',
        '1.0',
        'example.test',
        'GET|cached-plain',
        'ip',
        $ip,
    )))->toBe(1)
        ->and($limiter->attempts(routeOverrideBucketKey(
            'cached-routes',
            '1.0',
            'example.test',
            'GET|cached-admin',
            'ip',
            $ip,
        )))->toBe(1);
});

it('matches a URI-only override when no more specific key exists', function () {
    setRouteOverrideConfig([
        'uri-only' => [
            'max_attempts' => 5,
            'routes' => [
                'users/{user}' => [
                    ['max_attempts' => 1],
                ],
            ],
        ],
    ]);

    Route::get('/users/{user}', fn () => 'ok')->middleware('route-throttler:uri-only');

    $ip = '203.0.113.12';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    $url = 'http://example.test/users/42';

    $this->get($url)->assertOk();
    $this->get($url)->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);
    $key = routeOverrideBucketKey(
        'uri-only',
        '1.0',
        'example.test',
        'GET|users/{user}',
        'ip',
        $ip,
    );

    expect($limiter->attempts($key))->toBe(1);
});

it('matches route override URIs with the route group prefix', function () {
    setRouteOverrideConfig([
        'grouped' => [
            'max_attempts' => 5,
            'routes' => [
                'parent/test2' => [
                    ['max_attempts' => 1],
                ],
                'test2' => [
                    ['max_attempts' => 5],
                ],
            ],
        ],
    ]);

    Route::prefix('parent')->group(function () {
        Route::get('/test2', fn () => 'ok')->middleware('route-throttler:grouped');
    });

    $ip = '203.0.113.13';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    $url = 'http://example.test/parent/test2';

    $this->get($url)->assertOk();
    $this->get($url)->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);
    $key = routeOverrideBucketKey(
        'grouped',
        '1.0',
        'example.test',
        'GET|parent/test2',
        'ip',
        $ip,
    );

    expect($limiter->attempts($key))->toBe(1);
});

it('prefers domain-qualified overrides on their host and falls back to domain-agnostic overrides elsewhere', function () {
    setRouteOverrideConfig([
        'domain-qualified' => [
            'max_attempts' => 5,
            'routes' => [
                'example.test:users' => [
                    ['max_attempts' => 1],
                ],
                'users' => [
                    ['max_attempts' => 3],
                ],
            ],
        ],
    ]);

    Route::get('/users', fn () => 'ok')->middleware('route-throttler:domain-qualified');

    $ip = '203.0.113.14';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get('http://example.test/users')->assertOk();
    $this->get('http://example.test/users')->assertStatus(429);

    $this->get('http://other.test/users')->assertOk();
    $this->get('http://other.test/users')->assertOk();
    $this->get('http://other.test/users')->assertOk();
    $this->get('http://other.test/users')->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);

    expect($limiter->attempts(routeOverrideBucketKey(
        'domain-qualified',
        '1.0',
        'example.test',
        'GET|users',
        'ip',
        $ip,
    )))->toBe(1)
        ->and($limiter->attempts(routeOverrideBucketKey(
            'domain-qualified',
            '1.0',
            'other.test',
            'GET|users',
            'ip',
            $ip,
        )))->toBe(3);
});

it('isolates the same route override on different request hosts', function () {
    setRouteOverrideConfig([
        'host-isolated' => [
            'max_attempts' => 5,
            'routes' => [
                'users' => [
                    ['max_attempts' => 1],
                ],
            ],
        ],
    ]);

    Route::get('/users', fn () => 'ok')->middleware('route-throttler:host-isolated');

    $ip = '203.0.113.32';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get('http://example.test/users')->assertOk();
    $this->get('http://example.test/users')->assertStatus(429);
    $this->get('http://other.test/users')->assertOk();
    $this->get('http://other.test/users')->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);

    expect($limiter->attempts(routeOverrideBucketKey(
        'host-isolated',
        '1.0',
        'example.test',
        'GET|users',
        'ip',
        $ip,
    )))->toBe(1)
        ->and($limiter->attempts(routeOverrideBucketKey(
            'host-isolated',
            '1.0',
            'other.test',
            'GET|users',
            'ip',
            $ip,
        )))->toBe(1);
});

it('matches bracketed IPv6 hosts exactly for domain-qualified overrides', function () {
    setRouteOverrideConfig([
        'ipv6' => [
            'max_attempts' => 5,
            'routes' => [
                '[::1]:ipv6-users' => [
                    ['max_attempts' => 1],
                ],
            ],
        ],
    ]);

    Route::get('/ipv6-users', fn () => 'ok')->middleware('route-throttler:ipv6');

    $ip = '203.0.113.15';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get('http://[::1]/ipv6-users')->assertOk();
    $this->get('http://[::1]/ipv6-users')->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);
    $key = routeOverrideBucketKey(
        'ipv6',
        '1.0',
        '[::1]',
        'GET|ipv6-users',
        'ip',
        $ip,
    );

    expect($limiter->attempts($key))->toBe(1);
});

it('replaces the base entry and isolates route override buckets from the base budget and other routes', function () {
    setRouteOverrideConfig([
        'isolated' => [
            'max_attempts' => 2,
            'routes' => [
                'override-a' => [
                    ['max_attempts' => 2],
                ],
                'override-b' => [
                    ['max_attempts' => 2],
                ],
            ],
        ],
    ]);

    Route::get('/override-a', fn () => 'ok')->middleware('route-throttler:isolated');
    Route::get('/override-b', fn () => 'ok')->middleware('route-throttler:isolated');
    Route::get('/base-budget', fn () => 'ok')->middleware('route-throttler:isolated');

    $ip = '203.0.113.16';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get('http://example.test/override-a')->assertOk();
    $this->get('http://example.test/override-a')->assertOk();
    $this->get('http://example.test/override-a')->assertStatus(429);
    $this->get('http://example.test/override-b')->assertOk();
    $this->get('http://example.test/base-budget')->assertOk();
    $this->get('http://example.test/base-budget')->assertOk();

    $limiter = app(RateLimiterInstance::class);

    expect($limiter->attempts(routeOverrideBucketKey(
        'isolated',
        '1.0',
        'example.test',
        'GET|override-a',
        'ip',
        $ip,
    )))->toBe(2)
        ->and($limiter->attempts(routeOverrideBucketKey(
            'isolated',
            '1.0',
            'example.test',
            'GET|override-b',
            'ip',
            $ip,
        )))->toBe(1)
        ->and($limiter->attempts(BucketKey::base('isolated', 1, 'example.test', 'ip', $ip)))->toBe(2);
});

it('uses a route-specific bucket for a response-only override', function () {
    setRouteOverrideConfig([
        'response-only' => [
            'max_attempts' => 2,
            'response' => null,
            'routes' => [
                'response-only' => [
                    ['response' => null],
                ],
            ],
        ],
    ]);

    Route::get('/response-only', fn () => 'ok')
        ->middleware('route-throttler:response-only');

    $ip = '203.0.113.17';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    $url = 'http://example.test/response-only';

    $this->get($url)->assertOk();
    $this->get($url)->assertOk();
    $this->get($url)->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);
    $overrideKey = routeOverrideBucketKey(
        'response-only',
        '1.0',
        'example.test',
        'GET|response-only',
        'ip',
        $ip,
    );

    expect($limiter->attempts($overrideKey))->toBe(2)
        ->and($limiter->attempts(BucketKey::base('response-only', 1, 'example.test', 'ip', $ip)))->toBe(0);
});

it('clears inherited custom responses with explicit null values in overrides and base entries', function () {
    setRouteOverrideConfig(
        [
            'override-clear' => [
                'max_attempts' => 5,
                'response' => TracksCallsRateLimitResponse::class,
                'routes' => [
                    'clear' => [
                        ['max_attempts' => 1, 'response' => null],
                    ],
                ],
            ],
            'base-clear' => [
                'max_attempts' => 1,
                'response' => null,
            ],
        ],
        ['response' => TracksCallsRateLimitResponse::class],
    );

    Route::get('/clear', fn () => 'ok')->middleware('route-throttler:override-clear');
    Route::get('/base-clear', fn () => 'ok')->middleware('route-throttler:base-clear');

    $ip = '203.0.113.18';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get('http://example.test/clear')->assertOk();
    $this->get('http://example.test/clear')->assertStatus(429);

    $this->get('http://example.test/base-clear')->assertOk();
    $this->get('http://example.test/base-clear')->assertStatus(429);

    expect(TracksCallsRateLimitResponse::$calls)->toBe(0);
});

it('inherits each override entry independently and requires all override entries to pass', function () {
    $this->freezeTime();

    setRouteOverrideConfig([
        'multi-override' => [
            'max_attempts' => 5,
            'window_seconds' => 120,
            'routes' => [
                'multi-override' => [
                    ['max_attempts' => 2],
                    ['window_seconds' => 30],
                ],
            ],
        ],
    ]);

    Route::get('/multi-override', fn () => 'ok')->middleware('route-throttler:multi-override');

    $ip = '203.0.113.19';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    $url = 'http://example.test/multi-override';

    $this->get($url)->assertOk();
    $this->get($url)->assertOk();
    $this->get($url)->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);
    $firstKey = routeOverrideBucketKey('multi-override', '1.0', 'example.test', 'GET|multi-override', 'ip', $ip);
    $secondKey = routeOverrideBucketKey('multi-override', '1.1', 'example.test', 'GET|multi-override', 'ip', $ip);

    expect($limiter->attempts($firstKey))->toBe(2)
        ->and($limiter->availableIn($firstKey))->toBe(120)
        ->and($limiter->attempts($secondKey))->toBe(2)
        ->and($limiter->availableIn($secondKey))->toBe(30);
});

it('skips unlimited route override entries without creating buckets or counters', function () {
    setRouteOverrideConfig([
        'unlimited-override' => [
            'max_attempts' => 1,
            'routes' => [
                'unlimited-override' => [
                    ['max_attempts' => MaxAttempts::Unlimited],
                ],
            ],
        ],
    ]);

    Route::get('/unlimited-override', fn () => 'ok')
        ->middleware('route-throttler:unlimited-override');

    $ip = '203.0.113.20';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    foreach (range(1, 3) as $_) {
        $this->get('http://example.test/unlimited-override')->assertOk();
    }

    $limiter = app(RateLimiterInstance::class);
    $overrideKey = routeOverrideBucketKey(
        'unlimited-override',
        '1.0',
        'example.test',
        'GET|unlimited-override',
        'ip',
        $ip,
    );

    expect($limiter->attempts($overrideKey))->toBe(0)
        ->and($limiter->attempts(BucketKey::base('unlimited-override', 1, 'example.test', 'ip', $ip)))->toBe(0);
});

it('keeps base-plus-sub-index bucket indices stable across base entries and override lists', function () {
    setRouteOverrideConfig([
        'stable-index' => [
            [
                'max_attempts' => 5,
                'routes' => [
                    'first' => [
                        ['max_attempts' => 1],
                        ['max_attempts' => 5],
                    ],
                    'second' => [
                        ['max_attempts' => 1],
                    ],
                ],
            ],
            [
                'max_attempts' => 5,
                'routes' => [
                    'first' => [
                        ['max_attempts' => 1],
                    ],
                ],
            ],
        ],
    ]);

    Route::get('/first', fn () => 'ok')->middleware('route-throttler:stable-index');
    Route::get('/second', fn () => 'ok')->middleware('route-throttler:stable-index');

    $ip = '203.0.113.21';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get('http://example.test/first')->assertOk();
    $this->get('http://example.test/second')->assertOk();

    $limiter = app(RateLimiterInstance::class);

    expect($limiter->attempts(routeOverrideBucketKey(
        'stable-index',
        '1.0',
        'example.test',
        'GET|first',
        'ip',
        $ip,
    )))->toBe(1)
        ->and($limiter->attempts(routeOverrideBucketKey(
            'stable-index',
            '1.1',
            'example.test',
            'GET|first',
            'ip',
            $ip,
        )))->toBe(1)
        ->and($limiter->attempts(routeOverrideBucketKey(
            'stable-index',
            '2.0',
            'example.test',
            'GET|first',
            'ip',
            $ip,
        )))->toBe(1)
        ->and($limiter->attempts(routeOverrideBucketKey(
            'stable-index',
            '1.0',
            'example.test',
            'GET|second',
            'ip',
            $ip,
        )))->toBe(1)
        ->and($limiter->attempts(BucketKey::base('stable-index', 2, 'example.test', 'ip', $ip)))->toBe(1);
});

it('uses a matching route-key map from a RoutesResolver and memoizes the resolver result per request', function () {
    $this->freezeTime();

    ConfigurableRoutesResolver::$entries = [
        'resolver-route' => [
            ['max_attempts' => 1],
        ],
        'other-route' => [
            ['max_attempts' => 10],
        ],
    ];

    setRouteOverrideConfig([
        'resolver-route' => [
            'max_attempts' => 5,
            'window_seconds' => 120,
            'routes' => ConfigurableRoutesResolver::class,
        ],
    ]);

    Route::get('/resolver-route', fn () => 'ok')
        ->middleware('route-throttler:resolver-route');

    $ip = '203.0.113.22';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    $url = 'http://example.test/resolver-route';

    $this->get($url)->assertOk();
    $this->get($url)->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);
    $overrideKey = routeOverrideBucketKey(
        'resolver-route',
        '1.0',
        'example.test',
        'GET|resolver-route',
        'ip',
        $ip,
    );

    expect(ConfigurableRoutesResolver::$constructed)->toBe(2)
        ->and(ConfigurableRoutesResolver::$calls)->toBe(2)
        ->and($limiter->attempts($overrideKey))->toBe(1)
        ->and($limiter->availableIn($overrideKey))->toBe(120)
        ->and($limiter->attempts(BucketKey::base('resolver-route', 1, 'example.test', 'ip', $ip)))->toBe(0);
});

it('accepts a single override entry per key and domain-qualified precedence from a RoutesResolver', function () {
    $this->freezeTime();

    ConfigurableRoutesResolver::$entries = [
        'example.test:resolver-map' => ['max_attempts' => 1],
        'resolver-map' => ['max_attempts' => 2],
    ];

    setRouteOverrideConfig([
        'resolver-map' => [
            'max_attempts' => 10,
            'routes' => ConfigurableRoutesResolver::class,
        ],
    ]);

    Route::get('/resolver-map', fn () => 'ok')
        ->middleware('route-throttler:resolver-map');

    $ip = '203.0.113.39';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get('http://example.test/resolver-map')
        ->assertOk()
        ->assertHeader('X-RateLimit-Limit', '1');
    $this->get('http://example.test/resolver-map')->assertStatus(429);

    $this->get('http://other.test/resolver-map')
        ->assertOk()
        ->assertHeader('X-RateLimit-Limit', '2');
    $this->get('http://other.test/resolver-map')
        ->assertOk()
        ->assertHeader('X-RateLimit-Remaining', '0');
    $this->get('http://other.test/resolver-map')->assertStatus(429);
});

it('matches HEAD_method and METHOD_uri precedence from a RoutesResolver', function () {
    $this->freezeTime();

    ConfigurableRoutesResolver::$entries = [
        'HEAD_resolver-head' => ['max_attempts' => 1],
        'GET_resolver-head' => ['max_attempts' => 5],
        'GET_resolver-method' => ['max_attempts' => 1],
        'resolver-method' => ['max_attempts' => 5],
    ];

    setRouteOverrideConfig([
        'resolver-head' => [
            'max_attempts' => 10,
            'routes' => ConfigurableRoutesResolver::class,
        ],
        'resolver-method' => [
            'max_attempts' => 10,
            'routes' => ConfigurableRoutesResolver::class,
        ],
    ]);

    Route::get('/resolver-head', fn () => 'ok')->middleware('route-throttler:resolver-head');
    Route::get('/resolver-method', fn () => 'ok')->middleware('route-throttler:resolver-method');

    $ip = '203.0.113.40';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $headUrl = 'http://example.test/resolver-head';
    $this->head($headUrl)->assertOk();
    $this->head($headUrl)->assertStatus(429);

    $methodUrl = 'http://example.test/resolver-method';
    $this->get($methodUrl)->assertOk();
    $this->get($methodUrl)->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);

    expect($limiter->attempts(routeOverrideBucketKey(
        'resolver-head',
        '1.0',
        'example.test',
        'GET|resolver-head',
        'ip',
        $ip,
    )))->toBe(1)
        ->and($limiter->attempts(routeOverrideBucketKey(
            'resolver-method',
            '1.0',
            'example.test',
            'GET|resolver-method',
            'ip',
            $ip,
        )))->toBe(1);
});

it('falls back to the base entry when a RoutesResolver returns an empty map or no key matches', function (array $entries) {
    ConfigurableRoutesResolver::$entries = $entries;

    setRouteOverrideConfig([
        'resolver-empty' => [
            'max_attempts' => 1,
            'routes' => ConfigurableRoutesResolver::class,
        ],
    ]);

    Route::get('/resolver-empty', fn () => 'ok')
        ->middleware('route-throttler:resolver-empty');

    $ip = '203.0.113.23';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    $url = 'http://example.test/resolver-empty';

    $this->get($url)->assertOk();
    $this->get($url)->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);

    expect(ConfigurableRoutesResolver::$constructed)->toBe(2)
        ->and(ConfigurableRoutesResolver::$calls)->toBe(2)
        ->and($limiter->attempts(BucketKey::base('resolver-empty', 1, 'example.test', 'ip', $ip)))->toBe(1)
        ->and($limiter->attempts(routeOverrideBucketKey(
            'resolver-empty',
            '1.0',
            'example.test',
            'GET|resolver-empty',
            'ip',
            $ip,
        )))->toBe(0);
})->with([
    'empty map' => [[]],
    'no matching key' => [['other-route' => [['max_attempts' => 1]]]],
    'invalid entry under an unmatched key' => [['other-route' => [['unknown' => true]]]],
    'invalid unmatched route key' => [['bad key' => [['max_attempts' => 1]]]],
]);

it('memoizes one RoutesResolver across multiple base entries in a request', function () {
    ConfigurableRoutesResolver::$entries = [
        'resolver-shared' => [
            ['max_attempts' => 2],
        ],
    ];

    setRouteOverrideConfig([
        'resolver-shared' => [
            [
                'max_attempts' => 5,
                'routes' => ConfigurableRoutesResolver::class,
            ],
            [
                'max_attempts' => 6,
                'routes' => ConfigurableRoutesResolver::class,
            ],
        ],
    ]);

    Route::get('/resolver-shared', fn () => 'ok')
        ->middleware('route-throttler:resolver-shared');

    $ip = '203.0.113.24';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    $url = 'http://example.test/resolver-shared';

    $this->get($url)->assertOk();

    expect(ConfigurableRoutesResolver::$constructed)->toBe(1)
        ->and(ConfigurableRoutesResolver::$calls)->toBe(1);

    $this->get($url)->assertOk();
    $this->get($url)->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);

    expect(ConfigurableRoutesResolver::$constructed)->toBe(3)
        ->and(ConfigurableRoutesResolver::$calls)->toBe(3)
        ->and($limiter->attempts(routeOverrideBucketKey(
            'resolver-shared',
            '1.0',
            'example.test',
            'GET|resolver-shared',
            'ip',
            $ip,
        )))->toBe(2)
        ->and($limiter->attempts(routeOverrideBucketKey(
            'resolver-shared',
            '2.0',
            'example.test',
            'GET|resolver-shared',
            'ip',
            $ip,
        )))->toBe(2);
});

it('resolves a container-bound RoutesResolver binding with constructor dependencies', function () {
    $this->app->instance(ResolverDependency::class, new ResolverDependency(TracksCallsKeyResolver::class));
    $this->app->bind('custom.routes', InjectedRoutesResolver::class);

    setRouteOverrideConfig([
        'resolver-bound' => [
            'max_attempts' => 5,
            'routes' => 'custom.routes',
        ],
    ]);

    Route::get('/resolver-bound', fn () => 'ok')
        ->middleware('route-throttler:resolver-bound');

    $ip = '203.0.113.25';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get('http://example.test/resolver-bound')->assertOk();

    $limiter = app(RateLimiterInstance::class);
    $key = routeOverrideBucketKey(
        'resolver-bound',
        '1.0',
        'example.test',
        'GET|resolver-bound',
        'custom:'.TracksCallsKeyResolver::class,
        'custom-key',
    );

    expect(InjectedRoutesResolver::$constructed)->toBe(1)
        ->and(InjectedRoutesResolver::$calls)->toBe(1)
        ->and(TracksCallsKeyResolver::$constructed)->toBe(1)
        ->and(TracksCallsKeyResolver::$calls)->toBe(1)
        ->and($limiter->attempts($key))->toBe(1);
});

it('validates and reuses container-bound resolver values returned by RoutesResolver', function () {
    $this->app->bind('dynamic.key', TracksCallsKeyResolver::class);

    ConfigurableRoutesResolver::$entries = [
        'resolver-bound-values' => [
            ['key' => 'dynamic.key', 'max_attempts' => 1],
        ],
    ];

    setRouteOverrideConfig([
        'resolver-bound-values' => [
            'max_attempts' => 5,
            'routes' => ConfigurableRoutesResolver::class,
        ],
    ]);

    Route::get('/resolver-bound-values', fn () => 'ok')
        ->middleware('route-throttler:resolver-bound-values');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.33']);

    $this->get('http://example.test/resolver-bound-values')->assertOk();

    $limiter = app(RateLimiterInstance::class);
    $key = routeOverrideBucketKey(
        'resolver-bound-values',
        '1.0',
        'example.test',
        'GET|resolver-bound-values',
        'custom:dynamic.key',
        'custom-key',
    );

    expect(TracksCallsKeyResolver::$constructed)->toBe(1)
        ->and(TracksCallsKeyResolver::$calls)->toBe(1)
        ->and($limiter->attempts($key))->toBe(1);
});

it('rejects container-bound resolver values with the wrong contract returned by RoutesResolver', function () {
    $this->app->bind('dynamic.wrong-key', NotAKeyResolver::class);

    ConfigurableRoutesResolver::$entries = [
        'resolver-wrong-binding' => [
            ['key' => 'dynamic.wrong-key', 'max_attempts' => 1],
        ],
    ];

    setRouteOverrideConfig([
        'resolver-wrong-binding' => [
            'max_attempts' => 5,
            'routes' => ConfigurableRoutesResolver::class,
        ],
    ]);

    Route::get('/resolver-wrong-binding', fn () => 'ok')
        ->middleware('route-throttler:resolver-wrong-binding');

    $ip = '203.0.113.34';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('http://example.test/resolver-wrong-binding'))
        ->toThrow(UnexpectedValueException::class, ConfigurableRoutesResolver::class);

    $limiter = app(RateLimiterInstance::class);

    expect($limiter->attempts(BucketKey::base('resolver-wrong-binding', 1, 'example.test', 'ip', $ip)))->toBe(0)
        ->and($limiter->attempts(routeOverrideBucketKey(
            'resolver-wrong-binding',
            '1.0',
            'example.test',
            'GET|resolver-wrong-binding',
            'ip',
            $ip,
        )))->toBe(0);
});

it('rejects malformed RoutesResolver output shapes with UnexpectedValueException naming the resolver', function (array $entries) {
    ConfigurableRoutesResolver::$entries = $entries;

    setRouteOverrideConfig([
        'resolver-malformed' => [
            'max_attempts' => 5,
            'routes' => ConfigurableRoutesResolver::class,
        ],
    ]);

    $handlerCalls = 0;

    Route::get('/resolver-malformed', function () use (&$handlerCalls) {
        $handlerCalls++;

        return 'ok';
    })->middleware('route-throttler:resolver-malformed');

    $ip = '203.0.113.26';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('http://example.test/resolver-malformed'))
        ->toThrow(UnexpectedValueException::class, ConfigurableRoutesResolver::class);

    expect($handlerCalls)->toBe(0)
        ->and(app(RateLimiterInstance::class)->attempts(BucketKey::base(
            'resolver-malformed',
            1,
            'example.test',
            'ip',
            $ip,
        )))->toBe(0);
})->with([
    'flat list of entries' => [[['max_attempts' => 1]]],
    'duplicate normalized host key' => [['Example.test:user' => [['max_attempts' => 1]], 'example.test:user' => [['max_attempts' => 2]]]],
    'empty override list' => [['resolver-malformed' => []]],
    'scalar override value' => [['resolver-malformed' => 'bad']],
    'list with scalar entry' => [['resolver-malformed' => ['bad']]],
    'list with null entry' => [['resolver-malformed' => [null]]],
]);

it('rejects invalid RoutesResolver override entries before changing buckets', function (array $entries) {
    ConfigurableRoutesResolver::$entries = $entries;

    setRouteOverrideConfig([
        'resolver-invalid' => [
            'max_attempts' => 5,
            'routes' => ConfigurableRoutesResolver::class,
        ],
    ]);

    $handlerCalls = 0;

    Route::get('/resolver-invalid', function () use (&$handlerCalls) {
        $handlerCalls++;

        return 'ok';
    })->middleware('route-throttler:resolver-invalid');

    $ip = '203.0.113.27';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('http://example.test/resolver-invalid'))
        ->toThrow(UnexpectedValueException::class, ConfigurableRoutesResolver::class);

    $limiter = app(RateLimiterInstance::class);

    expect($handlerCalls)->toBe(0)
        ->and($limiter->attempts(BucketKey::base('resolver-invalid', 1, 'example.test', 'ip', $ip)))->toBe(0)
        ->and($limiter->attempts(routeOverrideBucketKey(
            'resolver-invalid',
            '1.0',
            'example.test',
            'GET|resolver-invalid',
            'ip',
            $ip,
        )))->toBe(0);
})->with([
    'unknown option' => [['resolver-invalid' => [['unknown' => true]]]],
    'routes key' => [['resolver-invalid' => [['routes' => null]]]],
    'invalid max attempts' => [['resolver-invalid' => [['max_attempts' => 0]]]],
    'invalid window seconds' => [['resolver-invalid' => [['window_seconds' => 0]]]],
    'empty key option' => [['resolver-invalid' => [['key' => '']]]],
    'unlimited key option' => [['resolver-invalid' => [['key' => 'unlimited']]]],
    'unknown key strategy' => [['resolver-invalid' => [['key' => 'missing-key']]]],
    'invalid response class' => [['resolver-invalid' => [['response' => 'Missing\\Response']]]],
    'wrong response contract' => [['resolver-invalid' => [['response' => NotAKeyResolver::class]]]],
    'second entry invalid' => [['resolver-invalid' => [['max_attempts' => 1], ['unknown' => true]]]],
]);

it('rejects a dynamic sanctum key from RoutesResolver when Sanctum is unavailable', function () {
    ConfigurableRoutesResolver::$entries = [
        'resolver-sanctum' => [
            ['key' => 'sanctum', 'max_attempts' => 1],
        ],
    ];

    setRouteOverrideConfig([
        'resolver-sanctum' => [
            'max_attempts' => 5,
            'routes' => ConfigurableRoutesResolver::class,
        ],
    ]);

    $this->app->instance(SanctumKey::class, new FakeSanctumKey(false));

    foreach ([
        ThrottleValueGate::class,
        ThrottlerDefinitionParser::class,
        ConfigurationValidator::class,
        DefinitionResolver::class,
        RouteOverrideResolver::class,
    ] as $abstract) {
        $this->app->forgetInstance($abstract);
    }

    Route::get('/resolver-sanctum', fn () => 'ok')
        ->middleware('route-throttler:resolver-sanctum');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.28']);
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('http://example.test/resolver-sanctum'))
        ->toThrow(UnexpectedValueException::class, ConfigurableRoutesResolver::class);
});

it('accepts a dynamic sanctum key from RoutesResolver when Sanctum is available', function () {
    ConfigurableRoutesResolver::$entries = [
        'resolver-sanctum' => [
            ['key' => 'sanctum', 'max_attempts' => 1],
        ],
    ];

    setRouteOverrideConfig([
        'resolver-sanctum' => [
            'max_attempts' => 5,
            'routes' => ConfigurableRoutesResolver::class,
        ],
    ]);

    Route::get('/resolver-sanctum', fn () => 'ok')
        ->middleware('route-throttler:resolver-sanctum');

    $ip = '203.0.113.29';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    $url = 'http://example.test/resolver-sanctum';

    $this->get($url)->assertOk();
    $this->get($url)->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);
    $key = routeOverrideBucketKey(
        'resolver-sanctum',
        '1.0',
        'example.test',
        'GET|resolver-sanctum',
        'sanctum',
        'ip:'.$ip,
    );

    expect($limiter->attempts($key))->toBe(1);
});

it('clears inherited custom responses from RoutesResolver override entries with explicit null', function () {
    ConfigurableRoutesResolver::$entries = [
        'resolver-clear' => [
            ['max_attempts' => 1, 'response' => null],
        ],
    ];

    setRouteOverrideConfig([
        'resolver-clear' => [
            'max_attempts' => 5,
            'response' => TracksCallsRateLimitResponse::class,
            'routes' => ConfigurableRoutesResolver::class,
        ],
    ]);

    Route::get('/resolver-clear', fn () => 'ok')
        ->middleware('route-throttler:resolver-clear');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.30']);
    $url = 'http://example.test/resolver-clear';

    $this->get($url)->assertOk();
    $this->get($url)->assertStatus(429);

    expect(TracksCallsRateLimitResponse::$calls)->toBe(0);
});

it('validates the matched dynamic override before checking or incrementing any base bucket', function () {
    ConfigurableRoutesResolver::$entries = [
        'prevalidate-dynamic' => [
            ['unknown' => true],
        ],
    ];

    setRouteOverrideConfig([
        'prevalidate-dynamic' => [
            [
                'max_attempts' => 1,
                'window_seconds' => 60,
            ],
            [
                'max_attempts' => 5,
                'routes' => ConfigurableRoutesResolver::class,
            ],
        ],
    ]);

    $handlerCalls = 0;

    Route::get('/prevalidate-dynamic', function () use (&$handlerCalls) {
        $handlerCalls++;

        return 'ok';
    })->middleware('route-throttler:prevalidate-dynamic');

    $ip = '203.0.113.38';
    $firstBaseKey = BucketKey::base('prevalidate-dynamic', 1, 'example.test', 'ip', $ip);
    $limiter = app(RateLimiterInstance::class);
    $limiter->hit($firstBaseKey, 60);

    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('http://example.test/prevalidate-dynamic'))
        ->toThrow(UnexpectedValueException::class, ConfigurableRoutesResolver::class);

    expect($handlerCalls)->toBe(0)
        ->and($limiter->attempts($firstBaseKey))->toBe(1)
        ->and($limiter->attempts(BucketKey::base('prevalidate-dynamic', 2, 'example.test', 'ip', $ip)))->toBe(0);
});

it('propagates RoutesResolver exceptions unchanged', function () {
    $failure = new RuntimeException('routes resolver failure');
    ThrowingRoutesResolver::$failure = $failure;

    setRouteOverrideConfig([
        'throwing-routes' => [
            'routes' => ThrowingRoutesResolver::class,
        ],
    ]);

    Route::get('/throwing-routes', fn () => 'ok')
        ->middleware('route-throttler:throwing-routes');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.31']);
    $this->withoutExceptionHandling();

    $caught = null;

    try {
        $this->get('http://example.test/throwing-routes');
    } catch (Throwable $exception) {
        $caught = $exception;
    } finally {
        ThrowingRoutesResolver::$failure = null;
    }

    expect($caught)->toBe($failure);
});

it('applies a single route override entry like a one-entry list', function () {
    config()->set('route-throttler.throttlers', [
        'shorthand' => [
            'max_attempts' => 5,
            'routes' => ['shorthand.show' => ['max_attempts' => 1]],
        ],
    ]);

    Route::get('/shorthand', fn () => 'ok')
        ->name('shorthand.show')
        ->middleware('route-throttler:shorthand');

    $this->get('/shorthand')->assertOk()->assertHeader('X-RateLimit-Limit', '1');
    $this->get('/shorthand')->assertStatus(429);
});
