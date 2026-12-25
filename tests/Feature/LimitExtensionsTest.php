<?php

declare(strict_types=1);

use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Cache\RateLimiter as RateLimiterInstance;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Foundation\Http\Kernel as FoundationKernel;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use P4scu41\RouteThrottler\Http\Middleware\ThrottleRouteRequests;
use P4scu41\RouteThrottler\Support\BucketKey;
use P4scu41\RouteThrottler\Support\MaxAttempts;
use P4scu41\RouteThrottler\Tests\Fixtures\AuthorizationDependentKeyResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\DualMaxAttemptsWindowSecondsResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\EmptyKeyResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\InjectedKeyResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\InvalidMaxAttemptsResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\InvalidWindowSecondsResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\MutableWindowSecondsResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\NonUtf8KeyResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\ResolverDependency;
use P4scu41\RouteThrottler\Tests\Fixtures\ThrowingKeyResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\ThrowingMaxAttemptsResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\ThrowingWindowSecondsResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\TracksCallsKeyResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\TracksCallsMaxAttemptsResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\TracksCallsWindowSecondsResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\UnlimitedMaxAttemptsResolver;

function setLimitExtensionConfig(array $throttlers, array $defaults = []): void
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

function limitExtensionBucketKey(
    string $throttler,
    string $strategy,
    string $identifier,
    int $index = 1,
    string $host = 'example.test',
): string {
    return BucketKey::base($throttler, $index, $host, $strategy, $identifier);
}

beforeEach(function () {
    MutableWindowSecondsResolver::$seconds = 60;
    MutableWindowSecondsResolver::$calls = 0;
    TracksCallsKeyResolver::$calls = 0;
    TracksCallsKeyResolver::$constructed = 0;
    TracksCallsMaxAttemptsResolver::$calls = 0;
    TracksCallsMaxAttemptsResolver::$constructed = 0;
    TracksCallsWindowSecondsResolver::$calls = 0;
    TracksCallsWindowSecondsResolver::$constructed = 0;
    UnlimitedMaxAttemptsResolver::$calls = 0;
    DualMaxAttemptsWindowSecondsResolver::$calls = 0;
    DualMaxAttemptsWindowSecondsResolver::$constructed = 0;
});

it('skips unlimited entries entirely without creating buckets or calling value resolvers', function () {
    setLimitExtensionConfig([
        'unlimited-enum' => [
            'key' => 'ip',
            'max_attempts' => MaxAttempts::Unlimited,
            'window_seconds' => 60,
        ],
        'unlimited-string' => [
            'key' => 'ip',
            'max_attempts' => 'unlimited',
            'window_seconds' => 60,
        ],
        'unlimited-resolved' => [
            'key' => TracksCallsKeyResolver::class,
            'max_attempts' => UnlimitedMaxAttemptsResolver::class,
            'window_seconds' => TracksCallsWindowSecondsResolver::class,
        ],
    ]);

    Route::get('/unlimited-enum', fn () => 'ok')->middleware('route-throttler:unlimited-enum');
    Route::get('/unlimited-string', fn () => 'ok')->middleware('route-throttler:unlimited-string');
    Route::get('/unlimited-resolved', fn () => 'ok')->middleware('route-throttler:unlimited-resolved');

    $ip = '203.0.113.201';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    foreach (range(1, 3) as $_) {
        $this->get('http://example.test/unlimited-enum')->assertOk();
        $this->get('http://example.test/unlimited-string')->assertOk();
        $this->get('http://example.test/unlimited-resolved')->assertOk();
    }

    $limiter = app(RateLimiterInstance::class);

    expect($limiter->attempts(limitExtensionBucketKey('unlimited-enum', 'ip', $ip)))->toBe(0)
        ->and($limiter->attempts(limitExtensionBucketKey('unlimited-string', 'ip', $ip)))->toBe(0)
        ->and($limiter->attempts(limitExtensionBucketKey('unlimited-resolved', 'custom:'.TracksCallsKeyResolver::class, 'custom-key')))->toBe(0)
        ->and(UnlimitedMaxAttemptsResolver::$calls)->toBe(3)
        ->and(TracksCallsKeyResolver::$calls)->toBe(0)
        ->and(TracksCallsKeyResolver::$constructed)->toBe(0)
        ->and(TracksCallsWindowSecondsResolver::$calls)->toBe(0)
        ->and(TracksCallsWindowSecondsResolver::$constructed)->toBe(0);
});

