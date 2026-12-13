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
- standard Laravel rate-limit behavior: `429 Too Many Attempts` responses and
  `X-RateLimit-*` / `Retry-After` headers.

No database tables or migrations are required. The limiter uses the
application's configured cache store.

## 2. Goals

- Allow a route to be throttled by adding middleware in the route definition.
- Support two identity strategies: client IP and authenticated user.
- Make the request budget and window configurable globally and per route.
- Reuse Laravel's `RateLimiter` and exception/response conventions.
- Keep the package small, predictable, and compatible with route/config caching.

## 3. Non-goals

The initial version does **not** include:

- named limiter profiles or presets;
- custom key resolver closures;
- custom 429 response bodies, views, or callbacks;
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

| Position | Parameter        | Example | Falls back to config key |
|----------|------------------|---------|--------------------------|
| 1        | `key`            | `ip`    | `key`                    |
| 2        | `max_attempts`   | `5`     | `max_attempts`           |
| 3        | `window_seconds` | `60`    | `window_seconds`         |

Rules:

- Omitted or empty parameters fall back to the published configuration.
- `key` must be `ip` or `user`.
- `max_attempts` and `window_seconds` must be integers greater than or equal to
  `1`; numeric strings are accepted and cast to `int`.
- Invalid values must throw `InvalidArgumentException` before the request is
  passed to the application.

Examples:

```php
// Uses config key, config max_attempts, config window_seconds.
->middleware('route-throttler');

// Uses "user" and config max_attempts/window_seconds.
->middleware('route-throttler:user');

// Uses "ip" with 10 attempts per 30 seconds.
->middleware('route-throttler:ip,10,30');
```

### 4.3 Configuration file

The package ships `config/route-throttler.php` and merges it under the
`route-throttler` key. Applications may publish it with the
`route-throttler-config` tag.

```php
<?php

declare(strict_types=1);

return [

    /*
     * Identity used for rate-limit buckets: "ip" or "user".
     */
    'key' => env('ROUTE_THROTTLER_KEY', 'ip'),

    /*
     * Maximum number of requests allowed inside one window.
     */
    'max_attempts' => (int) env('ROUTE_THROTTLER_MAX_ATTEMPTS', 60),

    /*
     * Length of the rate-limit window, in seconds.
     */
    'window_seconds' => (int) env('ROUTE_THROTTLER_WINDOW_SECONDS', 60),

];
```

| Key              | Type                | Default | Constraints            |
|------------------|---------------------|---------|------------------------|
| `key`            | `string`            | `ip`    | `ip` or `user`         |
| `max_attempts`   | `int` / numeric     | `60`    | `>= 1`                 |
| `window_seconds` | `int` / numeric     | `60`    | `>= 1`                 |

The configuration must work with `php artisan config:cache`.

## 5. Key resolution

The middleware resolves a bucket identity from the request.

### 5.1 `key = ip`

Use `$request->ip()`.

All requests from the same IP share the same budget for the same route scope,
regardless of authentication state.

### 5.2 `key = user`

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

### 5.3 Bucket scope

Limits are scoped to the matched route, not globally to the application. The
bucket is derived from:

- HTTP method;
- route domain;
- matched route URI (the route pattern, so dynamic parameters share a bucket);
- resolved key type (`ip` or `user`);
- resolved identifier.

Conceptual cache key:

```text
route-throttler:{sha1(method|domain|route-uri|key-type|identifier)}
```

If no route is available, use the request path in place of the route URI.

Consequences:

- `GET /users/1` and `GET /users/2` share a bucket for the same client.
- `GET /users/1` and `POST /users/1` are separate buckets.
- Two different routes never share a bucket, even when using the same config.

Buckets must not leak raw IP addresses or user identifiers into cache keys;
hash the composed signature.

## 6. Request lifecycle

For each request passing through the middleware:

1. Resolve the effective configuration.
   - Start with the values from `config('route-throttler')`.
   - Apply any middleware parameters provided in the route definition.
   - Validate the resulting values.
