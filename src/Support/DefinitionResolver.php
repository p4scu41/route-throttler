<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

use InvalidArgumentException;

final class DefinitionResolver
{
    /**
     * @var array<string, array{hasDefaults: bool, defaults: mixed, raw: mixed, definition: ThrottlerDefinition}>
     */
    private array $cache = [];

    public function __construct(
        private readonly ThrottleValueGate $gate,
        private readonly ThrottlerDefinitionParser $parser,
    ) {}

    /**
     * Resolve a named throttler's base entries with inherited defaults.
     *
     * @param  array<string, mixed>  $config
     */
    public function resolve(string $name, array $config): ThrottlerDefinition
    {
        if (! ThrottlerName::isValid($name)) {
            throw new InvalidArgumentException("Invalid throttler name [{$name}].");
        }

        $throttlers = $config['throttlers'] ?? [];

        if (! is_array($throttlers) || ! array_key_exists($name, $throttlers)) {
            throw new InvalidArgumentException("Unknown throttler [{$name}].");
        }

        $hasDefaults = array_key_exists('defaults', $config);
        $rawDefaults = $hasDefaults ? $config['defaults'] : null;
        $rawDefinition = $throttlers[$name];

        $cached = $this->cache[$name] ?? null;

        if (
            $cached !== null
            && $cached['hasDefaults'] === $hasDefaults
            && $cached['defaults'] === $rawDefaults
            && $cached['raw'] === $rawDefinition
        ) {
            return $cached['definition'];
        }

        $effectiveDefaults = $this->parser->normalizeDefaults($config, resolveContainerBindings: false);

        $parsed = $this->parser->parseDefinition($rawDefinition, "route-throttler.throttlers.{$name}");
        $isList = $parsed['is_list'];

        $entries = [];

        foreach ($parsed['entries'] as $index => $rawEntry) {
            $entryPath = $isList
                ? "route-throttler.throttlers.{$name}.{$index}"
                : "route-throttler.throttlers.{$name}";

            $normalized = $this->gate->validateEntry($rawEntry, $entryPath, allowRoutes: true, resolveContainerBindings: false);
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

        $definition = new ThrottlerDefinition($name, $entries);

        $this->cache[$name] = [
            'hasDefaults' => $hasDefaults,
            'defaults' => $rawDefaults,
            'raw' => $rawDefinition,
            'definition' => $definition,
        ];

        return $definition;
    }
}
