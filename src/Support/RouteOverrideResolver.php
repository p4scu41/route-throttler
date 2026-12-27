<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

use Illuminate\Http\Request;
use InvalidArgumentException;
use P4scu41\RouteThrottler\Contracts\KeyResolver;
use P4scu41\RouteThrottler\Contracts\MaxAttemptsResolver;
use P4scu41\RouteThrottler\Contracts\RateLimitResponse;
use P4scu41\RouteThrottler\Contracts\WindowSecondsResolver;
use UnexpectedValueException;

final class RouteOverrideResolver
{
    private const array DYNAMIC_CONTRACTS = [
        'key' => KeyResolver::class,
        'max_attempts' => MaxAttemptsResolver::class,
        'window_seconds' => WindowSecondsResolver::class,
        'response' => RateLimitResponse::class,
    ];

    public function __construct(
        private readonly RouteOverrideMatcher $matcher,
        private readonly ThrottleValueGate $gate,
    ) {}

    /**
     * @return list<EffectiveLimitEntry>
     */
    public function resolve(
        ThrottlerDefinition $definition,
        Request $request,
        LimitValueResolver $resolvers,
    ): array {
        $effectiveEntries = [];

        foreach ($definition->entries as $entry) {
            $overrides = $this->overridesForEntry($entry, $request, $resolvers);

            if ($overrides === null) {
                $effectiveEntries[] = EffectiveLimitEntry::fromBase($entry);

                continue;
            }

            $resolverName = is_string($entry->routes) ? $entry->routes : null;

            foreach ($overrides as $subIndex => $override) {
                $merged = array_replace([
                    'key' => $entry->key,
                    'max_attempts' => $entry->maxAttempts,
                    'window_seconds' => $entry->windowSeconds,
                    'response' => $entry->response,
                ], $override);

                try {
                    if ($resolverName !== null) {
                        $this->validateDynamicBindings($merged, $resolvers);
                    }

                    /** @var array{key: string, max_attempts: int|MaxAttempts|string, window_seconds: int|string, response: ?string} $effective */
                    $effective = $this->gate->validateEntry(
                        $merged,
                        "route-throttler.throttlers.{$definition->name}.entry-{$entry->position}.override-{$subIndex}",
                        allowRoutes: false,
                        requireSanctumAvailability: $resolverName !== null,
                        resolveContainerBindings: false,
                    );
                } catch (InvalidArgumentException $exception) {
                    if ($resolverName === null) {
                        throw $exception;
                    }

                    throw new UnexpectedValueException(
                        "RoutesResolver [{$resolverName}] returned an invalid override entry at index {$subIndex}: {$exception->getMessage()}",
                        0,
                        $exception,
                    );
                }

                $effectiveEntries[] = new EffectiveLimitEntry(
                    bucketIndex: $entry->position.'.'.$subIndex,
                    isOverride: true,
                    key: $effective['key'],
                    maxAttempts: $effective['max_attempts'],
                    windowSeconds: $effective['window_seconds'],
                    response: $effective['response'],
                );
            }
        }

        return $effectiveEntries;
    }

    /**
     * @param  array<mixed>  $entry
     */
    private function validateDynamicBindings(array $entry, LimitValueResolver $resolvers): void
    {
        foreach (self::DYNAMIC_CONTRACTS as $option => $contract) {
            if (! array_key_exists($option, $entry)) {
                continue;
            }

            $value = $entry[$option];

            if (! is_string($value) || $value === '' || $this->isBuiltIn($option, $value)) {
                continue;
            }

            $resolvers->validateBinding($value, $contract);
        }
    }

    private function isBuiltIn(string $option, string $value): bool
    {
        return match ($option) {
            'key' => in_array($value, ['ip', 'user', 'sanctum'], true),
            'max_attempts' => $value === 'unlimited' || preg_match('/^[1-9][0-9]*\z/', $value) === 1,
            'window_seconds' => preg_match('/^[1-9][0-9]*\z/', $value) === 1,
            default => false,
        };
    }

