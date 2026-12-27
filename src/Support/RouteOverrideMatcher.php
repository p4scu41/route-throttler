<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use InvalidArgumentException;

final class RouteOverrideMatcher
{
    private const string ROUTE_NAME_PATTERN = '/^[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*\z/';

    private const string HOST_LABEL_PATTERN = '/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\z/';

    private const string URI_LITERAL_SEGMENT_PATTERN = '/^[A-Za-z0-9_~-]+(?:\.[A-Za-z0-9_~-]+)*\z/';

    private const string URI_EMBEDDED_SEGMENT_PATTERN = '/^(?:[A-Za-z0-9._~@-]+|\{[A-Za-z_][A-Za-z0-9_]*\??\})+\z/';

    private const string URI_ROOT_PATTERN = '/^(?:[A-Z][A-Z0-9-]*_)?\/\z/';

    /**
     * Match the most specific route override list for the request.
     *
     * Keys are expected to be validated and have normalized domain hosts.
     *
     * @param  array<string, list<array<string, mixed>>>  $routes
     * @return list<array<string, mixed>>|null
     */
    public function match(array $routes, Request $request): ?array
    {
        foreach ($this->requestCandidateKeys($request) as $candidate) {
            if (array_key_exists($candidate, $routes)) {
                return $routes[$candidate];
            }
        }

        return null;
    }

    /**
     * The override keys that apply to a request, most specific first.
     *
     * @return list<string>
     */
    public function requestCandidateKeys(Request $request): array
    {
        $route = $request->route();
        $isRoute = $route instanceof Route;

        return $this->candidateKeys(
            RequestHost::fromRequest($request),
            $isRoute ? RouteIdentity::stableName($route) : null,
            $isRoute ? $route->uri() : null,
            $request->getMethod(),
        );
    }

    /**
     * Validate a static route override map's keys and list structure.
     *
     * @param  array<mixed>  $routes
     */
    public function validateRoutesMap(array $routes, string $path = 'routes'): void
    {
        foreach ($this->normalizeRouteEntries($routes, $path) as $entry) {
            $this->validateOverrideList($entry['value'], $entry['path']);
        }
    }

    /**
     * Validate route keys, normalize domain hosts, and reject normalized collisions.
     *
     * @param  array<mixed>  $routes
     * @return list<array{normalizedKey: string, path: string, value: mixed}>
     */
    public function normalizeRouteEntries(array $routes, string $path = 'routes'): array
    {
        $entries = [];
        $normalizedKeys = [];

        foreach ($routes as $key => $value) {
            $keyString = (string) $key;
            $keyPath = "{$path}.{$keyString}";
            $normalizedKey = $this->normalizeKey($keyString, $keyPath);

            if (array_key_exists($normalizedKey, $normalizedKeys)) {
                throw new InvalidArgumentException("Invalid configuration at {$keyPath}: duplicate route override key [{$normalizedKey}] after host normalization.");
            }

            $normalizedKeys[$normalizedKey] = true;

            // A single entry is shorthand for a one-entry list, as for throttler definitions.
            if (is_array($value) && $value !== [] && ! array_is_list($value)) {
                $value = [$value];
            }

            $entries[] = [
                'normalizedKey' => $normalizedKey,
                'path' => $keyPath,
                'value' => $value,
            ];
        }

        return $entries;
    }

    /**
     * Validate a route override key against the strict documented syntax.
     *
     * Validation is syntax-only and does not check registered routes or hosts.
     */
    public function validateKey(string $key, string $path = 'route key'): void
    {
        $this->normalizeKey($key, $path);
    }

    /**
     * Validate a route override key and normalize its domain host to lowercase.
     */
    public function normalizeKey(string $key, string $path = 'route key'): string
    {
        if ($key === '') {
            throw new InvalidArgumentException("Invalid route override key at {$path}: key must not be empty.");
        }

        if (preg_match('/\s/', $key) === 1) {
            throw new InvalidArgumentException("Invalid route override key at {$path}: whitespace is not allowed.");
        }

        [$host, $component] = $this->splitDomainQualifiedKey($key, $path);

        if ($host !== null) {
            $this->validateHost($host, $path);
        }

        $this->validateRouteComponent($component, $path);

        return $host === null ? $key : strtolower($host).':'.$component;
    }

    /**
     * Validate a static route override value.
     */
    public function validateOverrideList(mixed $overrideList, string $path = 'route override'): void
    {
        if (! is_array($overrideList) || ! array_is_list($overrideList)) {
            throw new InvalidArgumentException("Invalid route override at {$path}: value must be a non-empty list of arrays.");
        }

        if ($overrideList === []) {
            throw new InvalidArgumentException("Invalid route override at {$path}: value must be a non-empty list of arrays.");
        }

        foreach ($overrideList as $index => $entry) {
            if (! is_array($entry)) {
                throw new InvalidArgumentException("Invalid route override at {$path}.{$index}: each override entry must be an array.");
            }
        }
    }

