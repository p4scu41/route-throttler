<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiter as RateLimiterInstance;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use P4scu41\RouteThrottler\Support\BucketKey;
use P4scu41\RouteThrottler\Support\MaxAttempts;

function setHttpContractConfig(array $throttlers, array $defaults = []): void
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

function httpContractBaseKey(int $index, string $throttler, string $ip): string
{
    return BucketKey::base($throttler, $index, 'example.test', 'ip', $ip);
}

it('adds rate-limit headers to allowed responses after consuming an attempt', function () {
    $this->freezeTime();

    setHttpContractConfig([
        'allowed-headers' => [
            'max_attempts' => 2,
            'window_seconds' => 60,
        ],
    ]);

    Route::get('/allowed-headers', function () {
        return response('created', 201, ['X-Downstream' => 'yes']);
    })->middleware('route-throttler:allowed-headers');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.101']);
    $url = 'http://example.test/allowed-headers';

    $first = $this->get($url);

    $first->assertStatus(201)
        ->assertSee('created')
        ->assertHeader('X-Downstream', 'yes')
        ->assertHeader('X-RateLimit-Limit', '2')
        ->assertHeader('X-RateLimit-Remaining', '1');

    expect($first->headers->has('X-RateLimit-Reset'))->toBeFalse();

    $this->get($url)
        ->assertStatus(201)
        ->assertHeader('X-RateLimit-Limit', '2')
        ->assertHeader('X-RateLimit-Remaining', '0');
});

it('uses the entry with the lowest remaining value for allowed response headers', function () {
    $this->freezeTime();

    setHttpContractConfig([
        'lowest-remaining' => [
            ['max_attempts' => 5, 'window_seconds' => 60],
            ['max_attempts' => 10, 'window_seconds' => 60],
        ],
    ]);

    Route::get('/lowest-remaining', fn () => 'ok')
        ->middleware('route-throttler:lowest-remaining');

    $ip = '203.0.113.102';
    $limiter = app(RateLimiterInstance::class);
    $secondKey = httpContractBaseKey(2, 'lowest-remaining', $ip);

    foreach (range(1, 7) as $_) {
        $limiter->hit($secondKey, 60);
    }

    $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->get('http://example.test/lowest-remaining')
        ->assertOk()
        ->assertHeader('X-RateLimit-Limit', '10')
        ->assertHeader('X-RateLimit-Remaining', '2');

    expect($limiter->attempts(httpContractBaseKey(1, 'lowest-remaining', $ip)))->toBe(1)
        ->and($limiter->attempts($secondKey))->toBe(8);
});

it('uses first effective order for allowed response header ties across base and override entries', function () {
    $this->freezeTime();

    setHttpContractConfig([
        'header-tie' => [
            [
                'max_attempts' => 10,
                'window_seconds' => 60,
                'routes' => [
                    'header-tie' => [
                        ['max_attempts' => 5, 'window_seconds' => 60],
                    ],
                ],
            ],
            [
                'max_attempts' => 10,
                'window_seconds' => 60,
            ],
        ],
    ]);

    Route::get('/header-tie', fn () => 'ok')
        ->middleware('route-throttler:header-tie');

    $ip = '203.0.113.103';
    $limiter = app(RateLimiterInstance::class);
    $secondBaseKey = httpContractBaseKey(2, 'header-tie', $ip);

    foreach (range(1, 5) as $_) {
        $limiter->hit($secondBaseKey, 60);
    }

    $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->get('http://example.test/header-tie')
        ->assertOk()
        ->assertHeader('X-RateLimit-Limit', '5')
        ->assertHeader('X-RateLimit-Remaining', '4');

    expect($limiter->attempts(BucketKey::routeOverride(
        throttler: 'header-tie',
        bucketIndex: '1.0',
        host: 'example.test',
        routeIdentity: 'GET|header-tie',
        keyStrategy: 'ip',
        identifier: $ip,
    )))->toBe(1)
        ->and($limiter->attempts($secondBaseKey))->toBe(6);
});

