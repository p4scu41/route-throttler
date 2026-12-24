<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use P4scu41\RouteThrottler\Support\RouteOverrideMatcher;

function routeOverrideMatcher(): RouteOverrideMatcher
{
    return new RouteOverrideMatcher;
}

function routeOverrideMatcherRequest(
    string $method,
    string $url,
    string $routeUri,
    ?string $routeName = null,
): Request {
    $request = Request::create($url, $method);
    $route = new Route([$method], $routeUri, static fn () => null);

    if ($routeName !== null) {
        $route->name($routeName);
    }

    $request->setRouteResolver(static fn () => $route);

    return $request;
}

it('accepts every documented static route override key form', function (string $key) {
    routeOverrideMatcher()->validateKey($key);

    expect(true)->toBeTrue();
})->with([
    'route name' => 'admin.users.index',
    'route name with hyphen and underscore' => 'admin_user.show-item',
    'route name with digits' => 'api.v2.users',
    'method and uri' => 'POST_users',
    'method and parameterized uri' => 'POST_users/{user}',
    'method and nested uri' => 'GET_parent/test2',
    'root route uri' => '/',
    'method qualified root route uri' => 'GET_/',
    'method qualified root route with hyphenated method' => 'M-SEARCH_/',
    'method qualified root route with digits' => 'M2_/',
    'uri only' => 'users',
    'uri with parameter' => 'users/{user}',
    'uri with optional parameter' => 'users/{user?}',
    'uri with group prefix' => 'parent/test2',
    'uri with literal punctuation' => 'api/v1.0/health-check_~status',
    'uri with leading dot segment' => '.well-known/openid-configuration',
    'uri with embedded parameter suffix' => 'users/{user}.json',
    'uri with multiple embedded parameters' => 'files/{name}.{ext}',
    'uri with embedded parameter hyphen' => 'post-{id}',
    'uri with parameter prefix' => '@{username}',
    'domain qualified route name' => 'example.com:admin.users.index',
    'domain qualified method and uri' => 'example.com:POST_users',
    'domain qualified uri' => 'sub.example.com:users/{user}',
    'domain qualified localhost' => 'localhost:users',
    'bracketed ipv6 domain qualified' => '[::1]:users',
    'bracketed ipv6 route name' => '[2001:db8::1]:api.users.show',
    'syntax only unregistered route and host' => 'other-host.example:never.registered/{item}',
]);

it('normalizes domain-qualified override keys to lowercase hosts', function (string $key, string $normalized) {
    expect(routeOverrideMatcher()->normalizeKey($key))->toBe($normalized);
})->with([
    'mixed case host' => ['Example.COM:Admin.Users.Index', 'example.com:Admin.Users.Index'],
    'uppercase host with method uri' => ['EXAMPLE.COM:GET_users/{user}', 'example.com:GET_users/{user}'],
    'uppercase ipv6 host' => ['[2001:DB8::1]:GET_users', '[2001:db8::1]:GET_users'],
    'domain agnostic route name keeps case' => ['Admin.Users.Index', 'Admin.Users.Index'],
    'domain agnostic uri keeps case' => ['API/Users/{User}', 'API/Users/{User}'],
]);

it('rejects malformed static route override keys', function (string $key) {
    expect(fn () => routeOverrideMatcher()->validateKey($key))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'empty key' => '',
    'whitespace only' => ' ',
    'internal whitespace' => 'admin users',
    'trailing whitespace' => 'users ',
    'leading whitespace' => ' users',
    'trailing newline' => "users\n",
    'leading slash' => '/users',
    'trailing slash' => 'users/',
    'empty uri segment' => 'users//{user}',
    'empty route name dot segment' => 'admin..users',
    'leading dot route name' => '.admin',
    'leading dot single segment uri' => '.well-known',
    'trailing dot route name' => 'admin.',
    'trailing dot single segment uri' => 'foo.',
    'repeated dot single segment uri' => 'foo..bar',
    'bare dot route name' => '.',
    'invalid route name character' => 'admin@users',
    'at-prefixed single segment uri' => '@me',
    'invalid method token character' => 'P@ST_users',
    'invalid root method token punctuation' => 'M@_/',
    'underscore root method token' => 'M_SEARCH_/',
    'invalid uri segment character' => 'users/$id',
    'invalid uri percent encoding' => 'users/%20',
    'invalid parameter name start' => 'users/{1user}',
    'invalid parameter name hyphen' => 'users/{user-name}',
    'empty parameter placeholder' => 'users/{}',
    'unclosed parameter placeholder' => 'users/{user',
    'colon in uri route component' => 'example.com:users:edit',
    'empty host' => ':users',
    'empty route component after host' => 'example.com:',
    'empty route component after ipv6 host' => '[::1]:',
    'double colon route key' => 'admin::users',
    'lowercase root method' => 'get_/',
    'root with trailing path' => '/users',
    'malformed embedded parameter' => 'users/{1user}.json',
    'unclosed embedded parameter' => 'files/{name.{ext}',
    'host with underscore' => 'example_com:users',
    'host with empty label' => 'example..com:users',
    'host with leading hyphen label' => '-example.com:users',
    'host with trailing hyphen label' => 'example-.com:users',
    'host with trailing dot' => 'example.com.:users',
    'host with bracket characters' => 'exa[mple.com:users',
    'ipv6 host without brackets' => '::1:users',
    'ipv6 host missing closing bracket' => '[::1:users',
    'ipv6 host without colon to route' => '[::1]',
    'empty ipv6 host' => '[]:users',
    'invalid bracketed ipv6 host' => '[not-ipv6]:users',
    'ipv4 in brackets is not ipv6' => '[127.0.0.1]:users',
]);

