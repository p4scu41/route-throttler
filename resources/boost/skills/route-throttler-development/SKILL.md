---
name: route-throttler-development
description: >
  Configure and apply the Route Throttler package in Laravel applications.
license: MIT
metadata:
  author: Pascual Perez
---

# Route Throttler

Use this skill when a Laravel application needs to install and configure the Route Throttler package.

## Primary Goal

- apply the `p4scu41/route-throttler` package's public API in the smallest correct way

## Workflow

### 1. Inspect the Laravel app context

- confirm the app runs PHP 8.3+ on Laravel 12 or 13
- confirm the app satisfies the package Composer requirements: explicit runtime dependencies `illuminate/cache`, `illuminate/contracts`, `illuminate/http`, `illuminate/routing`, and `illuminate/support` (`^12.0 || ^13.0`) plus `symfony/http-foundation` (`^7.2 || ^8.0`); `laravel/sanctum` is optional, listed under `suggest`, never required by the package, and needed only when configuration uses `key = sanctum`
- find the routes that need named throttlers and the users, tokens, or IPs that should have independent budgets
- check whether the app already uses Sanctum and needs the `sanctum` key strategy

### 2. Install and publish configuration

Install the package:

```bash
composer require p4scu41/route-throttler
```

Install `laravel/sanctum` only when a throttler uses `key = sanctum`; the package never requires it:

```bash
composer require laravel/sanctum
```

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
Route::middleware(['auth:sanctum', 'route-throttler:api'])
    ->group(function () {
        Route::get('/api/user', UserController::class);
    });
```

Publish the configuration with either tag:

```bash
php artisan vendor:publish --tag=route-throttler-config
```

```bash
php artisan vendor:publish --tag=route-throttler
```

The provider merges package `defaults` key by key with application `defaults` and replaces the package `throttlers` array when the application defines `throttlers`.

### 3. Configure defaults and named throttlers

Define shared `defaults` and named `throttlers` in `config/route-throttler.php`:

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
        'registration' => [
            'max_attempts' => 5,
            'window_seconds' => 120,
        ],
        'health' => [
            'max_attempts' => MaxAttempts::Unlimited,
        ],
        'api' => [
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
    ],
];
```

A named throttler is one entry or a list of entries that must all pass. An empty array is a single entry inheriting `defaults`. A base entry may add a static `routes` map of overrides or a `RoutesResolver` class/binding; each static override value is a non-empty list of entry arrays.

Static route overrides are configured on a base entry's `routes` map:

```php
'admin' => [
    'key' => 'user',
    'max_attempts' => 100,
    'response' => JsonRateLimitResponse::class,
    'routes' => [
        'example.com:admin.users.index' => [
            ['max_attempts' => 120],
        ],
        'POST_users' => [
            ['max_attempts' => 3, 'window_seconds' => 60],
        ],
        'parent/test2' => [
            ['max_attempts' => 10, 'response' => null],
        ],
    ],
],
```

The domain-qualified key applies only on `example.com`, `POST_users` matches a method-qualified route URI, and `parent/test2` includes the Laravel route group prefix and clears the inherited custom response with explicit `response => null`.

Use `key = ip` for client-IP identity, `key = user` for authenticated user identity with a guest IP fallback, and `key = sanctum` only when Sanctum is installed. A missing, `null`, or empty user identifier falls back to the client IP. `key = sanctum` resolves persisted tokens as `token:{id}`, falls back to `user:{identifier}` for users without a persisted token such as Sanctum's `TransientToken`, and falls back to `ip:{ip}` for guests or when the identifier is `null` or empty; it never includes the bearer token, its hash, or abilities in the bucket. Boot validation checks Sanctum availability only when a static definition resolves `key = sanctum`.

### 4. Use the middleware alias

Apply a named throttler with the `route-throttler` alias and exactly one throttler name:

```php
Route::get('/registration', RegistrationController::class)
    ->middleware('route-throttler:registration');
```

```php
Route::name('admin.')
    ->resource('users', UserController::class)
    ->middleware('route-throttler:admin');
```

```php
Route::prefix('admin')
    ->name('admin.')
    ->middleware('route-throttler:admin')
    ->group(function () {
        Route::get('/users', UserController::class)->name('users.index');
    });
```

Throttler names are required, case-sensitive, and must match `^[A-Za-z0-9_-]+$`. Missing, unknown, or extra middleware parameters throw `InvalidArgumentException` before the route handler runs. Do not reference the middleware by class; only the alias is public API.

