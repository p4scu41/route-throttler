<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiter as RateLimiterInstance;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\TransientToken;
use P4scu41\RouteThrottler\Support\BucketKey;
use P4scu41\RouteThrottler\Support\SanctumKey;
use P4scu41\RouteThrottler\Tests\Fixtures\FakeSanctumKey;
use P4scu41\RouteThrottler\Tests\Fixtures\SanctumUser;
use P4scu41\RouteThrottler\Tests\Support\TestApplication;

function setSanctumKeyConfig(array $throttlers): void
{
    config()->set('route-throttler', [
        'defaults' => [
            'key' => 'ip',
            'max_attempts' => 60,
            'window_seconds' => 60,
            'response' => null,
        ],
        'throttlers' => $throttlers,
    ]);
}

it('boots without Sanctum when no static definition uses the sanctum key', function () {
    $app = TestApplication::boot(
        [
            'throttlers' => [
                'ip-only' => ['key' => 'ip', 'max_attempts' => 5],
            ],
        ],
        instances: [SanctumKey::class => new FakeSanctumKey(false)],
    );

    expect($app['config']->get('route-throttler.throttlers.ip-only.key'))->toBe('ip');
});

it('rejects static sanctum usage at boot when the Sanctum availability check reports absent', function () {
    expect(fn () => TestApplication::boot(
        [
            'throttlers' => [
                'token' => [
                    'key' => 'sanctum',
                    'max_attempts' => 5,
                ],
            ],
        ],
        instances: [SanctumKey::class => new FakeSanctumKey(false)],
    ))->toThrow(InvalidArgumentException::class, 'route-throttler.throttlers.token.key');
});

it('isolates persisted tokens and falls back to user or IP identifiers for key sanctum', function () {
    setSanctumKeyConfig([
        'sanctum-key' => ['key' => 'sanctum', 'max_attempts' => 1],
    ]);

    Route::get('/sanctum-key', fn () => 'ok')
        ->middleware('route-throttler:sanctum-key');

    $ip = '203.0.253.2';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    $first = new SanctumUser;
    $first->forceFill(['id' => 801]);
    $first->withAccessToken(new TransientToken);
    $this->actingAs($first, 'sanctum');

    $this->get('http://example.test/sanctum-key')->assertOk();
    $this->get('http://example.test/sanctum-key')->assertStatus(429);

    $second = new SanctumUser;
    $second->forceFill(['id' => 802]);
    $second->withAccessToken(new TransientToken);
    $this->actingAs($second, 'sanctum');

    $this->get('http://example.test/sanctum-key')->assertOk();

    $guest = new User;
    $this->app['auth']->guard('sanctum')->forgetUser();
    $this->actingAs($guest, 'sanctum');

    $this->get('http://example.test/sanctum-key')->assertOk();
    $this->get('http://example.test/sanctum-key')->assertStatus(429);

    $limiter = app(RateLimiterInstance::class);

    expect($limiter->attempts(BucketKey::base('sanctum-key', 1, 'example.test', 'sanctum', 'user:801')))->toBe(1)
        ->and($limiter->attempts(BucketKey::base('sanctum-key', 1, 'example.test', 'sanctum', 'user:802')))->toBe(1)
        ->and($limiter->attempts(BucketKey::base('sanctum-key', 1, 'example.test', 'sanctum', 'ip:'.$ip)))->toBe(1);
});
