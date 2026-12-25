<?php

declare(strict_types=1);

use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Contracts\Session\Middleware\AuthenticatesSessions;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application as FoundationApplication;
use Illuminate\Foundation\Http\Kernel as FoundationKernel;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use P4scu41\RouteThrottler\Http\Middleware\ThrottleRouteRequests;
use P4scu41\RouteThrottler\Support\MiddlewarePriority;
use P4scu41\RouteThrottler\Tests\Support\TestApplication;

it('inserts the middleware immediately after AuthenticatesRequests in the default priority list', function () {
    $kernel = app(HttpKernelContract::class);

    expect($kernel)->toBeInstanceOf(FoundationKernel::class);

    $priority = $kernel->getMiddlewarePriority();
    $index = array_search(ThrottleRouteRequests::class, $priority, true);
    $anchorIndex = array_search(AuthenticatesRequests::class, $priority, true);

    expect($index)->toBeInt()
        ->and($anchorIndex)->toBeInt()
        ->and($index)->toBe($anchorIndex + 1)
        ->and(array_search(ThrottleRequests::class, $priority, true))->toBeGreaterThan($index)
        ->and(array_search(ThrottleRequestsWithRedis::class, $priority, true))->toBeGreaterThan($index)
        ->and(array_search(AuthenticatesSessions::class, $priority, true))->toBeGreaterThan($index)
        ->and(array_search(SubstituteBindings::class, $priority, true))->toBeGreaterThan($index)
        ->and(array_search(Authorize::class, $priority, true))->toBeGreaterThan($index)
        ->and(app(Router::class)->middlewarePriority)->toBe($priority);
});

it('keeps middleware priority registration idempotent', function () {
    $kernel = app(HttpKernelContract::class);
    $router = app(Router::class);
    $before = $kernel->getMiddlewarePriority();

    MiddlewarePriority::register(app(), $router);
    MiddlewarePriority::register(app(), $router);

    expect($kernel->getMiddlewarePriority())->toBe($before)
        ->and(array_keys($kernel->getMiddlewarePriority(), ThrottleRouteRequests::class, true))->toHaveCount(1);
});

it('does not call the kernel priority insertion method when already registered', function () {
    $app = TestApplication::boot();
    $router = $app->make(Router::class);
    $kernel = new class($app, $router) extends FoundationKernel
    {
        public int $addCalls = 0;

        public function addToMiddlewarePriorityAfter($after, $middleware)
        {
            $this->addCalls++;

            return parent::addToMiddlewarePriorityAfter($after, $middleware);
        }
    };
    $priority = $kernel->getMiddlewarePriority();
    $anchorIndex = array_search(AuthenticatesRequests::class, $priority, true);

    expect($anchorIndex)->toBeInt();

    array_splice($priority, $anchorIndex + 1, 0, [ThrottleRouteRequests::class]);
    $kernel->setMiddlewarePriority($priority);
    $app->instance(HttpKernelContract::class, $kernel);

    MiddlewarePriority::register($app, $router);

    expect($kernel->addCalls)->toBe(0)
        ->and($kernel->getMiddlewarePriority())->toBe($priority);
});

it('preserves application-defined placement after SubstituteBindings', function () {
    $app = TestApplication::boot(
        resolvingCallback: function (FoundationApplication $app): void {
            $app->afterResolving(HttpKernelContract::class, function ($kernel): void {
                $kernel->addToMiddlewarePriorityAfter(SubstituteBindings::class, ThrottleRouteRequests::class);
            });
        },
    );

    $kernel = $app->make(HttpKernelContract::class);
    $priority = $kernel->getMiddlewarePriority();
    $index = array_search(ThrottleRouteRequests::class, $priority, true);
    $bindingsIndex = array_search(SubstituteBindings::class, $priority, true);

    expect($index)->toBeInt()
        ->and($bindingsIndex)->toBeInt()
        ->and($index)->toBe($bindingsIndex + 1)
        ->and(array_keys($priority, ThrottleRouteRequests::class, true))->toHaveCount(1)
        ->and($app->make(Router::class)->middlewarePriority)->toBe($priority);
});

it('preserves application-defined placement before Authorize', function () {
    $app = TestApplication::boot(
        resolvingCallback: function (FoundationApplication $app): void {
            $app->afterResolving(HttpKernelContract::class, function ($kernel): void {
                $kernel->addToMiddlewarePriorityBefore(Authorize::class, ThrottleRouteRequests::class);
            });
        },
    );

    $kernel = $app->make(HttpKernelContract::class);
    $priority = $kernel->getMiddlewarePriority();
    $index = array_search(ThrottleRouteRequests::class, $priority, true);
    $authorizeIndex = array_search(Authorize::class, $priority, true);
    $authIndex = array_search(AuthenticatesRequests::class, $priority, true);

    expect($index)->toBeInt()
        ->and($authorizeIndex)->toBeInt()
        ->and($authIndex)->toBeInt()
        ->and($index)->toBe($authorizeIndex - 1)
        ->and($index)->toBeGreaterThan($authIndex)
        ->and(array_keys($priority, ThrottleRouteRequests::class, true))->toHaveCount(1);
});

