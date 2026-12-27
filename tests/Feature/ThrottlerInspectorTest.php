<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiter as RateLimiterInstance;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use P4scu41\RouteThrottler\Support\BucketKey;
use P4scu41\RouteThrottler\Support\ThrottlerInspector;
use P4scu41\RouteThrottler\Tests\Fixtures\ConfigurableRoutesResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\TracksCallsMaxAttemptsResolver;

beforeEach(function () {
    ConfigurableRoutesResolver::$entries = [];
    ConfigurableRoutesResolver::$calls = 0;
    ConfigurableRoutesResolver::$constructed = 0;
    TracksCallsMaxAttemptsResolver::$calls = 0;
    TracksCallsMaxAttemptsResolver::$constructed = 0;
});

it('computes, inspects, and clears base throttler buckets with host normalization', function () {
    $this->freezeTime();

    config()->set('route-throttler.throttlers', [
        'login' => [
            'max_attempts' => 2,
            'window_seconds' => 60,
        ],
    ]);

    Route::post('/inspect-login', fn () => 'ok')
        ->middleware('route-throttler:login');

    $ip = '203.0.113.50';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->post('http://example.test/inspect-login')->assertOk();
    $this->post('http://example.test/inspect-login')->assertOk();
    $this->post('http://example.test/inspect-login')->assertStatus(429);

    /** @var ThrottlerInspector $inspector */
    $inspector = app(ThrottlerInspector::class);

    $expectedKey = BucketKey::base('login', 1, 'example.test', 'ip', $ip);

    expect($inspector->key('login', 1, 'EXAMPLE.TEST.', 'ip', $ip))->toBe($expectedKey);

    $state = $inspector->inspect('login', 1, 'EXAMPLE.TEST.', 'ip', $ip);

    expect($state)->toBe([
        'key' => $expectedKey,
        'attempts' => 2,
        'remaining' => 0,
        'available_in' => 60,
    ]);

    $clearedKey = $inspector->clear('login', 1, 'EXAMPLE.TEST.', 'ip', $ip);

    expect($clearedKey)->toBe($expectedKey)
        ->and($inspector->inspect('login', 1, 'example.test', 'ip', $ip))->toBe([
            'key' => $expectedKey,
            'attempts' => 0,
            'remaining' => 2,
            'available_in' => 0,
        ]);

    $this->post('http://example.test/inspect-login')->assertOk();
});

it('computes, inspects, and clears route-override buckets without touching the base bucket', function () {
    $this->freezeTime();

    config()->set('route-throttler.throttlers', [
        'admin' => [
            'max_attempts' => 5,
            'window_seconds' => 60,
            'routes' => [
                'admin.export' => [
                    ['max_attempts' => 1, 'window_seconds' => 120],
                ],
            ],
        ],
    ]);

    Route::post('/admin/export', fn () => 'ok')
        ->name('admin.export')
        ->middleware('route-throttler:admin');

    $ip = '203.0.113.51';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->post('http://example.test/admin/export')->assertOk();
    $this->post('http://example.test/admin/export')->assertStatus(429);

    /** @var ThrottlerInspector $inspector */
    $inspector = app(ThrottlerInspector::class);
    $limiter = app(RateLimiterInstance::class);

    $overrideKey = BucketKey::routeOverride('admin', '1.0', 'example.test', 'admin.export', 'ip', $ip);
    $baseKey = BucketKey::base('admin', 1, 'example.test', 'ip', $ip);

    expect($inspector->key('admin', '1.0', 'example.test', 'ip', $ip, 'admin.export'))->toBe($overrideKey)
        ->and($inspector->inspect('admin', '1.0', 'example.test', 'ip', $ip, 'admin.export'))->toBe([
            'key' => $overrideKey,
            'attempts' => 1,
            'remaining' => 0,
            'available_in' => 120,
        ])
        ->and($limiter->attempts($baseKey))->toBe(0);

    $inspector->clear('admin', '1.0', 'example.test', 'ip', $ip, 'admin.export');

    $this->post('http://example.test/admin/export')->assertOk();
});

it('calculates remaining from configured defaults and entries and reports unlimited entries as null', function () {
    $this->freezeTime();

    config()->set('route-throttler', [
        'defaults' => [
            'key' => 'ip',
            'max_attempts' => 5,
            'window_seconds' => 60,
            'response' => null,
        ],
        'throttlers' => [
            'inherited' => [],
            'numeric-string' => ['max_attempts' => '3'],
            'unlimited' => ['max_attempts' => 'unlimited'],
        ],
    ]);

    /** @var ThrottlerInspector $inspector */
    $inspector = app(ThrottlerInspector::class);
    $limiter = app(RateLimiterInstance::class);

    $inheritedKey = BucketKey::base('inherited', 1, 'example.test', 'ip', '203.0.113.60');
    $limiter->hit($inheritedKey, 60);
    $limiter->hit($inheritedKey, 60);

    $numericKey = BucketKey::base('numeric-string', 1, 'example.test', 'ip', '203.0.113.60');
    $limiter->hit($numericKey, 60);

    expect($inspector->inspect('inherited', 1, 'example.test', 'ip', '203.0.113.60'))->toBe([
        'key' => $inheritedKey,
        'attempts' => 2,
        'remaining' => 3,
        'available_in' => 60,
    ])->and($inspector->inspect('numeric-string', 1, 'example.test', 'ip', '203.0.113.60'))->toBe([
        'key' => $numericKey,
        'attempts' => 1,
        'remaining' => 2,
        'available_in' => 60,
    ])->and($inspector->inspect('unlimited', 1, 'example.test', 'ip', '203.0.113.60')['remaining'])->toBeNull();
});

