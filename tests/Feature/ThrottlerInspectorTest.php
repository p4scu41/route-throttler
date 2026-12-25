<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiter as RateLimiterInstance;
use Illuminate\Support\Facades\Route;
use P4scu41\RouteThrottler\Support\BucketKey;
use P4scu41\RouteThrottler\Support\ThrottlerInspector;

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

    $state = $inspector->inspect('login', 1, 'EXAMPLE.TEST.', 'ip', $ip, maxAttempts: 2);

    expect($state)->toBe([
        'key' => $expectedKey,
        'attempts' => 2,
        'remaining' => 0,
        'available_in' => 60,
    ]);

    $clearedKey = $inspector->clear('login', 1, 'EXAMPLE.TEST.', 'ip', $ip);

    expect($clearedKey)->toBe($expectedKey)
        ->and($inspector->inspect('login', 1, 'example.test', 'ip', $ip, maxAttempts: 2))->toBe([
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
            'remaining' => null,
            'available_in' => 120,
        ])
        ->and($limiter->attempts($baseKey))->toBe(0);

    $inspector->clear('admin', '1.0', 'example.test', 'ip', $ip, 'admin.export');

    $this->post('http://example.test/admin/export')->assertOk();
});