it('preserves complete stricter upstream rate-limit headers case-insensitively', function () {
    setHttpContractConfig([
        'upstream-preserved' => [
            'max_attempts' => 5,
            'window_seconds' => 60,
        ],
    ]);

    Route::get('/upstream-preserved', function () {
        return response('ok', 200, [
            'x-ratelimit-limit' => '3',
            'X-RATELIMIT-REMAINING' => '1',
            'x-RateLimit-Reset' => '1700000050',
        ]);
    })->middleware('route-throttler:upstream-preserved');

    $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.104'])
        ->get('http://example.test/upstream-preserved');

    $response->assertOk()
        ->assertHeader('x-ratelimit-limit', '3')
        ->assertHeader('X-RATELIMIT-REMAINING', '1')
        ->assertHeader('x-RateLimit-Reset', '1700000050');

    $headers = $response->baseResponse->headers->allPreserveCase();

    expect($headers)->toHaveKey('x-ratelimit-limit')
        ->and($headers)->toHaveKey('X-RATELIMIT-REMAINING')
        ->and($headers)->toHaveKey('x-RateLimit-Reset');
});

it('preserves stricter upstream limit and remaining headers without requiring reset', function () {
    setHttpContractConfig([
        'upstream-no-reset' => [
            'max_attempts' => 5,
            'window_seconds' => 60,
        ],
    ]);

    Route::get('/upstream-no-reset', function () {
        return response('ok', 200, [
            'x-ratelimit-limit' => '3',
            'x-ratelimit-remaining' => '0',
        ]);
    })->middleware('route-throttler:upstream-no-reset');

    $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.115'])
        ->get('http://example.test/upstream-no-reset');

    $response->assertOk()
        ->assertHeader('x-ratelimit-limit', '3')
        ->assertHeader('x-ratelimit-remaining', '0');

    expect($response->baseResponse->headers->allPreserveCase())->toHaveKeys([
        'x-ratelimit-limit',
        'x-ratelimit-remaining',
    ])->not->toHaveKey('X-RateLimit-Reset');
});

it('preserves a lower valid upstream remaining when limit and reset are absent', function () {
    setHttpContractConfig([
        'upstream-remaining-only' => [
            'max_attempts' => 5,
            'window_seconds' => 60,
        ],
    ]);

    Route::get('/upstream-remaining-only', function () {
        return response('ok', 200, [
            'X-RateLimit-Remaining' => '1',
        ]);
    })->middleware('route-throttler:upstream-remaining-only');

    $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.116'])
        ->get('http://example.test/upstream-remaining-only');

    $response->assertOk()
        ->assertHeader('X-RateLimit-Remaining', '1');

    expect($response->headers->has('X-RateLimit-Limit'))->toBeFalse()
        ->and($response->headers->has('X-RateLimit-Reset'))->toBeFalse();
});

it('preserves tighter inner throttler headers when throttlers are stacked', function () {
    $this->freezeTime();

    $now = Carbon::now()->getTimestamp();

    setHttpContractConfig([
        'stacked-outer' => [
            'max_attempts' => 60,
            'window_seconds' => 60,
        ],
        'stacked-inner' => [
            'max_attempts' => 1,
            'window_seconds' => 60,
        ],
    ]);

    $handlerCalls = 0;

    Route::get('/stacked-throttlers', function () use (&$handlerCalls) {
        $handlerCalls++;

        return 'ok';
    })->middleware([
        'route-throttler:stacked-outer',
        'route-throttler:stacked-inner',
    ]);

    $ip = '203.0.113.117';
    $url = 'http://example.test/stacked-throttlers';

    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get($url)
        ->assertOk()
        ->assertHeader('X-RateLimit-Limit', '1')
        ->assertHeader('X-RateLimit-Remaining', '0');

    $this->get($url)
        ->assertStatus(429)
        ->assertHeader('X-RateLimit-Limit', '1')
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertHeader('Retry-After', '60')
        ->assertHeader('X-RateLimit-Reset', (string) ($now + 60));

    $limiter = app(RateLimiterInstance::class);

    expect($handlerCalls)->toBe(1)
        ->and($limiter->attempts(httpContractBaseKey(1, 'stacked-outer', $ip)))->toBe(2)
        ->and($limiter->attempts(httpContractBaseKey(1, 'stacked-inner', $ip)))->toBe(1);
});