it('matches static override max attempts by host and route identity precedence', function () {
    config()->set('route-throttler.throttlers', [
        'api' => [
            'max_attempts' => 10,
            'routes' => [
                'example.test:GET_users' => [['max_attempts' => 2]],
                'GET_users' => [['max_attempts' => 8]],
                'users' => [['max_attempts' => 9]],
            ],
        ],
    ]);

    /** @var ThrottlerInspector $inspector */
    $inspector = app(ThrottlerInspector::class);

    expect($inspector->inspect('api', '1.0', 'EXAMPLE.TEST.', 'ip', '203.0.113.62', 'GET|users')['remaining'])->toBe(2)
        ->and($inspector->inspect('api', '1.0', 'other.test', 'ip', '203.0.113.62', 'GET|users')['remaining'])->toBe(8)
        ->and($inspector->inspect('api', '1.0', 'other.test', 'ip', '203.0.113.62', 'HEAD|users')['remaining'])->toBe(8);
});

it('reports null remaining when a route name alone cannot determine the override', function () {
    config()->set('route-throttler.throttlers', [
        'api' => [
            'max_attempts' => 10,
            'routes' => [
                'example.test:users' => [['max_attempts' => 2]],
                'users.index' => [['max_attempts' => 8]],
            ],
        ],
    ]);

    $inspector = app(ThrottlerInspector::class);

    expect($inspector->inspect('api', '1.0', 'example.test', 'ip', '203.0.113.65', 'users.index')['remaining'])->toBeNull()
        ->and($inspector->inspect('api', '1.0', 'other.test', 'ip', '203.0.113.65', 'users.index')['remaining'])->toBe(8);
});

it('resolves request-dependent max attempts and route resolvers when a request is supplied', function () {
    ConfigurableRoutesResolver::$entries = [
        'exports/report' => [['max_attempts' => 2]],
    ];

    config()->set('route-throttler', [
        'defaults' => [
            'key' => 'ip',
            'max_attempts' => 60,
            'window_seconds' => 60,
            'response' => null,
        ],
        'throttlers' => [
            'dynamic-max' => ['max_attempts' => TracksCallsMaxAttemptsResolver::class],
            'dynamic-routes' => [
                'max_attempts' => 5,
                'routes' => ConfigurableRoutesResolver::class,
            ],
        ],
    ]);

    /** @var ThrottlerInspector $inspector */
    $inspector = app(ThrottlerInspector::class);
    $request = Request::create('http://example.test/exports/report', 'GET');
    $route = new RoutingRoute(['GET'], 'exports/report', static fn () => null);
    $request->setRouteResolver(static fn () => $route);

    expect($inspector->inspect('dynamic-max', 1, 'example.test', 'ip', '203.0.113.63')['remaining'])->toBeNull()
        ->and($inspector->inspect('dynamic-routes', '1.0', 'example.test', 'ip', '203.0.113.63', 'GET|exports/report')['remaining'])->toBeNull()
        ->and(TracksCallsMaxAttemptsResolver::$calls)->toBe(0)
        ->and($inspector->inspect('dynamic-max', 1, 'example.test', 'ip', '203.0.113.63', request: $request)['remaining'])->toBe(10)
        ->and($inspector->inspect('dynamic-routes', '1.0', 'example.test', 'ip', '203.0.113.63', 'GET|exports/report', $request)['remaining'])->toBe(2)
        ->and(TracksCallsMaxAttemptsResolver::$calls)->toBe(1);
});

it('reports null remaining for unknown throttlers and unmatched bucket indexes without failing', function () {
    config()->set('route-throttler.throttlers', [
        'login' => [
            'max_attempts' => 2,
            'window_seconds' => 60,
        ],
    ]);

    /** @var ThrottlerInspector $inspector */
    $inspector = app(ThrottlerInspector::class);

    expect($inspector->inspect('missing', 1, 'example.test', 'ip', '203.0.113.64')['remaining'])->toBeNull()
        ->and($inspector->inspect('login', 2, 'example.test', 'ip', '203.0.113.64')['remaining'])->toBeNull()
        ->and($inspector->inspect('login', '1.0', 'example.test', 'ip', '203.0.113.64', 'login.store')['remaining'])->toBeNull();
});
