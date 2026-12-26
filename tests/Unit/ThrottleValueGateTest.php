<?php

declare(strict_types=1);

use Illuminate\Contracts\Container\Container;
use P4scu41\RouteThrottler\Support\MaxAttempts;
use P4scu41\RouteThrottler\Support\RouteOverrideMatcher;
use P4scu41\RouteThrottler\Support\ThrottleValueGate;
use P4scu41\RouteThrottler\Tests\Fixtures\AbstractKeyResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\FakeSanctumKey;
use P4scu41\RouteThrottler\Tests\Fixtures\NeedsDependencyKeyResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\NotAKeyResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\OtherKeyResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\PrivateConstructorKeyResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\TracksCallsKeyResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\TracksCallsMaxAttemptsResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\TracksCallsRateLimitResponse;
use P4scu41\RouteThrottler\Tests\Fixtures\TracksCallsRoutesResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\TracksCallsWindowSecondsResolver;
use P4scu41\RouteThrottler\Tests\Fixtures\UnboundDependency;

function throttleValueGate(bool $sanctumAvailable = true): ThrottleValueGate
{
    /** @var Container $container */
    $container = app();

    return new ThrottleValueGate(
        $container,
        new FakeSanctumKey($sanctumAvailable),
        new RouteOverrideMatcher,
    );
}

it('validates and normalizes accepted built-in values', function () {
    $normalized = throttleValueGate()->validateEntry([
        'key' => 'user',
        'max_attempts' => '10',
        'window_seconds' => '30',
        'response' => null,
        'routes' => null,
    ], 'entry');

    expect($normalized)->toBe([
        'key' => 'user',
        'max_attempts' => 10,
        'window_seconds' => 30,
        'response' => null,
        'routes' => null,
    ]);

    expect(throttleValueGate()->validateEntry(['key' => 'ip'], 'entry')['key'])->toBe('ip')
        ->and(throttleValueGate()->validateEntry(['key' => 'sanctum'], 'entry')['key'])->toBe('sanctum')
        ->and(throttleValueGate()->validateEntry(['max_attempts' => 1], 'entry')['max_attempts'])->toBe(1)
        ->and(throttleValueGate()->validateEntry(['max_attempts' => 60], 'entry')['max_attempts'])->toBe(60)
        ->and(throttleValueGate()->validateEntry(['max_attempts' => MaxAttempts::Unlimited], 'entry')['max_attempts'])->toBe(MaxAttempts::Unlimited)
        ->and(throttleValueGate()->validateEntry(['max_attempts' => 'unlimited'], 'entry')['max_attempts'])->toBe(MaxAttempts::Unlimited)
        ->and(throttleValueGate()->validateEntry(['window_seconds' => 1], 'entry')['window_seconds'])->toBe(1)
        ->and(throttleValueGate()->validateEntry(['routes' => []], 'entry')['routes'])->toBe([]);
});

it('accepts custom classes through reflection without instantiating them', function () {
    TracksCallsKeyResolver::$constructed = 0;

    $normalized = throttleValueGate()->validateEntry([
        'key' => TracksCallsKeyResolver::class,
        'max_attempts' => TracksCallsMaxAttemptsResolver::class,
        'window_seconds' => TracksCallsWindowSecondsResolver::class,
        'response' => TracksCallsRateLimitResponse::class,
        'routes' => TracksCallsRoutesResolver::class,
    ], 'entry');

    expect($normalized['key'])->toBe(TracksCallsKeyResolver::class)
        ->and($normalized['max_attempts'])->toBe(TracksCallsMaxAttemptsResolver::class)
        ->and($normalized['window_seconds'])->toBe(TracksCallsWindowSecondsResolver::class)
        ->and($normalized['response'])->toBe(TracksCallsRateLimitResponse::class)
        ->and($normalized['routes'])->toBe(TracksCallsRoutesResolver::class)
        ->and(TracksCallsKeyResolver::$constructed)->toBe(0);
});

it('accepts a class with constructor dependencies through reflection', function () {
    $normalized = throttleValueGate()->validateEntry([
        'key' => NeedsDependencyKeyResolver::class,
    ], 'entry');

    expect($normalized['key'])->toBe(NeedsDependencyKeyResolver::class);
});

