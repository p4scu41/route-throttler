<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiter as RateLimiterInstance;
use Illuminate\Support\Facades\Route;
use P4scu41\RouteThrottler\Support\BucketKey;
use P4scu41\RouteThrottler\Tests\Fixtures\ConfigurableRateLimitResponse;
use P4scu41\RouteThrottler\Tests\Fixtures\ConfigurableRoutesResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\TracksCallsKeyResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\TracksCallsMaxAttemptsResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\TracksCallsWindowSecondsResolver;

function setCustomResolverConfig(array $throttlers, array $defaults = []): void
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
    ConfigurableRoutesResolver::$entries = [];
    ConfigurableRoutesResolver::$calls = 0;
    ConfigurableRoutesResolver::$constructed = 0;
    TracksCallsKeyResolver::$calls = 0;
    TracksCallsKeyResolver::$constructed = 0;
    TracksCallsMaxAttemptsResolver::$calls = 0;
    TracksCallsMaxAttemptsResolver::$constructed = 0;
    TracksCallsWindowSecondsResolver::$calls = 0;
    TracksCallsWindowSecondsResolver::$constructed = 0;
});

it('resolves key, max-attempts, window-seconds, and response contracts from container bindings', function () {
    $this->app->bind('custom.resolver.key', TracksCallsKeyResolver::class);
    $this->app->bind('custom.resolver.max', TracksCallsMaxAttemptsResolver::class);
    $this->app->bind('custom.resolver.window', TracksCallsWindowSecondsResolver::class);
    $this->app->bind('custom.resolver.response', ConfigurableRateLimitResponse::class);

    setCustomResolverConfig([
        'custom-contracts' => [
            'key' => 'custom.resolver.key',
            'max_attempts' => 'custom.resolver.max',
            'window_seconds' => 'custom.resolver.window',
            'response' => 'custom.resolver.response',
        ],
    ]);

    Route::get('/custom-contracts', fn () => 'ok')
        ->middleware('route-throttler:custom-contracts');

    $ip = '203.0.113.252';
    $url = 'http://example.test/custom-contracts';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    foreach (range(1, 10) as $_) {
        $this->get($url)->assertOk();
    }

    $this->get($url)
        ->assertStatus(429)
        ->assertSee('custom blocked');

    $key = BucketKey::base(
        'custom-contracts',
        1,
        'example.test',
        'custom:custom.resolver.key',
        'custom-key',
    );
    $limiter = app(RateLimiterInstance::class);

    expect($limiter->attempts($key))->toBe(10)
        ->and($limiter->availableIn($key))->toBe(60)
        ->and(TracksCallsKeyResolver::$calls)->toBe(11)
        ->and(TracksCallsMaxAttemptsResolver::$calls)->toBe(11)
        ->and(TracksCallsWindowSecondsResolver::$calls)->toBe(11)
        ->and(ConfigurableRateLimitResponse::$calls)->toBe(1);
});

it('resolves a RoutesResolver and custom response from container bindings', function () {
    $this->app->bind('custom.resolver.routes', ConfigurableRoutesResolver::class);
    $this->app->bind('custom.resolver.override-response', ConfigurableRateLimitResponse::class);

    ConfigurableRoutesResolver::$entries = [
        [
            'max_attempts' => 1,
            'response' => 'custom.resolver.override-response',
        ],
    ];

    setCustomResolverConfig([
        'custom-routes-contract' => [
            'max_attempts' => 5,
            'routes' => 'custom.resolver.routes',
        ],
    ]);

    Route::get('/custom-routes-contract', fn () => 'ok')
        ->middleware('route-throttler:custom-routes-contract');

    $ip = '203.0.253.1';
    $url = 'http://example.test/custom-routes-contract';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get($url)->assertOk();
    $this->get($url)
        ->assertStatus(429)
        ->assertSee('custom blocked');

    $key = BucketKey::routeOverride(
        throttler: 'custom-routes-contract',
        bucketIndex: '1.0',
        host: 'example.test',
        routeIdentity: 'GET|custom-routes-contract',
        keyStrategy: 'ip',
        identifier: $ip,
    );

    expect(ConfigurableRoutesResolver::$calls)->toBe(2)
        ->and(ConfigurableRoutesResolver::$constructed)->toBe(2)
        ->and(ConfigurableRateLimitResponse::$calls)->toBe(1)
        ->and(app(RateLimiterInstance::class)->attempts($key))->toBe(1);
});
