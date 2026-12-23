<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Kernel as FoundationKernel;
use Illuminate\Routing\Router;
use P4scu41\RouteThrottler\Http\Middleware\ThrottleRouteRequests;
use Throwable;

final class MiddlewarePriority
{
    public const string ANCHOR = AuthenticatesRequests::class;

    public static function register(
        Container $app,
        Router $router,
        string $middleware = ThrottleRouteRequests::class,
    ): void {
        $kernel = self::resolveKernel($app);

        if ($kernel !== null) {
            self::registerOnKernel($kernel, $middleware);

            return;
        }

        self::registerOnRouter($router, $middleware);
    }

    private static function registerOnKernel(FoundationKernel $kernel, string $middleware): void
    {
        $priorityBefore = $kernel->getMiddlewarePriority();
        $alreadyPresent = in_array($middleware, $priorityBefore, true);

        $kernel->addToMiddlewarePriorityAfter(self::ANCHOR, $middleware);

        if ($alreadyPresent) {
            return;
        }

        $priority = $kernel->getMiddlewarePriority();
        $anchorIndex = array_search(self::ANCHOR, $priority, true);

        if (! is_int($anchorIndex) || ($priority[$anchorIndex + 1] ?? null) === $middleware) {
            return;
        }

        if (! self::supportsPriorityReplacement($kernel)) {
            return;
        }

        $corrected = [];

        foreach ($priority as $existing) {
            if ($existing !== $middleware) {
                $corrected[] = $existing;
            }
        }

        $anchorIndex = array_search(self::ANCHOR, $corrected, true);

        if (! is_int($anchorIndex)) {
            return;
        }

        array_splice($corrected, $anchorIndex + 1, 0, [$middleware]);

        $kernel->setMiddlewarePriority($corrected);
    }

    private static function resolveKernel(Container $app): ?FoundationKernel
    {
        $kernel = self::makeKernel($app);

        if (! $kernel instanceof FoundationKernel || ! self::supportsPriorityRegistration($kernel)) {
            return null;
        }

        return $kernel;
    }

    private static function makeKernel(Container $app): mixed
    {
        if (! class_exists(FoundationKernel::class) || ! $app->bound(HttpKernel::class)) {
            return null;
        }

        try {
            return $app->make(HttpKernel::class);
        } catch (Throwable) {
            return null;
        }
    }

    private static function supportsPriorityRegistration(object $kernel): bool
    {
        return method_exists($kernel, 'addToMiddlewarePriorityAfter');
    }

    private static function supportsPriorityReplacement(object $kernel): bool
    {
        return method_exists($kernel, 'setMiddlewarePriority');
    }

    private static function registerOnRouter(Router $router, string $middleware): void
    {
        $priority = $router->middlewarePriority;

        if (in_array($middleware, $priority, true)) {
            return;
        }

        $anchorIndex = array_search(self::ANCHOR, $priority, true);

        if (! is_int($anchorIndex)) {
            $priority[] = $middleware;
        } else {
            array_splice($priority, $anchorIndex + 1, 0, [$middleware]);
        }

        $router->middlewarePriority = array_values($priority);
    }
}
