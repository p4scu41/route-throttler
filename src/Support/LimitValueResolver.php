<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use InvalidArgumentException;
use P4scu41\RouteThrottler\Contracts\KeyResolver;
use P4scu41\RouteThrottler\Contracts\MaxAttemptsResolver;
use P4scu41\RouteThrottler\Contracts\WindowSecondsResolver;
use UnexpectedValueException;

final class LimitValueResolver
{
    private const string REQUEST_ATTRIBUTE = '_route_throttler_limit_resolvers';

    /**
     * @var array<string, object>
     */
    private array $instances = [];

    /**
     * @var array<string, string>
     */
    private array $keys = [];

    /**
     * @var array<string, int|MaxAttempts>
     */
    private array $maxAttempts = [];

    /**
     * @var array<string, int>
     */
    private array $windowSeconds = [];

    public function __construct(
        private readonly Container $container,
    ) {}

    public static function forRequest(Container $container, Request $request): self
    {
        $existing = $request->attributes->get(self::REQUEST_ATTRIBUTE);

        if ($existing instanceof self) {
            return $existing;
        }

        $resolvers = new self($container);
        $request->attributes->set(self::REQUEST_ATTRIBUTE, $resolvers);

        return $resolvers;
    }

    public function key(string $configured, Request $request): string
    {
        if (array_key_exists($configured, $this->keys)) {
            return $this->keys[$configured];
        }

        $resolver = $this->instance($configured);

        if (! $resolver instanceof KeyResolver) {
            throw new InvalidArgumentException("Invalid resolver [{$configured}]: must resolve to a KeyResolver.");
        }

        $value = $resolver->resolve($request);

        if ($value === '') {
            throw new UnexpectedValueException("KeyResolver [{$configured}] must return a non-empty string.");
        }

        return $this->keys[$configured] = $value;
    }

    public function maxAttempts(string $configured, Request $request): int|MaxAttempts
    {
        if (array_key_exists($configured, $this->maxAttempts)) {
            return $this->maxAttempts[$configured];
        }

        $resolver = $this->instance($configured);

        if (! $resolver instanceof MaxAttemptsResolver) {
            throw new InvalidArgumentException("Invalid resolver [{$configured}]: must resolve to a MaxAttemptsResolver.");
        }

        $value = $resolver->resolve($request);

        if ($value instanceof MaxAttempts) {
            return $this->maxAttempts[$configured] = $value;
        }

        if ($value < 1) {
            throw new UnexpectedValueException("MaxAttemptsResolver [{$configured}] must return an integer greater than or equal to 1 or MaxAttempts::Unlimited.");
        }

        return $this->maxAttempts[$configured] = $value;
    }

    public function windowSeconds(string $configured, Request $request): int
    {
        if (array_key_exists($configured, $this->windowSeconds)) {
            return $this->windowSeconds[$configured];
        }

        $resolver = $this->instance($configured);

        if (! $resolver instanceof WindowSecondsResolver) {
            throw new InvalidArgumentException("Invalid resolver [{$configured}]: must resolve to a WindowSecondsResolver.");
        }

        $value = $resolver->resolve($request);

        if ($value < 1) {
            throw new UnexpectedValueException("WindowSecondsResolver [{$configured}] must return an integer greater than or equal to 1.");
        }

        return $this->windowSeconds[$configured] = $value;
    }

    private function instance(string $configured): object
    {
        if (array_key_exists($configured, $this->instances)) {
            return $this->instances[$configured];
        }

        $resolver = $this->container->make($configured);

        if (! is_object($resolver)) {
            throw new InvalidArgumentException("Invalid resolver [{$configured}]: must resolve to an object implementing the required resolver contract.");
        }

        return $this->instances[$configured] = $resolver;
    }
}
