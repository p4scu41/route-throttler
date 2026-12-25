<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiter as RateLimiterInstance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use P4scu41\RouteThrottler\Events\RequestThrottled;
use P4scu41\RouteThrottler\Http\Middleware\ThrottleRouteRequests;
use P4scu41\RouteThrottler\Support\BucketKey;
use P4scu41\RouteThrottler\Tests\Fixtures\ConfigurableRateLimitResponse;
use Symfony\Component\HttpFoundation\Response;

function setDuplicateThrottlerConfig(array $throttlers, array $defaults = []): void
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

beforeEach(function () {
    ConfigurableRateLimitResponse::$body = 'custom blocked';
    ConfigurableRateLimitResponse::$status = 429;
    ConfigurableRateLimitResponse::$headers = [];
    ConfigurableRateLimitResponse::$request = null;
    ConfigurableRateLimitResponse::$context = null;
    ConfigurableRateLimitResponse::$onResponse = null;
    ConfigurableRateLimitResponse::$calls = 0;
    ConfigurableRateLimitResponse::$constructed = 0;
});

it('processes a duplicated named throttler once per active entry', function () {
    setDuplicateThrottlerConfig([
        'duplicated' => [
            [
                'max_attempts' => 3,
                'window_seconds' => 60,
            ],
            [
                'max_attempts' => 3,
                'window_seconds' => 60,
            ],
        ],
    ]);

    Event::fake([RequestThrottled::class]);

    $ip = '203.0.113.190';
    $request = Request::create(
        'http://example.test/duplicated',
        'GET',
        server: ['REMOTE_ADDR' => $ip],
    );

    $middleware = app(ThrottleRouteRequests::class);
    $nextCalls = 0;
    $next = function (Request $request) use (&$nextCalls): Response {
        $nextCalls++;

        return new Response('ok', 200);
    };

    $response = $middleware->handle(
        $request,
        fn (Request $request): Response => $middleware->handle($request, $next, 'duplicated'),
        'duplicated',
    );

    $limiter = app(RateLimiterInstance::class);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getContent())->toBe('ok')
        ->and($response->headers->get('X-RateLimit-Limit'))->toBe('3')
        ->and($response->headers->get('X-RateLimit-Remaining'))->toBe('2')
        ->and($nextCalls)->toBe(1)
        ->and($limiter->attempts(BucketKey::base('duplicated', 1, 'example.test', 'ip', $ip)))->toBe(1)
        ->and($limiter->attempts(BucketKey::base('duplicated', 2, 'example.test', 'ip', $ip)))->toBe(1);

    Event::assertNotDispatched(RequestThrottled::class);
});

it('processes different named throttlers independently on the same request', function () {
    setDuplicateThrottlerConfig([
        'first-named' => [
            'max_attempts' => 2,
            'window_seconds' => 60,
        ],
        'second-named' => [
            'max_attempts' => 2,
            'window_seconds' => 60,
        ],
    ]);

    Route::get('/independent-throttlers', fn () => 'ok')
        ->middleware([
            'route-throttler:first-named',
            'route-throttler:second-named',
        ]);

    $ip = '203.0.113.191';
    $url = 'http://example.test/independent-throttlers';

    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get($url)
        ->assertOk()
        ->assertSee('ok')
        ->assertHeader('X-RateLimit-Limit', '2')
        ->assertHeader('X-RateLimit-Remaining', '1');

    $limiter = app(RateLimiterInstance::class);

    expect($limiter->attempts(BucketKey::base('first-named', 1, 'example.test', 'ip', $ip)))->toBe(1)
        ->and($limiter->attempts(BucketKey::base('second-named', 1, 'example.test', 'ip', $ip)))->toBe(1);

    $this->get($url)
        ->assertOk()
        ->assertHeader('X-RateLimit-Limit', '2')
        ->assertHeader('X-RateLimit-Remaining', '0');

    expect($limiter->attempts(BucketKey::base('first-named', 1, 'example.test', 'ip', $ip)))->toBe(2)
        ->and($limiter->attempts(BucketKey::base('second-named', 1, 'example.test', 'ip', $ip)))->toBe(2);
});

it('dispatches at most one event when a duplicated named throttler is rejected', function () {
    setDuplicateThrottlerConfig([
        'duplicate-reject' => [
            'max_attempts' => 1,
            'window_seconds' => 60,
            'response' => ConfigurableRateLimitResponse::class,
        ],
    ]);

    Event::fake([RequestThrottled::class]);

    $ip = '203.0.113.192';
    $key = BucketKey::base('duplicate-reject', 1, 'example.test', 'ip', $ip);
    $limiter = app(RateLimiterInstance::class);
    $limiter->hit($key, 60);

    $request = Request::create(
        'http://example.test/duplicate-reject',
        'GET',
        server: ['REMOTE_ADDR' => $ip],
    );

    $middleware = app(ThrottleRouteRequests::class);
    $nextCalls = 0;
    $next = function (Request $request) use (&$nextCalls): Response {
        $nextCalls++;

        return new Response('next ok', 200);
    };

    $blocked = $middleware->handle($request, $next, 'duplicate-reject');
    $passed = $middleware->handle($request, $next, 'duplicate-reject');

    expect($blocked->getStatusCode())->toBe(429)
        ->and($blocked->getContent())->toBe('custom blocked')
        ->and($passed->getStatusCode())->toBe(200)
        ->and($passed->getContent())->toBe('next ok')
        ->and($nextCalls)->toBe(1)
        ->and(ConfigurableRateLimitResponse::$calls)->toBe(1)
        ->and($limiter->attempts($key))->toBe(1);

    Event::assertDispatchedTimes(RequestThrottled::class, 1);
});
