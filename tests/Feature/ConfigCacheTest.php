<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use P4scu41\RouteThrottler\Tests\Support\TestApplication;

function runConfigCacheCommand(array $routeThrottlerConfig): array
{
    $directory = sys_get_temp_dir().'/route-throttler-config-cache-'.bin2hex(random_bytes(6));
    mkdir($directory);

    $autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
    $bootstrapSource = "<?php\n\nrequire ".var_export($autoload, true).";\n\nreturn \\P4scu41\\RouteThrottler\\Tests\\Support\\TestApplication::boot(".var_export($routeThrottlerConfig, true).");\n";
    file_put_contents($directory.'/app.php', $bootstrapSource);

    $cachePath = $directory.'/config.php';
    $originalGetenv = getenv('APP_CONFIG_CACHE');
    $originalEnv = $_ENV['APP_CONFIG_CACHE'] ?? null;
    $originalServer = $_SERVER['APP_CONFIG_CACHE'] ?? null;

    putenv("APP_CONFIG_CACHE={$cachePath}");
    $_ENV['APP_CONFIG_CACHE'] = $cachePath;
    $_SERVER['APP_CONFIG_CACHE'] = $cachePath;

    try {
        $app = TestApplication::boot([]);
        $app->useBootstrapPath($directory);

        /** @var ConsoleKernel $kernel */
        $kernel = $app->make(ConsoleKernel::class);
        $exitCode = $kernel->call('config:cache');

        $cachedConfig = null;

        if (is_file($cachePath)) {
            $cachedConfig = require $cachePath;
        }

        return [
            'exit_code' => $exitCode,
            'output' => $kernel->output(),
            'cached_config' => $cachedConfig,
        ];
    } finally {
        if ($originalGetenv === false) {
            putenv('APP_CONFIG_CACHE');
        } else {
            putenv("APP_CONFIG_CACHE={$originalGetenv}");
        }

        if ($originalEnv === null) {
            unset($_ENV['APP_CONFIG_CACHE']);
        } else {
            $_ENV['APP_CONFIG_CACHE'] = $originalEnv;
        }

        if ($originalServer === null) {
            unset($_SERVER['APP_CONFIG_CACHE']);
        } else {
            $_SERVER['APP_CONFIG_CACHE'] = $originalServer;
        }

        if (is_file($cachePath)) {
            unlink($cachePath);
        }

        if (is_file($directory.'/app.php')) {
            unlink($directory.'/app.php');
        }

        $cacheDirectory = $directory.'/cache';

        if (is_dir($cacheDirectory)) {
            foreach (glob($cacheDirectory.'/*') ?: [] as $file) {
                unlink($file);
            }

            rmdir($cacheDirectory);
        }

        rmdir($directory);
    }
}

it('caches valid route-throttler configuration with config:cache', function () {
    $result = runConfigCacheCommand([
        'throttlers' => [
            'custom' => ['max_attempts' => 5],
        ],
    ]);

    expect($result['exit_code'])->toBe(0)
        ->and($result['output'])->toContain('Configuration cached successfully')
        ->and($result['cached_config'])->toBeArray()
        ->and($result['cached_config']['route-throttler']['defaults'])->toMatchArray([
            'key' => 'ip',
            'max_attempts' => 60,
            'window_seconds' => 60,
            'response' => null,
        ])
        ->and($result['cached_config']['route-throttler']['throttlers'])->toBe([
            'custom' => ['max_attempts' => 5],
        ]);
});

it('fails config:cache when route-throttler configuration is invalid', function () {
    $directory = sys_get_temp_dir().'/route-throttler-config-cache-invalid-'.bin2hex(random_bytes(6));
    mkdir($directory);

    $autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
    $bootstrapSource = "<?php\n\nrequire ".var_export($autoload, true).";\n\nreturn \\P4scu41\\RouteThrottler\\Tests\\Support\\TestApplication::boot(['throttlers' => ['custom' => ['max_attempts' => 0]]]);\n";
    file_put_contents($directory.'/app.php', $bootstrapSource);

    $cachePath = $directory.'/config.php';
    $originalGetenv = getenv('APP_CONFIG_CACHE');
    $originalEnv = $_ENV['APP_CONFIG_CACHE'] ?? null;
    $originalServer = $_SERVER['APP_CONFIG_CACHE'] ?? null;

    putenv("APP_CONFIG_CACHE={$cachePath}");
    $_ENV['APP_CONFIG_CACHE'] = $cachePath;
    $_SERVER['APP_CONFIG_CACHE'] = $cachePath;

    try {
        $app = TestApplication::boot([]);
        $app->useBootstrapPath($directory);

        /** @var ConsoleKernel $kernel */
        $kernel = $app->make(ConsoleKernel::class);

        expect(fn () => $kernel->call('config:cache'))
            ->toThrow(InvalidArgumentException::class, 'max_attempts')
            ->and(is_file($cachePath))->toBeFalse();
    } finally {
        if ($originalGetenv === false) {
            putenv('APP_CONFIG_CACHE');
        } else {
            putenv("APP_CONFIG_CACHE={$originalGetenv}");
        }

        if ($originalEnv === null) {
            unset($_ENV['APP_CONFIG_CACHE']);
        } else {
            $_ENV['APP_CONFIG_CACHE'] = $originalEnv;
        }

        if ($originalServer === null) {
            unset($_SERVER['APP_CONFIG_CACHE']);
        } else {
            $_SERVER['APP_CONFIG_CACHE'] = $originalServer;
        }

        foreach ([$cachePath, $directory.'/app.php'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        $cacheDirectory = $directory.'/cache';

        if (is_dir($cacheDirectory)) {
            foreach (glob($cacheDirectory.'/*') ?: [] as $file) {
                unlink($file);
            }

            rmdir($cacheDirectory);
        }

        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
});
