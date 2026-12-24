<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

use InvalidArgumentException;

final class DefinitionResolver
{
    private const string THROTTLER_NAME_PATTERN = '/^[A-Za-z0-9_-]+\z/';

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
        if (preg_match(self::THROTTLER_NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException("Invalid throttler name [{$name}].");
        }

        $throttlers = $config['throttlers'] ?? [];

        if (! is_array($throttlers) || ! array_key_exists($name, $throttlers)) {
            throw new InvalidArgumentException("Unknown throttler [{$name}].");
        }

        $effectiveDefaults = $this->parser->normalizeDefaults($config, resolveContainerBindings: false);

        $definition = $throttlers[$name];
        $parsed = $this->parser->parseDefinition($definition, "route-throttler.throttlers.{$name}");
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

        return new ThrottlerDefinition($name, $entries);
    }
}