it('accepts explicit container binding keys and resolves them over the class name', function () {
    $container = app();

    $container->bind('custom.key', TracksCallsKeyResolver::class);
    $container->bind(NotAKeyResolver::class, TracksCallsKeyResolver::class);
    $container->bind(OtherKeyResolver::class, UnboundDependency::class);

    expect(throttleValueGate()->validateEntry(['key' => 'custom.key'], 'entry')['key'])->toBe('custom.key')
        ->and(throttleValueGate()->validateEntry(['key' => NotAKeyResolver::class], 'entry')['key'])->toBe(NotAKeyResolver::class);

    expect(fn () => throttleValueGate()->validateEntry(['key' => OtherKeyResolver::class], 'entry'))
        ->toThrow(InvalidArgumentException::class);

    $container->bind('broken.key', function (): never {
        throw new RuntimeException('Unable to resolve');
    });

    expect(fn () => throttleValueGate()->validateEntry(['key' => 'broken.key'], 'entry'))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects invalid custom classes and non-instantiable classes', function (string $class, string $option) {
    expect(fn () => throttleValueGate()->validateEntry([$option => $class], 'entry'))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'abstract key resolver' => [AbstractKeyResolver::class, 'key'],
    'private constructor key resolver' => [PrivateConstructorKeyResolver::class, 'key'],
    'wrong contract for key' => [NotAKeyResolver::class, 'key'],
    'wrong contract for max attempts' => [NotAKeyResolver::class, 'max_attempts'],
    'wrong contract for window seconds' => [NotAKeyResolver::class, 'window_seconds'],
    'wrong contract for response' => [NotAKeyResolver::class, 'response'],
    'wrong contract for routes' => [NotAKeyResolver::class, 'routes'],
    'missing key class' => ['App\\Missing\\KeyResolver', 'key'],
    'missing max attempts class' => ['App\\Missing\\MaxAttemptsResolver', 'max_attempts'],
    'missing window seconds class' => ['App\\Missing\\WindowSecondsResolver', 'window_seconds'],
    'missing response class' => ['App\\Missing\\RateLimitResponse', 'response'],
    'missing routes class' => ['App\\Missing\\RoutesResolver', 'routes'],
]);

it('rejects invalid max attempts values', function (mixed $value) {
    expect(fn () => throttleValueGate()->validateEntry(['max_attempts' => $value], 'entry'))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'zero' => 0,
    'negative' => -10,
    'zero string' => '0',
    'negative string' => '-10',
    'signed positive string' => '+10',
    'leading zero' => '010',
    'decimal' => '10.5',
    'exponent' => '1e2',
    'uppercase exponent' => '1E2',
    'leading whitespace' => ' 10',
    'trailing whitespace' => '10 ',
    'padded whitespace' => "10\n",
    'empty string' => '',
    'non numeric string' => 'many',
    'float' => 10.5,
    'boolean' => true,
    'null' => null,
    'array' => [[10]],
    'object' => new stdClass,
]);

it('rejects invalid window seconds values', function (mixed $value) {
    expect(fn () => throttleValueGate()->validateEntry(['window_seconds' => $value], 'entry'))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'zero' => 0,
    'negative' => -10,
    'zero string' => '0',
    'negative string' => '-10',
    'signed positive string' => '+10',
    'leading zero' => '010',
    'decimal' => '10.5',
    'exponent' => '1e2',
    'upper exponent' => '1E2',
    'leading whitespace' => ' 10',
    'trailing whitespace' => '10 ',
    'empty string' => '',
    'non numeric string' => 'soon',
    'float' => 10.5,
    'boolean' => true,
    'null' => null,
    'array' => [[10]],
    'unlimited string' => 'unlimited',
    'enum unlimited' => MaxAttempts::Unlimited,
]);

