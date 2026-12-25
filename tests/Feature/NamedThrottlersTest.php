<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiter as RateLimiterInstance;
use Illuminate\Support\Facades\Route;
use P4scu41\RouteThrottler\Support\BucketKey;

function setNamedThrottlerConfig(array $throttlers, array $defaults = []): void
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

it('applies a single-entry named throttler with values inherited from defaults', function () {
    setNamedThrottlerConfig(
        ['single-named' => []],
        ['max_attempts' => 1, 'window_seconds' => 30],
    );

    Route::get('/single-named', fn () => 'ok')
        ->middleware('route-throttler:single-named');

    $ip = '203.0.113.250';
    $url = 'http://example.test/single-named';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get($url)->assertOk();
    $this->get($url)->assertStatus(429);

    $key = BucketKey::base('single-named', 1, 'example.test', 'ip', $ip);

    expect(app(RateLimiterInstance::class)->attempts($key))->toBe(1)
        ->and(app(RateLimiterInstance::class)->availableIn($key))->toBe(30);
});

it('requires every entry in a named throttler list to pass with independent buckets', function () {
    setNamedThrottlerConfig([
        'multi-named' => [
            ['max_attempts' => 3, 'window_seconds' => 60],
            ['max_attempts' => 1, 'window_seconds' => 60],
        ],
    ]);

    Route::get('/multi-named', fn () => 'ok')
        ->middleware('route-throttler:multi-named');

    $ip = '203.0.113.251';
    $url = 'http://example.test/multi-named';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get($url)->assertOk();
    $this->get($url)->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);
    $firstKey = BucketKey::base('multi-named', 1, 'example.test', 'ip', $ip);
    $secondKey = BucketKey::base('multi-named', 2, 'example.test', 'ip', $ip);

    expect($firstKey)->not->toBe($secondKey)
        ->and($limiter->attempts($firstKey))->toBe(1)
        ->and($limiter->attempts($secondKey))->toBe(1);
});