it('enforces finite entries in a throttler that also contains unlimited entries', function () {
    setLimitExtensionConfig([
        'mixed-unlimited' => [
            [
                'max_attempts' => MaxAttempts::Unlimited,
            ],
            [
                'max_attempts' => 2,
                'window_seconds' => 60,
            ],
        ],
    ]);

    Route::get('/mixed-unlimited', fn () => 'ok')->middleware('route-throttler:mixed-unlimited');

    $ip = '203.0.113.202';
    $url = 'http://example.test/mixed-unlimited';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get($url)->assertOk();
    $this->get($url)->assertOk();
    $this->get($url)->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);

    expect($limiter->attempts(limitExtensionBucketKey('mixed-unlimited', 'ip', $ip, 1)))->toBe(0)
        ->and($limiter->attempts(limitExtensionBucketKey('mixed-unlimited', 'ip', $ip, 2)))->toBe(2);
});

it('accepts positive integer strings for max attempts and window seconds at runtime', function () {
    setLimitExtensionConfig([
        'numeric-strings' => [
            'max_attempts' => '2',
            'window_seconds' => '60',
        ],
    ]);

    Route::get('/numeric-strings', fn () => 'ok')->middleware('route-throttler:numeric-strings');

    $ip = '203.0.113.203';
    $url = 'http://example.test/numeric-strings';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get($url)->assertOk();
    $this->get($url)->assertOk();
    $this->get($url)->assertStatus(429);

    $this->travel(60)->seconds();

    $this->get($url)->assertOk();
});

it('uses a custom key resolver identity and memoizes the resolver per request', function () {
    setLimitExtensionConfig([
        'custom-key' => [
            [
                'key' => TracksCallsKeyResolver::class,
                'max_attempts' => 1,
            ],
            [
                'key' => TracksCallsKeyResolver::class,
                'max_attempts' => 10,
            ],
        ],
    ]);

    Route::get('/custom-key', fn () => 'ok')->middleware('route-throttler:custom-key');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.204']);
    $this->get('http://example.test/custom-key')->assertOk();

    $limiter = app(RateLimiterInstance::class);
    $strategy = 'custom:'.TracksCallsKeyResolver::class;

    expect(TracksCallsKeyResolver::$constructed)->toBe(1)
        ->and(TracksCallsKeyResolver::$calls)->toBe(1)
        ->and($limiter->attempts(limitExtensionBucketKey('custom-key', $strategy, 'custom-key', 1)))->toBe(1)
        ->and($limiter->attempts(limitExtensionBucketKey('custom-key', $strategy, 'custom-key', 2)))->toBe(1);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.205']);
    $this->get('http://example.test/custom-key')->assertStatus(429);
});

it('throttles requests using non-UTF-8 key resolver identities', function () {
    setLimitExtensionConfig([
        'non-utf8-key' => [
            'key' => NonUtf8KeyResolver::class,
            'max_attempts' => 1,
        ],
    ]);

    Route::get('/non-utf8-key', fn () => 'ok')->middleware('route-throttler:non-utf8-key');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.205']);

    $this->get('http://example.test/non-utf8-key')->assertOk();
    $this->get('http://example.test/non-utf8-key')->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);
    $key = limitExtensionBucketKey('non-utf8-key', 'custom:'.NonUtf8KeyResolver::class, "\xB1");

    expect($limiter->attempts($key))->toBe(1);
});

it('uses a custom max attempts resolver to control allowed requests', function () {
    setLimitExtensionConfig([
        'custom-max' => [
            'max_attempts' => TracksCallsMaxAttemptsResolver::class,
        ],
    ]);

    Route::get('/custom-max', fn () => 'ok')->middleware('route-throttler:custom-max');

    $ip = '203.0.113.206';
    $url = 'http://example.test/custom-max';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    foreach (range(1, 10) as $_) {
        $this->get($url)->assertOk();
    }

    $this->get($url)->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);

    expect(TracksCallsMaxAttemptsResolver::$calls)->toBe(11)
        ->and(TracksCallsMaxAttemptsResolver::$constructed)->toBe(11)
        ->and($limiter->attempts(limitExtensionBucketKey('custom-max', 'ip', $ip)))->toBe(10);
});