2. Resolve the bucket identity.
3. Build the scoped cache key.
4. Ask `RateLimiter::tooManyAttempts($key, $maxAttempts)`.
5. If the limit is exceeded:
   - do **not** increment the counter;
   - calculate `$retryAfter = max(1, $limiter->availableIn($key))`;
   - throw `Illuminate\Http\Exceptions\ThrottleRequestsException` with the
     rate-limit headers described in section 7.
6. Otherwise call `RateLimiter::hit($key, $windowSeconds)`.
7. Pass the request to the next middleware/controller.
8. Add success rate-limit headers to the response.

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

The middleware throws `ThrottleRequestsException`, letting Laravel render the
standard `429 Too Many Attempts` response for HTML and JSON clients.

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

The package must not introduce a custom error envelope for 429 responses.

## 8. Validation and failure behavior

Configuration is validated on first use by the middleware.

Invalid input includes:

- an unknown `key` value;
- non-numeric `max_attempts` or `window_seconds`;
- values below `1`.

On invalid input, throw `InvalidArgumentException` with a message naming the
offending option. Do not silently substitute defaults for invalid explicit
values.

Missing config values fall back to the package defaults (`ip`, `60`, `60`).

## 9. Laravel integration

### 9.1 Service provider

`RouteThrottlerServiceProvider` must:

- merge `config/route-throttler.php` under `route-throttler`;
- publish the config under the existing `route-throttler` and
  `route-throttler-config` tags;
- register the `route-throttler` middleware alias through the router;
- resolve `Illuminate\Cache\RateLimiter` from the container when handling
  requests.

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
- For `key = user`, ensure authentication middleware runs first.
- The middleware has no effect on console commands or queued jobs.

### 9.4 Composer requirements

The implementation uses classes from:

- `illuminate/cache` — `RateLimiter`;
- `illuminate/http` — `Request` and `ThrottleRequestsException`;
- `illuminate/routing` — middleware alias registration;
- `illuminate/support` — service provider integration.

Each must support the same Laravel versions as the package (`^12.0 || ^13.0`,
following the existing `composer.json` constraints).

## 10. Proposed file layout

```text
config/
  route-throttler.php
src/
  Http/
    Middleware/
      ThrottleRouteRequests.php
  Support/
    RateLimitKey.php          # "ip" | "user" enum/helper
  RouteThrottlerServiceProvider.php
tests/
  Feature/
    ThrottleRouteRequestsTest.php
  Unit/
    RateLimitConfigurationTest.php
```

The existing `RouteThrottler` class and facade may remain, but they are not part
of the v1 public API. The middleware and configuration file are the supported
surface.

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
13. Invalid `key`, `max_attempts`, or `window_seconds` values throw
    `InvalidArgumentException`.
14. The middleware alias is registered and usable with `->middleware('route-throttler')`.
15. Config publishing works under the `route-throttler-config` tag.

Tests should use Pest and Orchestra Testbench, consistent with the repository.
Use a controllable clock (for example `$this->travel()`) for window-expiry tests.
Reset the rate limiter or use a fresh cache between tests to prevent leakage.

## 12. Acceptance criteria

The package is complete when:

- a Laravel application can install it and throttle a route with
  `->middleware('route-throttler')` without additional setup;
- `key`, `max_attempts`, and `window_seconds` are configurable through the
  published config file;
- route-level overrides work as specified;
- IP and authenticated-user keys behave as specified, including the guest
  fallback;
- allowed and blocked responses contain the expected headers and status;
- invalid configuration fails loudly;
- the full test suite, static analysis, type coverage, and lint checks pass;
- README and the bundled Boost skill document the final public API and usage.

## 13. Future considerations

Potential follow-up features that must not change the v1 behavior:

- named limiter profiles (for example `route-throttler:login`);
- a custom key-resolver callback;
- a configurable 429 response callback;
- multiple limits per middleware instance;
- support for per-user dynamic `max_attempts` values.
