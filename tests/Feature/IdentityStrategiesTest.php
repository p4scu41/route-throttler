<?php

declare(strict_types=1);

use Illuminate\Auth\AuthenticationException;
use Illuminate\Cache\RateLimiter as RateLimiterInstance;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\TransientToken;
use P4scu41\RouteThrottler\Support\BucketKey;
use P4scu41\RouteThrottler\Tests\Fixtures\SanctumUser;

function setIdentityRuntimeConfig(array $throttlers, array $defaults = []): void
{
    config()->set('route-throttler', [
        'defaults' => array_merge([
            'key' => 'ip',
            'max_attempts' => 60,
            'window_seconds' => 60,
            'response' => null,
        ], $defaults),
        'throttlers' => $throttlers,
    ]);
}

function identityBucketKey(
    string $throttler,
    string $strategy,
    string $identifier,
    int $index = 1,
    string $host = 'example.test',
): string {
    return BucketKey::base($throttler, $index, $host, $strategy, $identifier);
}

function identityToken(int $id): PersonalAccessToken
{
    $token = new PersonalAccessToken;
    $token->forceFill([
        'id' => $id,
        'name' => 'test-token',
        'token' => 'hashed-token-value',
        'abilities' => ['*'],
    ]);

    return $token;
}

it('isolates authenticated users by identifier regardless of IP', function () {
    setIdentityRuntimeConfig([
        'user-key' => ['key' => 'user', 'max_attempts' => 1],
    ]);

    Route::get('/user-key', fn (Request $request) => (string) $request->user()?->getAuthIdentifier())
        ->middleware('route-throttler:user-key');

    $first = new User;
    $first->forceFill(['id' => 101]);

    $second = new User;
    $second->forceFill(['id' => 202]);

    $this->actingAs($first);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10']);
    $this->get('http://example.test/user-key')->assertOk()->assertSee('101');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.11']);
    $this->get('http://example.test/user-key')->assertStatus(429);

    $this->actingAs($second);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10']);
    $this->get('http://example.test/user-key')->assertOk()->assertSee('202');

    $limiter = app(RateLimiterInstance::class);

    expect($limiter->attempts(identityBucketKey('user-key', 'user', '101')))->toBe(1)
        ->and($limiter->attempts(identityBucketKey('user-key', 'user', '202')))->toBe(1);
});

it('falls back to the client IP for guests when key is user', function () {
    setIdentityRuntimeConfig([
        'guest-user-key' => ['key' => 'user', 'max_attempts' => 1],
    ]);

    Route::get('/guest-user-key', fn () => 'guest')
        ->middleware('route-throttler:guest-user-key');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.20']);
    $this->get('http://example.test/guest-user-key')->assertOk();
    $this->get('http://example.test/guest-user-key')->assertStatus(429);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.21']);
    $this->get('http://example.test/guest-user-key')->assertOk();

    $limiter = app(RateLimiterInstance::class);

    expect($limiter->attempts(identityBucketKey('guest-user-key', 'user', '203.0.113.20')))->toBe(1)
        ->and($limiter->attempts(identityBucketKey('guest-user-key', 'user', '203.0.113.21')))->toBe(1);
});

it('runs authentication before key user even when route-throttler is listed first', function () {
    setIdentityRuntimeConfig([
        'user-auth-order' => ['key' => 'user', 'max_attempts' => 1],
    ]);

    Route::get('/user-auth-order', fn (Request $request) => (string) $request->user()?->getAuthIdentifier())
        ->middleware(['route-throttler:user-auth-order', 'auth']);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.30']);
    $this->withHeaders(['Accept' => 'application/json']);
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('http://example.test/user-auth-order'))
        ->toThrow(AuthenticationException::class)
        ->and(fn () => $this->get('http://example.test/user-auth-order'))
        ->toThrow(AuthenticationException::class);

    $this->withExceptionHandling();
    $limiter = app(RateLimiterInstance::class);
    expect($limiter->attempts(identityBucketKey('user-auth-order', 'user', '203.0.113.30')))->toBe(0);

    $user = new User;
    $user->forceFill(['id' => 303]);

    $this->actingAs($user);
    $this->get('http://example.test/user-auth-order')->assertOk()->assertSee('303');
    $this->get('http://example.test/user-auth-order')->assertStatus(429);

    expect($limiter->attempts(identityBucketKey('user-auth-order', 'user', '303')))->toBe(1);
});

