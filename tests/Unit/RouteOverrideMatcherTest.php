<?php

declare(strict_types=1);

use P4scu41\RouteThrottler\Support\RouteOverrideMatcher;

function routeOverrideMatcher(): RouteOverrideMatcher
{
    return new RouteOverrideMatcher;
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
