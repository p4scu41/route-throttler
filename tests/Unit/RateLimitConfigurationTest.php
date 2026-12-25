<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use P4scu41\RouteThrottler\Contracts\KeyResolver;
use P4scu41\RouteThrottler\Contracts\MaxAttemptsResolver;
use P4scu41\RouteThrottler\Contracts\RateLimitResponse;
use P4scu41\RouteThrottler\Contracts\RoutesResolver;
use P4scu41\RouteThrottler\Contracts\WindowSecondsResolver;
use P4scu41\RouteThrottler\Events\RequestThrottled;
use P4scu41\RouteThrottler\Http\Middleware\ThrottleRouteRequests;
use P4scu41\RouteThrottler\RouteThrottlerServiceProvider;
use P4scu41\RouteThrottler\Support\ConfigurationMerger;
use P4scu41\RouteThrottler\Support\DefinitionResolver;
use P4scu41\RouteThrottler\Support\MaxAttempts;
use P4scu41\RouteThrottler\Support\RateLimitContext;
use P4scu41\RouteThrottler\Support\RequestContext;
use P4scu41\RouteThrottler\Tests\Fixtures\TracksCallsRateLimitResponse;
use P4scu41\RouteThrottler\Tests\Support\TestApplication;
use Symfony\Component\HttpFoundation\Response;

function rootPath(string $path = ''): string
{
    return dirname(__DIR__, 2).($path === '' ? '' : '/'.$path);
}

it('declares explicit runtime dependencies without requiring sanctum', function () {
    $composer = json_decode((string) file_get_contents(rootPath('composer.json')), true, flags: JSON_THROW_ON_ERROR);

    foreach ([
        'illuminate/cache',
        'illuminate/contracts',
        'illuminate/http',
        'illuminate/routing',
        'illuminate/support',
    ] as $package) {
        expect($composer['require'])->toHaveKey($package)
            ->and($composer['require'][$package])->toBe('^12.0||^13.0');
    }

    expect($composer['require'])->toHaveKey('symfony/http-foundation')
        ->and($composer['require']['symfony/http-foundation'])->toBe('^7.2||^8.0')
        ->and($composer['require'])->not->toHaveKey('laravel/sanctum')
        ->and($composer['require-dev'])->toHaveKey('laravel/sanctum')
        ->and($composer['suggest'])->toHaveKey('laravel/sanctum')
        ->and($composer['suggest']['laravel/sanctum'])->toContain('sanctum')
        ->and($composer['extra']['laravel'])->toHaveKey('providers')
        ->and($composer['extra']['laravel'])->not->toHaveKey('aliases')
        ->and(file_exists(rootPath('src/Facades/RouteThrottler.php')))->toBeFalse()
        ->and(class_exists('P4scu41\\RouteThrottler\\Facades\\RouteThrottler'))->toBeFalse()
        ->and(class_exists('P4scu41\\RouteThrottler\\RouteThrottler'))->toBeFalse();
});

it('exposes the expected contracts and signatures', function () {
    $contracts = [
        KeyResolver::class => ['resolve' => 'string'],
        MaxAttemptsResolver::class => ['resolve' => ['int', MaxAttempts::class]],
        WindowSecondsResolver::class => ['resolve' => 'int'],
        RoutesResolver::class => ['resolve' => 'array'],
        RateLimitResponse::class => ['toResponse' => Response::class],
    ];

    foreach ($contracts as $contract => $methods) {
        $reflection = new ReflectionClass($contract);

        expect($reflection->isInterface())->toBeTrue();

        foreach ($methods as $methodName => $expectedReturn) {
            $method = $reflection->getMethod($methodName);

            expect($method->isPublic())->toBeTrue();

            $returnType = $method->getReturnType();
            $names = $returnType instanceof ReflectionUnionType
                ? array_map(static fn (ReflectionNamedType $type): string => $type->getName(), $returnType->getTypes())
                : [$returnType instanceof ReflectionNamedType ? $returnType->getName() : null];

            expect($names)->toEqualCanonicalizing((array) $expectedReturn);
        }
    }

    $keyParameters = (new ReflectionClass(KeyResolver::class))->getMethod('resolve')->getParameters();
    expect($keyParameters)->toHaveCount(1)
        ->and($keyParameters[0]->getType()?->getName())->toBe(Request::class);

    $responseParameters = (new ReflectionClass(RateLimitResponse::class))->getMethod('toResponse')->getParameters();
    expect($responseParameters)->toHaveCount(2)
        ->and($responseParameters[0]->getType()?->getName())->toBe(Request::class)
        ->and($responseParameters[1]->getType()?->getName())->toBe(RateLimitContext::class);
});