it('isolates and shares Sanctum persisted tokens without exposing the bearer token', function () {
    setIdentityRuntimeConfig([
        'sanctum-token' => ['key' => 'sanctum', 'max_attempts' => 1],
    ]);

    Route::get('/sanctum-token', fn (Request $request) => (string) $request->user()?->getAuthIdentifier())
        ->middleware('route-throttler:sanctum-token');

    $firstUser = new SanctumUser;
    $firstUser->forceFill(['id' => 501]);
    $firstUser->withAccessToken(identityToken(9001));
    $this->actingAs($firstUser, 'sanctum');

    $this->get('http://example.test/sanctum-token')->assertOk()->assertSee('501');
    $this->get('http://example.test/sanctum-token')->assertStatus(429);

    $firstUserWithAnotherToken = new SanctumUser;
    $firstUserWithAnotherToken->forceFill(['id' => 501]);
    $firstUserWithAnotherToken->withAccessToken(identityToken(9002));
    $this->actingAs($firstUserWithAnotherToken, 'sanctum');

    $this->get('http://example.test/sanctum-token')->assertOk()->assertSee('501');

    $secondUser = new SanctumUser;
    $secondUser->forceFill(['id' => 502]);
    $secondUser->withAccessToken(identityToken(9003));
    $this->actingAs($secondUser, 'sanctum');

    $this->get('http://example.test/sanctum-token')->assertOk()->assertSee('502');

    $limiter = app(RateLimiterInstance::class);

    expect($limiter->attempts(identityBucketKey('sanctum-token', 'sanctum', 'token:9001')))->toBe(1)
        ->and($limiter->attempts(identityBucketKey('sanctum-token', 'sanctum', 'token:9002')))->toBe(1)
        ->and($limiter->attempts(identityBucketKey('sanctum-token', 'sanctum', 'token:9003')))->toBe(1)
        ->and(identityBucketKey('sanctum-token', 'sanctum', 'token:9001'))->not->toContain('hashed-token-value');
});

it('falls back to the user identifier for Sanctum transient tokens', function () {
    setIdentityRuntimeConfig([
        'sanctum-transient' => ['key' => 'sanctum', 'max_attempts' => 1],
    ]);

    Route::get('/sanctum-transient', fn () => 'ok')
        ->middleware('route-throttler:sanctum-transient');

    $user = new SanctumUser;
    $user->forceFill(['id' => 601]);
    $user->withAccessToken(new TransientToken);

    $this->actingAs($user, 'sanctum');
    $this->get('http://example.test/sanctum-transient')->assertOk();
    $this->get('http://example.test/sanctum-transient')->assertStatus(429);

    $userWithPersistedToken = new SanctumUser;
    $userWithPersistedToken->forceFill(['id' => 601]);
    $userWithPersistedToken->withAccessToken(identityToken(9601));

    $this->actingAs($userWithPersistedToken, 'sanctum');
    $this->get('http://example.test/sanctum-transient')->assertOk();

    $limiter = app(RateLimiterInstance::class);

    expect($limiter->attempts(identityBucketKey('sanctum-transient', 'sanctum', 'user:601')))->toBe(1)
        ->and($limiter->attempts(identityBucketKey('sanctum-transient', 'sanctum', 'token:9601')))->toBe(1);
});

it('falls back to the user identifier when the Sanctum user has no currentAccessToken method', function () {
    setIdentityRuntimeConfig([
        'sanctum-user-fallback' => ['key' => 'sanctum', 'max_attempts' => 1],
    ]);

    Route::get('/sanctum-user-fallback', fn () => 'ok')
        ->middleware('route-throttler:sanctum-user-fallback');

    $user = new User;
    $user->forceFill(['id' => 602]);

    $this->actingAs($user, 'sanctum');
    $this->get('http://example.test/sanctum-user-fallback')->assertOk();
    $this->get('http://example.test/sanctum-user-fallback')->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);

    expect($limiter->attempts(identityBucketKey('sanctum-user-fallback', 'sanctum', 'user:602')))->toBe(1);
});

