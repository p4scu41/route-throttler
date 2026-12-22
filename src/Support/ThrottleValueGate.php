<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

use Closure;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use P4scu41\RouteThrottler\Contracts\KeyResolver;
use P4scu41\RouteThrottler\Contracts\MaxAttemptsResolver;
use P4scu41\RouteThrottler\Contracts\RateLimitResponse;
use P4scu41\RouteThrottler\Contracts\RoutesResolver;
use P4scu41\RouteThrottler\Contracts\WindowSecondsResolver;
use ReflectionClass;
use Throwable;

final class ThrottleValueGate
{
    private const array OPTIONS = ['key', 'max_attempts', 'window_seconds', 'response', 'routes'];

    private const array BUILTIN_KEYS = ['ip', 'user', 'sanctum'];

    public function __construct(
        private readonly Container $container,
        private readonly SanctumKey $sanctum,
        private readonly RouteOverrideMatcher $matcher,
    ) {}

    /**
     * Validate and normalize a definition entry.
     *
     * @param  array<mixed>  $entry
     * @return array<string, mixed>
     */
    public function validateEntry(
        array $entry,
        string $path,
        bool $allowRoutes = true,
        bool $requireSanctumAvailability = false,
    ): array {
        $normalized = [];

        foreach ($entry as $option => $value) {
            if (! in_array($option, self::OPTIONS, true)) {
                $label = (string) $option;

                throw new InvalidArgumentException("Invalid configuration at {$path}.{$label}: unknown option [{$label}].");
            }

            if ($option === 'routes' && ! $allowRoutes) {
                throw new InvalidArgumentException("Invalid configuration at {$path}.routes: the [routes] option is not allowed here.");
            }

            $normalized[$option] = match ($option) {
                'key' => $this->normalizeKey($value, "{$path}.key", $requireSanctumAvailability),
                'max_attempts' => $this->normalizeMaxAttempts($value, "{$path}.max_attempts"),
                'window_seconds' => $this->normalizeWindowSeconds($value, "{$path}.window_seconds"),
                'response' => $this->normalizeResponse($value, "{$path}.response"),
                'routes' => $this->normalizeRoutes($value, "{$path}.routes", $requireSanctumAvailability),
            };
        }

        return $normalized;
    }

    public function assertSanctumAvailable(string $path): void
    {
        if (! $this->sanctum->isAvailable()) {
            throw new InvalidArgumentException("Invalid configuration at {$path}: the \"sanctum\" key strategy requires laravel/sanctum to be installed.");
        }
    }

    private function normalizeKey(mixed $value, string $path, bool $requireSanctumAvailability): string
    {
        if ($value instanceof MaxAttempts || $value instanceof Closure || ! is_string($value)) {
            throw new InvalidArgumentException("Invalid configuration at {$path}: key must be a built-in key strategy or a class/binding implementing ".KeyResolver::class.'.');
        }

        if (in_array($value, self::BUILTIN_KEYS, true)) {
            if ($value === 'sanctum' && $requireSanctumAvailability) {
                $this->assertSanctumAvailable($path);
            }

            return $value;
        }

        if ($value === 'unlimited') {
            throw new InvalidArgumentException("Invalid configuration at {$path}: [unlimited] is only valid for max_attempts.");
        }

        return $this->normalizeCustomContract($value, KeyResolver::class, 'key', $path);
    }

    private function normalizeMaxAttempts(mixed $value, string $path): int|MaxAttempts|string
    {
        if ($value instanceof MaxAttempts) {
            return $value;
        }

        if ($value instanceof Closure || is_object($value)) {
            throw new InvalidArgumentException("Invalid configuration at {$path}: max_attempts must be an integer, a positive integer string, [unlimited], MaxAttempts::Unlimited, or a class/binding implementing ".MaxAttemptsResolver::class.'.');
        }

        if (is_int($value)) {
            if ($value >= 1) {
                return $value;
            }

            throw new InvalidArgumentException("Invalid configuration at {$path}: max_attempts must be at least 1.");
        }

        if (is_string($value)) {
            if ($value === 'unlimited') {
                return MaxAttempts::Unlimited;
            }

            if (preg_match('/^[1-9][0-9]*\z/', $value) === 1) {
                return (int) $value;
            }

            if ($this->looksLikeInvalidNumericString($value)) {
                throw new InvalidArgumentException("Invalid configuration at {$path}: max_attempts positive integer strings must match ^[1-9][0-9]*$.");
            }

            if ($value === '') {
                throw new InvalidArgumentException("Invalid configuration at {$path}: max_attempts must not be empty.");
            }

            return $this->normalizeCustomContract($value, MaxAttemptsResolver::class, 'max_attempts', $path);
        }

        throw new InvalidArgumentException("Invalid configuration at {$path}: max_attempts must be an integer, a positive integer string, [unlimited], MaxAttempts::Unlimited, or a class/binding implementing ".MaxAttemptsResolver::class.'.');
    }

