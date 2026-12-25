# Route Throttler Documentation

Route Throttler (`p4scu41/route-throttler`) is a Laravel package for named route throttling with shared defaults, multi-entry limits, contract-based extension points, static and dynamic route overrides, custom blocked responses, queue-safe throttling events, idempotent duplicate middleware handling, and strict boot-time configuration validation.

## Table of Contents

- [Overview and Core Concepts](#overview-and-core-concepts)
- [Prerequisites and Compatibility](#prerequisites-and-compatibility)
- [Installation](#installation)
- [Configuration](#configuration)
- [Attaching the Middleware](#attaching-the-middleware)
- [Identity Strategies](#identity-strategies)
- [Unlimited Entries and Window TTL Behavior](#unlimited-entries-and-window-ttl-behavior)
- [Route Overrides](#route-overrides)
- [Runtime Behavior, Headers, and Responses](#runtime-behavior-headers-and-responses)
- [Events and Observability](#events-and-observability)
- [Custom Resolvers and Container Bindings](#custom-resolvers-and-container-bindings)
- [Boot Validation and Config Caching](#boot-validation-and-config-caching)
- [Practical Recipes](#practical-recipes)
- [Troubleshooting](#troubleshooting)
- [Public API Reference](#public-api-reference)

## Overview and Core Concepts

Instead of repeating inline `throttle:60,1` strings across routes, Route Throttler lets you define named throttling policies in `config/route-throttler.php` and attach them to routes or route groups with the `route-throttler:<name>` middleware alias. All static configuration is validated during application boot, works with `php artisan config:cache` (no closures), and uses Laravel's default cache store via `Illuminate\Cache\RateLimiter` with no database migrations or tables.

Key concepts used throughout this guide:

- **Named throttler**: A policy key under `route-throttler.throttlers` (for example `login`, `api`, or `admin`). Names are case-sensitive and must match `^[A-Za-z0-9_-]+$`.
- **Base entry**: One rate-limit rule inside a named throttler. A throttler can contain a single base entry or a list of base entries that a request must all pass.
- **Override entry**: A rule from a static `routes` map or a `RoutesResolver` that replaces a single base entry in place for a matching request.
- **Effective entry**: The final ordered list of rules evaluated for a request after inheriting `defaults` and applying any matched route overrides.
- **Bucket and bucket index**: Each active (non-unlimited) entry tracks attempts in Laravel's `RateLimiter` using a hashed key (`route-throttler:{sha1(...)}`). Base entries use a stable 1-based index (`1`, `2`, ...); override entries use `<parent>.<sub-index>` (`1.0`, `1.1`, ...).
- **Host scoping**: Every bucket includes the normalized request host (`$request->getHost()`, lowercased, trailing dot stripped, port removed). Base entries share their budget across all routes that use the same named throttler on the same host; matched route overrides get separate route-specific buckets.

## Prerequisites and Compatibility

| Requirement | Supported Versions |
| --- | --- |
| PHP | `^8.3` |
| Laravel | `12.x` or `13.x` |
| `illuminate/cache` | `^12.0 \|\| ^13.0` |
| `illuminate/contracts` | `^12.0 \|\| ^13.0` |
| `illuminate/http` | `^12.0 \|\| ^13.0` |
| `illuminate/routing` | `^12.0 \|\| ^13.0` |
| `illuminate/support` | `^12.0 \|\| ^13.0` |
| `symfony/http-foundation` | `^7.2 \|\| ^8.0` |
| `laravel/sanctum` (optional) | Needed only if you configure `key => 'sanctum'` |

The package declares its Illuminate and Symfony runtime dependencies explicitly rather than relying on transitive dependencies from the host application. Because it relies on Laravel's `RateLimiter`, you need a working cache store. For single-server local development, any store works; for multi-server deployments, configure a shared store such as Redis or database cache.

There is no facade, no migration to run, no routes registered by the package, and no Artisan command beyond standard Laravel commands like `vendor:publish` and `config:cache`.

## Installation

Install the package via Composer:

```bash
composer require p4scu41/route-throttler
```

Laravel auto-discovers `P4scu41\RouteThrottler\RouteThrottlerServiceProvider` and registers the `route-throttler` middleware alias automatically.

Publish the configuration file using either publish tag:

```bash
php artisan vendor:publish --tag=route-throttler-config
```

```bash
php artisan vendor:publish --tag=route-throttler
```

### Optional Sanctum Setup

`laravel/sanctum` is suggested in `composer.json` and is never required by the package. Install and configure it only when you use the `sanctum` key strategy:

```bash
composer require laravel/sanctum
```

Applications that do not use `key => 'sanctum'` boot normally without Sanctum installed. If a throttler entry or static override resolves to `key => 'sanctum'` when `Laravel\Sanctum\Sanctum` is unavailable, application boot fails with an `InvalidArgumentException`.

## Configuration

The package configuration lives at `config/route-throttler.php` and is merged under the `route-throttler` config key.

### How Application Config Merges with Package Config

When configuration is not cached, the service provider merges your `config/route-throttler.php` with the package's bundled config:

- **`defaults`** is merged key by key (`array_replace`). If your published file omits a default key such as `window_seconds` or `response`, it inherits the package default.
- **`throttlers`** is replaced as a whole when present. If your config defines a `throttlers` key (even an empty array `[]`), the bundled example throttlers are completely replaced. If your config omits the `throttlers` key, the bundled examples (`login`, `registration`, `health`, `api`, and `admin`) remain available.

When configuration is cached (`php artisan config:cache`), the service provider skips merging and uses the cached array directly.

### Default Configuration Structure

Below is the package's bundled `config/route-throttler.php`:

```php
<?php

declare(strict_types=1);

use P4scu41\RouteThrottler\Support\MaxAttempts;

return [
    'defaults' => [
        'key' => env('ROUTE_THROTTLER_KEY', 'ip'),
        'max_attempts' => env('ROUTE_THROTTLER_MAX_ATTEMPTS', 60),
        'window_seconds' => env('ROUTE_THROTTLER_WINDOW_SECONDS', 60),
        'response' => null,
    ],

    'throttlers' => [
        'login' => [
            'max_attempts' => 3,
        ],
        'registration' => [
            'max_attempts' => 5,
            'window_seconds' => 120,
        ],
        'health' => [
            'max_attempts' => MaxAttempts::Unlimited,
        ],
        'api' => [
            // Multiple entries: a request must pass all of them.
            [
                'max_attempts' => 60,
                'window_seconds' => 60,
            ],
            [
                'key' => 'user',
                'max_attempts' => 1000,
                'window_seconds' => 3600,
            ],
        ],
        'admin' => [
            'key' => 'user',
            'max_attempts' => 100,
            'window_seconds' => 60,
            'routes' => [
                'admin.users.index' => [
                    [
                        'max_attempts' => 120,
                    ],
                ],
                'admin.users.show' => [
                    [
                        'max_attempts' => MaxAttempts::Unlimited,
                    ],
                ],
                'POST_users' => [
                    [
                        'max_attempts' => 3,
                        'window_seconds' => 60,
                    ],
                ],
            ],
        ],
    ],
];
```

### Environment Variables

The bundled defaults read three optional environment variables:

| Environment Variable | Default | Notes |
| --- | --- | --- |
| `ROUTE_THROTTLER_KEY` | `'ip'` | Accepts `'ip'`, `'user'`, `'sanctum'`, or a `KeyResolver` class-string/binding. |
| `ROUTE_THROTTLER_MAX_ATTEMPTS` | `60` | Accepts positive integers, positive integer strings, or `'unlimited'`. |
| `ROUTE_THROTTLER_WINDOW_SECONDS` | `60` | Accepts positive integers or positive integer strings. |

### Accepted Options and Values

Every definition entry accepts the options below. Unknown option keys are rejected during validation.

| Option | Allowed Where | Accepted Values | Package Default |
| --- | --- | --- | --- |
| `key` | `defaults`, base entry, override entry | `'ip'`, `'user'`, `'sanctum'`, or a class-string / container binding implementing `P4scu41\RouteThrottler\Contracts\KeyResolver` | `'ip'` |
| `max_attempts` | `defaults`, base entry, override entry | Integer `>= 1`, `MaxAttempts::Unlimited`, exact string `'unlimited'`, positive integer string (`^[1-9][0-9]*$`), or a class-string / container binding implementing `P4scu41\RouteThrottler\Contracts\MaxAttemptsResolver` | `60` |
| `window_seconds` | `defaults`, base entry, override entry | Integer `>= 1`, positive integer string (`^[1-9][0-9]*$`), or a class-string / container binding implementing `P4scu41\RouteThrottler\Contracts\WindowSecondsResolver` | `60` |
| `response` | `defaults`, base entry, override entry | `null`, or a class-string / container binding implementing `P4scu41\RouteThrottler\Contracts\RateLimitResponse` | `null` |
| `routes` | Base entry only | `null`, a static route override map, or a class-string / container binding implementing `P4scu41\RouteThrottler\Contracts\RoutesResolver` | `null` |

Important validation rules:

- **Positive integer strings** must match `^[1-9][0-9]*$` so `.env` values like `"60"` work seamlessly. Values such as `"0"`, `"060"`, `"+60"`, `"-1"`, `"60.0"`, `"1e2"`, or `" 60 "` are rejected.
- **`unlimited`** is normalized to `MaxAttempts::Unlimited` and is valid only for `max_attempts`. Using `'unlimited'` or `MaxAttempts::Unlimited` for `key`, `window_seconds`, `response`, or `routes` throws `InvalidArgumentException`.
- **`routes` is disallowed in `defaults` and in override entries**, even when explicitly set to `null`.
- **Closures are never allowed** in configuration because config files must be serializable for `php artisan config:cache`.
- **Single vs. multi-entry throttlers**: An associative array defines one base entry. A sequential list (`array_is_list`) defines multiple base entries that a request must all pass. An empty array (`'basic' => []`) is treated as a single base entry that inherits all `defaults`.
- **Explicit `null` overrides inheritance**: Setting `'response' => null` on a base entry or override entry counts as a defined value and clears any custom `response` inherited from `defaults` or a parent base entry.

## Attaching the Middleware

The service provider registers the middleware alias `route-throttler` pointing to `P4scu41\RouteThrottler\Http\Middleware\ThrottleRouteRequests`. Attach it to routes, resource routes, or route groups using the alias (do not rely on referencing the middleware class directly as your public route configuration).

```php
use Illuminate\Support\Facades\Route;

// Single route
Route::post('/login', LoginController::class)
    ->middleware('route-throttler:login');

// Resource routes
Route::name('admin.')
    ->resource('users', UserController::class)
    ->middleware('route-throttler:admin');

// Route group
Route::prefix('admin')
    ->name('admin.')
    ->middleware('route-throttler:admin')
    ->group(function (): void {
        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::get('/users/{user}', [UserController::class, 'show'])->name('users.show');
    });
```

### Middleware Parameter Rules

- A single throttler name parameter is required (`route-throttler:<name>`).
- Passing no name, an empty name, or more than one parameter throws `InvalidArgumentException` before the route handler runs.
- Names must match `^[A-Za-z0-9_-]+$`, are case-sensitive, and are looked up by direct array key (never dot notation).
- Referencing an unknown throttler name throws `InvalidArgumentException`.

### Duplicate Throttler Processing

The middleware records processed throttler names on the current request (`$request->attributes`). If the same named throttler is applied twice to the same request (for example, once on a group and once on a nested route), it runs only once, consumes at most one attempt per active entry, and dispatches at most one `RequestThrottled` event. Different named throttlers on the same request are independent and each one runs normally.

### Middleware Priority

During `boot()`, the service provider inserts `ThrottleRouteRequests` immediately after `Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests` in Laravel's middleware priority list (via `Kernel::addToMiddlewarePriorityAfter()` when available, falling back to the router's `$middlewarePriority` array). If the anchor is absent from a custom priority list, the middleware is appended.

By default, this ensures:

1. Authentication middleware runs first so `key => 'user'`, `key => 'sanctum'`, and user-aware resolvers can inspect `$request->user()`.
2. `ThrottleRouteRequests` runs before `ThrottleRequests`, `ThrottleRequestsWithRedis`, `AuthenticatesSessions`, `SubstituteBindings`, and `Authorize`, so throttled requests are rejected before route model binding and authorization queries run.

Priority ordering applies only to route middleware; `route-throttler` is never global and has no effect on routes without the alias, console commands, or queued jobs.

If a custom resolver depends on authorization state (for example, checking a policy or gate), move `ThrottleRouteRequests` after `Authorize` in `bootstrap/app.php`. The service provider detects that the middleware is already in the priority list and preserves your placement:

```php
// bootstrap/app.php
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Middleware;
use P4scu41\RouteThrottler\Http\Middleware\ThrottleRouteRequests;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php')
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->appendToPriorityList(
            Authorize::class,
            ThrottleRouteRequests::class,
        );
    })
    ->create();
```

You can also define the complete list with `$middleware->priority([...])` or call `$kernel->addToMiddlewarePriorityAfter(...)` yourself.

## Identity Strategies

The `key` option determines how requests are grouped into rate-limit buckets.

| Strategy | Identity Resolved | Fallback Behavior |
| --- | --- | --- |
| `'ip'` | `(string) $request->ip()` | Authenticated and guest requests from the same IP share the same identity. |
| `'user'` | Authenticated user's `getAuthIdentifier()` cast to string | Falls back to `(string) $request->ip()` for guests, or if the identifier is `null` or `''`. |
| `'sanctum'` | If the user has a `currentAccessToken()` object whose `getKey()` returns a non-empty value: `'token:<id>'` | If there is no persisted token (for example, a Sanctum `TransientToken` or a user without `currentAccessToken()`), uses `'user:<authIdentifier>'`. If the user is a guest or has no non-empty auth identifier, uses `'ip:<ip>'`. |
| Custom `KeyResolver` | Return value of `resolve(Request $request)` | Must return a non-empty string or `UnexpectedValueException` is thrown. |

When using `'sanctum'`, the token's plaintext bearer value, hash, and abilities are never read or stored in bucket keys. Only the persisted token's primary key (`getKey()`) is used.

> **Security note on host scoping:** Every bucket includes the normalized request host (`$request->getHost()`, lowercased with port removed and trailing dot stripped). If your application accepts arbitrary `Host` headers, a client can send a different `Host` header on each request to obtain a fresh bucket — even for login throttling. Restrict accepted hosts in `bootstrap/app.php` with `$middleware->trustHosts(...)` or at your web server / reverse proxy layer. Also ensure trusted proxies are configured properly so `$request->ip()` and `$request->getHost()` reflect real client values.

## Unlimited Entries and Window TTL Behavior

### Unlimited Entries

Setting `max_attempts` to `MaxAttempts::Unlimited` or the string `'unlimited'` skips that entry entirely: no bucket key is computed, no cache lookup occurs, and no attempt is consumed.

- In a throttler with both finite and unlimited entries, only the finite entries are enforced and contribute headers.
- If every active entry in a throttler is unlimited, the downstream response is returned untouched with no rate-limit headers added.
- A route override can use `MaxAttempts::Unlimited` to exempt a specific route (such as `admin.users.show`) from a throttler applied to its entire group.

### Window TTL Behavior

`window_seconds` sets the cache decay TTL passed to `RateLimiter::hit($key, $windowSeconds)`. Laravel's `RateLimiter` writes the decay TTL when a bucket is first created, and subsequent hits do not overwrite it.

Because of this Laravel behavior, if a `WindowSecondsResolver` returns a different value while a bucket is already active, that existing bucket keeps its original expiration window. The new window takes effect only after the bucket expires and a new one is created. If you need an immediate change, clear the bucket from the cache or switch to a new throttler name or key strategy.

## Route Overrides

A base entry may define a `routes` option to replace itself with one or more override entries for matching requests. `routes` can be either a static array map or a `RoutesResolver` class-string / container binding.

### Static Route Override Key Syntax

Static `routes` maps accept four key forms:

1. **Route name**, such as `admin.users.index`.
2. **HTTP method, underscore, and route URI**, such as `POST_users`, `POST_users/{user}`, or `GET_/` for the root route.
3. **Route URI only**, such as `users`, `users/{user}`, or `/` for the root route.
4. **Domain-qualified versions** of any of the above, prefixed with a host and colon, such as `example.com:admin.users.index`, `api.example.com:POST_users/{user}`, or `[::1]:users`.

Syntax validation rules enforced at boot:

- Validation is syntax-only; keys pointing to unregistered routes or other hosts are accepted and simply ignored at runtime.
- Whitespace and empty components are rejected anywhere in a key.
- Route names allow ASCII letters, digits, underscores, hyphens, and dots (`^[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*$`).
- URIs match Laravel's matched route URI without a leading slash and **include route group prefixes** (for example, a route inside `Route::prefix('parent')` with `/test2` has URI `parent/test2`, not `test2`).
- Root routes accept `/` and method-qualified root keys matching `^(?:[A-Z][A-Z0-9-]*_)?/$` (such as `GET_/`, `MKCOL_/`, `M-SEARCH_/`).
- Single-segment URIs without `/` or `{` use the stricter literal form: ASCII letters, digits, `.`, `_`, `~`, and `-`, with dots only between non-empty runs and no `@`. Values like `@me`, `.well-known`, `foo..bar`, and `foo.` are rejected in single-segment literal form.
- URIs containing `/` or `{` allow segments with ASCII letters, digits, `.`, `_`, `~`, `@`, and `-`, plus parameter placeholders like `{user}` and `{user?}` (for example `.well-known/openid-configuration`, `users/{user}.json`, `files/{name}.{ext}`, `post-{id}`, `@{username}`).
- Domain-qualified hosts must be valid hostnames (max 253 chars, valid DNS labels, no trailing dot) or valid bracketed IPv6 addresses (such as `[::1]`). Hosts are normalized to lowercase during validation; two keys that collide after normalization (such as `Example.COM:users` and `example.com:users`) throw `InvalidArgumentException`.
- Wildcard hosts (`*.example.com`) and pattern keys are not supported; host matching is exact.
- Each static override key's value must be a **non-empty list of arrays** (for example `[['max_attempts' => 5]]`).

### Matching Precedence

For each base entry with a static `routes` map, the middleware tries candidate keys in this exact order and uses only the first match:

1. `host:routeName`
2. `host:METHOD_routeUri`
3. `host:routeUri`
4. `routeName`
5. `METHOD_routeUri`
6. `routeUri`

For `HEAD` requests, the method-qualified steps check `HEAD_routeUri` first and then `GET_routeUri` (at both the domain-qualified and domain-agnostic levels). This lets a `GET_` override automatically cover a `GET` route's shared `HEAD` handler when no explicit `HEAD_` override exists.

If a domain-qualified key does not match the current request host, matching continues down the precedence list so a domain-agnostic fallback key can still apply. If no key matches, the base entry itself is used.

### Replacement, Inheritance, and Bucket Isolation

When a route override matches a base entry:

- The override list **replaces** that base entry in place (it does not add to it). Every entry in the override list must pass.
- Each override entry independently inherits any omitted option (`key`, `max_attempts`, `window_seconds`, `response`) from its parent base entry, which already includes values inherited from `defaults`.
- Explicit `response => null` clears an inherited custom response and restores the default `ThrottleRequestsException` behavior.
- Override entries cannot contain their own `routes` key, even if `null`.
- Effective ordering preserves the base list order, with matched override lists expanded in place in their list order.
- Bucket indices are stable: base entries use `1`, `2`, ...; overrides under base entry `1` use `1.0`, `1.1`, ... Changing one override list never renumbers other base entries or override lists.

#### Base Buckets vs. Route-Override Buckets

- **Base buckets** hash `[$throttler, $bucketIndex, $host, $keyStrategy, $identifier]`. They intentionally omit route identity, so all routes on the same host sharing the same named throttler share one base budget per identity (including `GET` and `POST` on the same URI).
- **Route-override buckets** hash `[$throttler, $bucketIndex, $host, $routeIdentity, $keyStrategy, $identifier]`. Two different routes with overrides always use independent buckets, even if their override values are identical, and a route override never consumes or extends the base entry's shared budget (this includes response-only overrides).

How `$routeIdentity` is computed:

- When the matched route has a non-empty name that does **not** contain `generated::` and does **not** end with `.`, that route name is used. (Laravel's route cache assigns synthetic names like `generated::...` or trailing-dot group names like `admin.` to unnamed routes; ignoring them keeps buckets stable across cache rebuilds and independent servers.)
- Otherwise, `METHOD|routeUri` is used (with `HEAD` canonicalized to `GET`, so `GET` and `HEAD` share one bucket on unnamed routes).
- If no route object is attached to the request, `METHOD|requestPath` is used (again with `HEAD` canonicalized to `GET`).

All bucket keys are formatted as `route-throttler:{sha1(encode($components))}` using JSON encoding (falling back to unambiguous length-prefixed encoding if JSON encoding fails, e.g. invalid UTF-8). Raw IP addresses and user identifiers never appear in cache keys.

### Static Route Override Example

```php
'admin' => [
    'key' => 'user',
    'max_attempts' => 100,
    'window_seconds' => 60,
    'response' => JsonRateLimitResponse::class,
    'routes' => [
        // Only on example.com for the named route
        'example.com:admin.users.index' => [
            ['max_attempts' => 120],
        ],
        // Two stacked limits for POST_users
        'POST_users' => [
            ['max_attempts' => 3, 'window_seconds' => 60],
            ['key' => 'ip', 'max_attempts' => 10, 'window_seconds' => 300],
        ],
        // Group-prefixed URI; clears inherited custom response
        'parent/test2' => [
            ['max_attempts' => 10, 'response' => null],
        ],
    ],
],
```

### Dynamic Route Overrides (`RoutesResolver`)

For dynamic logic (such as database-backed or tenant-specific overrides), assign a class-string or container binding implementing `P4scu41\RouteThrottler\Contracts\RoutesResolver` to a base entry's `routes` option.

- `resolve(Request $request): array` returns a **list of override entry arrays** directly (not a route-key map).
- Returning an empty array `[]` means no override applies and the base entry is used.
- Returned override entries follow the exact same inheritance, bucket isolation, and option rules as static overrides.
- The resolver is instantiated from the container and `resolve()` is called **at most once per request** (memoized across entries and throttlers sharing the same configured key).
- The entire returned list is validated before any bucket is checked or incremented. Invalid shapes, non-array items, unknown options, nested `routes`, invalid values/classes, or `key => 'sanctum'` without Sanctum throw `UnexpectedValueException` naming the resolver. Exceptions thrown by the resolver propagate unchanged.

```php
use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\RoutesResolver;

final class TenantRoutesResolver implements RoutesResolver
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function resolve(Request $request): array
    {
        if ($request->header('X-Plan') === 'enterprise') {
            return [['max_attempts' => 500]];
        }

        if ($request->is('exports/*')) {
            return [['max_attempts' => 2, 'window_seconds' => 300]];
        }

        return [];
    }
}
```

## Runtime Behavior, Headers, and Responses

### Check-Then-Hit Execution

For every request handled by `route-throttler:<name>`:

1. Effective entries are resolved (inheriting `defaults` and applying matched route overrides). Unlimited entries are skipped.
2. All active buckets are checked with `RateLimiter::tooManyAttempts()` **before any counter is incremented**.
3. If **any** active bucket is exceeded:
   - No counter is incremented (blocked requests do not extend lockouts).
   - The **blocking entry** is the **first exceeded entry in effective order**.
   - `RequestThrottled` is dispatched once with the blocking entry's context.
   - Either the blocking entry's custom `RateLimitResponse` is rendered, or `Illuminate\Http\Exceptions\ThrottleRequestsException` is thrown.
4. Otherwise (all active buckets have remaining capacity):
   - Every active bucket is incremented with `RateLimiter::hit($key, $windowSeconds)` **before** the downstream route executes. A downstream error or exception still consumes its attempt.
   - The downstream response is returned with rate-limit headers applied.

Because checking and incrementing are two separate cache operations, brief concurrent overshoot is possible under heavy parallel load, matching Laravel's standard `RateLimiter` behavior. Cache read/write exceptions propagate unchanged.

### Allowed Response Headers

When a request is allowed and at least one finite bucket was checked:

- The package selects the bucket with the **lowest remaining count** after hitting (ties keep the first entry in effective order).
- It sets `X-RateLimit-Limit` and `X-RateLimit-Remaining` on the response. (Note: `X-RateLimit-Reset` and `Retry-After` are set on blocked responses, not on allowed responses.)
- **Stricter upstream preservation**: If the downstream response already has an `X-RateLimit-Remaining` header (case-insensitive) whose value is a non-negative integer (`^[0-9]+$`) strictly lower than the value this middleware would set, the middleware preserves the existing response headers and does not overwrite them. This allows tighter inner throttlers to keep their headers when throttlers are stacked. Non-numeric, negative, equal, or higher upstream values are replaced.

### Blocked Response Headers and Default Exception

When a request is blocked:

| Header | Value |
| --- | --- |
| `X-RateLimit-Limit` | Blocking entry's `maxAttempts` |
| `X-RateLimit-Remaining` | `0` |
| `X-RateLimit-Reset` | Unix timestamp (`now + availableIn`) when the blocking entry resets |
| `Retry-After` | Maximum of `1` and `availableIn` across **all** exceeded entries (longest lockout) |

When the blocking entry's `response` resolves to `null`, the middleware throws `Illuminate\Http\Exceptions\ThrottleRequestsException('Too Many Attempts.', null, $headers)`. Laravel renders its standard `429 Too Many Requests` response for both HTML and JSON requests.

### Custom Blocked Responses (`RateLimitResponse`)

If the selected blocking entry defines a `response` class-string or container binding implementing `P4scu41\RouteThrottler\Contracts\RateLimitResponse`, the package resolves it from the container and calls `toResponse(Request $request, RateLimitContext $context): Response`.

Notice how selection interacts with `response`:

- The **blocking entry** (first exceeded in effective order) decides which `response` runs. If that entry resolves to `response => null`, the default `ThrottleRequestsException` is thrown even if another throttler entry configured a custom response.
- `$context` describes only the blocking entry:
  - `$context->throttler`: middleware throttler name.
  - `$context->maxAttempts`: blocking entry's effective limit.
  - `$context->remaining`: `0`.
  - `$context->retryAfter`: seconds until the blocking entry resets (minimum `1`).
  - `$context->resetAt`: Unix timestamp when the blocking entry becomes available.
- The `Retry-After` HTTP header may be **longer** than `$context->retryAfter` when another exceeded entry has a longer remaining lockout.
- The returned status code and body are preserved as-is. Returning `429` is recommended, but any valid Symfony `Response` (such as a redirect or challenge page) is allowed.
- The package merges `X-RateLimit-Limit`, `X-RateLimit-Remaining`, `Retry-After`, and `X-RateLimit-Reset` **only if the custom response did not already set them**, so custom headers always win.
- Exceptions thrown by `toResponse()` propagate unchanged.

```php
use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\RateLimitResponse;
use P4scu41\RouteThrottler\Support\RateLimitContext;
use Symfony\Component\HttpFoundation\Response;

final class JsonRateLimitResponse implements RateLimitResponse
{
    public function toResponse(Request $request, RateLimitContext $context): Response
    {
        return response()->json([
            'message' => 'Too many requests. Please try again later.',
            'throttler' => $context->throttler,
            'retry_after' => $context->retryAfter,
        ], 429);
    }
}
```

## Events and Observability

Every rejected request dispatches `P4scu41\RouteThrottler\Events\RequestThrottled` **exactly once** through Laravel's event dispatcher:

- Dispatched after building `RequestContext` and `RateLimitContext`, and **before** rendering a custom response or throwing `ThrottleRequestsException`.
- Dispatched for both custom response and default exception paths.
- Never dispatched for allowed requests.
- When multiple entries are exceeded on a single request, only one event is dispatched using the blocking entry's context.
- Exceptions thrown by listeners propagate unchanged.

The event contains only immutable scalar readonly snapshots—never the live `Request`, `Route`, uploaded files, session, Eloquent models, closures, or `Response`—so it is safe to pass to queued listeners.

### Event Properties

- `$event->requestContext` (`P4scu41\RouteThrottler\Support\RequestContext`):
  - `string $method` — HTTP method (e.g. `'POST'`).
  - `string $path` — request path (`$request->path()`).
  - `?string $routeName` — stable route name, or `null` if unnamed or synthetic (contains `generated::` or ends with `.`).
  - `?string $routeUri` — matched route URI (`$route->uri()`), or `null` if no route matched.
  - `string $domain` — normalized request host.
  - `?string $ip` — client IP from `$request->ip()` (follows trusted-proxy config).
- `$event->context` (`P4scu41\RouteThrottler\Support\RateLimitContext`):
  - `string $throttler`
  - `int $maxAttempts`
  - `int $remaining` (`0`)
  - `int $retryAfter` (blocking entry's `max(1, availableIn)`)
  - `int $resetAt` (Unix timestamp)

> **Privacy note:** `$event->requestContext->ip` is personal data and is not redacted or hashed by the package. Applications that log, queue, or store `RequestThrottled` events own their retention and redaction policy.

### Listener Example

```php
use Illuminate\Contracts\Queue\ShouldQueue;
use P4scu41\RouteThrottler\Events\RequestThrottled;

final class RecordThrottledRequest implements ShouldQueue
{
    public function handle(RequestThrottled $event): void
    {
        logger()->warning('Request throttled', [
            'throttler' => $event->context->throttler,
            'max_attempts' => $event->context->maxAttempts,
            'retry_after' => $event->context->retryAfter,
            'method' => $event->requestContext->method,
            'route' => $event->requestContext->routeName,
            'path' => $event->requestContext->path,
            'domain' => $event->requestContext->domain,
        ]);
    }
}
```

## Custom Resolvers and Container Bindings

All extension points are contract-based interfaces under `P4scu41\RouteThrottler\Contracts`:

```php
namespace P4scu41\RouteThrottler\Contracts;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Support\MaxAttempts;
use P4scu41\RouteThrottler\Support\RateLimitContext;
use Symfony\Component\HttpFoundation\Response;

interface KeyResolver
{
    public function resolve(Request $request): string;
}

interface MaxAttemptsResolver
{
    public function resolve(Request $request): int|MaxAttempts;
}

interface WindowSecondsResolver
{
    public function resolve(Request $request): int;
}

interface RoutesResolver
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function resolve(Request $request): array;
}

interface RateLimitResponse
{
    public function toResponse(Request $request, RateLimitContext $context): Response;
}
```

### Runtime Validation and Memoization

- Resolvers and responses are instantiated through Laravel's service container, so constructor dependency injection works automatically.
- Each configured resolver is instantiated and its `resolve()` method is executed **at most once per request**. The returned value is memoized on the request and reused across repeated entries or throttlers referencing the same configured class-string or binding key.
- Return values are validated at runtime:
  - `KeyResolver`: must return a non-empty `string`.
  - `MaxAttemptsResolver`: must return an `int >= 1` or `MaxAttempts::Unlimited`.
  - `WindowSecondsResolver`: must return an `int >= 1`.
  - `RoutesResolver`: must return a sequential list of override entry arrays.
- Invalid return values throw `UnexpectedValueException` naming the resolver. Exceptions thrown inside a resolver propagate unchanged.

### Registering Custom Container Bindings

You can configure a custom container binding key (such as `'throttler.tenant-key'`) instead of a class-string. Because Laravel boots package service providers **before** application service providers, you must register those bindings in a service provider's `register()` method—not `boot()`.

```php
// app/Providers/AppServiceProvider.php
namespace App\Providers;

use App\Throttling\TenantKeyResolver;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton('throttler.tenant-key', TenantKeyResolver::class);
    }
}
```

```php
// config/route-throttler.php
'tenant-api' => [
    'key' => 'throttler.tenant-key',
    'max_attempts' => 120,
    'window_seconds' => 60,
],
```

## Boot Validation and Config Caching

During `boot()`—in **every** environment, including console commands—`RouteThrottlerServiceProvider` validates the entire `route-throttler` configuration array before registering middleware or publish tags. It validates `defaults`, every named throttler, every base entry, and every static route override map (even throttlers not currently attached to any route).

- **Class-strings** are checked using reflection to confirm they exist, are instantiable (not abstract/interface/private constructor), and implement the required contract. They are never instantiated during boot.
- **Explicit container bindings** are resolved from the container during boot to verify the bound object implements the required contract, without calling `resolve()` or `toResponse()`.
- **Invalid configuration** throws `InvalidArgumentException` with the offending config path or throttler name, causing `php artisan config:cache` to fail fast rather than deploy broken limits.

Because static configuration never uses closures, `php artisan config:cache` works out of the box.

## Practical Recipes

### Login Brute-Force Protection with Dual Limits

Combine a short burst limit with a longer sustained limit on the same IP so rapid credential-stuffing bursts are blocked quickly while prolonged attempts hit a stricter lockout:

```php
// config/route-throttler.php
'login' => [
    [
        'key' => 'ip',
        'max_attempts' => 10,
        'window_seconds' => 60,
    ],
    [
        'key' => 'ip',
        'max_attempts' => 30,
        'window_seconds' => 900,
    ],
],
```

### Sanctum API Token Throttling

Throttle API clients by their Sanctum token ID, falling back automatically to user ID or IP when using transient tokens or unauthenticated routes:

```php
// config/route-throttler.php
return [
    'throttlers' => [
        'api' => [
            'key' => 'sanctum',
            'max_attempts' => 60,
            'window_seconds' => 60,
        ],
    ],
];
```

```php
// routes/api.php
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'route-throttler:api'])
    ->group(function (): void {
        Route::get('/user', UserController::class);
    });
```

### Tenant-Based API Throttling with Dynamic Plan Limits

```php
use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\KeyResolver;
use P4scu41\RouteThrottler\Contracts\MaxAttemptsResolver;
use P4scu41\RouteThrottler\Contracts\WindowSecondsResolver;
use P4scu41\RouteThrottler\Support\MaxAttempts;

final class HeaderTenantKeyResolver implements KeyResolver
{
    public function resolve(Request $request): string
    {
        $tenant = trim((string) $request->header('X-Tenant'));

        return $tenant === '' ? 'guest' : 'tenant:'.$tenant;
    }
}

final class PlanMaxAttemptsResolver implements MaxAttemptsResolver
{
    public function __construct(private readonly PlanLimits $limits) {}

    public function resolve(Request $request): int|MaxAttempts
    {
        return $this->limits->maxAttemptsFor($request);
    }
}

final class PlanWindowSecondsResolver implements WindowSecondsResolver
{
    public function resolve(Request $request): int
    {
        return $request->is('api/*') ? 60 : 300;
    }
}
```

```php
// config/route-throttler.php
'tenant-api' => [
    'key' => HeaderTenantKeyResolver::class,
    'max_attempts' => PlanMaxAttemptsResolver::class,
    'window_seconds' => PlanWindowSecondsResolver::class,
    'response' => JsonRateLimitResponse::class,
],
```

### Exempting a Health Check or Admin Detail Route

Use `MaxAttempts::Unlimited` either as a standalone throttler or as a route override inside a throttled group:

```php
use P4scu41\RouteThrottler\Support\MaxAttempts;

return [
    'throttlers' => [
        'health' => [
            'max_attempts' => MaxAttempts::Unlimited,
        ],
        'admin' => [
            'key' => 'user',
            'max_attempts' => 100,
            'window_seconds' => 60,
            'routes' => [
                'admin.status' => [
                    ['max_attempts' => MaxAttempts::Unlimited],
                ],
            ],
        ],
    ],
];
```

### Host-Specific Override for Multi-Domain Apps

```php
'api' => [
    'key' => 'user',
    'max_attempts' => 60,
    'window_seconds' => 60,
    'routes' => [
        'partner.example.com:api.orders.store' => [
            ['max_attempts' => 300, 'window_seconds' => 60],
        ],
        'api.orders.store' => [
            ['max_attempts' => 20, 'window_seconds' => 60],
        ],
        '[::1]:health' => [
            ['max_attempts' => MaxAttempts::Unlimited],
        ],
    ],
],
```

### Multi-Server Production Setup

Because buckets are stored via Laravel's `RateLimiter` using your default cache store, set `CACHE_STORE=redis` (or another shared store) in multi-server environments. Avoid the `array` or local `file` store across multiple app servers, or each server will enforce an independent budget.

## Troubleshooting

| Symptom / Exception | Cause | Fix |
| --- | --- | --- |
| `InvalidArgumentException: the "sanctum" key strategy requires laravel/sanctum to be installed.` | A throttler entry or static override resolves to `key => 'sanctum'` without Sanctum installed. | Run `composer require laravel/sanctum`, or switch `key` to `'ip'`, `'user'`, or a custom `KeyResolver`. |
| `InvalidArgumentException: ... is not a valid built-in value or class/binding implementing ...` | A class-string does not exist, a binding was registered in `boot()` instead of `register()`, or a custom string has a typo. | Register container bindings inside a service provider's `register()` method and verify the FQCN implements the contract. |
| `InvalidArgumentException: ... positive integer strings must match ^[1-9][0-9]*$.` | An environment variable or string value is `"0"`, negative, decimal, padded with whitespace, has leading zeros, or uses scientific notation. | Set a positive integer string like `"60"` or an integer `>= 1` (or `"unlimited"` for `max_attempts`). |
| `InvalidArgumentException: the [routes] option is not allowed here.` | `routes` was placed in `defaults` or inside a route override entry (even as `'routes' => null`). | Place `routes` only on base entries inside `throttlers`. |
| `InvalidArgumentException: duplicate route override key [...] after host normalization.` | Two keys in the same `routes` map normalize to the same key after lowercasing the host (e.g. `Example.com:users` and `example.com:users`). | Remove the duplicate key. |
| `InvalidArgumentException: Unknown throttler [...]` or `names must match ^[A-Za-z0-9_-]+$` | The middleware name is missing from `config('route-throttler.throttlers')`, has wrong casing, or contains dots/spaces. | Check exact spelling and casing under `throttlers`. Remember defining `throttlers` replaces the package examples. |
| `InvalidArgumentException: The route-throttler middleware accepts only one throttler name parameter.` | Route middleware was written like `route-throttler:api,60`. | Pass only the throttler name (`route-throttler:api`) and configure limits in `config/route-throttler.php`. |
| `UnexpectedValueException: ...Resolver [...] must return ...` | A custom resolver returned an empty string, `0`, negative integer, float, non-list array, or invalid override entry. | Return the exact type specified by the contract (`non-empty string`, `int >= 1`, `MaxAttempts::Unlimited`, or `list<array>`). |
| Route override never matches a grouped route | The override key omitted the route group prefix (e.g. `test2` instead of `parent/test2`) or included a leading slash (`/parent/test2`). | Use Laravel's full matched route URI without a leading slash (except `/` for the root route), or use the route name. |
| Changing `WindowSecondsResolver` return value does not change lockout duration immediately | Laravel's `RateLimiter` writes the bucket TTL only when the bucket is first created. | Wait for the active bucket to expire, clear it from the cache, or use a new throttler name or key strategy. |
| Custom `response` is ignored when multiple entries exist | Another entry (earlier in effective order) with `response => null` was the first exceeded entry. | Configure the custom `response` on `defaults` or on every entry that should render it. |
| Clients bypass limits by spoofing the `Host` header | Host is part of every bucket key, and the app accepts arbitrary `Host` headers. | Restrict accepted hosts with `$middleware->trustHosts(...)` in `bootstrap/app.php` or at your reverse proxy. |
| Resolver sees `null` for gate/policy authorization state | By default `ThrottleRouteRequests` runs right after `AuthenticatesRequests`, before `Authorize`. | Move `ThrottleRouteRequests::class` after `Authorize::class` via `$middleware->appendToPriorityList(...)` in `bootstrap/app.php`. |
| `php artisan config:cache` fails | Configuration contains a closure or fails boot validation. | Replace closures with contract class-strings/container bindings and fix the reported config path. |

## Public API Reference

| Element | Identifier |
| --- | --- |
| Service Provider | `P4scu41\RouteThrottler\RouteThrottlerServiceProvider` |
| Middleware Alias | `route-throttler` (`P4scu41\RouteThrottler\Http\Middleware\ThrottleRouteRequests`) |
| Config Key | `route-throttler` (`config/route-throttler.php`) |
| Publish Tags | `route-throttler`, `route-throttler-config` |
| Key Contract | `P4scu41\RouteThrottler\Contracts\KeyResolver` |
| Max Attempts Contract | `P4scu41\RouteThrottler\Contracts\MaxAttemptsResolver` |
| Window Seconds Contract | `P4scu41\RouteThrottler\Contracts\WindowSecondsResolver` |
| Routes Override Contract | `P4scu41\RouteThrottler\Contracts\RoutesResolver` |
| Response Contract | `P4scu41\RouteThrottler\Contracts\RateLimitResponse` |
| Enum | `P4scu41\RouteThrottler\Support\MaxAttempts` (`MaxAttempts::Unlimited = 'unlimited'`) |
| Rate Limit Context | `P4scu41\RouteThrottler\Support\RateLimitContext` (`$throttler`, `$maxAttempts`, `$remaining`, `$retryAfter`, `$resetAt`) |
| Request Context | `P4scu41\RouteThrottler\Support\RequestContext` (`$method`, `$path`, `$routeName`, `$routeUri`, `$domain`, `$ip`) |
| Event | `P4scu41\RouteThrottler\Events\RequestThrottled` (`$requestContext`, `$context`) |