The request throttling runtime resolves each active entry, checks all of them with `RateLimiter::tooManyAttempts()` before incrementing any counter, and rejects exceeded requests without consuming attempts by throwing `ThrottleRequestsException` with Laravel's standard `429` response. The blocking entry is the first exceeded entry in effective order: blocked `X-RateLimit-Limit`, `X-RateLimit-Remaining: 0`, and `X-RateLimit-Reset` headers describe that entry, while `Retry-After` is the maximum of `1` and `availableIn` across all exceeded entries. Without a rejection, the middleware increments every active entry with `RateLimiter::hit()` before running downstream middleware, and a failed downstream request still consumes its attempts. Allowed responses receive `X-RateLimit-Limit` and `X-RateLimit-Remaining` from the entry with the lowest remaining value after the hit; ties use the first entry in effective order, remaining never goes negative, and all-unlimited throttlers add no headers. A case-insensitive downstream `X-RateLimit-Remaining` value is preserved when it is a non-negative integer lower than the package value, even when `X-RateLimit-Limit` or `X-RateLimit-Reset` is absent; this also preserves tighter inner throttler headers when throttlers are stacked. Missing, non-numeric, negative, equal, or higher values are not treated as stricter, so the package sets its own `X-RateLimit-Limit` and `X-RateLimit-Remaining` headers and replaces same-name headers already present. Exactly `max_attempts` requests are allowed per window. An entry with `max_attempts = MaxAttempts::Unlimited` or the normalized string `unlimited` is skipped entirely and creates no bucket or counter, while finite entries in the same throttler still apply. The middleware records processed throttler names on the request for the remainder of its lifecycle, so applying the same named throttler twice to one request processes it once, consumes at most one attempt per active entry, and dispatches at most one event; different named throttlers remain independent. Base buckets are shared across all routes and route groups on the same normalized request host that apply the same named throttler, include the stable 1-based base entry position, and never include route identity. The request host is lowercased with any port and trailing dot removed and follows Laravel's trusted-proxy configuration; different hosts, throttler names, and base entries use independent buckets.

`key = user` uses the authenticated user's auth identifier cast to a string and falls back to the client IP for guests or when the identifier is `null` or empty. `key = sanctum` uses the authenticated user's persisted token primary key as `token:{id}`, falls back to `user:{identifier}` for users without a persisted token such as `TransientToken`, and falls back to `ip:{ip}` for guests or when the identifier is `null` or empty; it never stores the bearer token, its hash, or abilities. Custom `KeyResolver`, `MaxAttemptsResolver`, and `WindowSecondsResolver` class-strings or container bindings are resolved through Laravel's container with constructor dependency injection and memoized per request. Resolver return values are validated at request time: an empty key or a max/window value below `1` throws `UnexpectedValueException` naming the resolver, while exceptions thrown by a resolver propagate unchanged.

`window_seconds` accepts a positive integer, a positive integer string, or `WindowSecondsResolver` and sets the bucket lifetime when the bucket is first created. A changed `WindowSecondsResolver` value does not rewrite an existing bucket's TTL; the new window applies after that bucket expires and a new one is created. To change an existing bucket immediately, clear it from the cache or use a different throttler name or key strategy.

The request host comes from the client's `Host` header and is part of every base bucket. Restrict accepted hosts before relying on host-scoped budgets, for example with Laravel's `$middleware->trustHosts(...)` in `bootstrap/app.php` or a web-server host allowlist; otherwise changing the header yields a fresh budget for each host.

Static route overrides are matched per base entry using the normalized host and matched route. Precedence is `domain:route name`, `domain:METHOD_uri`, `domain:uri`, exact route name, `METHOD_uri`, then `uri`; for `HEAD` requests, method-qualified matching tries `HEAD_uri` before `GET_uri` at both levels, so `GET_` overrides also cover a `GET` route's shared `HEAD` handler when no `HEAD_` override exists. Only the first match is used, and no match falls back to the base entry. URIs are Laravel's route URI without a leading slash and include group prefixes (for `Route::prefix('parent')`, match `parent/test2`, not `test2`). Domain matching is exact, including bracketed IPv6 hosts, with no wildcards. A matched override list replaces its base entry in place, all of its entries must pass, and each override entry independently inherits unspecified values from its parent base entry (including `defaults` and `response`). Explicit `null` counts as defined, so `response => null` clears an inherited custom response. Effective order keeps base entries in declared order with matched override lists in place; base bucket indices are 1-based positions and override indices use the parent position plus a zero-based sub-index (`1.0`, `1.1`, …). A matched override uses a route-specific bucket that adds route identity to the base bucket components: the stable route name when available (ignoring route-cache names containing `generated::` and trailing-dot names such as `admin.`), otherwise `METHOD|route URI` with `HEAD` canonicalized to `GET`, or canonical `METHOD|request path` when no route is available. Cached unnamed routes therefore keep a stable URI-based identity across cache rebuilds, and `GET`/`HEAD` requests share one route-override budget. Overrides never consume or extend the base budget on other routes, and they remain isolated per host. A response-only override also uses a route-specific bucket.

