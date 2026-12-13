# Route Throttler — Package Specification

- **Status:** Draft
- **Package:** `p4scu41/route-throttler`
- **Namespace:** `P4scu41\RouteThrottler`
- **Framework:** Laravel 12 / 13
- **PHP:** 8.3+

## 1. Summary

Route Throttler is a small Laravel package that provides route-level request
throttling on top of Laravel's built-in `Illuminate\Cache\RateLimiter`.

The package exposes:

- a `route-throttler` middleware alias that can be attached to routes and
  route groups;
- a publishable `config/route-throttler.php` file with `key`, `max_attempts`,
  and `window_seconds` options;
- built-in key strategies plus contract-based custom resolvers for key,
  maximum attempts, and window duration;
- a contract-based custom response for blocked requests;
- standard Laravel rate-limit behavior: `429 Too Many Attempts` responses and
  `X-RateLimit-*` / `Retry-After` headers.

The same configuration values accept either a built-in form or a class that
implements the corresponding contract. There are no separate resolver config
keys.

No database tables or migrations are required. The limiter uses the
application's configured cache store.

## 2. Goals

- Allow a route to be throttled by adding middleware in the route definition.
- Support two built-in identity strategies: client IP and authenticated user.
- Make the request budget and window configurable globally and per route.
- Allow applications to replace key, max-attempts, and window behavior by
  assigning a contract implementation to the same config value.
- Allow applications to customize the blocked response with a contract
  implementation.
- Reuse Laravel's `RateLimiter` and exception/response conventions.
- Keep the package small, predictable, and compatible with route/config caching.

## 3. Non-goals

The initial version does **not** include:

- named limiter profiles or presets;
- closure-based resolver configuration (custom behavior must be implemented as
  classes implementing the package contracts);
- multiple simultaneous limits per middleware instance;
- weighted limits, quotas, or billing-style counters;
- a database driver, dashboard, or Artisan commands.

These can be added later without breaking the public API described here.

## 4. Public API

### 4.1 Middleware alias

The service provider registers the alias `route-throttler` for
`P4scu41\RouteThrottler\Http\Middleware\ThrottleRouteRequests`.

Minimal usage:

```php
use Illuminate\Support\Facades\Route;

Route::get('/reports', ReportController::class)
    ->middleware('route-throttler');
```

The middleware may also be referenced by class:

```php
use P4scu41\RouteThrottler\Http\Middleware\ThrottleRouteRequests;

Route::get('/reports', ReportController::class)
    ->middleware(ThrottleRouteRequests::class);
```

### 4.2 Per-route overrides

The middleware accepts up to three optional, positional parameters:

```php
Route::post('/login', LoginController::class)
    ->middleware('route-throttler:ip,5,60');
```

Parameter order:

| Position | Parameter        | Example                                         | Falls back to config key |
|----------|------------------|-------------------------------------------------|--------------------------|
| 1        | `key`            | `ip`, `user`, or a `KeyResolver` class          | `key`                    |
| 2        | `max_attempts`   | `5` or a `MaxAttemptsResolver` class            | `max_attempts`           |
| 3        | `window_seconds` | `60` or a `WindowSecondsResolver` class         | `window_seconds`         |

Rules:

- An explicitly provided parameter takes precedence over the corresponding
  config value.
- Omitted or empty parameters fall back to the published configuration.
- Each value goes through the same validation gate as config values:
  - `key` accepts `ip`, `user`, or a class/container binding implementing
    `KeyResolver`;
  - `max_attempts` and `window_seconds` accept an integer, an integer-valued
    numeric string, or a class/container binding implementing their resolver
    contract.
- Invalid values must throw `InvalidArgumentException` before the request is
  passed to the application.

Examples:

```php
// Uses config values for every option.
->middleware('route-throttler');

// Uses the built-in "user" key and the configured max/window.
->middleware('route-throttler:user');

// Uses "ip" with 10 attempts per 30 seconds.
->middleware('route-throttler:ip,10,30');

// Uses a custom key resolver for this route only.
->middleware('route-throttler:'.TenantKeyResolver::class);
```

