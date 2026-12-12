<?php

declare(strict_types=1);

use RouteThrottler\RouteThrottler\RouteThrottler;

it('resolves the singleton', function () {
    expect(app(RouteThrottler::class))->toBeInstanceOf(RouteThrottler::class);
});

it('returns the same instance from the container', function () {
    expect(app(RouteThrottler::class))->toBe(app(RouteThrottler::class));
});

it('merges the package config', function () {
    expect(config('route-throttler.placeholder'))->toBe('default');
});