it('accepts a non-empty list of override arrays', function (array $overrideList) {
    routeOverrideMatcher()->validateOverrideList($overrideList);

    expect(true)->toBeTrue();
})->with([
    'single entry' => [[['max_attempts' => 1]]],
    'multiple entries' => [[['max_attempts' => 1], ['key' => 'user']]],
    'empty entry inherits values' => [[[]]],
]);

it('rejects invalid route override list structures', function (mixed $value) {
    expect(fn () => routeOverrideMatcher()->validateOverrideList($value))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'empty list' => [[]],
    'single entry not wrapped in list' => [['max_attempts' => 1]],
    'scalar' => ['bad'],
    'null' => [null],
    'list with scalar' => [['bad']],
    'list with null' => [[null]],
    'list with mixed entries' => [[['max_attempts' => 1], 'bad']],
]);

it('matches route overrides using domain-qualified-first precedence', function () {
    $request = routeOverrideMatcherRequest('GET', 'http://example.test/users/42', 'users/{user}', 'users.show');
    $routes = [
        'users.show' => [['marker' => 'route-name']],
        'GET_users/{user}' => [['marker' => 'method-uri']],
        'users/{user}' => [['marker' => 'uri']],
        'example.test:users.show' => [['marker' => 'domain-route-name']],
        'example.test:GET_users/{user}' => [['marker' => 'domain-method-uri']],
        'example.test:users/{user}' => [['marker' => 'domain-uri']],
    ];

    $expected = [
        ['example.test:users.show', 'domain-route-name'],
        ['example.test:GET_users/{user}', 'domain-method-uri'],
        ['example.test:users/{user}', 'domain-uri'],
        ['users.show', 'route-name'],
        ['GET_users/{user}', 'method-uri'],
        ['users/{user}', 'uri'],
    ];

    foreach ($expected as [$matchedKey, $marker]) {
        $match = routeOverrideMatcher()->match($routes, $request);

        expect($match)->toBe([['marker' => $marker]]);

        unset($routes[$matchedKey]);
    }

    expect(routeOverrideMatcher()->match($routes, $request))->toBeNull();
});

it('matches GET_ overrides for HEAD requests with HEAD_ precedence at both levels', function () {
    $request = routeOverrideMatcherRequest('HEAD', 'http://example.test/users/42', 'users/{user}', 'users.show');
    $routes = [
        'users.show' => [['marker' => 'route-name']],
        'HEAD_users/{user}' => [['marker' => 'head-method-uri']],
        'GET_users/{user}' => [['marker' => 'get-method-uri']],
        'users/{user}' => [['marker' => 'uri']],
        'example.test:users.show' => [['marker' => 'domain-route-name']],
        'example.test:HEAD_users/{user}' => [['marker' => 'domain-head-method-uri']],
        'example.test:GET_users/{user}' => [['marker' => 'domain-get-method-uri']],
        'example.test:users/{user}' => [['marker' => 'domain-uri']],
    ];

    $expected = [
        ['example.test:users.show', 'domain-route-name'],
        ['example.test:HEAD_users/{user}', 'domain-head-method-uri'],
        ['example.test:GET_users/{user}', 'domain-get-method-uri'],
        ['example.test:users/{user}', 'domain-uri'],
        ['users.show', 'route-name'],
        ['HEAD_users/{user}', 'head-method-uri'],
        ['GET_users/{user}', 'get-method-uri'],
        ['users/{user}', 'uri'],
    ];

    foreach ($expected as [$matchedKey, $marker]) {
        $match = routeOverrideMatcher()->match($routes, $request);

        expect($match)->toBe([['marker' => $marker]]);

        unset($routes[$matchedKey]);
    }

    expect(routeOverrideMatcher()->match($routes, $request))->toBeNull();
});

