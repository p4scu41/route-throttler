<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Tests\Support;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application as FoundationApplication;
use Illuminate\Support\Facades\Facade;
use Orchestra\Testbench\Foundation\Application as TestbenchApplication;
use P4scu41\RouteThrottler\RouteThrottlerServiceProvider;

final class TestApplication extends TestbenchApplication
{
    /**
     * @var array<string, mixed>|null
     */
    private ?array $routeThrottlerConfig = null;

    /**
     * @var array<class-string, mixed>
     */
    private array $containerInstances = [];

    /**
     * @var array<string, Closure|string>
     */
    private array $containerBindings = [];

    private ?bool $forcedRunningInConsole = null;

    /**
     * @param  array<string, mixed>|null  $config
     * @param  array<string, mixed>  $instances
     * @param  array<string, Closure|string>  $bindings
     * @param  list<class-string>  $providers
     * @param  (Closure(FoundationApplication): void)|null  $resolvingCallback
     */
    public static function boot(
        ?array $config = null,
        array $instances = [],
        array $bindings = [],
        array $providers = [],
        ?Closure $resolvingCallback = null,
        ?bool $runningInConsole = null,
    ): FoundationApplication {
        $originalContainer = Container::getInstance();
        $originalFacadeApplication = Facade::getFacadeApplication();

        $application = self::make(null, $resolvingCallback, [
            'extra' => [
                'providers' => [RouteThrottlerServiceProvider::class, ...$providers],
                'dont-discover' => ['*'],
            ],
        ]);

        $application->routeThrottlerConfig = $config;
        $application->containerInstances = $instances;
        $application->containerBindings = $bindings;
        $application->forcedRunningInConsole = $runningInConsole;

        try {
            return $application->createApplication();
        } finally {
            Container::setInstance($originalContainer);
            Facade::setFacadeApplication($originalFacadeApplication);
        }
    }

    public function runningInConsole()
    {
        return $this->forcedRunningInConsole ?? parent::runningInConsole();
    }

    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        foreach ($this->containerInstances as $abstract => $instance) {
            $app->instance($abstract, $instance);
        }

        foreach ($this->containerBindings as $abstract => $concrete) {
            $app->bind($abstract, $concrete);
        }

        if ($this->routeThrottlerConfig !== null) {
            $app['config']->set('route-throttler', $this->routeThrottlerConfig);
        }
    }
}
