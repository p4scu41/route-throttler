<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use P4scu41\RouteThrottler\Events\RequestThrottled;
use P4scu41\RouteThrottler\Tests\Fixtures\ConfigurableRateLimitResponse;

function setThrottledEventConfig(array $throttlers, array $defaults = []): void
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

it('dispatches RequestThrottled exactly once per rejected request with the blocking context', function () {
    $this->freezeTime();

    $now = Carbon::now()->getTimestamp();

    setThrottledEventConfig([
        'event-blocking' => [
            [
                'max_attempts' => 1,
                'window_seconds' => 30,
            ],
            [
                'max_attempts' => 1,
                'window_seconds' => 120,
            ],
        ],
    ]);

    Route::get('/events/blocked/{id}', fn () => 'ok')
        ->name('events.blocked')
        ->middleware('route-throttler:event-blocking');

    $ip = '203.0.113.180';
    $url = 'http://example.test/events/blocked/7';

    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    Event::fake([RequestThrottled::class]);

    $this->get($url)->assertOk();

    Event::assertNotDispatched(RequestThrottled::class);

    $blocked = $this->get($url);

    $blocked->assertStatus(429)
        ->assertHeader('X-RateLimit-Limit', '1')
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertHeader('Retry-After', '120')
        ->assertHeader('X-RateLimit-Reset', (string) ($now + 30));

    Event::assertDispatchedTimes(RequestThrottled::class, 1);

    /** @var array{0: RequestThrottled} $arguments */
    $arguments = Event::dispatched(RequestThrottled::class)->first();
    $event = $arguments[0];

    expect($event->requestContext->method)->toBe('GET')
        ->and($event->requestContext->path)->toBe('events/blocked/7')
        ->and($event->requestContext->routeName)->toBe('events.blocked')
        ->and($event->requestContext->routeUri)->toBe('events/blocked/{id}')
        ->and($event->requestContext->domain)->toBe('example.test')
        ->and($event->requestContext->ip)->toBe($ip)
        ->and($event->context->throttler)->toBe('event-blocking')
        ->and($event->context->maxAttempts)->toBe(1)
        ->and($event->context->remaining)->toBe(0)
        ->and($event->context->retryAfter)->toBe(30)
        ->and($event->context->resetAt)->toBe($now + 30);

    $serialized = serialize($event);

    expect($serialized)
        ->not->toContain('Illuminate\\Http\\Request')
        ->not->toContain('Illuminate\\Routing\\Route');

    $unserialized = unserialize($serialized);

    expect($unserialized)->toEqual($event)
        ->and($unserialized->requestContext)->toEqual($event->requestContext)
        ->and($unserialized->context)->toEqual($event->context);

    $this->get($url)->assertStatus(429);

    Event::assertDispatchedTimes(RequestThrottled::class, 2);
});

it('dispatches RequestThrottled for a custom response before rendering it', function () {
    $order = [];

    setThrottledEventConfig([
        'event-custom' => [
            'max_attempts' => 1,
            'window_seconds' => 60,
            'response' => ConfigurableRateLimitResponse::class,
        ],
    ]);

    Route::get('/events/custom', fn () => 'ok')
        ->middleware('route-throttler:event-custom');

    ConfigurableRateLimitResponse::$body = 'Event custom response';
    ConfigurableRateLimitResponse::$onResponse = function () use (&$order): void {
        $order[] = 'response';
    };

    Event::listen(RequestThrottled::class, function () use (&$order): void {
        $order[] = 'event';
    });

    $ip = '203.0.113.182';
    $url = 'http://example.test/events/custom';

    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $this->get($url)->assertOk();

    expect($order)->toBe([]);

    $this->get($url)
        ->assertStatus(429)
        ->assertSee('Event custom response');

    expect($order)->toBe(['event', 'response'])
        ->and(ConfigurableRateLimitResponse::$calls)->toBe(1)
        ->and(ConfigurableRateLimitResponse::$context?->throttler)->toBe('event-custom');
});