it('falls back to the client IP for guests when key is sanctum', function () {
    setIdentityRuntimeConfig([
        'sanctum-guest' => ['key' => 'sanctum', 'max_attempts' => 1],
    ]);

    Route::get('/sanctum-guest', fn () => 'guest')
        ->middleware('route-throttler:sanctum-guest');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.70']);
    $this->get('http://example.test/sanctum-guest')->assertOk();
    $this->get('http://example.test/sanctum-guest')->assertStatus(429);
    $this->get('http://example.test/sanctum-guest')->assertStatus(429);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.71']);
    $this->get('http://example.test/sanctum-guest')->assertOk();

    $limiter = app(RateLimiterInstance::class);

    expect($limiter->attempts(identityBucketKey('sanctum-guest', 'sanctum', 'ip:203.0.113.70')))->toBe(1)
        ->and($limiter->attempts(identityBucketKey('sanctum-guest', 'sanctum', 'ip:203.0.113.71')))->toBe(1);
});

it('falls back to the client IP when an authenticated user has no identifier', function () {
    setIdentityRuntimeConfig([
        'missing-user-id' => ['key' => 'user', 'max_attempts' => 1],
        'missing-sanctum-id' => ['key' => 'sanctum', 'max_attempts' => 1],
    ]);

    Route::get('/missing-user-id', fn () => 'ok')->middleware('route-throttler:missing-user-id');
    Route::get('/missing-sanctum-id', fn () => 'ok')->middleware('route-throttler:missing-sanctum-id');

    $this->actingAs(new User);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.90']);
    $this->get('http://example.test/missing-user-id')->assertOk();
    $this->get('http://example.test/missing-user-id')->assertStatus(429);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.91']);
    $this->get('http://example.test/missing-user-id')->assertOk();

    $this->actingAs(new SanctumUser, 'sanctum');
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.92']);
    $this->get('http://example.test/missing-sanctum-id')->assertOk();
    $this->get('http://example.test/missing-sanctum-id')->assertStatus(429);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.93']);
    $this->get('http://example.test/missing-sanctum-id')->assertOk();

    $limiter = app(RateLimiterInstance::class);

    expect($limiter->attempts(identityBucketKey('missing-user-id', 'user', '203.0.113.90')))->toBe(1)
        ->and($limiter->attempts(identityBucketKey('missing-user-id', 'user', '203.0.113.91')))->toBe(1)
        ->and($limiter->attempts(identityBucketKey('missing-sanctum-id', 'sanctum', 'ip:203.0.113.92')))->toBe(1)
        ->and($limiter->attempts(identityBucketKey('missing-sanctum-id', 'sanctum', 'ip:203.0.113.93')))->toBe(1);
});

it('runs auth:sanctum before key sanctum even when route-throttler is listed first', function () {
    setIdentityRuntimeConfig([
        'sanctum-auth-order' => ['key' => 'sanctum', 'max_attempts' => 1],
    ]);

    Route::get('/sanctum-auth-order', fn (Request $request) => (string) $request->user()?->getAuthIdentifier())
        ->middleware(['route-throttler:sanctum-auth-order', 'auth:sanctum']);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.80']);
    $this->withHeaders(['Accept' => 'application/json']);
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('http://example.test/sanctum-auth-order'))
        ->toThrow(AuthenticationException::class)
        ->and(fn () => $this->get('http://example.test/sanctum-auth-order'))
        ->toThrow(AuthenticationException::class);

    $this->withExceptionHandling();
    $limiter = app(RateLimiterInstance::class);
    expect($limiter->attempts(identityBucketKey('sanctum-auth-order', 'sanctum', 'ip:203.0.113.80')))->toBe(0);

    $user = new SanctumUser;
    $user->forceFill(['id' => 701]);
    $user->withAccessToken(identityToken(9701));

    $this->actingAs($user, 'sanctum');
    $this->get('http://example.test/sanctum-auth-order')->assertOk()->assertSee('701');
    $this->get('http://example.test/sanctum-auth-order')->assertStatus(429);

    expect($limiter->attempts(identityBucketKey('sanctum-auth-order', 'sanctum', 'token:9701')))->toBe(1);
});
