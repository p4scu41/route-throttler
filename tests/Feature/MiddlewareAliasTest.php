<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use P4scu41\RouteThrottler\Http\Middleware\ThrottleRouteRequests;
use Symfony\Component\HttpFoundation\Response;

it('registers the route-throttler middleware alias through the router', function () {
    /** @var Router $router */
    $router = app(Router::class);

    expect($router->getMiddleware())->toMatchArray([
        'route-throttler' => ThrottleRouteRequests::class,
    ]);
});

it('runs a route using the route-throttler alias with a valid throttler name', function () {
    config()->set('route-throttler.throttlers', [
        'registration' => ['max_attempts' => 5, 'window_seconds' => 120],
    ]);

    Route::get('/route-throttler-valid', function () {
        return 'valid';
    })->middleware('route-throttler:registration');

    $this->get('/route-throttler-valid')
        ->assertOk()
        ->assertSee('valid');
});

it('rejects invalid middleware parameters before the route handler runs', function (string $middleware, string $message) {
    $handlerRan = false;

    Route::get('/route-throttler-invalid', function () use (&$handlerRan) {
        $handlerRan = true;

        return 'invalid';
    })->middleware($middleware);

    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/route-throttler-invalid'))
        ->toThrow(InvalidArgumentException::class, $message)
        ->and($handlerRan)->toBeFalse();
})->with([
    'missing throttler name' => ['route-throttler', 'requires a throttler name'],
    'empty throttler name' => ['route-throttler:', 'requires a throttler name'],
    'unknown throttler name' => ['route-throttler:missing', 'Unknown throttler [missing]'],
    'case sensitive throttler name' => ['route-throttler:LOGIN', 'Unknown throttler [LOGIN]'],
    'extra middleware parameter' => ['route-throttler:login,extra', 'only one throttler name parameter'],
    'dot in middleware throttler name' => ['route-throttler:login.name', 'names must match'],
    'comma in middleware throttler name' => ['route-throttler:login,name', 'only one throttler name parameter'],
    'colon in middleware throttler name' => ['route-throttler:login:name', 'names must match'],
]);

it('rejects malformed middleware throttler names in direct invocation', function (string $name) {
    $middleware = app(ThrottleRouteRequests::class);
    $request = Request::create('/direct', 'GET');
    $nextCalled = false;
    $next = function (Request $request) use (&$nextCalled): Response {
        $nextCalled = true;

        return new Response('ok');
    };

    expect(fn () => $middleware->handle($request, $next, $name))
        ->toThrow(InvalidArgumentException::class)
        ->and($nextCalled)->toBeFalse();
})->with([
    'dot' => 'login.name',
    'comma' => 'login,name',
    'colon' => 'login:name',
    'slash' => 'login/name',
    'space' => 'login name',
    'newline' => "login\n",
]);

it('rejects missing and extra direct middleware parameters before calling next', function () {
    $middleware = app(ThrottleRouteRequests::class);
    $request = Request::create('/direct', 'GET');
    $nextCalled = false;
    $next = function (Request $request) use (&$nextCalled): Response {
        $nextCalled = true;

        return new Response('ok');
    };

    expect(fn () => $middleware->handle($request, $next))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $middleware->handle($request, $next, 'login', 'extra'))
        ->toThrow(InvalidArgumentException::class)
        ->and($nextCalled)->toBeFalse();
});

it('delegates to next for a valid direct middleware invocation', function () {
    config()->set('route-throttler.throttlers', [
        'login' => ['max_attempts' => 3],
    ]);

    $middleware = app(ThrottleRouteRequests::class);
    $request = Request::create('/direct', 'GET');
    $nextCalled = false;
    $next = function (Request $request) use (&$nextCalled): Response {
        $nextCalled = true;

        return new Response('delegated');
    };

    $response = $middleware->handle($request, $next, 'login');

    expect($response->getContent())->toBe('delegated')
        ->and($nextCalled)->toBeTrue();
});

it('looks up throttlers with direct case-sensitive array access', function () {
    config()->set('route-throttler.throttlers', [
        'CaseSensitive' => ['max_attempts' => 1],
    ]);

    Route::get('/case-sensitive-valid', fn () => 'ok')
        ->middleware('route-throttler:CaseSensitive');
    Route::get('/case-sensitive-invalid', fn () => 'bad')
        ->middleware('route-throttler:casesensitive');

    $this->get('/case-sensitive-valid')->assertOk();

    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/case-sensitive-invalid'))
        ->toThrow(InvalidArgumentException::class, 'Unknown throttler [casesensitive]');
});
