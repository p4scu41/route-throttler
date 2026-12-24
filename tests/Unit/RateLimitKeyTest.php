<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User;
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

it('resolves user identifiers and falls back to the request ip for guests', function () {
    $request = Request::create(
        'http://example.test/path',
        'GET',
        server: ['REMOTE_ADDR' => '203.0.113.20'],
    );

    expect(RateLimitKey::identifier('user', $request))->toBe('203.0.113.20');

    $user = new User;
    $user->forceFill(['id' => 77]);
    $request->setUserResolver(fn () => $user);

    expect(RateLimitKey::identifier('user', $request))->toBe('77');
});

it('resolves sanctum token, user, and guest identifiers through the fallback chain', function (mixed $token, string $expected) {
    $request = Request::create(
        'http://example.test/path',
        'GET',
        server: ['REMOTE_ADDR' => '203.0.113.21'],
    );

    expect(RateLimitKey::identifier('sanctum', $request))->toBe('ip:203.0.113.21');

    $user = new class($token)
    {
        public function __construct(private readonly mixed $token) {}

        public function getAuthIdentifier(): mixed
        {
            return 88;
        }

        public function currentAccessToken(): mixed
        {
            return $this->token;
        }
    };

    $request->setUserResolver(fn () => $user);

    expect(RateLimitKey::identifier('sanctum', $request))->toBe($expected);
})->with([
    'persisted token' => [
        new class
        {
            public function getKey(): mixed
            {
                return 123;
            }
        },
        'token:123',
    ],
    'null token key' => [
        new class
        {
            public function getKey(): mixed
            {
                return null;
            }
        },
        'user:88',
    ],
    'empty token key' => [
        new class
        {
            public function getKey(): mixed
            {
                return '';
            }
        },
        'user:88',
    ],
    'token without key method' => [new class {}, 'user:88'],
    'missing current access token' => [null, 'user:88'],
]);

it('falls back to the user identifier when a sanctum user lacks currentAccessToken', function () {
    $request = Request::create('http://example.test/path', 'GET');
    $user = new User;
    $user->forceFill(['id' => 99]);
    $request->setUserResolver(fn () => $user);

    expect(RateLimitKey::identifier('sanctum', $request))->toBe('user:99');
});

it('falls back to the request ip when an authenticated user has no identifier', function (mixed $identifier) {
    $request = Request::create(
        'http://example.test/path',
        'GET',
        server: ['REMOTE_ADDR' => '203.0.113.22'],
    );
    $user = new class($identifier)
    {
        public function __construct(private readonly mixed $identifier) {}

        public function getAuthIdentifier(): mixed
        {
            return $this->identifier;
        }

        public function currentAccessToken(): mixed
        {
            return null;
        }
    };
    $request->setUserResolver(fn () => $user);

    expect(RateLimitKey::identifier('user', $request))->toBe('203.0.113.22')
        ->and(RateLimitKey::identifier('sanctum', $request))->toBe('ip:203.0.113.22');
})->with([
    'null identifier' => [null],
    'empty string identifier' => [''],
]);