it('preserves application-defined placement after Authorize', function () {
    $app = TestApplication::boot(
        resolvingCallback: function (FoundationApplication $app): void {
            $app->afterResolving(HttpKernelContract::class, function ($kernel): void {
                $kernel->addToMiddlewarePriorityAfter(Authorize::class, ThrottleRouteRequests::class);
            });
        },
    );

    $kernel = $app->make(HttpKernelContract::class);
    $priority = $kernel->getMiddlewarePriority();
    $index = array_search(ThrottleRouteRequests::class, $priority, true);
    $authorizeIndex = array_search(Authorize::class, $priority, true);

    expect($index)->toBeInt()
        ->and($authorizeIndex)->toBeInt()
        ->and($index)->toBe($authorizeIndex + 1)
        ->and(array_keys($priority, ThrottleRouteRequests::class, true))->toHaveCount(1)
        ->and($app->make(Router::class)->middlewarePriority)->toBe($priority);
});

it('appends the middleware when the anchor is absent from a custom priority list', function () {
    $app = TestApplication::boot(
        resolvingCallback: function (FoundationApplication $app): void {
            $app->afterResolving(HttpKernelContract::class, function ($kernel): void {
                $kernel->setMiddlewarePriority([
                    ThrottleRequests::class,
                    SubstituteBindings::class,
                ]);
            });
        },
    );

    $kernel = $app->make(HttpKernelContract::class);

    expect($kernel->getMiddlewarePriority())->toBe([
        ThrottleRequests::class,
        SubstituteBindings::class,
        ThrottleRouteRequests::class,
    ])->and($app->make(Router::class)->middlewarePriority)->toBe([
        ThrottleRequests::class,
        SubstituteBindings::class,
        ThrottleRouteRequests::class,
    ]);
});

it('inserts immediately after the anchor when the anchor is first in a custom priority list', function () {
    $app = TestApplication::boot(
        resolvingCallback: function (FoundationApplication $app): void {
            $app->afterResolving(HttpKernelContract::class, function ($kernel): void {
                $kernel->setMiddlewarePriority([
                    AuthenticatesRequests::class,
                    ThrottleRequests::class,
                    SubstituteBindings::class,
                ]);
            });
        },
    );

    $kernel = $app->make(HttpKernelContract::class);
    $expected = [
        AuthenticatesRequests::class,
        ThrottleRouteRequests::class,
        ThrottleRequests::class,
        SubstituteBindings::class,
    ];

    expect($kernel->getMiddlewarePriority())->toBe($expected)
        ->and($app->make(Router::class)->middlewarePriority)->toBe($expected);
});

it('falls back to the router priority list when the Foundation HTTP kernel is unavailable', function () {
    $container = new Container;
    $router = new Router(new Dispatcher($container), $container);
    $router->middlewarePriority = [
        AuthenticatesRequests::class,
        ThrottleRequests::class,
    ];

    MiddlewarePriority::register($container, $router);

    expect($router->middlewarePriority)->toBe([
        AuthenticatesRequests::class,
        ThrottleRouteRequests::class,
        ThrottleRequests::class,
    ]);

    MiddlewarePriority::register($container, $router);

    expect($router->middlewarePriority)->toBe([
        AuthenticatesRequests::class,
        ThrottleRouteRequests::class,
        ThrottleRequests::class,
    ]);

    $container->instance(HttpKernelContract::class, new stdClass);

    $secondRouter = new Router(new Dispatcher($container), $container);
    $secondRouter->middlewarePriority = [
        ThrottleRequests::class,
        SubstituteBindings::class,
    ];

    MiddlewarePriority::register($container, $secondRouter);

    expect($secondRouter->middlewarePriority)->toBe([
        ThrottleRequests::class,
        SubstituteBindings::class,
        ThrottleRouteRequests::class,
    ]);

    $thirdRouter = new Router(new Dispatcher($container), $container);
    $thirdRouter->middlewarePriority = [
        ThrottleRequests::class,
        ThrottleRouteRequests::class,
        SubstituteBindings::class,
    ];

    MiddlewarePriority::register($container, $thirdRouter);

    expect($thirdRouter->middlewarePriority)->toBe([
        ThrottleRequests::class,
        ThrottleRouteRequests::class,
        SubstituteBindings::class,
    ]);
});

it('does not register the middleware as global', function () {
    config()->set('route-throttler', [
        'defaults' => [
            'key' => 'ip',
            'max_attempts' => 60,
            'window_seconds' => 60,
            'response' => null,
        ],
        'throttlers' => [
            'limited' => ['max_attempts' => 1],
        ],
    ]);

    Route::get('/priority-unthrottled', fn () => 'free');
    Route::get('/priority-throttled', fn () => 'limited')->middleware('route-throttler:limited');

    $kernel = app(HttpKernelContract::class);

    expect($kernel->getGlobalMiddleware())->not->toContain(ThrottleRouteRequests::class);

    $this->get('/priority-unthrottled')->assertOk();
    $this->get('/priority-unthrottled')->assertOk();
    $this->get('/priority-unthrottled')->assertOk();

    $this->get('/priority-throttled')->assertOk();
    $this->get('/priority-throttled')->assertStatus(429);
});