it('matches a GET_ override for a HEAD request on a GET route', function () {
    $request = Request::create('http://example.test/users/42', 'HEAD');
    $route = new Route(['GET'], 'users/{user}', static fn () => null);
    $request->setRouteResolver(static fn () => $route);

    expect(routeOverrideMatcher()->match([
        'GET_users/{user}' => [['max_attempts' => 1]],
    ], $request))->toBe([['max_attempts' => 1]]);
});

it('matches route overrides by domain-qualified name, METHOD_uri, and URI independently', function (string $key) {
    $request = routeOverrideMatcherRequest('POST', 'http://Example.TEST.:8080/users/42', 'users/{user}', 'users.store');

    expect(routeOverrideMatcher()->match([$key => [['max_attempts' => 1]]], $request))
        ->toBe([['max_attempts' => 1]]);
})->with([
    'domain qualified route name' => 'example.test:users.store',
    'domain qualified method and uri' => 'example.test:POST_users/{user}',
    'domain qualified uri' => 'example.test:users/{user}',
    'route name' => 'users.store',
    'method and uri' => 'POST_users/{user}',
    'uri' => 'users/{user}',
]);

it('matches group-prefixed route URIs and ignores unprefixed keys', function () {
    $request = routeOverrideMatcherRequest('GET', 'http://example.test/parent/test2', 'parent/test2');

    expect(routeOverrideMatcher()->match([
        'test2' => [['marker' => 'unprefixed']],
        'parent/test2' => [['marker' => 'prefixed']],
    ], $request))->toBe([['marker' => 'prefixed']]);

    expect(routeOverrideMatcher()->match([
        'test2' => [['marker' => 'unprefixed']],
    ], $request))->toBeNull();
});

it('matches bracketed IPv6 hosts exactly and falls back to domain-agnostic keys', function () {
    $request = routeOverrideMatcherRequest('GET', 'http://[::1]/users', 'users');

    expect(routeOverrideMatcher()->match([
        '[::1]:users' => [['marker' => 'ipv6']],
        'users' => [['marker' => 'agnostic']],
    ], $request))->toBe([['marker' => 'ipv6']]);

    $otherHost = routeOverrideMatcherRequest('GET', 'http://[2001:db8::1]/users', 'users');

    expect(routeOverrideMatcher()->match([
        '[::1]:users' => [['marker' => 'ipv6']],
        'users' => [['marker' => 'agnostic']],
    ], $otherHost))->toBe([['marker' => 'agnostic']]);
});

it('falls back from a domain-qualified key to the domain-agnostic key on another host', function () {
    $routes = [
        'example.test:users.show' => [['marker' => 'domain-name']],
        'users.show' => [['marker' => 'agnostic-name']],
    ];

    $sameHost = routeOverrideMatcherRequest('GET', 'http://example.test/users/42', 'users/{user}', 'users.show');
    $otherHost = routeOverrideMatcherRequest('GET', 'http://other.test/users/42', 'users/{user}', 'users.show');

    expect(routeOverrideMatcher()->match($routes, $sameHost))->toBe([['marker' => 'domain-name']])
        ->and(routeOverrideMatcher()->match($routes, $otherHost))->toBe([['marker' => 'agnostic-name']]);
});

it('validates every key and list in a static routes map', function () {
    $matcher = new RouteOverrideMatcher;

    $matcher->validateRoutesMap([
        'admin.users.index' => [['max_attempts' => 1]],
        'example.com:POST_users/{user}' => [['max_attempts' => 2], ['window_seconds' => 30]],
        '[::1]:users' => [[]],
    ]);

    expect(fn () => $matcher->validateRoutesMap([
        'valid' => [['max_attempts' => 1]],
        'invalid key' => [['max_attempts' => 1]],
    ]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $matcher->validateRoutesMap([
            'valid' => [],
        ]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $matcher->validateRoutesMap([
            'Example.COM:users' => [['max_attempts' => 1]],
            'example.com:users' => [['max_attempts' => 2]],
        ]))->toThrow(InvalidArgumentException::class, 'duplicate route override key')
        ->and(fn () => $matcher->validateRoutesMap([
            '[2001:DB8::1]:users' => [['max_attempts' => 1]],
            '[2001:db8::1]:users' => [['max_attempts' => 2]],
        ]))->toThrow(InvalidArgumentException::class, 'duplicate route override key');
});
