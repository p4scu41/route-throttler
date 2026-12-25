<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use P4scu41\RouteThrottler\Http\Middleware\ThrottleRouteRequests;
use P4scu41\RouteThrottler\Support\ConfigurationMerger;
use P4scu41\RouteThrottler\Support\ConfigurationValidator;
use P4scu41\RouteThrottler\Support\DefinitionResolver;
use P4scu41\RouteThrottler\Support\MiddlewarePriority;
use P4scu41\RouteThrottler\Support\RateLimitSelector;
use P4scu41\RouteThrottler\Support\RouteOverrideMatcher;
use P4scu41\RouteThrottler\Support\RouteOverrideResolver;
use P4scu41\RouteThrottler\Support\SanctumKey;
use P4scu41\RouteThrottler\Support\ThrottlerDefinitionParser;
use P4scu41\RouteThrottler\Support\ThrottleValueGate;

class RouteThrottlerServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->mergeRouteThrottlerConfig();

        if (! $this->app->bound(SanctumKey::class)) {
            $this->app->singleton(SanctumKey::class);
        }

        if (! $this->app->bound(RouteOverrideMatcher::class)) {
            $this->app->singleton(RouteOverrideMatcher::class);
        }

        if (! $this->app->bound(RateLimitSelector::class)) {
            $this->app->singleton(RateLimitSelector::class);
        }

        if (! $this->app->bound(ThrottleValueGate::class)) {
            $this->app->singleton(ThrottleValueGate::class, function (Container $app): ThrottleValueGate {
                return new ThrottleValueGate(
                    $app,
                    $app->make(SanctumKey::class),
                    $app->make(RouteOverrideMatcher::class),
                );
            });
        }

        if (! $this->app->bound(ThrottlerDefinitionParser::class)) {
            $this->app->singleton(ThrottlerDefinitionParser::class, function (Container $app): ThrottlerDefinitionParser {
                return new ThrottlerDefinitionParser($app->make(ThrottleValueGate::class));
            });
        }

        if (! $this->app->bound(ConfigurationValidator::class)) {
            $this->app->singleton(ConfigurationValidator::class, function (Container $app): ConfigurationValidator {
                return new ConfigurationValidator(
                    $app->make(ThrottleValueGate::class),
                    $app->make(SanctumKey::class),
                    $app->make(ThrottlerDefinitionParser::class),
                );
            });
        }

        if (! $this->app->bound(DefinitionResolver::class)) {
            $this->app->singleton(DefinitionResolver::class, function (Container $app): DefinitionResolver {
                return new DefinitionResolver(
                    $app->make(ThrottleValueGate::class),
                    $app->make(ThrottlerDefinitionParser::class),
                );
            });
        }

        if (! $this->app->bound(RouteOverrideResolver::class)) {
            $this->app->singleton(RouteOverrideResolver::class, function (Container $app): RouteOverrideResolver {
                return new RouteOverrideResolver(
                    $app->make(RouteOverrideMatcher::class),
                    $app->make(ThrottleValueGate::class),
                );
            });
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->validateConfiguration();

        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('route-throttler', ThrottleRouteRequests::class);
        MiddlewarePriority::register($this->app, $router);

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/route-throttler.php' => config_path('route-throttler.php'),
        ], ['route-throttler', 'route-throttler-config']);
    }

    private function mergeRouteThrottlerConfig(): void
    {
        if ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached()) {
            return;
        }

        /** @var Repository $config */
        $config = $this->app->make('config');

        /** @var array<string, mixed> $packageConfig */
        $packageConfig = require __DIR__.'/../config/route-throttler.php';

        $merger = new ConfigurationMerger;

        $config->set(
            'route-throttler',
            $merger->merge($packageConfig, $config->get('route-throttler', [])),
        );
    }

    private function validateConfiguration(): void
    {
        /** @var Repository $config */
        $config = $this->app->make('config');

        $this->app->make(ConfigurationValidator::class)->validate(
            $config->get('route-throttler'),
        );
    }
}