### 4.3 Configuration file

The package ships `config/route-throttler.php` and merges it under the
`route-throttler` key. Applications may publish it with the
`route-throttler-config` tag.

```php
<?php

declare(strict_types=1);

use App\RouteThrottling\PlanMaxAttemptsResolver;
use App\RouteThrottling\PlanWindowSecondsResolver;

return [

    /*
     * "ip", "user", or a class-string/container binding implementing
     * P4scu41\RouteThrottler\Contracts\KeyResolver.
     */
    'key' => env('ROUTE_THROTTLER_KEY', 'ip'),

    /*
     * Integer >= 1, integer-valued numeric string, or a class-string/container
     * binding implementing MaxAttemptsResolver.
     */
    'max_attempts' => env('ROUTE_THROTTLER_MAX_ATTEMPTS', 60),

    /*
     * Integer >= 1, integer-valued numeric string, or a class-string/container
     * binding implementing WindowSecondsResolver.
     */
    'window_seconds' => env('ROUTE_THROTTLER_WINDOW_SECONDS', 60),

    /*
     * null, or a class-string/container binding implementing RateLimitResponse.
     */
    'response' => null,

];
```

Example using custom resolvers with the standard config keys:

```php
'key' => \App\RouteThrottling\TenantKeyResolver::class,
'max_attempts' => PlanMaxAttemptsResolver::class,
'window_seconds' => PlanWindowSecondsResolver::class,
```

| Key              | Accepted forms                                                       | Default |
|------------------|----------------------------------------------------------------------|---------|
| `key`            | `ip`, `user`, or class/binding implementing `KeyResolver`            | `ip`    |
| `max_attempts`   | integer `>= 1`, integer-valued numeric string, or class/binding implementing `MaxAttemptsResolver` | `60` |
| `window_seconds` | integer `>= 1`, integer-valued numeric string, or class/binding implementing `WindowSecondsResolver` | `60` |
| `response`       | `null` or class/binding implementing `RateLimitResponse`             | `null`  |

Custom classes are resolved through Laravel's service container, so constructor
dependency injection and interface bindings are supported. The configured value
may be a concrete class name or a container binding key that resolves to an
implementation of the required contract.

The configuration must work with `php artisan config:cache`.

### 4.4 Contract-based resolvers

Custom resolvers are classes, not closures. Each resolver receives the current
`Illuminate\Http\Request` and is resolved from the container once per request.

A config value is treated as a custom resolver when it is not one of the
built-in forms for that option. The validation gate described in section 8
then checks that the value resolves to the required contract.

#### Key resolver

Contract: `P4scu41\RouteThrottler\Contracts\KeyResolver`

```php
namespace P4scu41\RouteThrottler\Contracts;

use Illuminate\Http\Request;

interface KeyResolver
{
    /**
     * Resolve the rate-limit identity for the request.
     *
     * Return the identity value only (for example a user ID or tenant ID).
     * The package scopes and hashes this value before using it as a cache key.
     */
    public function resolve(Request $request): string;
}
```

Example:

```php
namespace App\RouteThrottling;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\KeyResolver;

final class TenantKeyResolver implements KeyResolver
{
    public function resolve(Request $request): string
    {
        return (string) ($request->user()?->tenant_id ?? $request->ip());
    }
}
```

```php
'key' => \App\RouteThrottling\TenantKeyResolver::class,
```

The returned value is an identity, not a complete cache key. It must be a
non-empty string.

#### Max-attempts resolver

Contract: `P4scu41\RouteThrottler\Contracts\MaxAttemptsResolver`

```php
namespace P4scu41\RouteThrottler\Contracts;

use Illuminate\Http\Request;

interface MaxAttemptsResolver
{
    public function resolve(Request $request): int;
}
```

Example:

```php
namespace App\RouteThrottling;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\MaxAttemptsResolver;

final class PlanMaxAttemptsResolver implements MaxAttemptsResolver
{
    public function resolve(Request $request): int
    {
        return $request->user()?->isPro() ? 600 : 60;
    }
}
```