it('uses a custom window seconds resolver to control when the bucket resets', function () {
    MutableWindowSecondsResolver::$seconds = 30;

    setLimitExtensionConfig([
        'custom-window' => [
            'max_attempts' => 1,
            'window_seconds' => MutableWindowSecondsResolver::class,
        ],
    ]);

    Route::get('/custom-window', fn () => 'ok')->middleware('route-throttler:custom-window');

    $ip = '203.0.113.207';
    $url = 'http://example.test/custom-window';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get($url)->assertOk();
    $this->get($url)->assertStatus(429);

    $this->travel(29)->seconds();
    $this->get($url)->assertStatus(429);

    $this->travel(1)->seconds();
    $this->get($url)->assertOk();

    expect(MutableWindowSecondsResolver::$calls)->toBe(4);
});

it('resolves custom resolvers with constructor dependencies from the container', function () {
    $this->app->instance(ResolverDependency::class, new ResolverDependency('tenant-42'));

    setLimitExtensionConfig([
        'injected-key' => [
            'key' => InjectedKeyResolver::class,
            'max_attempts' => 1,
        ],
    ]);

    Route::get('/injected-key', fn () => 'ok')->middleware('route-throttler:injected-key');

    $ip = '203.0.113.208';
    $url = 'http://example.test/injected-key';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get($url)->assertOk();
    $this->get($url)->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);

    expect($limiter->attempts(limitExtensionBucketKey(
        'injected-key',
        'custom:'.InjectedKeyResolver::class,
        'tenant-42',
    )))->toBe(1);
});

it('resolves container binding aliases and memoizes resolver construction per request', function () {
    $this->app->bind('custom.limit.key', TracksCallsKeyResolver::class);
    $this->app->bind('custom.limit.max', TracksCallsMaxAttemptsResolver::class);
    $this->app->bind('custom.limit.window', TracksCallsWindowSecondsResolver::class);

    setLimitExtensionConfig([
        'container-bound' => [
            [
                'key' => 'custom.limit.key',
                'max_attempts' => 'custom.limit.max',
                'window_seconds' => 'custom.limit.window',
            ],
            [
                'key' => 'custom.limit.key',
                'max_attempts' => 'custom.limit.max',
                'window_seconds' => 'custom.limit.window',
            ],
        ],
    ]);

    Route::get('/container-bound', fn () => 'ok')->middleware('route-throttler:container-bound');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.209']);
    $this->get('http://example.test/container-bound')->assertOk();

    expect(TracksCallsKeyResolver::$constructed)->toBe(1)
        ->and(TracksCallsKeyResolver::$calls)->toBe(1)
        ->and(TracksCallsMaxAttemptsResolver::$constructed)->toBe(1)
        ->and(TracksCallsMaxAttemptsResolver::$calls)->toBe(1)
        ->and(TracksCallsWindowSecondsResolver::$constructed)->toBe(1)
        ->and(TracksCallsWindowSecondsResolver::$calls)->toBe(1);
});

it('memoizes a resolver class shared by max attempts and window seconds options', function () {
    $this->freezeTime();

    setLimitExtensionConfig([
        'dual-resolver' => [
            'max_attempts' => DualMaxAttemptsWindowSecondsResolver::class,
            'window_seconds' => DualMaxAttemptsWindowSecondsResolver::class,
        ],
    ]);

    Route::get('/dual-resolver', fn () => 'ok')->middleware('route-throttler:dual-resolver');

    $ip = '203.0.113.215';
    $url = 'http://example.test/dual-resolver';
    $key = limitExtensionBucketKey('dual-resolver', 'ip', $ip);
    $limiter = app(RateLimiterInstance::class);

    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    $this->get($url)->assertOk();

    expect(DualMaxAttemptsWindowSecondsResolver::$constructed)->toBe(1)
        ->and(DualMaxAttemptsWindowSecondsResolver::$calls)->toBe(1)
        ->and($limiter->attempts($key))->toBe(1)
        ->and($limiter->availableIn($key))->toBe(1);

    $this->get($url)->assertStatus(429);

    $this->travel(1)->seconds();
    $this->get($url)->assertOk();

    expect(DualMaxAttemptsWindowSecondsResolver::$calls)->toBe(3);
});