A `RoutesResolver` class or container binding returns override entry arrays directly, not a static route-key map. An empty list means the base entry applies. The resolver is memoized per request across base entries, and its complete result is validated before any bucket is checked or changed: malformed output, invalid override entries, nested `routes`, invalid values or responses, and `key = sanctum` without Sanctum throw `UnexpectedValueException` naming the resolver. Resolver exceptions propagate unchanged.

A `response` class-string or container binding implementing `RateLimitResponse` renders the blocked response from the selected blocking entry. If that entry resolves to `null`, the middleware throws the default `ThrottleRequestsException` even when a broader definition configured a custom response; route overrides may select or clear an inherited response, and explicit `response => null` clears it. `RateLimitContext` describes only the blocking entry: `throttler`, effective `maxAttempts`, `remaining: 0`, `retryAfter` with a minimum of `1`, and `resetAt`; the response `Retry-After` header can be longer because it reflects the longest lockout across all exceeded entries. Preserve the response body and status without forcing `429`, merge standard rate-limit headers only when the response did not set them so custom values win, and let `toResponse()` exceptions propagate unchanged. Boot validation checks the response contract without calling `toResponse()`.

The service provider registers the middleware in Laravel's priority list immediately after `Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests` during boot, is idempotent, preserves application-defined `appendToPriorityList()`, `prependToPriorityList()`, or after-`Authorize` placement, and falls back to the router priority list when the Foundation HTTP kernel is unavailable. Place the middleware after `Authorize` when a custom resolver depends on authorization state. The middleware is not global; attach it only to routes or groups that need throttling.

```php
// bootstrap/app.php
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Middleware;
use P4scu41\RouteThrottler\Http\Middleware\ThrottleRouteRequests;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php')
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->appendToPriorityList(
            \Illuminate\Auth\Middleware\Authorize::class,
            ThrottleRouteRequests::class,
        );
    })
    ->create();
```

You can also pass the complete priority list with `$middleware->priority([...])` or call `$kernel->addToMiddlewarePriorityAfter(...)` from an application kernel hook.

The limiter uses Laravel's configured default cache store through `RateLimiter`, requires no database tables or migrations, and propagates cache read and write failures unchanged. Use a shared cache store such as Redis or the database cache for multi-server applications.

### 5. Configure route overrides and extension points

A base entry's `routes` value may be a static map or a class/binding implementing `RoutesResolver`. Use static route override keys in one of these forms: route name (`admin.users.index`), method plus route URI (`POST_users`, `POST_users/{user}`, `GET_/`, `MKCOL_/`, or `M-SEARCH_/`), route URI (`users/{user}` or `/`), or a domain-qualified host prefix (`example.com:admin.users.index` or `[::1]:users`). Root and multi-segment or embedded-placeholder URIs such as `/`, `GET_/`, `MKCOL_/`, `M-SEARCH_/`, `.well-known/openid-configuration`, `users/{user}.json`, `files/{name}.{ext}`, `post-{id}`, and `@{username}` are valid. Single-segment URIs without `/` or `{` use the stricter literal form (dot-separated runs of ASCII letters, digits, `_`, `~`, and `-`; no `@`), so `@me`, `.well-known`, `foo..bar`, and `foo.` are rejected. Root method prefixes use uppercase ASCII letters, digits, and hyphens. Domain-qualified hosts are normalized to lowercase during validation, including bracketed IPv6 hosts; keys that collide after normalization are invalid. Key grammar is strict and syntax-only; do not use wildcard hosts or pattern keys. Matching precedence is domain-qualified route name, domain-qualified `METHOD_uri`, domain-qualified URI, exact route name, `METHOD_uri`, then URI; for `HEAD` requests, `HEAD_uri` is tried before `GET_uri` at both method-qualified positions. Matched override lists replace their base entry in place with per-entry inheritance, and route override requests use route-specific buckets with stable base-plus-sub-index indices and stable identity: a non-generated, non-trailing-dot route name, otherwise canonical method (`HEAD` as `GET`) plus `|` and route URI or request path.

Configure custom behavior by class-string or container binding key that implements one of the contracts:

- `P4scu41\RouteThrottler\Contracts\KeyResolver` returns a non-empty identity string.
- `P4scu41\RouteThrottler\Contracts\MaxAttemptsResolver` returns an integer or `MaxAttempts::Unlimited`.
- `P4scu41\RouteThrottler\Contracts\WindowSecondsResolver` returns an integer.
- `P4scu41\RouteThrottler\Contracts\RoutesResolver` returns override entry arrays directly; an empty array means use the base entry.
- `P4scu41\RouteThrottler\Contracts\RateLimitResponse` builds the custom blocked response.

