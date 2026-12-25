<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter as RateLimiterInstance;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Foundation\Http\Kernel as FoundationKernel;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use P4scu41\RouteThrottler\Events\RequestThrottled;
use P4scu41\RouteThrottler\Http\Middleware\ThrottleRouteRequests;
use P4scu41\RouteThrottler\RouteThrottlerServiceProvider;
use P4scu41\RouteThrottler\Support\BucketKey;
use P4scu41\RouteThrottler\Tests\Support\TestApplication;

it('wires configuration, publishing, aliases, and priority through the service provider', function () {
    $app = TestApplication::boot([
        'defaults' => [
            'max_attempts' => 7,
        ],
        'throttlers' => [
            'custom' => [
                'window_seconds' => 30,
            ],
        ],
    ]);

    expect($app['config']->get('route-throttler.defaults'))->toMatchArray([
        'key' => 'ip',
        'max_attempts' => 7,
        'window_seconds' => 60,
        'response' => null,
    ])->and($app['config']->get('route-throttler.throttlers'))->toBe([
        'custom' => [
            'window_seconds' => 30,
        ],
    ]);

    $router = $app->make(Router::class);
    expect($router->getMiddleware())->toMatchArray([
        'route-throttler' => ThrottleRouteRequests::class,
    ]);

    $kernel = $app->make(HttpKernelContract::class);
    expect($kernel)->toBeInstanceOf(FoundationKernel::class);

    if ($kernel instanceof FoundationKernel) {
        $priority = $kernel->getMiddlewarePriority();
        $index = array_search(ThrottleRouteRequests::class, $priority, true);
        $anchorIndex = array_search(AuthenticatesRequests::class, $priority, true);

        expect($index)->toBeInt()
            ->and($anchorIndex)->toBeInt()
            ->and($index)->toBe($anchorIndex + 1);
    }

    $sourcePath = realpath(dirname(__DIR__, 2).'/config/route-throttler.php');

    foreach (['route-throttler', 'route-throttler-config'] as $group) {
        $paths = ServiceProvider::pathsToPublish(RouteThrottlerServiceProvider::class, $group);

        expect($sourcePath)->not->toBeFalse()
            ->and(array_map('realpath', array_keys($paths)))->toContain($sourcePath)
            ->and(array_values($paths)[0])->toBe(config_path('route-throttler.php'));
    }
});

it('resolves RateLimiter from the container and dispatches events through the application dispatcher', function () {
    $ip = '203.0.113.240';

    config()->set('route-throttler', [
        'defaults' => [
            'key' => 'ip',
            'max_attempts' => 60,
            'window_seconds' => 60,
            'response' => null,
        ],
        'throttlers' => [
            'provider-wired' => [
                'max_attempts' => 1,
                'window_seconds' => 60,
            ],
        ],
    ]);

    $cache = new CacheRepository(new ArrayStore);
    $limiter = new RateLimiterInstance($cache);
    $this->app->instance(RateLimiterInstance::class, $limiter);

    $events = [];
    Event::listen(RequestThrottled::class, function (RequestThrottled $event) use (&$events): void {
        $events[] = $event;
    });

    Route::get('/provider-wired', fn () => 'ok')
        ->middleware('route-throttler:provider-wired');

    $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    $url = 'http://example.test/provider-wired';

    $this->get($url)
        ->assertOk()
        ->assertHeader('X-RateLimit-Limit', '1')
        ->assertHeader('X-RateLimit-Remaining', '0');

    $this->get($url)
        ->assertStatus(429)
        ->assertHeader('X-RateLimit-Limit', '1')
        ->assertHeader('X-RateLimit-Remaining', '0');

    $key = BucketKey::base('provider-wired', 1, 'example.test', 'ip', $ip);

    expect($limiter->attempts($key))->toBe(1)
        ->and($events)->toHaveCount(1)
        ->and($events[0])->toBeInstanceOf(RequestThrottled::class)
        ->and($events[0]->context->throttler)->toBe('provider-wired');
});
