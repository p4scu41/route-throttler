<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

use InvalidArgumentException;

final class ConfigurationValidator
{
    private const string THROTTLER_NAME_PATTERN = '/^[A-Za-z0-9_-]+\z/';

    public function __construct(
        private readonly ThrottleValueGate $gate,
        private readonly SanctumKey $sanctum,
        private readonly ThrottlerDefinitionParser $parser,
    ) {}

    public function validate(mixed $config, string $basePath = 'route-throttler'): void
    {
        if (! is_array($config)) {
            throw new InvalidArgumentException("Invalid configuration at {$basePath}: configuration must be an array.");
        }

        $effectiveDefaults = $this->parser->normalizeDefaults($config, $basePath);

        $throttlers = array_key_exists('throttlers', $config)
            ? $config['throttlers']
            : [];

        if (! is_array($throttlers)) {
            throw new InvalidArgumentException("Invalid configuration at {$basePath}.throttlers: must be an array.");
        }

        $sanctumPath = null;

        foreach ($throttlers as $name => $definition) {
            $name = (string) $name;
            $path = "{$basePath}.throttlers.{$name}";

            if (preg_match(self::THROTTLER_NAME_PATTERN, $name) !== 1) {
                throw new InvalidArgumentException("Invalid throttler name at {$path}: names must match ^[A-Za-z0-9_-]+$.");
            }

            $parsed = $this->parser->parseDefinition($definition, $path);
            $isList = $parsed['is_list'];

            foreach ($parsed['entries'] as $index => $entry) {
                $entryPath = $isList ? "{$path}.{$index}" : $path;

                $normalizedEntry = $this->gate->validateEntry($entry, $entryPath, allowRoutes: true);

                $effectiveKey = $normalizedEntry['key'] ?? $effectiveDefaults['key'];

                if ($effectiveKey === 'sanctum') {
                    $sanctumPath ??= "{$entryPath}.key";
                }

                if (($normalizedEntry['routes'] ?? null) === null || ! is_array($normalizedEntry['routes'])) {
                    continue;
                }

                foreach ($normalizedEntry['routes'] as $routeKey => $overrideList) {
                    foreach ($overrideList as $overrideIndex => $overrideEntry) {
                        $overrideKey = $overrideEntry['key'] ?? $effectiveKey;

                        if ($overrideKey === 'sanctum') {
                            $sanctumPath ??= "{$entryPath}.routes.{$routeKey}.{$overrideIndex}.key";
                        }
                    }
                }
            }
        }

        if ($sanctumPath !== null && ! $this->sanctum->isAvailable()) {
            $this->gate->assertSanctumAvailable($sanctumPath);
        }
    }
}