it('replaces upstream rate-limit headers when remaining is not lower than the package value', function (string $upstreamRemaining) {
    setHttpContractConfig([
        'upstream-equal' => [
            'max_attempts' => 2,
            'window_seconds' => 60,
        ],
    ]);

    Route::get('/upstream-equal', function () use ($upstreamRemaining) {
        return response('ok', 200, [
            'X-RateLimit-Limit' => '99',
            'X-RateLimit-Remaining' => $upstreamRemaining,
            'X-RateLimit-Reset' => '1700000050',
        ]);
    })->middleware('route-throttler:upstream-equal');

    $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.105'])
        ->get('http://example.test/upstream-equal');

    $response->assertOk()
        ->assertHeader('X-RateLimit-Limit', '2')
        ->assertHeader('X-RateLimit-Remaining', '1')
        ->assertHeader('X-RateLimit-Reset', '1700000050');
})->with([
    'equal remaining' => '1',
    'higher remaining' => '2',
]);

it('does not treat missing or invalid upstream remaining headers as stricter', function (array $upstream, string $expectedReset) {
    setHttpContractConfig([
        'upstream-replaced' => [
            'max_attempts' => 5,
            'window_seconds' => 60,
        ],
    ]);

    Route::get('/upstream-replaced', function () use ($upstream) {
        return response('ok', 200, $upstream);
    })->middleware('route-throttler:upstream-replaced');

    $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.106'])
        ->get('http://example.test/upstream-replaced');

    $response->assertOk()
        ->assertHeader('X-RateLimit-Limit', '5')
        ->assertHeader('X-RateLimit-Remaining', '4')
        ->assertHeader('X-RateLimit-Reset', $expectedReset);
})->with([
    'partial set with reset but no remaining' => [[
        'x-ratelimit-limit' => '3',
        'x-ratelimit-reset' => '999',
    ], '999'],
    'non-numeric remaining' => [[
        'X-RateLimit-Limit' => '3',
        'X-RateLimit-Remaining' => 'nope',
        'X-RateLimit-Reset' => '999',
    ], '999'],
    'decimal remaining' => [[
        'X-RateLimit-Limit' => '3',
        'X-RateLimit-Remaining' => '0.5',
        'X-RateLimit-Reset' => '999',
    ], '999'],
    'negative remaining' => [[
        'X-RateLimit-Limit' => '3',
        'X-RateLimit-Remaining' => '-1',
        'X-RateLimit-Reset' => '999',
    ], '999'],
    'whitespace-padded remaining' => [[
        'X-RateLimit-Limit' => '3',
        'X-RateLimit-Remaining' => ' 1 ',
        'X-RateLimit-Reset' => '999',
    ], '999'],
]);

it('adds no rate-limit headers and preserves upstream headers when every entry is unlimited', function () {
    setHttpContractConfig([
        'all-unlimited' => [
            'max_attempts' => MaxAttempts::Unlimited,
        ],
    ]);

    Route::get('/all-unlimited', function () {
        return response('ok', 200, [
            'X-RateLimit-Limit' => '9',
            'x-ratelimit-remaining' => '7',
            'X-RateLimit-Reset' => '1700000050',
        ]);
    })->middleware('route-throttler:all-unlimited');

    $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.107'])
        ->get('http://example.test/all-unlimited');

    $response->assertOk()
        ->assertHeader('X-RateLimit-Limit', '9')
        ->assertHeader('x-ratelimit-remaining', '7')
        ->assertHeader('X-RateLimit-Reset', '1700000050');

    expect($response->baseResponse->headers->allPreserveCase())->toHaveKeys([
        'X-RateLimit-Limit',
        'x-ratelimit-remaining',
        'X-RateLimit-Reset',
    ]);
});

it('returns a standard 429 response with blocked headers at max_attempts plus one', function () {
    $this->freezeTime();

    $now = Carbon::now()->getTimestamp();

    setHttpContractConfig([
        'blocked-basic' => [
            'max_attempts' => 2,
            'window_seconds' => 60,
        ],
    ]);

    $handlerCalls = 0;

    Route::get('/blocked-basic', function () use (&$handlerCalls) {
        $handlerCalls++;

        return 'ok';
    })->middleware('route-throttler:blocked-basic');

    $ip = '203.0.113.108';
    $limiter = app(RateLimiterInstance::class);
    $key = httpContractBaseKey(1, 'blocked-basic', $ip);

    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    $url = 'http://example.test/blocked-basic';

    $this->get($url)->assertOk();
    $this->get($url)->assertOk();

    $response = $this->get($url);

    $response->assertStatus(429)
        ->assertHeader('X-RateLimit-Limit', '2')
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertHeader('Retry-After', '60')
        ->assertHeader('X-RateLimit-Reset', (string) ($now + 60));

    expect($handlerCalls)->toBe(2)
        ->and($limiter->attempts($key))->toBe(2);
});

