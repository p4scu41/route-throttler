<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiter as RateLimiterInstance;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use P4scu41\RouteThrottler\Support\BucketKey;
use P4scu41\RouteThrottler\Tests\Fixtures\ThrowingCacheStore;
use P4scu41\RouteThrottler\Tests\Fixtures\TracksCallsRateLimitResponse;
use P4scu41\RouteThrottler\Tests\Fixtures\TracksCallsRoutesResolver;

function setRouteThrottlerRuntimeConfig(array $throttlers, array $defaults = []): void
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

function routeThrottlerIpBucketKey(string $throttler, int $index, string $host, string $ip): string
{
    return BucketKey::base($throttler, $index, $host, 'ip', $ip);
}

it('allows exactly max_attempts requests, rejects the next, and does not consume attempts on rejection', function () {
    setRouteThrottlerRuntimeConfig([
        'limited' => [
            'max_attempts' => 2,
            'window_seconds' => 60,
        ],
    ]);

    $handlerCalls = 0;

    Route::get('/limited', function () use (&$handlerCalls) {
        $handlerCalls++;

        return response('ok', 201, ['X-Downstream' => 'yes']);
    })->middleware('route-throttler:limited');

    $ip = '203.0.113.10';
    $url = 'http://example.test/limited';

    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $first = $this->get($url);
    $first->assertStatus(201)
        ->assertSee('ok')
        ->assertHeader('X-Downstream', 'yes');

    expect($first->headers->has('X-RateLimit-Limit'))->toBeFalse()
        ->and($first->headers->has('X-RateLimit-Remaining'))->toBeFalse();

    $this->get($url)->assertStatus(201);

    $key = routeThrottlerIpBucketKey('limited', 1, 'example.test', $ip);
    $timerBeforeRejection = app('cache')->store()->get($key.':timer');

    $this->get($url)->assertStatus(429);

    expect($handlerCalls)->toBe(2)
        ->and(app(RateLimiterInstance::class)->attempts($key))->toBe(2)
        ->and(app('cache')->store()->get($key.':timer'))->toBe($timerBeforeRejection);
});

it('checks every active entry before incrementing any counter and uses independent buckets', function () {
    setRouteThrottlerRuntimeConfig([
        'multi' => [
            [
                'max_attempts' => 2,
                'window_seconds' => 60,
            ],
            [
                'max_attempts' => 1,
                'window_seconds' => 60,
            ],
        ],
    ]);

    Route::get('/multi-check', fn () => 'ok')->middleware('route-throttler:multi');

    $ip = '203.0.113.20';
    $url = 'http://example.test/multi-check';

    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get($url)->assertOk();
    $this->get($url)->assertStatus(429);

    $firstKey = routeThrottlerIpBucketKey('multi', 1, 'example.test', $ip);
    $secondKey = routeThrottlerIpBucketKey('multi', 2, 'example.test', $ip);
    $limiter = app(RateLimiterInstance::class);

    expect($firstKey)->not->toBe($secondKey)
        ->and($limiter->attempts($firstKey))->toBe(1)
        ->and($limiter->attempts($secondKey))->toBe(1);
});

it('isolates different IP addresses', function () {
    setRouteThrottlerRuntimeConfig([
        'ip-limited' => [
            'key' => 'ip',
            'max_attempts' => 1,
        ],
    ]);

    Route::get('/ip-limited', fn () => 'ok')->middleware('route-throttler:ip-limited');

    $url = 'http://example.test/ip-limited';

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.31'])->get($url)->assertOk();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.31'])->get($url)->assertStatus(429);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.32'])->get($url)->assertOk();
});

it('treats authenticated and guest requests from the same IP as the same identity', function () {
    setRouteThrottlerRuntimeConfig([
        'ip-shared' => [
            'key' => 'ip',
            'max_attempts' => 2,
        ],
    ]);

    Route::get('/ip-shared', function (Request $request) {
        return (string) ($request->user()?->getAuthIdentifier() ?? 'guest');
    })->middleware('route-throttler:ip-shared');

    $url = 'http://example.test/ip-shared';
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.40']);

    $this->get($url)->assertOk()->assertSee('guest');

    $user = new User;
    $user->forceFill(['id' => 42]);

    $this->actingAs($user);

    $this->get($url)->assertOk()->assertSee('42');
    $this->get($url)->assertStatus(429);
});