    /**
     * @return list<array<mixed>>|null
     */
    private function overridesForEntry(
        ThrottlerEntry $entry,
        Request $request,
        LimitValueResolver $resolvers,
    ): ?array {
        if (is_array($entry->routes)) {
            return $this->matcher->match($entry->routes, $request);
        }

        if (is_string($entry->routes)) {
            return $this->matcher->match(
                $this->validatedResolverRoutes($entry, $entry->routes, $request, $resolvers),
                $request,
            );
        }

        return null;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function validatedResolverRoutes(
        ThrottlerEntry $entry,
        string $resolverName,
        Request $request,
        LimitValueResolver $resolvers,
    ): array {
        $rawRoutes = $resolvers->routes($resolverName, $request);

        if ($rawRoutes === []) {
            return [];
        }

        // A list would otherwise read as routes named "0", "1" and silently apply no override.
        if (array_is_list($rawRoutes)) {
            throw new UnexpectedValueException("RoutesResolver [{$resolverName}] must return a route-keyed map, not a list of override entries.");
        }

        // Only the matched override is validated, so the cost does not grow with the map.
        $matchedRoutes = $this->matchedResolverRoute($rawRoutes, $resolverName, $request);

        $basePath = "route-throttler.throttlers.{$entry->throttler}.entry-{$entry->position}.routes";

        try {
            $normalizedRoutes = [];

            foreach ($this->matcher->normalizeRouteEntries($matchedRoutes, $basePath) as $routeEntry) {
                $routePath = $routeEntry['path'];
                $overrideList = $routeEntry['value'];
                $this->matcher->validateOverrideList($overrideList, $routePath);

                $normalizedList = [];

                /** @var array<mixed> $overrideEntry */
                foreach ($overrideList as $index => $overrideEntry) {
                    $merged = array_replace([
                        'key' => $entry->key,
                        'max_attempts' => $entry->maxAttempts,
                        'window_seconds' => $entry->windowSeconds,
                        'response' => $entry->response,
                    ], $overrideEntry);

                    $this->validateDynamicBindings($merged, $resolvers);

                    /** @var array<string, mixed> $normalizedEntry */
                    $normalizedEntry = $this->gate->validateEntry(
                        $merged,
                        "{$routePath}.{$index}",
                        allowRoutes: false,
                        requireSanctumAvailability: true,
                        resolveContainerBindings: false,
                    );

                    $normalizedList[] = $normalizedEntry;
                }

                $normalizedRoutes[$routeEntry['normalizedKey']] = $normalizedList;
            }
        } catch (InvalidArgumentException $exception) {
            throw new UnexpectedValueException(
                "RoutesResolver [{$resolverName}] returned an invalid route override map: {$exception->getMessage()}",
                0,
                $exception,
            );
        }

        return $normalizedRoutes;
    }

    /**
     * The one map item that applies to the request, or an empty array.
     *
     * @param  array<mixed>  $routes
     * @return array<mixed>
     */
    private function matchedResolverRoute(array $routes, string $resolverName, Request $request): array
    {
        $prefix = RequestHost::fromRequest($request).':';

        // Hosts are case-insensitive: lowercase the prefix of this host's keys.
        foreach ($routes as $key => $value) {
            $key = (string) $key;

            if (strncasecmp($key, $prefix, strlen($prefix)) !== 0 || str_starts_with($key, $prefix)) {
                continue;
            }

            $normalizedKey = $prefix.substr($key, strlen($prefix));

            if (array_key_exists($normalizedKey, $routes)) {
                throw new UnexpectedValueException("RoutesResolver [{$resolverName}] returned duplicate route override key [{$normalizedKey}] after host normalization.");
            }

            $routes[$normalizedKey] = $value;
        }

        foreach ($this->matcher->requestCandidateKeys($request) as $candidate) {
            if (array_key_exists($candidate, $routes)) {
                return [$candidate => $routes[$candidate]];
            }
        }

        return [];
    }
}
