<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use P4scu41\RouteThrottler\Tests\Fixtures\ConfigurableRateLimitResponse;
use P4scu41\RouteThrottler\Tests\Fixtures\ThrowingRateLimitResponse;
use P4scu41\RouteThrottler\Tests\Fixtures\TracksCallsRateLimitResponse;

function setCustomResponseConfig(array $throttlers, array $defaults = []): void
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
    ThrowingRateLimitResponse::$failure = null;
    TracksCallsRateLimitResponse::$calls = 0;
    TracksCallsRateLimitResponse::$constructed = 0;
});

it('renders a custom blocked response with blocking context and standard headers', function () {
    $this->freezeTime();

    $now = Carbon::now()->getTimestamp();

    ConfigurableRateLimitResponse::$body = 'Slow down';
    ConfigurableRateLimitResponse::$status = 429;

    setCustomResponseConfig([
        'custom-response' => [
            'max_attempts' => 2,
            'window_seconds' => 60,
            'response' => ConfigurableRateLimitResponse::class,
        ],
    ]);

    Route::get('/custom-response', fn () => 'ok')
        ->middleware('route-throttler:custom-response');

    $ip = '203.0.113.170';
    $url = 'http://example.test/custom-response';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get($url)->assertOk()->assertSee('ok');

    expect(ConfigurableRateLimitResponse::$calls)->toBe(0)
        ->and(ConfigurableRateLimitResponse::$constructed)->toBe(0);

    $this->get($url)->assertOk();

    $blocked = $this->get($url);

    $blocked->assertStatus(429)
        ->assertSee('Slow down')
        ->assertHeader('X-RateLimit-Limit', '2')
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertHeader('Retry-After', '60')
        ->assertHeader('X-RateLimit-Reset', (string) ($now + 60));

    expect(ConfigurableRateLimitResponse::$calls)->toBe(1)
        ->and(ConfigurableRateLimitResponse::$constructed)->toBe(1)
        ->and(ConfigurableRateLimitResponse::$request?->path())->toBe('custom-response')
        ->and(ConfigurableRateLimitResponse::$context?->throttler)->toBe('custom-response')
        ->and(ConfigurableRateLimitResponse::$context?->maxAttempts)->toBe(2)
        ->and(ConfigurableRateLimitResponse::$context?->remaining)->toBe(0)
        ->and(ConfigurableRateLimitResponse::$context?->retryAfter)->toBe(60)
        ->and(ConfigurableRateLimitResponse::$context?->resetAt)->toBe($now + 60);
});

it('preserves custom headers, body, and non-429 status while merging missing headers', function () {
    $this->freezeTime();

    $now = Carbon::now()->getTimestamp();

    ConfigurableRateLimitResponse::$body = 'Complete the challenge';
    ConfigurableRateLimitResponse::$status = 403;
    ConfigurableRateLimitResponse::$headers = [
        'x-ratelimit-limit' => '99',
        'Retry-After' => '7',
        'X-Challenge' => 'required',
    ];

    setCustomResponseConfig([
        'custom-headers' => [
            'max_attempts' => 1,
            'window_seconds' => 60,
            'response' => ConfigurableRateLimitResponse::class,
        ],
    ]);

    Route::get('/custom-headers', fn () => 'ok')
        ->middleware('route-throttler:custom-headers');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.171']);
    $url = 'http://example.test/custom-headers';

    $this->get($url)->assertOk();

    $this->get($url)
        ->assertStatus(403)
        ->assertSee('Complete the challenge')
        ->assertHeader('X-RateLimit-Limit', '99')
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertHeader('Retry-After', '7')
        ->assertHeader('X-RateLimit-Reset', (string) ($now + 60))
        ->assertHeader('X-Challenge', 'required');
});

it('uses the blocking entry custom response and context when other exceeded entries differ', function () {
    $this->freezeTime();

    $now = Carbon::now()->getTimestamp();

    setCustomResponseConfig([
        'multi-custom' => [
            [
                'max_attempts' => 1,
                'window_seconds' => 30,
                'response' => ConfigurableRateLimitResponse::class,
            ],
            [
                'max_attempts' => 1,
                'window_seconds' => 120,
                'response' => TracksCallsRateLimitResponse::class,
            ],
        ],
    ]);

    Route::get('/multi-custom', fn () => 'ok')
        ->middleware('route-throttler:multi-custom');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.172']);
    $url = 'http://example.test/multi-custom';

    $this->get($url)->assertOk();

    $this->get($url)
        ->assertStatus(429)
        ->assertSee('custom blocked')
        ->assertHeader('X-RateLimit-Limit', '1')
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertHeader('Retry-After', '120')
        ->assertHeader('X-RateLimit-Reset', (string) ($now + 30));

    expect(ConfigurableRateLimitResponse::$calls)->toBe(1)
        ->and(TracksCallsRateLimitResponse::$calls)->toBe(0)
        ->and(ConfigurableRateLimitResponse::$context?->throttler)->toBe('multi-custom')
        ->and(ConfigurableRateLimitResponse::$context?->maxAttempts)->toBe(1)
        ->and(ConfigurableRateLimitResponse::$context?->retryAfter)->toBe(30)
        ->and(ConfigurableRateLimitResponse::$context?->resetAt)->toBe($now + 30);
});