it('uses independent buckets for different named throttlers on the same route', function () {
    setRouteThrottlerRuntimeConfig([
        'alpha' => ['max_attempts' => 1],
        'beta' => ['max_attempts' => 3],
    ]);

    Route::get('/alpha-only', fn () => 'alpha')->middleware('route-throttler:alpha');
    Route::get('/beta-only', fn () => 'beta')->middleware('route-throttler:beta');
    Route::get('/both', fn () => 'both')->middleware([
        'route-throttler:alpha',
        'route-throttler:beta',
    ]);

    $ip = '203.0.113.50';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get('http://example.test/both')->assertOk();
    $this->get('http://example.test/both')->assertStatus(429);
    $this->get('http://example.test/beta-only')->assertOk();

    $limiter = app(RateLimiterInstance::class);
    $alphaKey = routeThrottlerIpBucketKey('alpha', 1, 'example.test', $ip);
    $betaKey = routeThrottlerIpBucketKey('beta', 1, 'example.test', $ip);

    expect($alphaKey)->not->toBe($betaKey)
        ->and($limiter->attempts($alphaKey))->toBe(1)
        ->and($limiter->attempts($betaKey))->toBe(2);
});

it('inherits defaults for a single-entry throttler', function () {
    setRouteThrottlerRuntimeConfig(
        ['single' => []],
        ['max_attempts' => 2],
    );

    Route::get('/single', fn () => 'ok')->middleware('route-throttler:single');

    $ip = '203.0.113.55';
    $url = 'http://example.test/single';

    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get($url)->assertOk();
    $this->get($url)->assertOk();
    $this->get($url)->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);
    $key = routeThrottlerIpBucketKey('single', 1, 'example.test', $ip);

    expect($limiter->attempts($key))->toBe(2);
});

it('inherits defaults for each entry in a throttler list', function () {
    setRouteThrottlerRuntimeConfig(
        [
            'listed' => [
                ['max_attempts' => 3],
                ['window_seconds' => 120],
            ],
        ],
        ['max_attempts' => 2],
    );

    Route::get('/listed', fn () => 'ok')->middleware('route-throttler:listed');

    $ip = '203.0.113.56';
    $url = 'http://example.test/listed';

    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get($url)->assertOk();
    $this->get($url)->assertOk();
    $this->get($url)->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);
    $firstKey = routeThrottlerIpBucketKey('listed', 1, 'example.test', $ip);
    $secondKey = routeThrottlerIpBucketKey('listed', 2, 'example.test', $ip);

    expect($limiter->attempts($firstKey))->toBe(2)
        ->and($limiter->attempts($secondKey))->toBe(2);
});

it('shares one base bucket across routes, route groups, and GET/POST on the same URI', function () {
    setRouteThrottlerRuntimeConfig([
        'shared' => ['max_attempts' => 4],
    ]);

    Route::get('/shared-one', fn () => 'one')->middleware('route-throttler:shared');

    Route::prefix('group')->group(function () {
        Route::get('/shared-two', fn () => 'two')->middleware('route-throttler:shared');
    });

    Route::match(['get', 'post'], '/shared-uri', fn (Request $request) => $request->method())
        ->middleware('route-throttler:shared');

    $ip = '203.0.113.60';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get('http://example.test/shared-one')->assertOk()->assertSee('one');
    $this->get('http://example.test/group/shared-two')->assertOk()->assertSee('two');
    $this->get('http://example.test/shared-uri')->assertOk()->assertSee('GET');
    $this->post('http://example.test/shared-uri')->assertOk()->assertSee('POST');
    $this->get('http://example.test/shared-one')->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);
    $key = routeThrottlerIpBucketKey('shared', 1, 'example.test', $ip);

    expect($limiter->attempts($key))->toBe(4);
});

it('rejects unsupported routes and response values at request time', function (array $entry) {
    setRouteThrottlerRuntimeConfig([
        'unsupported' => $entry,
    ]);

    Route::get('/unsupported', fn () => 'ok')->middleware('route-throttler:unsupported');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.65']);
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('http://example.test/unsupported'))
        ->toThrow(
            InvalidArgumentException::class,
            'Throttler [unsupported] entry 1 routes and response are not supported in this release unit.',
        );
})->with([
    'routes map' => [['routes' => ['users' => [['max_attempts' => 1]]]]],
    'routes resolver' => [['routes' => TracksCallsRoutesResolver::class]],
    'response class' => [['response' => TracksCallsRateLimitResponse::class]],
]);

it('accepts explicit null routes and response values on base entries', function () {
    setRouteThrottlerRuntimeConfig([
        'nullable' => [
            'max_attempts' => 1,
            'routes' => null,
            'response' => null,
        ],
    ]);

    Route::get('/nullable', fn () => 'ok')->middleware('route-throttler:nullable');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.66'])
        ->get('http://example.test/nullable')
        ->assertOk();
});

