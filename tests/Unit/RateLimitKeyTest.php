<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Support\RateLimitKey;

it('resolves the ip identifier from the request ip', function () {
    $request = Request::create(
        'http://example.test/path',
        'GET',
        server: ['REMOTE_ADDR' => '203.0.113.9'],
    );

    expect(RateLimitKey::strategy('ip'))->toBe('ip')
        ->and(RateLimitKey::identifier('ip', $request))->toBe($request->ip())
        ->and(RateLimitKey::identifier('ip', $request))->toBe('203.0.113.9');
});

it('maps configured key values to key strategy components', function (string $configuredKey, string $expected) {
    expect(RateLimitKey::strategy($configuredKey))->toBe($expected);
})->with([
    'ip' => ['ip', 'ip'],
    'user' => ['user', 'user'],
    'sanctum' => ['sanctum', 'sanctum'],
    'custom resolver class' => ['App\\RouteThrottling\\TenantKeyResolver', 'custom:App\\RouteThrottling\\TenantKeyResolver'],
    'custom container binding' => ['tenant.key', 'custom:tenant.key'],
]);
