<?php

declare(strict_types=1);

use P4scu41\RouteThrottler\Support\BucketKey;

it('builds base bucket keys from hashed unambiguous components', function () {
    $components = ['registration', 1, 'example.com', 'ip', '203.0.113.9'];
    $expected = 'route-throttler:'.hash('sha1', json_encode($components, JSON_THROW_ON_ERROR));

    $key = BucketKey::base(
        throttler: 'registration',
        bucketIndex: 1,
        host: 'example.com',
        keyStrategy: 'ip',
        identifier: '203.0.113.9',
    );

    expect($key)->toBe($expected)
        ->and($key)->not->toContain('203.0.113.9')
        ->and($key)->not->toContain('example.com')
        ->and($key)->not->toContain('registration');
});

it('includes every base bucket component in the hash', function () {
    $base = BucketKey::base('login', 1, 'example.com', 'ip', '203.0.113.9');

    expect(BucketKey::base('other', 1, 'example.com', 'ip', '203.0.113.9'))->not->toBe($base)
        ->and(BucketKey::base('login', 2, 'example.com', 'ip', '203.0.113.9'))->not->toBe($base)
        ->and(BucketKey::base('login', 1, 'other.example.com', 'ip', '203.0.113.9'))->not->toBe($base)
        ->and(BucketKey::base('login', 1, 'example.com', 'user', '203.0.113.9'))->not->toBe($base)
        ->and(BucketKey::base('login', 1, 'example.com', 'ip', '203.0.113.10'))->not->toBe($base)
        ->and(BucketKey::base('login', 1, 'example.com', 'ip', '203.0.113.9'))->toBe($base);
});

it('serializes components unambiguously before hashing', function () {
    expect(BucketKey::hash(['ab', 'c']))->not->toBe(BucketKey::hash(['a', 'bc']))
        ->and(BucketKey::hash(['a:b', 'c']))->not->toBe(BucketKey::hash(['a', 'b:c']))
        ->and(BucketKey::hash([1]))->not->toBe(BucketKey::hash(['1']))
        ->and(BucketKey::encode(['ab', 'c']))->toBe('["ab","c"]');
});

it('builds keys for non-UTF-8 identifiers without collisions', function () {
    $first = BucketKey::base('login', 1, 'example.com', 'custom:resolver', "\xB1");
    $second = BucketKey::base('login', 1, 'example.com', 'custom:resolver', "\xB2");

    expect($first)->toBe(BucketKey::base('login', 1, 'example.com', 'custom:resolver', "\xB1"))
        ->and($first)->not->toBe($second)
        ->and(BucketKey::hash(["a\xB1", 'b']))->not->toBe(BucketKey::hash(['a', "\xB1b"]))
        ->and($first)->toStartWith('route-throttler:')
        ->and(strlen($first))->toBe(strlen('route-throttler:') + 40)
        ->and($first)->not->toContain("\xB1");
});

it('does not leak raw custom identifiers into bucket keys', function () {
    $key = BucketKey::base('api', 1, 'example.com', 'custom:App\\TenantKeyResolver', 'secret-user-123');

    expect($key)->toStartWith('route-throttler:')
        ->and(strlen($key))->toBe(strlen('route-throttler:') + 40)
        ->and($key)->not->toContain('secret-user-123')
        ->and($key)->not->toContain('TenantKeyResolver');
});

it('builds route-override bucket keys from hashed unambiguous components including route identity', function () {
    $components = ['admin', '1.0', 'example.com', 'admin.users.index', 'user', '42'];
    $expected = 'route-throttler:'.hash('sha1', json_encode($components, JSON_THROW_ON_ERROR));

    $key = BucketKey::routeOverride(
        throttler: 'admin',
        bucketIndex: '1.0',
        host: 'example.com',
        routeIdentity: 'admin.users.index',
        keyStrategy: 'user',
        identifier: '42',
    );

    expect($key)->toBe($expected)
        ->and($key)->not->toBe(BucketKey::base('admin', '1.0', 'example.com', 'user', '42'))
        ->and($key)->not->toBe(BucketKey::routeOverride('admin', '1.0', 'example.com', 'admin.users.show', 'user', '42'))
        ->and($key)->not->toBe(BucketKey::routeOverride('admin', '1.1', 'example.com', 'admin.users.index', 'user', '42'))
        ->and($key)->not->toBe(BucketKey::routeOverride('admin', '1.0', 'other.example.com', 'admin.users.index', 'user', '42'))
        ->and($key)->not->toContain('42')
        ->and($key)->not->toContain('admin.users.index')
        ->and($key)->not->toContain('example.com');
});