it('normalizes request hosts for base buckets and isolates different hosts', function () {
    setRouteThrottlerRuntimeConfig([
        'hosted' => ['max_attempts' => 1],
    ]);

    Route::get('/hosted', fn () => 'ok')->middleware('route-throttler:hosted');

    $ip = '203.0.113.70';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get('http://Example.COM.:8080/hosted')->assertOk();
    $this->get('http://example.com/hosted')->assertStatus(429);
    $this->get('http://other.example.com/hosted')->assertOk();

    $limiter = app(RateLimiterInstance::class);

    expect($limiter->attempts(routeThrottlerIpBucketKey('hosted', 1, 'example.com', $ip)))->toBe(1)
        ->and($limiter->attempts(routeThrottlerIpBucketKey('hosted', 1, 'other.example.com', $ip)))->toBe(1);
});

it('consumes attempts before running downstream middleware or the route handler', function () {
    setRouteThrottlerRuntimeConfig([
        'downstream-failure' => ['max_attempts' => 1],
    ]);

    Route::get('/downstream-failure', function () {
        throw new RuntimeException('downstream failure');
    })->middleware('route-throttler:downstream-failure');

    $url = 'http://example.test/downstream-failure';
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.80']);

    $this->get($url)->assertStatus(500);
    $this->get($url)->assertStatus(429);
});

it('uses the configured default cache store without requiring migrations', function () {
    setRouteThrottlerRuntimeConfig([
        'cache-store' => ['max_attempts' => 2],
    ]);

    config()->set('cache.stores.secondary', [
        'driver' => 'array',
        'serialize' => false,
    ]);
    config()->set('cache.default', 'secondary');

    app()->forgetInstance('cache.store');
    app()->forgetInstance(RateLimiterInstance::class);

    Route::get('/cache-store', fn () => 'ok')->middleware('route-throttler:cache-store');

    $ip = '203.0.113.90';
    $url = 'http://example.test/cache-store';

    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get($url)->assertOk();
    $this->get($url)->assertOk();
    $this->get($url)->assertStatus(429);

    $key = routeThrottlerIpBucketKey('cache-store', 1, 'example.test', $ip);
    $secondary = app('cache')->store('secondary');
    $array = app('cache')->store('array');

    expect($secondary->get($key))->toBe(2)
        ->and($secondary->has($key.':timer'))->toBeTrue()
        ->and($array->has($key.':timer'))->toBeFalse()
        ->and(is_dir(dirname(__DIR__, 2).'/database/migrations'))->toBeFalse();
});

function configureThrowingRouteThrottlerCacheStore(Throwable $failure, bool $failOnRead, bool $failOnWrite): void
{
    $store = new ThrowingCacheStore($failure, $failOnRead, $failOnWrite);

    config()->set('cache.stores.throwing', ['driver' => 'throwing']);
    config()->set('cache.default', 'throwing');

    app('cache')->extend(
        'throwing',
        fn ($app, array $config) => $app['cache']->repository($store, $config),
    );

    app()->forgetInstance('cache.store');
    app()->forgetInstance(RateLimiterInstance::class);
}

it('propagates cache read failures unchanged', function () {
    $failure = new RuntimeException('cache read failed');

    configureThrowingRouteThrottlerCacheStore($failure, failOnRead: true, failOnWrite: false);
    setRouteThrottlerRuntimeConfig([
        'cache-failure' => ['max_attempts' => 1],
    ]);

    Route::get('/cache-failure', fn () => 'ok')->middleware('route-throttler:cache-failure');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.100']);
    $this->withoutExceptionHandling();

    $caught = null;

    try {
        $this->get('http://example.test/cache-failure');
    } catch (Throwable $exception) {
        $caught = $exception;
    }

    expect($caught)->toBe($failure);
});

it('propagates cache write failures unchanged', function () {
    $failure = new RuntimeException('cache write failed');

    configureThrowingRouteThrottlerCacheStore($failure, failOnRead: false, failOnWrite: true);
    setRouteThrottlerRuntimeConfig([
        'cache-failure' => ['max_attempts' => 1],
    ]);

    Route::get('/cache-failure', fn () => 'ok')->middleware('route-throttler:cache-failure');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.101']);
    $this->withoutExceptionHandling();

    $caught = null;

    try {
        $this->get('http://example.test/cache-failure');
    } catch (Throwable $exception) {
        $caught = $exception;
    }

    expect($caught)->toBe($failure);
});