    /**
     * @return array{0: string|null, 1: string}
     */
    private function splitDomainQualifiedKey(string $key, string $path): array
    {
        if (str_starts_with($key, '[')) {
            $closingBracket = strpos($key, ']');

            if ($closingBracket === false) {
                throw new InvalidArgumentException("Invalid route override key at {$path}: IPv6 hosts must be bracketed.");
            }

            $host = substr($key, 0, $closingBracket + 1);

            if (($key[$closingBracket + 1] ?? null) !== ':') {
                throw new InvalidArgumentException("Invalid route override key at {$path}: domain-qualified keys must use the host:route form.");
            }

            return [$host, substr($key, $closingBracket + 2)];
        }

        $separator = strpos($key, ':');

        if ($separator === false) {
            return [null, $key];
        }

        $host = substr($key, 0, $separator);
        $component = substr($key, $separator + 1);

        if ($host === '') {
            throw new InvalidArgumentException("Invalid route override key at {$path}: host must not be empty.");
        }

        return [$host, $component];
    }

    private function validateHost(string $host, string $path): void
    {
        if (str_starts_with($host, '[')) {
            $ipv6 = substr($host, 1, -1);

            if (filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                throw new InvalidArgumentException("Invalid route override key at {$path}: host must be a valid bracketed IPv6 address.");
            }

            return;
        }

        if ($host === '' || str_contains($host, '[') || str_contains($host, ']') || str_ends_with($host, '.')) {
            throw new InvalidArgumentException("Invalid route override key at {$path}: host is not valid.");
        }

        if (strlen($host) > 253) {
            throw new InvalidArgumentException("Invalid route override key at {$path}: host is not valid.");
        }

        foreach (explode('.', $host) as $label) {
            if (preg_match(self::HOST_LABEL_PATTERN, $label) !== 1) {
                throw new InvalidArgumentException("Invalid route override key at {$path}: host is not valid.");
            }
        }
    }

    /**
     * The override keys that apply to a route, most specific first.
     *
     * @return list<string>
     */
    public function candidateKeys(string $host, ?string $routeName, ?string $routeUri, string $method): array
    {
        $method = strtoupper($method);
        $methods = $method === 'HEAD' ? ['HEAD', 'GET'] : [$method];
        $methodUris = $routeUri === null
            ? []
            : array_map(static fn (string $method): string => $method.'_'.$routeUri, $methods);

        $candidates = [];

        if ($routeName !== null) {
            $candidates[] = $host.':'.$routeName;
        }

        foreach ($methodUris as $methodUri) {
            $candidates[] = $host.':'.$methodUri;
        }

        if ($routeUri !== null) {
            $candidates[] = $host.':'.$routeUri;
        }

        if ($routeName !== null) {
            $candidates[] = $routeName;
        }

        foreach ($methodUris as $methodUri) {
            $candidates[] = $methodUri;
        }

        if ($routeUri !== null) {
            $candidates[] = $routeUri;
        }

        return $candidates;
    }

    private function validateRouteComponent(string $component, string $path): void
    {
        if ($component === '') {
            throw new InvalidArgumentException("Invalid route override key at {$path}: route component must not be empty.");
        }

        if (preg_match(self::ROUTE_NAME_PATTERN, $component) === 1) {
            return;
        }

        $this->validateUri($component, $path);
    }

    private function validateUri(string $uri, string $path): void
    {
        if (preg_match(self::URI_ROOT_PATTERN, $uri) === 1) {
            return;
        }

        if (str_starts_with($uri, '/') || str_ends_with($uri, '/')) {
            throw new InvalidArgumentException("Invalid route override key at {$path}: URI components must not be empty.");
        }

        if (str_contains($uri, '//')) {
            throw new InvalidArgumentException("Invalid route override key at {$path}: URI components must not be empty.");
        }

        $allowEmbeddedUriSyntax = str_contains($uri, '/') || str_contains($uri, '{');

        foreach (explode('/', $uri) as $segment) {
            if ($segment === '') {
                throw new InvalidArgumentException("Invalid route override key at {$path}: URI components must not be empty.");
            }

            $pattern = $allowEmbeddedUriSyntax
                ? self::URI_EMBEDDED_SEGMENT_PATTERN
                : self::URI_LITERAL_SEGMENT_PATTERN;

            if (preg_match($pattern, $segment) === 1) {
                continue;
            }

            throw new InvalidArgumentException("Invalid route override key at {$path}: URI contains an invalid segment.");
        }
    }
}