```php
'max_attempts' => \App\RouteThrottling\PlanMaxAttemptsResolver::class,
```

The returned value must be greater than or equal to `1`. There is no sentinel
for unlimited requests in v1.

#### Window-seconds resolver

Contract: `P4scu41\RouteThrottler\Contracts\WindowSecondsResolver`

```php
namespace P4scu41\RouteThrottler\Contracts;

use Illuminate\Http\Request;

interface WindowSecondsResolver
{
    public function resolve(Request $request): int;
}
```

Example:

```php
namespace App\RouteThrottling;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\WindowSecondsResolver;

final class PlanWindowSecondsResolver implements WindowSecondsResolver
{
    public function resolve(Request $request): int
    {
        return $request->user()?->isPro() ? 300 : 60;
    }
}
```

```php
'window_seconds' => \App\RouteThrottling\PlanWindowSecondsResolver::class,
```

The returned value must be greater than or equal to `1`.

### 4.5 Custom blocked response

Contract: `P4scu41\RouteThrottler\Contracts\RateLimitResponse`

```php
namespace P4scu41\RouteThrottler\Contracts;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Support\RateLimitContext;
use Symfony\Component\HttpFoundation\Response;

interface RateLimitResponse
{
    public function toResponse(Request $request, RateLimitContext $context): Response;
}
```

`RateLimitContext` is a readonly value object:

```php
namespace P4scu41\RouteThrottler\Support;

final readonly class RateLimitContext
{
    public function __construct(
        public int $maxAttempts,
        public int $remaining,
        public int $retryAfter,
        public int $resetAt,
    ) {}
}
```

- `maxAttempts` is the effective limit for the request.
- `remaining` is `0` for blocked requests.
- `retryAfter` is the number of seconds until the window resets, with a
  minimum of `1`.
- `resetAt` is the Unix timestamp at which the bucket becomes available.

Example:

```php
namespace App\RouteThrottling;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\RateLimitResponse;
use P4scu41\RouteThrottler\Support\RateLimitContext;
use Symfony\Component\HttpFoundation\Response;

final class JsonRateLimitResponse implements RateLimitResponse
{
    public function toResponse(Request $request, RateLimitContext $context): Response
    {
        return response()->json([
            'message' => 'Too many requests.',
            'retry_after' => $context->retryAfter,
        ], 429);
    }
}
```

```php
'response' => \App\RouteThrottling\JsonRateLimitResponse::class,
```

Behavior:

- The custom response class is resolved from the container when a request is
  blocked.
- The returned response is passed through unchanged.
- The package merges the standard rate-limit headers into the response only
  when the custom response did not already set them; custom values win.
- The package does not force status `429`. Returning `429` is recommended, but
  a custom response may return another status (for example a redirect or a
  challenge page).
- If `response` is `null`, the middleware throws
  `Illuminate\Http\Exceptions\ThrottleRequestsException`, preserving Laravel's
  default HTML/JSON `429` behavior.

## 5. Key resolution

The middleware resolves a bucket identity from the request.

### 5.1 Built-in `key = ip`

Use `$request->ip()`.

All requests from the same IP share the same budget for the same route scope,
regardless of authentication state.

### 5.2 Built-in `key = user`

Use the authenticated user's identifier:

```php
$request->user()?->getAuthIdentifier()
```

The identifier is cast to a string.

If no authenticated user is available, the middleware falls back to
`$request->ip()`. This prevents guests from being completely unthrottled and
avoids throwing a 500 error when the middleware is accidentally placed before
authentication middleware.

When using `key = user`, the `route-throttler` middleware should run **after**
the application's `auth` middleware so that `$request->user()` is populated.
If it runs first, every request is treated as a guest and throttled by IP.

### 5.3 Custom key resolver

When `key` is a class or container binding that resolves to a `KeyResolver`, the
middleware resolves the identity through that class.

Rules:

- The resolver result must be a non-empty string.
- The custom resolver replaces the built-in `ip` / `user` behavior.
- The resolver may return any identity (user ID, tenant ID, API-token hash,
  etc.). Do not return a full cache key; the package hashes and scopes it.

### 5.4 Bucket scope

Limits are scoped to the matched route, not globally to the application. The
bucket is derived from:

- HTTP method;
- route domain;
- matched route URI (the route pattern, so dynamic parameters share a bucket);
- resolved key strategy (`ip`, `user`, or `custom:{configured-key-value}`);
- resolved identifier.

Conceptual cache key:

```text
route-throttler:{sha1(method|domain|route-uri|key-strategy|identifier)}
```

If no route is available, use the request path in place of the route URI.

Consequences:

- `GET /users/1` and `GET /users/2` share a bucket for the same client.
- `GET /users/1` and `POST /users/1` are separate buckets.
- Two different routes never share a bucket, even when using the same config.
- Changing the configured key resolver starts a separate bucket, because the
  configured key value is part of the key strategy.

Buckets must not leak raw IP addresses or user identifiers into cache keys;
hash the composed signature.

## 6. Request lifecycle

For each request passing through the middleware:

1. Build the effective values:
   - start with `config('route-throttler')`;
   - replace a value with the corresponding middleware parameter when one is
     explicitly provided.
2. Pass the effective `key` through the validation gate:
   - `ip` and `user` select the built-in strategy;
   - anything else must resolve to a `KeyResolver`.
3. Pass the effective `max_attempts` through the validation gate:
   - an integer or integer-valued numeric string is used directly;
   - anything else must resolve to a `MaxAttemptsResolver`.
4. Pass the effective `window_seconds` through the validation gate:
   - an integer or integer-valued numeric string is used directly;
   - anything else must resolve to a `WindowSecondsResolver`.
5. Validate all resolved values:
   - key identity must be a non-empty string;
   - max attempts and window seconds must be `>= 1`.
6. Build the scoped cache key.
7. Ask `RateLimiter::tooManyAttempts($key, $maxAttempts)`.
8. If the limit is exceeded:
   - do **not** increment the counter;
   - calculate `$retryAfter = max(1, $limiter->availableIn($key))`;
   - build a `RateLimitContext`;
   - return the configured `RateLimitResponse` when available, or throw
     `Illuminate\Http\Exceptions\ThrottleRequestsException`;
   - merge rate-limit headers as described in section 7.
9. Otherwise call `RateLimiter::hit($key, $windowSeconds)`.
10. Pass the request to the next middleware/controller.
11. Add success rate-limit headers to the response.

Resolvers are resolved from the container once per request and receive the
current request. A resolver must be deterministic for the duration of that
request; the middleware calls each configured resolver at most once.

The counter is incremented **before** the downstream request runs, matching
Laravel's throttle middleware semantics. A failed downstream request still
consumes an attempt. Requests rejected with `429` do not consume an attempt and
therefore do not extend the lockout window.

Exactly `max_attempts` requests are allowed per window. For example, with
`max_attempts = 5`, requests 1–5 pass and request 6 is rejected until the
window expires.

## 7. HTTP contract

### 7.1 Allowed requests

The response is returned unchanged, with these headers added (unless an
existing `X-RateLimit-Remaining` header indicates a stricter upstream limit):

```http
X-RateLimit-Limit: 5
X-RateLimit-Remaining: 4
```

`X-RateLimit-Remaining` is calculated after the current request has consumed
an attempt and must never be negative.

### 7.2 Blocked requests

By default, the middleware throws `ThrottleRequestsException`, letting Laravel
render the standard `429 Too Many Attempts` response for HTML and JSON clients.

Headers on the exception:

```http
X-RateLimit-Limit: 5
X-RateLimit-Remaining: 0
Retry-After: 42
X-RateLimit-Reset: 1765552800
```

- `Retry-After` is the whole number of seconds until the window resets, with a
  minimum of `1`.
- `X-RateLimit-Reset` is the Unix timestamp at which the bucket becomes
  available again.

