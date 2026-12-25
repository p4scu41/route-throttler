<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Support;

trait ConfiguresRouteThrottler
{
    /**
     * @param  array<string, mixed>  $throttlers
     * @param  array<string, mixed>  $defaults
     */
    protected function configureRouteThrottler(array $throttlers, array $defaults = []): void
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
}