    private function normalizeWindowSeconds(mixed $value, string $path): int|string
    {
        if ($value instanceof MaxAttempts) {
            throw new InvalidArgumentException("Invalid configuration at {$path}: [unlimited] is only valid for max_attempts.");
        }

        if ($value instanceof Closure || is_object($value)) {
            throw new InvalidArgumentException("Invalid configuration at {$path}: window_seconds must be an integer, a positive integer string, or a class/binding implementing ".WindowSecondsResolver::class.'.');
        }

        if (is_int($value)) {
            if ($value >= 1) {
                return $value;
            }

            throw new InvalidArgumentException("Invalid configuration at {$path}: window_seconds must be at least 1.");
        }

        if (is_string($value)) {
            if ($value === 'unlimited') {
                throw new InvalidArgumentException("Invalid configuration at {$path}: [unlimited] is only valid for max_attempts.");
            }

            if (preg_match('/^[1-9][0-9]*\z/', $value) === 1) {
                return (int) $value;
            }

            if ($this->looksLikeInvalidNumericString($value)) {
                throw new InvalidArgumentException("Invalid configuration at {$path}: window_seconds positive integer strings must match ^[1-9][0-9]*$.");
            }

            if ($value === '') {
                throw new InvalidArgumentException("Invalid configuration at {$path}: window_seconds must not be empty.");
            }

            return $this->normalizeCustomContract($value, WindowSecondsResolver::class, 'window_seconds', $path);
        }

        throw new InvalidArgumentException("Invalid configuration at {$path}: window_seconds must be an integer, a positive integer string, or a class/binding implementing ".WindowSecondsResolver::class.'.');
    }

    private function normalizeResponse(mixed $value, string $path): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof MaxAttempts) {
            throw new InvalidArgumentException("Invalid configuration at {$path}: [unlimited] is only valid for max_attempts.");
        }

        if ($value instanceof Closure || ! is_string($value)) {
            throw new InvalidArgumentException("Invalid configuration at {$path}: response must be null or a class/binding implementing ".RateLimitResponse::class.'.');
        }

        if ($value === 'unlimited') {
            throw new InvalidArgumentException("Invalid configuration at {$path}: [unlimited] is only valid for max_attempts.");
        }

        if ($value === '') {
            throw new InvalidArgumentException("Invalid configuration at {$path}: response must not be empty.");
        }

        return $this->normalizeCustomContract($value, RateLimitResponse::class, 'response', $path);
    }

    /**
     * @return array<mixed, list<array<string, mixed>>>|string|null
     */
    private function normalizeRoutes(mixed $value, string $path, bool $requireSanctumAvailability): array|string|null
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof MaxAttempts) {
            throw new InvalidArgumentException("Invalid configuration at {$path}: [unlimited] is only valid for max_attempts.");
        }

        if (is_array($value)) {
            return $this->normalizeRoutesMap($value, $path, $requireSanctumAvailability);
        }

        if ($value instanceof Closure || ! is_string($value)) {
            throw new InvalidArgumentException("Invalid configuration at {$path}: routes must be null, an array map, or a class/binding implementing ".RoutesResolver::class.'.');
        }

        if ($value === 'unlimited') {
            throw new InvalidArgumentException("Invalid configuration at {$path}: [unlimited] is only valid for max_attempts.");
        }

        if ($value === '') {
            throw new InvalidArgumentException("Invalid configuration at {$path}: routes must not be empty.");
        }

        return $this->normalizeCustomContract($value, RoutesResolver::class, 'routes', $path);
    }

    /**
     * @param  array<mixed>  $routes
     * @return array<mixed, list<array<string, mixed>>>
     */
    private function normalizeRoutesMap(array $routes, string $path, bool $requireSanctumAvailability): array
    {
        $normalized = [];

        foreach ($routes as $key => $overrideList) {
            $keyString = (string) $key;
            $keyPath = "{$path}.{$keyString}";

            $normalizedKey = $this->matcher->normalizeKey($keyString, $keyPath);

            if (array_key_exists($normalizedKey, $normalized)) {
                throw new InvalidArgumentException("Invalid configuration at {$keyPath}: duplicate route override key [{$normalizedKey}] after host normalization.");
            }

            $this->matcher->validateOverrideList($overrideList, $keyPath);

            $normalizedList = [];

            /** @var array<mixed> $overrideEntry */
            foreach ($overrideList as $index => $overrideEntry) {
                $normalizedList[] = $this->validateEntry(
                    $overrideEntry,
                    "{$keyPath}.{$index}",
                    allowRoutes: false,
                    requireSanctumAvailability: $requireSanctumAvailability,
                );
            }

            $normalized[$normalizedKey] = $normalizedList;
        }

        return $normalized;
    }

    /**
     * @param  class-string  $contract
     */
    private function normalizeCustomContract(mixed $value, string $contract, string $option, string $path): string
    {
        if ($value instanceof Closure) {
            throw new InvalidArgumentException("Invalid configuration at {$path}: closure values are not supported.");
        }

        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException("Invalid configuration at {$path}: {$option} must resolve to a class/binding implementing {$contract}.");
        }

        if ($this->container->bound($value)) {
            try {
                $resolved = $this->container->make($value);
            } catch (Throwable $exception) {
                throw new InvalidArgumentException("Invalid configuration at {$path}: unable to resolve [{$value}] for {$option}.", 0, $exception);
            }

            if (! $resolved instanceof $contract) {
                throw new InvalidArgumentException("Invalid configuration at {$path}: [{$value}] must resolve to an object implementing {$contract}.");
            }

            return $value;
        }

        if (class_exists($value)) {
            $reflection = new ReflectionClass($value);

            if (! $reflection->isInstantiable()) {
                throw new InvalidArgumentException("Invalid configuration at {$path}: [{$value}] must be instantiable for {$option}.");
            }

            if (! $reflection->implementsInterface($contract)) {
                throw new InvalidArgumentException("Invalid configuration at {$path}: [{$value}] must implement {$contract} for {$option}.");
            }

            return $value;
        }

        throw new InvalidArgumentException("Invalid configuration at {$path}: [{$value}] is not a valid built-in value or class/binding implementing {$contract} for {$option}.");
    }

    private function looksLikeInvalidNumericString(string $value): bool
    {
        if (is_numeric($value)) {
            return true;
        }

        return trim($value) !== $value && preg_match('/[0-9]/', $value) === 1;
    }
}