When a custom `RateLimitResponse` is configured, its response replaces the
exception. The middleware merges the same standard headers into that response
when they are not already present. Header values explicitly set by the custom
response take precedence.

The default package behavior must not introduce a custom error envelope for
`429` responses.

## 8. Validation gate

Every effective `key`, `max_attempts`, and `window_seconds` value passes through
one validation gate, regardless of whether it came from the config file or a
route middleware parameter.

### 8.1 Accepted values

| Option           | Built-in form                                  | Custom form                                      |
|------------------|------------------------------------------------|--------------------------------------------------|
| `key`            | `ip`, `user`                                   | class/binding implementing `KeyResolver`         |
| `max_attempts`   | integer `>= 1` or integer-valued numeric string | class/binding implementing `MaxAttemptsResolver` |
| `window_seconds` | integer `>= 1` or integer-valued numeric string | class/binding implementing `WindowSecondsResolver` |

A string is treated as a custom class/binding only when it is not one of the
built-in forms for that option. Resolution failures, missing classes, and
objects that do not implement the required contract are invalid.

For `response`:

- `null` selects the default exception behavior;
- any other value must resolve to a `RateLimitResponse`.

### 8.2 Failure behavior

Configuration and classes are validated on first use by the middleware.

Invalid input includes:

- an unknown built-in `key` value that cannot be resolved as a `KeyResolver`;
- non-numeric, non-class values for `max_attempts` or `window_seconds`;
- numeric values below `1`;
- a class/binding that cannot be resolved;
- a resolved object that does not implement the required contract;
- a custom key resolver returning an empty string;
- a custom max-attempts or window resolver returning a value below `1`.

For invalid configuration or class contracts, throw `InvalidArgumentException`
with a message naming the offending config key. For invalid values returned by
a resolver at runtime, throw `UnexpectedValueException` naming the resolver.

Do not silently substitute defaults for invalid explicit values. Missing config
values fall back to the package defaults (`ip`, `60`, `60`) and the default
exception response.

Custom response classes are instantiated only when a request is blocked. An
invalid `response` class therefore fails on the first blocked request rather
than on every request.

## 9. Laravel integration

### 9.1 Service provider

`RouteThrottlerServiceProvider` must:

- merge `config/route-throttler.php` under `route-throttler`;
- publish the config under the existing `route-throttler` and
  `route-throttler-config` tags;
- register the `route-throttler` middleware alias through the router;
- resolve `Illuminate\Cache\RateLimiter` from the container when handling
  requests.

Custom resolver and response classes are resolved through the application
container by the middleware. The package does not need to bind the contracts
unless the application wants to use interface binding keys in config.

### 9.2 Cache behavior

The limiter uses Laravel's default cache store. For multi-server applications,
the application must configure a shared cache store (for example Redis or the
database cache) so all nodes enforce the same limits.

Counters use `RateLimiter`'s cache operations. The middleware performs the
standard check-then-hit sequence; cache increments are atomic, but a small
race between concurrent requests may allow slight overshoot. This matches
Laravel's built-in throttle behavior and is acceptable for the initial version.

### 9.3 Middleware ordering

- The middleware may be applied to individual routes or route groups.
- For `key = user`, ensure authentication middleware runs first. The same
  applies to custom resolvers that read `$request->user()` or other
  authentication state.
- The middleware has no effect on console commands or queued jobs.

### 9.4 Composer requirements

The implementation uses classes from:

- `illuminate/cache` — `RateLimiter`;
- `illuminate/http` — `Request` and `ThrottleRequestsException`;
- `illuminate/routing` — middleware alias registration;
- `illuminate/support` — service provider integration;
- `symfony/http-foundation` — `Response` return type for custom responses.

Each must support the same Laravel versions as the package (`^12.0 || ^13.0`,
following the existing `composer.json` constraints).

## 10. Proposed file layout