```php
use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\KeyResolver;
use P4scu41\RouteThrottler\Contracts\MaxAttemptsResolver;
use P4scu41\RouteThrottler\Contracts\RateLimitResponse;
use P4scu41\RouteThrottler\Contracts\RoutesResolver;
use P4scu41\RouteThrottler\Contracts\WindowSecondsResolver;
use P4scu41\RouteThrottler\Support\MaxAttempts;
use P4scu41\RouteThrottler\Support\RateLimitContext;
use Symfony\Component\HttpFoundation\Response;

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

final class RequestPathLimitResolver implements RoutesResolver
{
    public function resolve(Request $request): array
    {
        return $request->is('admin/*') ? [['max_attempts' => 10]] : [];
    }
}

final class JsonRateLimitResponse implements RateLimitResponse
{
    public function toResponse(Request $request, RateLimitContext $context): Response
    {
        return response()->json([
            'message' => 'Too many requests',
            'retry_after' => $context->retryAfter,
        ], 429);
    }
}
```

```php
'tenant-api' => [
    'key' => HeaderTenantKeyResolver::class,
    'max_attempts' => PlanMaxAttemptsResolver::class,
    'window_seconds' => PlanWindowSecondsResolver::class,
    'routes' => RequestPathLimitResolver::class,
    'response' => JsonRateLimitResponse::class,
],
```

Accepted values are declared in configuration with exact rules: `max_attempts` and `window_seconds` accept integers `>= 1` or positive integer strings matching `^[1-9][0-9]*$`; decimal, signed, whitespace-padded, leading-zero, and exponent forms are invalid. The exact string `unlimited` is accepted only for `max_attempts` and normalizes to `MaxAttempts::Unlimited`.

### 6. Listen for the event when needed

Every rejected request dispatches `P4scu41\RouteThrottler\Events\RequestThrottled` exactly once through Laravel's event dispatcher after contexts are built and before a custom response is rendered or `ThrottleRequestsException` is thrown, for both paths and never for allowed requests.

```php
use P4scu41\RouteThrottler\Events\RequestThrottled;

final class RecordThrottledRequest
{
    public function handle(RequestThrottled $event): void
    {
        logger()->warning('Request throttled', [
            'throttler' => $event->context->throttler,
            'retry_after' => $event->context->retryAfter,
            'route' => $event->requestContext->routeName,
            'path' => $event->requestContext->path,
        ]);
    }
}
```
 When multiple limit entries are exceeded, one event uses the blocking entry context. Use the event to record rejected requests. `P4scu41\RouteThrottler\Support\RequestContext` exposes the HTTP method, request path, matched route's stable name and URI when available, normalized request host, and client IP resolved through `$request->ip()` subject to Laravel's trusted-proxy configuration; synthetic route-cache names containing `generated::` or ending with `.` are ignored and reported as `null` in `routeName`. Event payloads are scalar readonly snapshots and never contain the live HTTP request, route object, uploaded files, session data, models, closures, or response, so queued listeners can serialize them safely. Listener exceptions propagate unchanged. Listeners own retention and redaction of the client IP, which is personal data not redacted or hashed by the package.

### 7. Validate the result

Run the application boot or tests to confirm static configuration validates, and confirm `php artisan config:cache` succeeds. Invalid configuration, unresolved classes, wrong contracts, and non-instantiable resolver classes fail boot with `InvalidArgumentException` naming the offending path or throttler. Register any container bindings used by resolver or response keys during a service provider's `register()` phase; package providers boot before application providers, so a binding first created in an application provider's `boot()` is not available to boot validation and fails as unresolved.

## Rules, References, and Templates

Read before executing:

- `config/route-throttler.php` in the package for the complete example configuration and tags
- `README.md` in the package repository for the complete configuration and contract reference

## Examples

- a login throttler uses `key = ip`, `max_attempts = 3`, and `->middleware('route-throttler:login')`
- an authenticated API throttler uses a list of entries with `key = ip` and `key = user`
- a custom response implements `RateLimitResponse` and is configured by class-string in `response`

## Anti-patterns

- do not use closures in configuration values
- do not reference the middleware class directly or expect a `RouteThrottler` facade
- do not use dots, colons, commas, whitespace, or empty throttler names
- do not use `routes` in `defaults` or in a route override entry, even with `null`
- do not return a static route-key map from `RoutesResolver`; return override entry arrays
- do not rely on wildcard hosts or pattern route keys; domain matching is exact
- do not install or require Sanctum unless the application uses `key = sanctum`
- do not register resolver or response container bindings only in an application provider's `boot()`: package boot validation runs before application providers boot, so register them during `register()`
- do not document package internals here; keep the skill focused on adoption in Laravel apps