it('defines the support value types and serializable event payload', function () {
    expect(MaxAttempts::Unlimited->value)->toBe('unlimited')
        ->and(MaxAttempts::tryFrom('unlimited'))->toBe(MaxAttempts::Unlimited);

    $rateLimitContext = new RateLimitContext(
        throttler: 'registration',
        maxAttempts: 5,
        remaining: 0,
        retryAfter: 30,
        resetAt: 1700000000,
    );

    $requestContext = new RequestContext(
        method: 'POST',
        path: 'registration',
        routeName: 'registration.store',
        routeUri: 'registration',
        domain: 'example.com',
        ip: '127.0.0.1',
    );

    $event = new RequestThrottled($requestContext, $rateLimitContext);

    foreach ([RateLimitContext::class, RequestContext::class, RequestThrottled::class] as $class) {
        $reflection = new ReflectionClass($class);
        expect($reflection->isFinal())->toBeTrue()
            ->and($reflection->isReadOnly())->toBeTrue();
    }

    $rateLimitProperties = array_map(
        static fn (ReflectionProperty $property): string => $property->getName(),
        (new ReflectionClass(RateLimitContext::class))->getProperties(),
    );
    expect($rateLimitProperties)->toBe(['throttler', 'maxAttempts', 'remaining', 'retryAfter', 'resetAt']);

    $requestProperties = array_map(
        static fn (ReflectionProperty $property): string => $property->getName(),
        (new ReflectionClass(RequestContext::class))->getProperties(),
    );
    expect($requestProperties)->toBe(['method', 'path', 'routeName', 'routeUri', 'domain', 'ip']);

    $eventProperties = array_map(
        static fn (ReflectionProperty $property): string => $property->getName(),
        (new ReflectionClass(RequestThrottled::class))->getProperties(),
    );
    expect($eventProperties)->toBe(['requestContext', 'context']);

    $serialized = serialize($event);
    expect($serialized)->not->toContain('Illuminate\\Http\\Request');

    $unserialized = unserialize($serialized);
    expect($unserialized)->toEqual($event)
        ->and($unserialized->requestContext)->toEqual($requestContext)
        ->and($unserialized->context)->toEqual($rateLimitContext);
});

it('ships the documented configuration file', function () {
    $config = require rootPath('config/route-throttler.php');

    expect(array_keys($config))->toBe(['defaults', 'throttlers'])
        ->and($config['defaults'])->toMatchArray([
            'key' => 'ip',
            'max_attempts' => 60,
            'window_seconds' => 60,
            'response' => null,
        ])
        ->and($config['throttlers'])->toBe([]);
});

it('merges defaults key by key and replaces throttlers when provided', function () {
    $packageConfig = require rootPath('config/route-throttler.php');
    $merger = new ConfigurationMerger;

    $partialDefaults = ['defaults' => ['max_attempts' => 5]];
    $merged = $merger->merge($packageConfig, $partialDefaults);

    expect($merged['defaults'])->toMatchArray([
        'key' => 'ip',
        'max_attempts' => 5,
        'window_seconds' => 60,
        'response' => null,
    ])
        ->and($merged['throttlers'])->toBe($packageConfig['throttlers']);

    $replacedThrottlers = [
        'throttlers' => [
            'custom' => ['max_attempts' => 2],
        ],
    ];
    $merged = $merger->merge($packageConfig, $replacedThrottlers);

    expect($merged['throttlers'])->toBe($replacedThrottlers['throttlers'])
        ->and($merged['defaults'])->toMatchArray($packageConfig['defaults']);

    $merged = $merger->merge($packageConfig, []);

    expect($merged['defaults'])->toMatchArray($packageConfig['defaults'])
        ->and($merged['throttlers'])->toBe($packageConfig['throttlers']);
});

