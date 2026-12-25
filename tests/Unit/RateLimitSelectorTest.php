<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
use Illuminate\Support\Carbon;
use P4scu41\RouteThrottler\Support\BucketKey;
use P4scu41\RouteThrottler\Support\RateLimitSelector;

it('selects the first exceeded bucket as blocking and uses the longest lockout for retry after', function () {
    $this->freezeTime();

    $limiter = new RateLimiter(new Repository(new ArrayStore));
    $limiter->hit('first', 30);
    $limiter->hit('second', 120);
    $limiter->hit('third', 60);

    $selection = (new RateLimitSelector)->select([
        ['key' => 'first', 'maxAttempts' => 2, 'windowSeconds' => 30, 'response' => 'FirstResponse'],
        ['key' => 'second', 'maxAttempts' => 5, 'windowSeconds' => 120, 'response' => 'SecondResponse'],
        ['key' => 'third', 'maxAttempts' => 3, 'windowSeconds' => 60, 'response' => null],
    ], $limiter);

    expect($selection->blockingKey)->toBe('first')
        ->and($selection->maxAttempts)->toBe(2)
        ->and($selection->blockingRetryAfter)->toBe(30)
        ->and($selection->retryAfter)->toBe(120)
        ->and($selection->resetAt)->toBe(Carbon::now()->getTimestamp() + 30)
        ->and($selection->response)->toBe('FirstResponse');
});

it('uses the first entry in effective order for equal lockouts', function () {
    $this->freezeTime();

    $limiter = new RateLimiter(new Repository(new ArrayStore));
    $limiter->hit('first', 60);
    $limiter->hit('second', 60);

    $selection = (new RateLimitSelector)->select([
        ['key' => 'first', 'maxAttempts' => 2, 'windowSeconds' => 60, 'response' => null],
        ['key' => 'second', 'maxAttempts' => 5, 'windowSeconds' => 60, 'response' => 'SecondResponse'],
    ], $limiter);

    expect($selection->blockingKey)->toBe('first')
        ->and($selection->maxAttempts)->toBe(2)
        ->and($selection->blockingRetryAfter)->toBe(60)
        ->and($selection->retryAfter)->toBe(60)
        ->and($selection->resetAt)->toBe(Carbon::now()->getTimestamp() + 60)
        ->and($selection->response)->toBeNull();
});

it('uses in-place effective order for tied lockouts across base and override entries', function () {
    $this->freezeTime();

    $limiter = new RateLimiter(new Repository(new ArrayStore));
    $overrideKey = BucketKey::routeOverride(
        throttler: 'ties',
        bucketIndex: '1.0',
        host: 'example.test',
        routeIdentity: 'GET|ties',
        keyStrategy: 'ip',
        identifier: '203.0.113.120',
    );
    $baseKey = BucketKey::base(
        throttler: 'ties',
        bucketIndex: 2,
        host: 'example.test',
        keyStrategy: 'ip',
        identifier: '203.0.113.120',
    );
    $limiter->hit($overrideKey, 60);
    $limiter->hit($baseKey, 60);

    $selection = (new RateLimitSelector)->select([
        ['key' => $overrideKey, 'maxAttempts' => 2, 'windowSeconds' => 60, 'response' => 'OverrideResponse'],
        ['key' => $baseKey, 'maxAttempts' => 5, 'windowSeconds' => 60, 'response' => 'BaseResponse'],
    ], $limiter);

    expect($selection->blockingKey)->toBe($overrideKey)
        ->and($selection->maxAttempts)->toBe(2)
        ->and($selection->blockingRetryAfter)->toBe(60)
        ->and($selection->retryAfter)->toBe(60)
        ->and($selection->resetAt)->toBe(Carbon::now()->getTimestamp() + 60)
        ->and($selection->response)->toBe('OverrideResponse');
});

it('floors retry after at one second when the blocking lockout has expired', function () {
    $this->freezeTime();

    $now = Carbon::now()->getTimestamp();
    $store = new Repository(new ArrayStore);
    $store->put('expired:timer', $now, 60);
    $limiter = new RateLimiter($store);

    $selection = (new RateLimitSelector)->select([
        ['key' => 'expired', 'maxAttempts' => 1, 'windowSeconds' => 60, 'response' => null],
    ], $limiter);

    expect($selection->blockingKey)->toBe('expired')
        ->and($selection->maxAttempts)->toBe(1)
        ->and($selection->blockingRetryAfter)->toBe(1)
        ->and($selection->retryAfter)->toBe(1)
        ->and($selection->resetAt)->toBe($now)
        ->and($selection->response)->toBeNull();
});