it('rejects closures for numeric options', function () {
    $closure = fn (): int => 10;

    expect(fn () => throttleValueGate()->validateEntry(['max_attempts' => $closure], 'entry'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => throttleValueGate()->validateEntry(['window_seconds' => $closure], 'entry'))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects unlimited or invalid values for other options', function (string $option, mixed $value) {
    expect(fn () => throttleValueGate()->validateEntry([$option => $value], 'entry'))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'key unlimited string' => ['key', 'unlimited'],
    'key enum' => ['key', MaxAttempts::Unlimited],
    'key integer' => ['key', 5],
    'key null' => ['key', null],
    'key array' => ['key', []],
    'key closure' => ['key', fn (): string => 'ip'],
    'key invalid string' => ['key', 'unknown'],
    'response unlimited string' => ['response', 'unlimited'],
    'response enum' => ['response', MaxAttempts::Unlimited],
    'response empty string' => ['response', ''],
    'response array' => ['response', []],
    'response closure' => ['response', fn (): string => 'response'],
    'response object' => ['response', new stdClass],
    'routes unlimited string' => ['routes', 'unlimited'],
    'routes enum' => ['routes', MaxAttempts::Unlimited],
    'routes empty string' => ['routes', ''],
    'routes scalar' => ['routes', 5],
    'routes closure' => ['routes', fn (): array => []],
    'routes object' => ['routes', new stdClass],
]);

it('rejects unknown entry options and routes outside base entries', function (array $entry, bool $allowRoutes, string $path) {
    expect(fn () => throttleValueGate()->validateEntry($entry, $path, allowRoutes: $allowRoutes))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'unknown option' => [['unknown' => true], true, 'entry'],
    'numeric option' => [[0 => 'ip'], true, 'entry'],
    'routes null in defaults' => [['routes' => null], false, 'defaults'],
    'routes map in defaults' => [['routes' => ['users' => [['max_attempts' => 1]]]], false, 'defaults'],
    'routes custom resolver in defaults' => [['routes' => TracksCallsRoutesResolver::class], false, 'defaults'],
]);

it('rejects invalid static route override maps and nested routes keys', function (array $routes) {
    expect(fn () => throttleValueGate()->validateEntry(['routes' => $routes], 'entry'))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'invalid key' => [['users/[' => [['max_attempts' => 1]]]],
    'at-prefixed single segment uri' => [['@me' => [['max_attempts' => 1]]]],
    'leading dot single segment uri' => [['.well-known' => [['max_attempts' => 1]]]],
    'repeated dot single segment uri' => [['foo..bar' => [['max_attempts' => 1]]]],
    'trailing dot single segment uri' => [['foo.' => [['max_attempts' => 1]]]],
    'invalid root method token punctuation' => [['M@_/' => [['max_attempts' => 1]]]],
    'empty override list' => [['users' => []]],
    'single override entry with unknown option' => [['users' => ['unknown' => true]]],
    'single override entry with nested routes' => [['users' => ['routes' => null]]],
    'scalar override value' => [['users' => 'bad']],
    'list containing scalar' => [['users' => ['bad']]],
    'override nested routes null' => [['users' => [['routes' => null]]]],
    'override nested routes map' => [['users' => [['routes' => ['a' => [['max_attempts' => 1]]]]]]],
    'override unknown option' => [['users' => [['unknown' => true]]]],
]);

it('normalizes a single route override entry to a one-entry list', function () {
    $normalized = throttleValueGate()->validateEntry([
        'routes' => ['users.show' => ['max_attempts' => '2']],
    ], 'entry', allowRoutes: true);

    expect($normalized['routes'])->toBe(['users.show' => [['max_attempts' => 2]]]);
});

it('validates static route override entries through the gate', function () {
    $normalized = throttleValueGate()->validateEntry([
        'routes' => [
            'example.com:admin.users.index' => [
                ['max_attempts' => '5', 'window_seconds' => '30'],
            ],
            'POST_users/{user}' => [
                ['response' => TracksCallsRateLimitResponse::class],
                ['max_attempts' => MaxAttempts::Unlimited],
            ],
            '[::1]:users' => [
                ['key' => 'user'],
            ],
        ],
    ], 'entry');

    expect($normalized['routes'])->toEqual([
        'example.com:admin.users.index' => [
            ['max_attempts' => 5, 'window_seconds' => 30],
        ],
        'POST_users/{user}' => [
            ['response' => TracksCallsRateLimitResponse::class],
            ['max_attempts' => MaxAttempts::Unlimited],
        ],
        '[::1]:users' => [
            ['key' => 'user'],
        ],
    ]);
});

it('normalizes domain-qualified route override hosts and rejects normalized duplicates', function () {
    $normalized = throttleValueGate()->validateEntry([
        'routes' => [
            'Example.COM:Admin.Users.Index' => [
                ['max_attempts' => 2],
            ],
            '[2001:DB8::1]:GET_files/{name}.{ext}' => [
                ['max_attempts' => 3],
            ],
        ],
    ], 'entry');

    expect($normalized['routes'])->toBe([
        'example.com:Admin.Users.Index' => [
            ['max_attempts' => 2],
        ],
        '[2001:db8::1]:GET_files/{name}.{ext}' => [
            ['max_attempts' => 3],
        ],
    ]);

    expect(fn () => throttleValueGate()->validateEntry([
        'routes' => [
            'Example.COM:users' => [['max_attempts' => 1]],
            'example.com:users' => [['max_attempts' => 2]],
        ],
    ], 'entry'))->toThrow(InvalidArgumentException::class, 'duplicate route override key');
});

it('accepts root and embedded-parameter route uris through static overrides', function () {
    $normalized = throttleValueGate()->validateEntry([
        'routes' => [
            '/' => [['max_attempts' => 1]],
            'GET_/' => [['max_attempts' => 2]],
            'MKCOL_/' => [['max_attempts' => 3]],
            'M-SEARCH_/' => [['max_attempts' => 4]],
            'M2_/' => [['max_attempts' => 5]],
            '.well-known/openid-configuration' => [['max_attempts' => 6]],
            'users/{user}.json' => [['max_attempts' => 7]],
            'files/{name}.{ext}' => [['max_attempts' => 8]],
            'post-{id}' => [['max_attempts' => 9]],
            '@{username}' => [['max_attempts' => 10]],
        ],
    ], 'entry');

    expect(array_keys($normalized['routes']))->toBe([
        '/',
        'GET_/',
        'MKCOL_/',
        'M-SEARCH_/',
        'M2_/',
        '.well-known/openid-configuration',
        'users/{user}.json',
        'files/{name}.{ext}',
        'post-{id}',
        '@{username}',
    ]);
});

it('requires sanctum availability only when requested by the caller', function () {
    $gate = throttleValueGate(sanctumAvailable: false);

    expect($gate->validateEntry(['key' => 'sanctum'], 'entry'))->toBe(['key' => 'sanctum'])
        ->and(fn () => $gate->validateEntry(['key' => 'sanctum'], 'entry', requireSanctumAvailability: true))
        ->toThrow(InvalidArgumentException::class);
});