it('merges configuration through the provider and registers publish tags', function () {
    $app = TestApplication::boot([
        'defaults' => ['max_attempts' => 5],
    ]);

    $config = $app['config']->get('route-throttler');

    expect($config['defaults'])->toMatchArray([
        'key' => 'ip',
        'max_attempts' => 5,
        'window_seconds' => 60,
        'response' => null,
    ])
        ->and($config['throttlers'])->toBe([]);

    $app = TestApplication::boot([
        'throttlers' => [
            'custom' => ['max_attempts' => 2],
        ],
    ]);

    expect($app['config']->get('route-throttler.throttlers'))->toBe([
        'custom' => ['max_attempts' => 2],
    ]);

    $publishGroup = ServiceProvider::pathsToPublish(RouteThrottlerServiceProvider::class, 'route-throttler');
    $configPublishGroup = ServiceProvider::pathsToPublish(RouteThrottlerServiceProvider::class, 'route-throttler-config');
    $sourcePath = realpath(rootPath('config/route-throttler.php'));

    expect($sourcePath)->not->toBeFalse()
        ->and(array_map('realpath', array_keys($publishGroup)))->toContain($sourcePath)
        ->and(array_map('realpath', array_keys($configPublishGroup)))->toContain($sourcePath)
        ->and(array_values($configPublishGroup)[0])->toBe(config_path('route-throttler.php'));
});

it('boots valid configuration from a cached configuration snapshot', function () {
    $sourceApplication = TestApplication::boot([]);
    $mergedConfig = $sourceApplication['config']->get('route-throttler');

    $cachePath = tempnam(sys_get_temp_dir(), 'route-throttler-config-');
    expect($cachePath)->not->toBeFalse();

    file_put_contents((string) $cachePath, '<?php return '.var_export($mergedConfig, true).';'.PHP_EOL);
    $serializedConfig = require $cachePath;
    unlink((string) $cachePath);

    expect($serializedConfig)->toEqual($mergedConfig);

    $cachedApplication = TestApplication::boot($serializedConfig, [
        'config_loaded_from_cache' => true,
    ]);

    expect($cachedApplication['config']->get('route-throttler.defaults.key'))->toBe('ip')
        ->and($cachedApplication['config']->get('route-throttler.throttlers'))->toBe([]);
});

