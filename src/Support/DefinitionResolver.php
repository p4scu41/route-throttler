<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

use InvalidArgumentException;

final class DefinitionResolver
{
    private const string THROTTLER_NAME_PATTERN = '/^[A-Za-z0-9_-]+\z/';

    public function __construct(
        private readonly ThrottleValueGate $gate,
    ) {}

    /**
     * Resolve a named throttler's base entries with inherited defaults.
     *
     * @param  array<string, mixed>  $config
     */
    public function resolve(string $name, array $config): ThrottlerDefinition
    {
        if (preg_match(self::THROTTLER_NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException("Invalid throttler name [{$name}].");
        }

        $throttlers = $config['throttlers'] ?? [];

        if (! is_array($throttlers) || ! array_key_exists($name, $throttlers)) {
            throw new InvalidArgumentException("Unknown throttler [{$name}].");
        }

        $rawDefaults = array_key_exists('defaults', $config)
            ? $config['defaults']
            : ConfigurationMerger::PACKAGE_DEFAULTS;

        if (! is_array($rawDefaults)) {
            throw new InvalidArgumentException('Invalid configuration at route-throttler.defaults: must be an array.');
        }

        $normalizedDefaults = $this->gate->validateEntry(
            $rawDefaults,
            'route-throttler.defaults',
            allowRoutes: false,
        );
        $effectiveDefaults = array_replace(ConfigurationMerger::PACKAGE_DEFAULTS, $normalizedDefaults);

        $definition = $throttlers[$name];

        if (! is_array($definition)) {
            throw new InvalidArgumentException("Invalid throttler definition at route-throttler.throttlers.{$name}: must be an entry or a list of entries.");
        }

        $isList = $definition !== [] && array_is_list($definition);

        if ($definition === []) {
            /** @var list<array<mixed>> $rawEntries */
            $rawEntries = [[]];
        } elseif ($isList) {
            $rawEntries = [];

            foreach ($definition as $index => $entry) {
                if (! is_array($entry)) {
                    throw new InvalidArgumentException("Invalid throttler definition at route-throttler.throttlers.{$name}.{$index}: each list entry must be an array.");
                }

                $rawEntries[] = $entry;
            }
        } else {
            $rawEntries = [$definition];
        }

        $entries = [];

        foreach ($rawEntries as $index => $rawEntry) {
            $entryPath = $isList
                ? "route-throttler.throttlers.{$name}.{$index}"
                : "route-throttler.throttlers.{$name}";

            $normalized = $this->gate->validateEntry($rawEntry, $entryPath, allowRoutes: true);
            $effective = array_replace($effectiveDefaults, $normalized);

            $entries[] = new ThrottlerEntry(
                throttler: $name,
                position: $index + 1,
                key: $effective['key'],
                maxAttempts: $effective['max_attempts'],
                windowSeconds: $effective['window_seconds'],
                response: $effective['response'],
                routes: $normalized['routes'] ?? null,
            );
        }

        return new ThrottlerDefinition($name, $entries);
    }
}
