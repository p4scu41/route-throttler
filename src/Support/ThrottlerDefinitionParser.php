<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

use InvalidArgumentException;

final class ThrottlerDefinitionParser
{
    public function __construct(
        private readonly ThrottleValueGate $gate,
    ) {}

    /**
     * Validate defaults and merge them over package defaults.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public function normalizeDefaults(array $config, string $basePath = 'route-throttler', bool $resolveContainerBindings = true): array
    {
        $rawDefaults = array_key_exists('defaults', $config)
            ? $config['defaults']
            : ConfigurationMerger::PACKAGE_DEFAULTS;

        if (! is_array($rawDefaults)) {
            throw new InvalidArgumentException("Invalid configuration at {$basePath}.defaults: must be an array.");
        }

        $normalizedDefaults = $this->gate->validateEntry(
            $rawDefaults,
            "{$basePath}.defaults",
            allowRoutes: false,
            resolveContainerBindings: $resolveContainerBindings,
        );

        return array_replace(ConfigurationMerger::PACKAGE_DEFAULTS, $normalizedDefaults);
    }

    /**
     * Split a throttler definition into ordered raw entries.
     *
     * @return array{is_list: bool, entries: list<array<mixed>>}
     */
    public function parseDefinition(mixed $definition, string $path): array
    {
        if (! is_array($definition)) {
            throw new InvalidArgumentException("Invalid throttler definition at {$path}: must be an entry or a list of entries.");
        }

        if ($definition === []) {
            return ['is_list' => false, 'entries' => [[]]];
        }

        if (! array_is_list($definition)) {
            /** @var array<mixed> $definition */
            return ['is_list' => false, 'entries' => [$definition]];
        }

        $entries = [];

        foreach ($definition as $index => $entry) {
            if (! is_array($entry)) {
                throw new InvalidArgumentException("Invalid throttler definition at {$path}.{$index}: each list entry must be an array.");
            }

            /** @var array<mixed> $entry */
            $entries[] = $entry;
        }

        return ['is_list' => true, 'entries' => $entries];
    }
}