it('resolves named throttler definitions with defaults inheritance and stable positions', function () {
    /** @var DefinitionResolver $resolver */
    $resolver = app(DefinitionResolver::class);
    $config = [
        'defaults' => [
            'key' => 'ip',
            'max_attempts' => 60,
            'window_seconds' => 60,
            'response' => null,
        ],
        'throttlers' => [
            'login' => [
                'max_attempts' => 3,
            ],
            'api' => [
                [
                    'max_attempts' => 60,
                    'window_seconds' => 60,
                ],
                [
                    'key' => 'user',
                    'max_attempts' => 1000,
                    'window_seconds' => 3600,
                ],
            ],
        ],
    ];

    $login = $resolver->resolve('login', $config);
    expect($login->name)->toBe('login')
        ->and($login->entries)->toHaveCount(1)
        ->and($login->entries[0]->throttler)->toBe('login')
        ->and($login->entries[0]->position)->toBe(1)
        ->and($login->entries[0]->key)->toBe('ip')
        ->and($login->entries[0]->maxAttempts)->toBe(3)
        ->and($login->entries[0]->windowSeconds)->toBe(60)
        ->and($login->entries[0]->response)->toBeNull()
        ->and($login->entries[0]->routes)->toBeNull();

    $api = $resolver->resolve('api', $config);
    expect($api->entries)->toHaveCount(2)
        ->and($api->entries[0]->position)->toBe(1)
        ->and($api->entries[0]->key)->toBe('ip')
        ->and($api->entries[0]->maxAttempts)->toBe(60)
        ->and($api->entries[0]->windowSeconds)->toBe(60)
        ->and($api->entries[1]->position)->toBe(2)
        ->and($api->entries[1]->key)->toBe('user')
        ->and($api->entries[1]->maxAttempts)->toBe(1000)
        ->and($api->entries[1]->windowSeconds)->toBe(3600);

    $customConfig = [
        'defaults' => [
            'key' => 'user',
            'max_attempts' => '10',
            'window_seconds' => '30',
            'response' => TracksCallsRateLimitResponse::class,
        ],
        'throttlers' => [
            'single' => ['max_attempts' => '5', 'routes' => ['users' => [['max_attempts' => 1]]]],
            'empty' => [],
            'multi' => [
                ['window_seconds' => 20],
                ['key' => 'ip', 'response' => null],
            ],
            'unlimited' => ['max_attempts' => 'unlimited'],
            'explicit-null-routes' => ['routes' => null],
        ],
    ];

    $single = $resolver->resolve('single', $customConfig);
    expect($single->entries)->toHaveCount(1)
        ->and($single->entries[0]->key)->toBe('user')
        ->and($single->entries[0]->maxAttempts)->toBe(5)
        ->and($single->entries[0]->windowSeconds)->toBe(30)
        ->and($single->entries[0]->response)->toBe(TracksCallsRateLimitResponse::class)
        ->and($single->entries[0]->routes)->toBe(['users' => [['max_attempts' => 1]]]);

    $empty = $resolver->resolve('empty', $customConfig);
    expect($empty->entries)->toHaveCount(1)
        ->and($empty->entries[0]->position)->toBe(1)
        ->and($empty->entries[0]->key)->toBe('user')
        ->and($empty->entries[0]->maxAttempts)->toBe(10)
        ->and($empty->entries[0]->windowSeconds)->toBe(30)
        ->and($empty->entries[0]->response)->toBe(TracksCallsRateLimitResponse::class)
        ->and($empty->entries[0]->routes)->toBeNull();

    $multi = $resolver->resolve('multi', $customConfig);
    expect($multi->entries)->toHaveCount(2)
        ->and($multi->entries[0]->position)->toBe(1)
        ->and($multi->entries[0]->key)->toBe('user')
        ->and($multi->entries[0]->maxAttempts)->toBe(10)
        ->and($multi->entries[0]->windowSeconds)->toBe(20)
        ->and($multi->entries[0]->response)->toBe(TracksCallsRateLimitResponse::class)
        ->and($multi->entries[1]->position)->toBe(2)
        ->and($multi->entries[1]->key)->toBe('ip')
        ->and($multi->entries[1]->maxAttempts)->toBe(10)
        ->and($multi->entries[1]->windowSeconds)->toBe(30)
        ->and($multi->entries[1]->response)->toBeNull();

    $unlimited = $resolver->resolve('unlimited', $customConfig);
    expect($unlimited->entries[0]->maxAttempts)->toBe(MaxAttempts::Unlimited);

    $explicitNullRoutes = $resolver->resolve('explicit-null-routes', $customConfig);
    expect($explicitNullRoutes->entries[0]->routes)->toBeNull();
});

it('memoizes parsed definitions until defaults or throttler config changes', function () {
    /** @var DefinitionResolver $resolver */
    $resolver = app(DefinitionResolver::class);

    $config = [
        'defaults' => [
            'key' => 'ip',
            'max_attempts' => 60,
            'window_seconds' => 60,
            'response' => null,
        ],
        'throttlers' => [
            'memoized' => ['max_attempts' => 5],
        ],
    ];

    $first = $resolver->resolve('memoized', $config);
    $second = $resolver->resolve('memoized', $config);

    expect($second)->toBe($first);

    $updatedThrottler = $config;
    $updatedThrottler['throttlers']['memoized']['max_attempts'] = 10;
    $third = $resolver->resolve('memoized', $updatedThrottler);

    expect($third)->not->toBe($first)
        ->and($third->entries[0]->maxAttempts)->toBe(10);

    $updatedDefaults = $updatedThrottler;
    $updatedDefaults['defaults']['window_seconds'] = 120;
    $fourth = $resolver->resolve('memoized', $updatedDefaults);

    expect($fourth)->not->toBe($third)
        ->and($fourth->entries[0]->windowSeconds)->toBe(120);
});