it('throws ThrottleRequestsException with the blocked headers by default', function () {
    $this->freezeTime();

    $now = Carbon::now()->getTimestamp();

    setHttpContractConfig([
        'blocked-exception' => [
            'max_attempts' => 1,
            'window_seconds' => 60,
        ],
    ]);

    Route::get('/blocked-exception', fn () => 'ok')
        ->middleware('route-throttler:blocked-exception');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.109']);

    $url = 'http://example.test/blocked-exception';

    $this->get($url)->assertOk();
    $this->withoutExceptionHandling();

    $caught = null;

    try {
        $this->get($url);
    } catch (Throwable $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(ThrottleRequestsException::class)
        ->and($caught instanceof ThrottleRequestsException ? $caught->getHeaders() : null)->toBe([
            'X-RateLimit-Limit' => '1',
            'X-RateLimit-Remaining' => '0',
            'Retry-After' => '60',
            'X-RateLimit-Reset' => (string) ($now + 60),
        ]);
});

it('renders standard HTML and JSON 429 responses without a custom error envelope', function () {
    setHttpContractConfig([
        'standard-html' => ['max_attempts' => 1, 'window_seconds' => 60],
        'standard-json' => ['max_attempts' => 1, 'window_seconds' => 60],
    ]);

    Route::get('/standard-html', fn () => 'ok')
        ->middleware('route-throttler:standard-html');
    Route::get('/standard-json', fn () => 'ok')
        ->middleware('route-throttler:standard-json');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.110']);

    $this->get('http://example.test/standard-html')->assertOk();
    $html = $this->get('http://example.test/standard-html');

    $html->assertStatus(429)
        ->assertSee('Too Many Requests');

    expect($html->headers->get('Content-Type'))->toContain('text/html');

    $this->getJson('http://example.test/standard-json')->assertOk();
    $json = $this->getJson('http://example.test/standard-json');

    $json->assertStatus(429)
        ->assertExactJson([
            'message' => 'Too Many Attempts.',
        ]);
});

it('uses the blocking entry and the longest lockout across multiple exceeded entries', function () {
    $this->freezeTime();

    $now = Carbon::now()->getTimestamp();

    setHttpContractConfig([
        'blocked-multi' => [
            ['max_attempts' => 1, 'window_seconds' => 30],
            ['max_attempts' => 1, 'window_seconds' => 120],
            ['max_attempts' => 1, 'window_seconds' => 60],
        ],
    ]);

    $handlerCalls = 0;

    Route::get('/blocked-multi', function () use (&$handlerCalls) {
        $handlerCalls++;

        return 'ok';
    })->middleware('route-throttler:blocked-multi');

    $ip = '203.0.113.111';
    $limiter = app(RateLimiterInstance::class);

    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    $url = 'http://example.test/blocked-multi';

    $this->get($url)->assertOk();

    $response = $this->get($url);

    $response->assertStatus(429)
        ->assertHeader('X-RateLimit-Limit', '1')
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertHeader('Retry-After', '120')
        ->assertHeader('X-RateLimit-Reset', (string) ($now + 30));

    expect($handlerCalls)->toBe(1)
        ->and($limiter->attempts(httpContractBaseKey(1, 'blocked-multi', $ip)))->toBe(1)
        ->and($limiter->attempts(httpContractBaseKey(2, 'blocked-multi', $ip)))->toBe(1)
        ->and($limiter->attempts(httpContractBaseKey(3, 'blocked-multi', $ip)))->toBe(1);
});

it('uses first in-place effective order for equal lockouts across base and override entries', function () {
    $this->freezeTime();

    $now = Carbon::now()->getTimestamp();

    setHttpContractConfig([
        'blocked-tie' => [
            [
                'max_attempts' => 5,
                'window_seconds' => 60,
                'routes' => [
                    'blocked-tie' => [
                        ['max_attempts' => 2, 'window_seconds' => 60],
                    ],
                ],
            ],
            [
                'max_attempts' => 3,
                'window_seconds' => 60,
            ],
        ],
    ]);

    $handlerCalls = 0;

    Route::get('/blocked-tie', function () use (&$handlerCalls) {
        $handlerCalls++;

        return 'ok';
    })->middleware('route-throttler:blocked-tie');

    $ip = '203.0.113.112';
    $limiter = app(RateLimiterInstance::class);
    $overrideKey = BucketKey::routeOverride(
        throttler: 'blocked-tie',
        bucketIndex: '1.0',
        host: 'example.test',
        routeIdentity: 'GET|blocked-tie',
        keyStrategy: 'ip',
        identifier: $ip,
    );
    $secondBaseKey = httpContractBaseKey(2, 'blocked-tie', $ip);

    foreach (range(1, 2) as $_) {
        $limiter->hit($overrideKey, 60);
    }

    foreach (range(1, 3) as $_) {
        $limiter->hit($secondBaseKey, 60);
    }

    $response = $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->get('http://example.test/blocked-tie');

    $response->assertStatus(429)
        ->assertHeader('X-RateLimit-Limit', '2')
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertHeader('Retry-After', '60')
        ->assertHeader('X-RateLimit-Reset', (string) ($now + 60));

    expect($handlerCalls)->toBe(0)
        ->and($limiter->attempts($overrideKey))->toBe(2)
        ->and($limiter->attempts($secondBaseKey))->toBe(3);
});

it('floors retry after at one second for blocked requests', function () {
    $this->freezeTime();

    $now = Carbon::now()->getTimestamp();

    setHttpContractConfig([
        'blocked-minimum' => [
            'max_attempts' => 1,
            'window_seconds' => 60,
        ],
    ]);

    Route::get('/blocked-minimum', fn () => 'ok')
        ->middleware('route-throttler:blocked-minimum');

    $ip = '203.0.113.113';
    $key = httpContractBaseKey(1, 'blocked-minimum', $ip);
    $store = app('cache')->store();
    $store->put($key, 1, 60);
    $store->put($key.':timer', $now, 60);

    $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->get('http://example.test/blocked-minimum')
        ->assertStatus(429)
        ->assertHeader('X-RateLimit-Limit', '1')
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertHeader('Retry-After', '1')
        ->assertHeader('X-RateLimit-Reset', (string) $now);
});

it('passes the request downstream when every entry is unlimited', function () {
    setHttpContractConfig([
        'unlimited-downstream' => [
            'max_attempts' => MaxAttempts::Unlimited,
        ],
    ]);

    $handlerCalls = 0;

    Route::get('/unlimited-downstream', function () use (&$handlerCalls) {
        $handlerCalls++;

        return response('ok', 200, ['X-Upstream' => 'yes']);
    })->middleware('route-throttler:unlimited-downstream');

    $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.114'])
        ->get('http://example.test/unlimited-downstream');

    $response->assertOk()
        ->assertHeader('X-Upstream', 'yes');

    expect($handlerCalls)->toBe(1)
        ->and($response->headers->has('X-RateLimit-Limit'))->toBeFalse()
        ->and($response->headers->has('X-RateLimit-Remaining'))->toBeFalse();
});

it('computes allowed remaining headers from hit without calling RateLimiter::remaining', function () {
    setHttpContractConfig([
        'hit-remaining' => [
            ['max_attempts' => 3, 'window_seconds' => 60],
            ['max_attempts' => 2, 'window_seconds' => 60],
        ],
    ]);

    $limiter = new class(app('cache')->store()) extends RateLimiterInstance
    {
        public int $remainingCalls = 0;

        public function remaining($key, $maxAttempts)
        {
            $this->remainingCalls++;

            return parent::remaining($key, $maxAttempts);
        }
    };

    $this->app->instance(RateLimiterInstance::class, $limiter);

    Route::get('/hit-remaining', fn () => 'ok')
        ->middleware('route-throttler:hit-remaining');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.118'])
        ->get('http://example.test/hit-remaining')
        ->assertOk()
        ->assertHeader('X-RateLimit-Limit', '2')
        ->assertHeader('X-RateLimit-Remaining', '1');

    expect($limiter->remainingCalls)->toBe(0);
});