it('allows a route override to select a custom response class', function () {
    $this->freezeTime();

    $now = Carbon::now()->getTimestamp();

    ConfigurableRateLimitResponse::$body = 'Override response';

    setCustomResponseConfig([
        'override-select' => [
            'max_attempts' => 2,
            'window_seconds' => 60,
            'response' => null,
            'routes' => [
                'override-select' => [
                    [
                        'max_attempts' => 1,
                        'response' => ConfigurableRateLimitResponse::class,
                    ],
                ],
            ],
        ],
    ]);

    Route::get('/override-select', fn () => 'ok')
        ->middleware('route-throttler:override-select');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.173']);
    $url = 'http://example.test/override-select';

    $this->get($url)->assertOk();

    $this->get($url)
        ->assertStatus(429)
        ->assertSee('Override response')
        ->assertHeader('X-RateLimit-Limit', '1')
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertHeader('Retry-After', '60')
        ->assertHeader('X-RateLimit-Reset', (string) ($now + 60));

    expect(ConfigurableRateLimitResponse::$calls)->toBe(1)
        ->and(ConfigurableRateLimitResponse::$context?->maxAttempts)->toBe(1);
});

it('clears an inherited custom response with explicit null on a route override', function () {
    $this->freezeTime();

    setCustomResponseConfig([
        'override-clear' => [
            'max_attempts' => 1,
            'response' => ConfigurableRateLimitResponse::class,
            'routes' => [
                'override-clear' => [
                    [
                        'max_attempts' => 1,
                        'response' => null,
                    ],
                ],
            ],
        ],
    ]);

    Route::get('/override-clear', fn () => 'ok')
        ->middleware('route-throttler:override-clear');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.174']);
    $url = 'http://example.test/override-clear';

    $this->get($url)->assertOk();

    $this->get($url)
        ->assertStatus(429)
        ->assertHeader('X-RateLimit-Limit', '1')
        ->assertHeader('X-RateLimit-Remaining', '0');

    expect(ConfigurableRateLimitResponse::$calls)->toBe(0)
        ->and(ConfigurableRateLimitResponse::$constructed)->toBe(0);
});

it('throws the default exception when the blocking entry resolves to null despite a broader response', function () {
    $this->freezeTime();

    $now = Carbon::now()->getTimestamp();

    setCustomResponseConfig(
        [
            'blocking-null' => [
                [
                    'max_attempts' => 1,
                    'window_seconds' => 30,
                    'response' => null,
                ],
                [
                    'max_attempts' => 1,
                    'window_seconds' => 120,
                ],
            ],
        ],
        ['response' => ConfigurableRateLimitResponse::class],
    );

    Route::get('/blocking-null', fn () => 'ok')
        ->middleware('route-throttler:blocking-null');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.175']);
    $url = 'http://example.test/blocking-null';

    $this->get($url)->assertOk();

    $this->get($url)
        ->assertStatus(429)
        ->assertHeader('X-RateLimit-Limit', '1')
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertHeader('Retry-After', '120')
        ->assertHeader('X-RateLimit-Reset', (string) ($now + 30));

    expect(ConfigurableRateLimitResponse::$calls)->toBe(0)
        ->and(ConfigurableRateLimitResponse::$constructed)->toBe(0);
});

it('resolves a custom response binding from the container to serve blocked requests', function () {
    $this->app->bind('custom.blocked.response', ConfigurableRateLimitResponse::class);

    setCustomResponseConfig([
        'bound-response' => [
            'max_attempts' => 1,
            'window_seconds' => 60,
            'response' => 'custom.blocked.response',
        ],
    ]);

    Route::get('/bound-response', fn () => 'ok')
        ->middleware('route-throttler:bound-response');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.176']);
    $url = 'http://example.test/bound-response';

    $this->get($url)->assertOk();

    $this->get($url)
        ->assertStatus(429)
        ->assertSee('custom blocked');

    expect(ConfigurableRateLimitResponse::$calls)->toBe(1)
        ->and(ConfigurableRateLimitResponse::$constructed)->toBe(1);
});

it('propagates custom response exceptions unchanged', function () {
    $failure = new RuntimeException('custom response failed');
    ThrowingRateLimitResponse::$failure = $failure;

    setCustomResponseConfig([
        'throwing-response' => [
            'max_attempts' => 1,
            'window_seconds' => 60,
            'response' => ThrowingRateLimitResponse::class,
        ],
    ]);

    Route::get('/throwing-response', fn () => 'ok')
        ->middleware('route-throttler:throwing-response');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.177']);
    $url = 'http://example.test/throwing-response';

    $this->get($url)->assertOk();
    $this->withoutExceptionHandling();

    $caught = null;

    try {
        $this->get($url);
    } catch (Throwable $exception) {
        $caught = $exception;
    } finally {
        ThrowingRateLimitResponse::$failure = null;
    }

    expect($caught)->toBe($failure);
});