it('resolves custom resolvers inherited from defaults', function () {
    $this->freezeTime();

    setLimitExtensionConfig(
        ['defaults-resolvers' => []],
        [
            'key' => TracksCallsKeyResolver::class,
            'max_attempts' => TracksCallsMaxAttemptsResolver::class,
            'window_seconds' => TracksCallsWindowSecondsResolver::class,
        ],
    );

    Route::get('/defaults-resolvers', fn () => 'ok')->middleware('route-throttler:defaults-resolvers');

    $ip = '203.0.113.216';
    $key = limitExtensionBucketKey(
        'defaults-resolvers',
        'custom:'.TracksCallsKeyResolver::class,
        'custom-key',
    );
    $limiter = app(RateLimiterInstance::class);

    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    $this->get('http://example.test/defaults-resolvers')->assertOk();

    expect(TracksCallsKeyResolver::$constructed)->toBe(1)
        ->and(TracksCallsKeyResolver::$calls)->toBe(1)
        ->and(TracksCallsMaxAttemptsResolver::$constructed)->toBe(1)
        ->and(TracksCallsMaxAttemptsResolver::$calls)->toBe(1)
        ->and(TracksCallsWindowSecondsResolver::$constructed)->toBe(1)
        ->and(TracksCallsWindowSecondsResolver::$calls)->toBe(1)
        ->and($limiter->attempts($key))->toBe(1)
        ->and($limiter->availableIn($key))->toBe(60);
});

it('rejects invalid resolver return values with UnexpectedValueException naming the resolver', function (string $option, string $resolver) {
    setLimitExtensionConfig([
        'invalid-return' => [
            $option => $resolver,
        ],
    ]);

    Route::get('/invalid-return', fn () => 'ok')->middleware('route-throttler:invalid-return');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.210']);
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('http://example.test/invalid-return'))
        ->toThrow(UnexpectedValueException::class, $resolver);
})->with([
    'empty key' => ['key', EmptyKeyResolver::class],
    'max attempts below one' => ['max_attempts', InvalidMaxAttemptsResolver::class],
    'window seconds below one' => ['window_seconds', InvalidWindowSecondsResolver::class],
]);

it('validates every resolver before checking or incrementing any active entry', function () {
    setLimitExtensionConfig([
        'prevalidate-resolvers' => [
            [
                'max_attempts' => 1,
                'window_seconds' => 60,
            ],
            [
                'max_attempts' => 5,
                'key' => EmptyKeyResolver::class,
            ],
        ],
    ]);

    $handlerCalls = 0;

    Route::get('/prevalidate-resolvers', function () use (&$handlerCalls) {
        $handlerCalls++;

        return 'ok';
    })->middleware('route-throttler:prevalidate-resolvers');

    $ip = '203.0.113.217';
    $firstKey = limitExtensionBucketKey('prevalidate-resolvers', 'ip', $ip, 1);
    $limiter = app(RateLimiterInstance::class);
    $limiter->hit($firstKey, 60);

    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('http://example.test/prevalidate-resolvers'))
        ->toThrow(UnexpectedValueException::class, EmptyKeyResolver::class);

    expect($handlerCalls)->toBe(0)
        ->and($limiter->attempts($firstKey))->toBe(1)
        ->and($limiter->attempts(limitExtensionBucketKey('prevalidate-resolvers', 'ip', $ip, 2)))->toBe(0);
});