it('propagates event listener exceptions unchanged before rendering a custom response', function () {
    setThrottledEventConfig([
        'event-listener-failure' => [
            'max_attempts' => 1,
            'window_seconds' => 60,
            'response' => ConfigurableRateLimitResponse::class,
        ],
    ]);

    Route::get('/events/listener-failure', fn () => 'ok')
        ->middleware('route-throttler:event-listener-failure');

    $failure = new RuntimeException('event listener failed');

    Event::listen(RequestThrottled::class, static function () use ($failure): void {
        throw $failure;
    });

    $ip = '203.0.113.183';
    $url = 'http://example.test/events/listener-failure';

    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    $this->get($url)->assertOk();
    $this->withoutExceptionHandling();

    $caught = null;

    try {
        $this->get($url);
    } catch (Throwable $exception) {
        $caught = $exception;
    }

    expect($caught)->toBe($failure)
        ->and(ConfigurableRateLimitResponse::$calls)->toBe(0);
});

it('uses the matched route and trusted-proxy ip in the event RequestContext', function () {
    setThrottledEventConfig([
        'event-context' => [
            'max_attempts' => 1,
            'window_seconds' => 60,
        ],
    ]);

    Route::get('/events/context/{id}', fn () => 'ok')
        ->name('events.context')
        ->middleware('route-throttler:event-context');

    Event::fake([RequestThrottled::class]);

    $url = 'http://External.Example.COM.:8080/events/context/9';

    config()->set('trustedproxy.proxies', '127.0.0.1');

    $this->withServerVariables([
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTP_X_FORWARDED_FOR' => '198.51.100.23',
    ]);

    try {
        $this->get($url)->assertOk();
        $this->get($url)->assertStatus(429);
    } finally {
        Request::setTrustedProxies([], 0);
    }

    Event::assertDispatchedTimes(RequestThrottled::class, 1);

    /** @var array{0: RequestThrottled} $arguments */
    $arguments = Event::dispatched(RequestThrottled::class)->first();
    $event = $arguments[0];

    expect($event->requestContext->method)->toBe('GET')
        ->and($event->requestContext->path)->toBe('events/context/9')
        ->and($event->requestContext->routeName)->toBe('events.context')
        ->and($event->requestContext->routeUri)->toBe('events/context/{id}')
        ->and($event->requestContext->domain)->toBe('external.example.com')
        ->and($event->requestContext->ip)->toBe('198.51.100.23');
});

it('sets a null route name for an unmatched route name while keeping the matched route URI', function () {
    setThrottledEventConfig([
        'event-unnamed' => [
            'max_attempts' => 1,
            'window_seconds' => 60,
        ],
    ]);

    Route::get('/events/unnamed', fn () => 'ok')
        ->middleware('route-throttler:event-unnamed');

    Event::fake([RequestThrottled::class]);

    $url = 'http://example.test/events/unnamed';

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.184']);
    $this->get($url)->assertOk();
    $this->get($url)->assertStatus(429);

    /** @var array{0: RequestThrottled} $arguments */
    $arguments = Event::dispatched(RequestThrottled::class)->first();
    $event = $arguments[0];

    expect($event->requestContext->routeName)->toBeNull()
        ->and($event->requestContext->routeUri)->toBe('events/unnamed');
});

it('ignores synthetic cached route names in the event RequestContext', function (string $routeName) {
    setThrottledEventConfig([
        'event-cached-route' => [
            'max_attempts' => 1,
            'window_seconds' => 60,
        ],
    ]);

    Route::get('/events/cached-route', fn () => 'ok')
        ->name($routeName)
        ->middleware('route-throttler:event-cached-route');

    Event::fake([RequestThrottled::class]);

    $url = 'http://example.test/events/cached-route';

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.185']);
    $this->get($url)->assertOk();
    $this->get($url)->assertStatus(429);

    /** @var array{0: RequestThrottled} $arguments */
    $arguments = Event::dispatched(RequestThrottled::class)->first();
    $event = $arguments[0];

    expect($event->requestContext->routeName)->toBeNull()
        ->and($event->requestContext->routeUri)->toBe('events/cached-route');
})->with([
    'generated route name' => 'generated::abc123',
    'prefixed generated route name' => 'admin.generated::abc123',
    'bare group prefix name' => 'admin.',
    'trailing-dot route name' => 'users.show.',
]);
