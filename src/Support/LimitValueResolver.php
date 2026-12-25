<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use InvalidArgumentException;
use P4scu41\RouteThrottler\Contracts\KeyResolver;
use P4scu41\RouteThrottler\Contracts\MaxAttemptsResolver;
use P4scu41\RouteThrottler\Contracts\RateLimitResponse;
use P4scu41\RouteThrottler\Contracts\RoutesResolver;
use P4scu41\RouteThrottler\Contracts\WindowSecondsResolver;
use Throwable;
use UnexpectedValueException;

final class LimitValueResolver
{
    private const string REQUEST_ATTRIBUTE = '_route_throttler_limit_resolvers';

    /**
     * @var array<string, object>
     */
    private array $instances = [];

    /**
     * @var array<string, mixed>
     */
    private array $results = [];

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
        $resolver = $this->instance($configured);

        if (! $resolver instanceof KeyResolver) {
            throw new InvalidArgumentException("Invalid resolver [{$configured}]: must resolve to a KeyResolver.");
        }

        $value = $this->result($configured, $resolver, $request);

        if (! is_string($value) || $value === '') {
            throw new UnexpectedValueException("KeyResolver [{$configured}] must return a non-empty string.");
        }

        return $value;
    }

    public function maxAttempts(string $configured, Request $request): int|MaxAttempts
    {
        $resolver = $this->instance($configured);

        if (! $resolver instanceof MaxAttemptsResolver) {
            throw new InvalidArgumentException("Invalid resolver [{$configured}]: must resolve to a MaxAttemptsResolver.");
        }

        $value = $this->result($configured, $resolver, $request);

        if ($value instanceof MaxAttempts) {
            return $value;
        }

        if (! is_int($value) || $value < 1) {
            throw new UnexpectedValueException("MaxAttemptsResolver [{$configured}] must return an integer greater than or equal to 1 or MaxAttempts::Unlimited.");
        }

        return $value;
    }

    public function windowSeconds(string $configured, Request $request): int
    {
        $resolver = $this->instance($configured);

        if (! $resolver instanceof WindowSecondsResolver) {
            throw new InvalidArgumentException("Invalid resolver [{$configured}]: must resolve to a WindowSecondsResolver.");
        }

        $value = $this->result($configured, $resolver, $request);

        if (! is_int($value) || $value < 1) {
            throw new UnexpectedValueException("WindowSecondsResolver [{$configured}] must return an integer greater than or equal to 1.");
        }

        return $value;
    }

    /**
     * @return list<array<mixed>>
     */
    public function routes(string $configured, Request $request): array
    {
        $resolver = $this->instance($configured);

        if (! $resolver instanceof RoutesResolver) {
            throw new InvalidArgumentException("Invalid resolver [{$configured}]: must resolve to a RoutesResolver.");
        }

        $value = $this->result($configured, $resolver, $request);

        if (! is_array($value) || ! array_is_list($value)) {
            throw new UnexpectedValueException("RoutesResolver [{$configured}] must return a list of override entry arrays.");
        }

        $entries = [];

        foreach ($value as $index => $entry) {
            if (! is_array($entry)) {
                throw new UnexpectedValueException("RoutesResolver [{$configured}] must return a list of override entry arrays; entry at index {$index} is not an array.");
            }

            $entries[] = $entry;
        }

        return $entries;
    }

    public function response(string $configured): RateLimitResponse
    {
        $response = $this->instance($configured);

        if (! $response instanceof RateLimitResponse) {
            throw new InvalidArgumentException("Invalid response [{$configured}]: must resolve to a RateLimitResponse.");
        }

        return $response;
    }

    /**
     * Resolve a container binding returned by a resolver without re-instantiating it later.
     */
    public function validateBinding(string $configured, string $contract): void
    {
        if (! $this->container->bound($configured)) {
            return;
        }

        try {
            $resolver = $this->instance($configured);
        } catch (Throwable $exception) {
            throw new InvalidArgumentException("Invalid resolver [{$configured}]: unable to resolve for binding.", 0, $exception);
        }

        if (! $resolver instanceof $contract) {
            throw new InvalidArgumentException("Invalid resolver [{$configured}]: must resolve to an object implementing {$contract}.");
        }
    }

    private function result(
        string $configured,
        KeyResolver|MaxAttemptsResolver|RoutesResolver|WindowSecondsResolver $resolver,
        Request $request,
    ): mixed {
        if (array_key_exists($configured, $this->results)) {
            return $this->results[$configured];
        }

        return $this->results[$configured] = $resolver->resolve($request);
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