```text
config/
  route-throttler.php
src/
  Contracts/
    KeyResolver.php
    MaxAttemptsResolver.php
    WindowSecondsResolver.php
    RateLimitResponse.php
  Http/
    Middleware/
      ThrottleRouteRequests.php
  Support/
    RateLimitContext.php
    RateLimitKey.php          # "ip" | "user" enum/helper
    ThrottleValueGate.php     # built-in vs class/binding validation
  RouteThrottlerServiceProvider.php
tests/
  Feature/
    ThrottleRouteRequestsTest.php
    CustomResolversTest.php
    CustomResponseTest.php
  Unit/
    RateLimitConfigurationTest.php
    ThrottleValueGateTest.php
```

The existing `RouteThrottler` class and facade may remain, but they are not part
of the v1 public API. The middleware, configuration file, and contracts are the
supported surface.

## 11. Testing requirements

Feature tests must cover at least:

1. Request passes while under the configured limit.
2. The request at `max_attempts + 1` returns `429`.
3. A blocked request includes `X-RateLimit-Limit`, `X-RateLimit-Remaining: 0`,
   `Retry-After`, and `X-RateLimit-Reset`.
4. A successful request includes `X-RateLimit-Limit` and the correct
   `X-RateLimit-Remaining`.
5. Different IP addresses have independent buckets.
6. `key = user` isolates authenticated users from each other.
7. `key = user` falls back to the IP for guests.
8. `key = ip` treats authenticated and guest requests from the same IP as the
   same identity.
9. Route-level parameters override config values.
10. Omitted middleware parameters use config values.
11. The window resets after `window_seconds` elapse.
12. Different routes do not share buckets.
13. Invalid built-in `key`, numeric `max_attempts`, or numeric
    `window_seconds` values throw `InvalidArgumentException`.
14. The middleware alias is registered and usable with `->middleware('route-throttler')`.
15. Config publishing works under the `route-throttler-config` tag.
16. Setting `key` to a `KeyResolver` class uses the custom identity and
    controls the bucket.
17. Setting `max_attempts` to a `MaxAttemptsResolver` class controls how many
    requests are allowed.
18. Setting `window_seconds` to a `WindowSecondsResolver` class controls when
    the bucket resets.
19. Custom resolvers may receive constructor dependencies from the container.
20. A route middleware parameter may provide a custom resolver class and
    override the config value.
21. Built-in values continue to work when no custom class is configured.
22. Integer-valued numeric strings are accepted for max attempts and window
    seconds.
23. A custom `RateLimitResponse` renders the blocked response.
24. Standard rate-limit headers are merged into the custom response.
25. Headers explicitly set by the custom response are not overwritten.
26. A custom response may return a status other than `429`.
27. Invalid custom resolver or response classes throw `InvalidArgumentException`.
28. A resolver returning an empty key, or a max/window value below `1`, throws
    `UnexpectedValueException`.

Tests should use Pest and Orchestra Testbench, consistent with the repository.
Use a controllable clock (for example `$this->travel()`) for window-expiry tests.
Reset the rate limiter or use a fresh cache between tests to prevent leakage.

## 12. Acceptance criteria

The package is complete when:

- a Laravel application can install it and throttle a route with
  `->middleware('route-throttler')` without additional setup;
- `key`, `max_attempts`, and `window_seconds` are configurable through the
  published config file;
- each of those values accepts either its built-in form or a contract
  implementation, with no separate resolver config keys;
- route-level overrides work as specified, including resolver class overrides;
- IP and authenticated-user keys behave as specified, including the guest
  fallback;
- custom key, max-attempts, window, and response classes are resolved from the
  container;
- custom responses receive a populated `RateLimitContext` and can control the
  final response body, status, and headers;
- allowed and blocked responses contain the expected headers and status;
- invalid configuration and invalid resolver results fail loudly with the
  specified exceptions;
- the full test suite, static analysis, type coverage, and lint checks pass;
- README and the bundled Boost skill document the final public API and usage.

## 13. Future considerations

Potential follow-up features that must not change the v1 behavior:

- named limiter profiles (for example `route-throttler:login`);
- closure-based resolver configuration;
- per-route response class selection;
- multiple limits per middleware instance;
- an explicit unlimited sentinel for max attempts;
- support for weighted limits.