it('documents the public API, examples, validation failures, headers, priority, and event privacy responsibilities', function (string $document) {
    $path = rootPath($document);
    expect($path)->toBeFile();

    $content = (string) file_get_contents($path);

    $required = [
        'p4scu41/route-throttler',
        'composer require laravel/sanctum',
        'vendor:publish --tag=route-throttler-config',
        'vendor:publish --tag=route-throttler',
        'illuminate/cache',
        'illuminate/contracts',
        'illuminate/http',
        'illuminate/routing',
        'illuminate/support',
        'symfony/http-foundation',
        'laravel/sanctum',
        'never requires',
        "'key' => 'sanctum'",
        'route-throttler:',
        "Route::prefix('admin')",
        "routes' =>",
        'example.com:admin.users.index',
        'parent/test2',
        'P4scu41\\RouteThrottler\\Contracts\\KeyResolver',
        'P4scu41\\RouteThrottler\\Contracts\\MaxAttemptsResolver',
        'P4scu41\\RouteThrottler\\Contracts\\WindowSecondsResolver',
        'P4scu41\\RouteThrottler\\Contracts\\RoutesResolver',
        'P4scu41\\RouteThrottler\\Contracts\\RateLimitResponse',
        'P4scu41\\RouteThrottler\\Events\\RequestThrottled',
        'P4scu41\\RouteThrottler\\Support\\MaxAttempts',
        'P4scu41\\RouteThrottler\\Support\\RateLimitContext',
        'P4scu41\\RouteThrottler\\Support\\RequestContext',
        'implements KeyResolver',
        'implements MaxAttemptsResolver',
        'implements WindowSecondsResolver',
        'implements RoutesResolver',
        'implements RateLimitResponse',
        'public function resolve(Request $request): string',
        'public function resolve(Request $request): int|MaxAttempts',
        'public function resolve(Request $request): int',
        'public function resolve(Request $request): array',
        'public function toResponse(Request $request, RateLimitContext $context): Response',
        'MaxAttempts::Unlimited',
        'X-RateLimit-Limit',
        'X-RateLimit-Remaining',
        'Retry-After',
        'X-RateLimit-Reset',
        'AuthenticatesRequests',
        'appendToPriorityList',
        'InvalidArgumentException',
        'UnexpectedValueException',
        'trusted-proxy',
        'personal data',
        'retention and redaction',
    ];

    foreach ($required as $needle) {
        expect($content)->toContain($needle);
    }

    foreach ([
        KeyResolver::class => 'resolve',
        MaxAttemptsResolver::class => 'resolve',
        WindowSecondsResolver::class => 'resolve',
        RoutesResolver::class => 'resolve',
        RateLimitResponse::class => 'toResponse',
        RequestThrottled::class => null,
        RequestContext::class => null,
        RateLimitContext::class => null,
        MaxAttempts::class => null,
    ] as $class => $method) {
        expect(class_exists($class) || interface_exists($class) || enum_exists($class))->toBeTrue()
            ->and($content)->toContain($class);

        if ($method !== null) {
            expect((new ReflectionClass($class))->hasMethod($method))->toBeTrue();
        }
    }
})->with([
    'README' => 'README.md',
    'Boost skill' => 'resources/boost/skills/route-throttler-development/SKILL.md',
]);

it('ships documentation, config, provider, middleware, contracts, event, and proposed test layout together', function () {
    $files = [
        'README.md',
        'resources/boost/skills/route-throttler-development/SKILL.md',
        'config/route-throttler.php',
        'src/RouteThrottlerServiceProvider.php',
        'src/Http/Middleware/ThrottleRouteRequests.php',
        'src/Events/RequestThrottled.php',
        'src/Contracts/KeyResolver.php',
        'src/Contracts/MaxAttemptsResolver.php',
        'src/Contracts/WindowSecondsResolver.php',
        'src/Contracts/RoutesResolver.php',
        'src/Contracts/RateLimitResponse.php',
        'tests/Feature/ThrottleRouteRequestsTest.php',
        'tests/Feature/NamedThrottlersTest.php',
        'tests/Feature/RouteOverridesTest.php',
        'tests/Feature/CustomResolversTest.php',
        'tests/Feature/CustomResponseTest.php',
        'tests/Feature/ThrottledEventTest.php',
        'tests/Feature/ConfigurationValidationTest.php',
        'tests/Feature/MiddlewarePriorityTest.php',
        'tests/Feature/SanctumKeyTest.php',
        'tests/Unit/RateLimitConfigurationTest.php',
        'tests/Unit/ThrottleValueGateTest.php',
        'tests/Unit/RouteOverrideMatcherTest.php',
    ];

    foreach ($files as $file) {
        expect(rootPath($file))->toBeFile();
    }

    expect(class_exists(RouteThrottlerServiceProvider::class))->toBeTrue()
        ->and(class_exists(ThrottleRouteRequests::class))->toBeTrue()
        ->and(class_exists(RequestThrottled::class))->toBeTrue();
});
