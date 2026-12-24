<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use P4scu41\RouteThrottler\Support\RouteIdentity;

it('uses the matched route name when the route is named', function () {
    $request = Request::create('http://example.test/users/42', 'GET');
    $route = new Route(['GET'], 'users/{user}', static fn () => null);
    $route->name('users.show');
    $request->setRouteResolver(static fn () => $route);

    expect(RouteIdentity::fromRequest($request))->toBe('users.show');
});

it('uses method and route URI for an unnamed matched route', function () {
    $request = Request::create('http://example.test/users/42', 'POST');
    $route = new Route(['POST'], 'users/{user}', static fn () => null);
    $request->setRouteResolver(static fn () => $route);

    expect(RouteIdentity::fromRequest($request))->toBe('POST|users/{user}');
});

it('falls back to method and request path when no route is available', function () {
    $request = Request::create('http://example.test/users/42', 'GET');

    expect(RouteIdentity::fromRequest($request))->toBe('GET|users/42');
});

it('canonicalizes HEAD requests to GET for route identity', function () {
    $request = Request::create('http://example.test/users/42', 'HEAD');
    $route = new Route(['GET'], 'users/{user}', static fn () => null);
    $request->setRouteResolver(static fn () => $route);

    expect(RouteIdentity::fromRequest($request))->toBe('GET|users/{user}');

    $requestWithoutRoute = Request::create('http://example.test/users/42', 'HEAD');

    expect(RouteIdentity::fromRequest($requestWithoutRoute))->toBe('GET|users/42');
});

it('ignores generated and trailing-dot route names from cached unnamed routes', function (string $routeName) {
    $request = Request::create('http://example.test/users/42', 'GET');
    $route = new Route(['GET'], 'users/{user}', static fn () => null);
    $route->name($routeName);
    $request->setRouteResolver(static fn () => $route);

    expect(RouteIdentity::fromRequest($request))->toBe('GET|users/{user}');
})->with([
    'generated route name' => 'generated::abc123',
    'prefixed generated route name' => 'admin.generated::abc123',
    'bare group prefix name' => 'admin.',
    'trailing-dot route name' => 'users.show.',
]);
