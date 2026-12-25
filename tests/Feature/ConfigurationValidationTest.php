<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Foundation\Http\Kernel as FoundationKernel;
use Illuminate\Routing\Router;
use P4scu41\RouteThrottler\Http\Middleware\ThrottleRouteRequests;
use P4scu41\RouteThrottler\Tests\Support\TestApplication;

it('runs boot validation in web and console contexts before the console publishing guard', function (bool $runningInConsole) {
    expect(fn () => TestApplication::boot(
        [
            'throttlers' => [
                'broken' => ['max_attempts' => 0],
            ],
        ],
        runningInConsole: $runningInConsole,
    ))->toThrow(
        InvalidArgumentException::class,
        'route-throttler.throttlers.broken.max_attempts',
    );
})->with([
    'web context' => false,
    'console context' => true,
]);

it('boots valid configuration and registers middleware integration in a web context', function () {
    $app = TestApplication::boot(
        [
            'throttlers' => [
                'web-valid' => ['max_attempts' => 1],
            ],
        ],
        runningInConsole: false,
    );

    $router = $app->make(Router::class);
    $kernel = $app->make(HttpKernelContract::class);

    expect($router->getMiddleware())->toMatchArray([
        'route-throttler' => ThrottleRouteRequests::class,
    ])->and($kernel)->toBeInstanceOf(FoundationKernel::class);

    if (! $kernel instanceof FoundationKernel) {
        return;
    }

    $priority = $kernel->getMiddlewarePriority();
    $index = array_search(ThrottleRouteRequests::class, $priority, true);
    $anchorIndex = array_search(AuthenticatesRequests::class, $priority, true);

    expect($index)->toBeInt()
        ->and($anchorIndex)->toBeInt()
        ->and($index)->toBe($anchorIndex + 1);
});

it('rejects normalized duplicate domain-qualified route override keys during boot', function () {
    expect(fn () => TestApplication::boot([
        'throttlers' => [
            'duplicate' => [
                'routes' => [
                    'Example.COM:users' => [
                        ['max_attempts' => 1],
                    ],
                    'example.com:users' => [
                        ['max_attempts' => 2],
                    ],
                ],
            ],
        ],
    ]))->toThrow(InvalidArgumentException::class, 'duplicate route override key');
});