it('propagates custom resolver exceptions unchanged', function (string $option, string $resolverClass) {
    $failure = new RuntimeException("{$option} resolver failure");
    $resolverClass::$failure = $failure;

    setLimitExtensionConfig([
        'throwing-resolver' => [
            $option => $resolverClass,
        ],
    ]);

    Route::get('/throwing-resolver', fn () => 'ok')->middleware('route-throttler:throwing-resolver');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.211']);
    $this->withoutExceptionHandling();

    $caught = null;

    try {
        $this->get('http://example.test/throwing-resolver');
    } catch (Throwable $exception) {
        $caught = $exception;
    } finally {
        $resolverClass::$failure = null;
    }

    expect($caught)->toBe($failure);
})->with([
    'key resolver' => ['key', ThrowingKeyResolver::class],
    'max attempts resolver' => ['max_attempts', ThrowingMaxAttemptsResolver::class],
    'window seconds resolver' => ['window_seconds', ThrowingWindowSecondsResolver::class],
]);

it('supports authorization-dependent resolvers when placed after Authorize', function () {
    setLimitExtensionConfig([
        'authz-dependent' => [
            'key' => AuthorizationDependentKeyResolver::class,
            'max_attempts' => 1,
        ],
    ]);

    /** @var FoundationKernel $kernel */
    $kernel = app(HttpKernelContract::class);
    $priority = $kernel->getMiddlewarePriority();
    $priority = array_values(array_filter(
        $priority,
        static fn (string $middleware): bool => $middleware !== ThrottleRouteRequests::class,
    ));
    $authorizeIndex = array_search(Authorize::class, $priority, true);

    expect($authorizeIndex)->toBeInt();

    array_splice($priority, $authorizeIndex + 1, 0, [ThrottleRouteRequests::class]);
    $kernel->setMiddlewarePriority($priority);

    Gate::define('check-throttler-gate', function (mixed $user = null): bool {
        request()->attributes->set('route_throttler_gate_checked', true);

        return true;
    });

    Route::get('/authz-dependent', fn () => 'ok')
        ->middleware(['route-throttler:authz-dependent', 'can:check-throttler-gate']);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.212'])
        ->get('http://example.test/authz-dependent')
        ->assertOk();

    $limiter = app(RateLimiterInstance::class);
    $strategy = 'custom:'.AuthorizationDependentKeyResolver::class;

    expect($limiter->attempts(limitExtensionBucketKey('authz-dependent', $strategy, 'authorized')))->toBe(1)
        ->and($limiter->attempts(limitExtensionBucketKey('authz-dependent', $strategy, 'not-authorization-checked')))->toBe(0);
});

it('does not rewrite an existing bucket TTL when a window resolver value changes', function () {
    MutableWindowSecondsResolver::$seconds = 30;

    setLimitExtensionConfig([
        'dynamic-window' => [
            'max_attempts' => 2,
            'window_seconds' => MutableWindowSecondsResolver::class,
        ],
    ]);

    Route::get('/dynamic-window', fn () => 'ok')->middleware('route-throttler:dynamic-window');

    $ip = '203.0.113.213';
    $url = 'http://example.test/dynamic-window';
    $key = limitExtensionBucketKey('dynamic-window', 'ip', $ip);
    $limiter = app(RateLimiterInstance::class);

    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get($url)->assertOk();

    expect($limiter->availableIn($key))->toBe(30);

    $this->travel(10)->seconds();
    MutableWindowSecondsResolver::$seconds = 120;

    $this->get($url)->assertOk();

    expect($limiter->availableIn($key))->toBe(20)
        ->and($limiter->attempts($key))->toBe(2);

    $this->travel(20)->seconds();

    expect($limiter->availableIn($key))->toBe(0);

    $this->get($url)->assertOk();

    expect($limiter->attempts($key))->toBe(1)
        ->and($limiter->availableIn($key))->toBe(120);
});

it('resets a bucket after the configured window elapses', function () {
    setLimitExtensionConfig([
        'window-reset' => [
            'max_attempts' => 1,
            'window_seconds' => 60,
        ],
    ]);

    Route::get('/window-reset', fn () => 'ok')->middleware('route-throttler:window-reset');

    $ip = '203.0.113.214';
    $url = 'http://example.test/window-reset';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get($url)->assertOk();
    $this->get($url)->assertStatus(429);

    $this->travel(59)->seconds();
    $this->get($url)->assertStatus(429);

    $this->travel(1)->seconds();
    $this->get($url)->assertOk();
});
