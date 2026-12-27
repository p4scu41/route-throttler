---
name: route-throttler-development
description: >
  Install, configure, apply, and debug the p4scu41/route-throttler package in Laravel applications.
  Use when adding named rate limits to routes, writing per-route overrides, custom key/limit
  resolvers or 429 responses, listening for throttled requests, or unlocking a throttled client.
license: MIT
metadata:
  author: Pascual Perez
---

# Route Throttler

Use the package's public API in the smallest correct way.

## 1. Check the app

- PHP 8.3+ and Laravel 12 or 13. Composer installs `illuminate/cache`, `illuminate/contracts`, `illuminate/http`, `illuminate/routing`, `illuminate/support`, and `symfony/http-foundation`.
- Which routes need limits, and what identifies a client: IP, user, Sanctum token, or something custom.
- More than one server needs a shared cache store (Redis or database). No migrations are needed.

## 2. Install

```bash
composer require p4scu41/route-throttler
php artisan vendor:publish --tag=route-throttler-config # or --tag=route-throttler
```

**The package ships no throttlers.** Define each one before applying it, or the request fails with `InvalidArgumentException`.

## 3. Configure

```php
// config/route-throttler.php
use P4scu41\RouteThrottler\Support\MaxAttempts;

return [
    // Omitted keys keep the package values: ip, 60, 60, null.
    'defaults' => ['key' => 'ip', 'max_attempts' => 60, 'window_seconds' => 60],

    'throttlers' => [
        'login' => ['max_attempts' => 3],
        'health' => ['max_attempts' => MaxAttempts::Unlimited],
        // A list: the request must pass every entry.
        'api' => [
            ['max_attempts' => 60],
            ['key' => 'user', 'max_attempts' => 1000, 'window_seconds' => 3600],
        ],
    ],
];
```

| Option | Accepted values |
| --- | --- |
| `key` | `ip`, `user`, `sanctum`, or a `KeyResolver` class/binding |
| `max_attempts` | integer `>= 1`, positive integer string, `MaxAttempts::Unlimited`, `'unlimited'`, or a `MaxAttemptsResolver` |
| `window_seconds` | integer `>= 1`, positive integer string, or a `WindowSecondsResolver` |
| `response` | `null` or a `RateLimitResponse` |
| `routes` | base entries only: `null`, a static map, or a `RoutesResolver` |

- Positive integer strings match `^[1-9][0-9]*$`.
- An empty array is one entry that inherits `defaults`.
- An unlimited entry is skipped: no counter, headers, or event. Other entries still apply.
- A changed window applies only after the existing bucket expires.

### Identity

| `key` | Identifier |
| --- | --- |
| `ip` | client IP |
| `user` | auth identifier; client IP for guests |
| `sanctum` | `token:{id}`; `user:{id}` without a persisted token (such as `TransientToken`); `ip:{ip}` for guests |

`laravel/sanctum` is optional. The package never requires it; install it only for `'key' => 'sanctum'`:

```bash
composer require laravel/sanctum
```

```php
'api-token' => ['key' => 'sanctum', 'max_attempts' => 60],
```

```php
Route::middleware(['auth:sanctum', 'route-throttler:api-token'])->get('/api/user', UserController::class);
```

## 4. Apply the middleware

Use the `route-throttler` alias with exactly one name matching `^[A-Za-z0-9_-]+$` (case-sensitive). Do not reference the middleware by class.

```php
Route::post('/login', LoginController::class)->middleware('route-throttler:login');

Route::prefix('admin')->name('admin.')->middleware('route-throttler:admin')->group(function () {
    Route::get('/users', UserController::class)->name('users.index');
});
```

**Budgets are shared.** All routes using the same throttler on the same host draw from one budget per identity. Use separate names for separate budgets, or a route override. Applying one name twice to a request counts once.

**Restrict hosts.** The host is part of every bucket and comes from the client's `Host` header. Use `$middleware->trustHosts(...)` or a web-server allowlist, or a client can get a fresh budget by changing it. Behind a proxy, configure Laravel's trusted-proxy settings so IP and host are correct.

### Ordering

The middleware is placed right after `Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests`, so `user` and `sanctum` work even if listed before `auth`. It runs before route-model binding and authorization. If a custom resolver needs those, move it in `bootstrap/app.php`:

```php
->withMiddleware(function (Middleware $middleware): void {
    $middleware->appendToPriorityList(
        \Illuminate\Auth\Middleware\Authorize::class,
        \P4scu41\RouteThrottler\Http\Middleware\ThrottleRouteRequests::class,
    );
})
```

## 5. Route overrides

A matching override **replaces** its base entry on that route, inherits omitted options from it, and gets its own bucket.

```php
'admin' => [
    'key' => 'user',
    'max_attempts' => 100,
    'response' => JsonRateLimitResponse::class,
    'routes' => [
        'example.com:admin.users.index' => [['max_attempts' => 120]], // one host only
        'POST_users' => [['max_attempts' => 3]],                      // METHOD_uri
        'parent/test2' => [['max_attempts' => 10, 'response' => null]], // URI with group prefix
    ],
],
```

- Keys are a route name, `METHOD_uri`, or URI, each optionally prefixed with `host:`. No wildcards. Omit the leading slash, except for the root route `/`.
- Each value is one entry, or a non-empty list of entries that must all pass.
- The first match wins: `host:name`, `host:METHOD_uri`, `host:uri`, `name`, `METHOD_uri`, `uri`.
- `HEAD` tries `HEAD_` keys, then `GET_` keys.
- `'response' => null` clears an inherited response. `routes` is not allowed in `defaults` or in an override.
- A `RoutesResolver` returns the same route-keyed map at request time; `[]` or no matching key uses the base entry.

## 6. Extend

Configure a class name or container binding. Closures are not accepted. The contracts are:

- `P4scu41\RouteThrottler\Contracts\KeyResolver`: non-empty string.
- `P4scu41\RouteThrottler\Contracts\MaxAttemptsResolver`: integer `>= 1` or `MaxAttempts::Unlimited`.
- `P4scu41\RouteThrottler\Contracts\WindowSecondsResolver`: integer `>= 1`.
- `P4scu41\RouteThrottler\Contracts\RoutesResolver`: the same route-keyed override map as a static `routes` map, including single-entry shorthand; `[]` keeps the base entry.
- `P4scu41\RouteThrottler\Contracts\RateLimitResponse`: the blocked response.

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

final class TenantKeyResolver implements KeyResolver
{
    public function resolve(Request $request): string
    {
        return (string) ($request->user()?->tenant_id ?? $request->ip());
    }
}

final class PlanMaxAttemptsResolver implements MaxAttemptsResolver
{
    public function resolve(Request $request): int|MaxAttempts
    {
        return $request->user()?->isPro() ? 600 : 60;
    }
}

final class PlanWindowSecondsResolver implements WindowSecondsResolver
{
    public function resolve(Request $request): int
    {
        return $request->is('api/*') ? 60 : 300;
    }
}

final class ExportRoutesResolver implements RoutesResolver
{
    public function resolve(Request $request): array
    {
        return $request->is('exports/*')
            ? ['exports/report' => ['max_attempts' => 2]]
            : [];
    }
}

final class JsonRateLimitResponse implements RateLimitResponse
{
    public function toResponse(Request $request, RateLimitContext $context): Response
    {
        return response()->json(['retry_after' => $context->retryAfter], 429);
    }
}
```

Invalid resolver results throw `UnexpectedValueException`. Exceptions from resolvers, responses, and listeners propagate unchanged. Register container bindings in a provider's `register()`, not `boot()`: the package validates configuration before application providers boot.

## 7. Behavior on limit

- No counter is incremented when any entry is exceeded. The **first** exceeded entry in configured order supplies the response and `RateLimitContext`.
- Without a custom response, `ThrottleRequestsException` renders a `429`. Headers: `X-RateLimit-Limit`, `X-RateLimit-Remaining`, `X-RateLimit-Reset`, `Retry-After`.
- `Retry-After` is the longest wait across all exceeded entries, so it can exceed `$context->retryAfter`.
- A custom response keeps its status and body; its own headers win.
- Allowed responses get `X-RateLimit-Limit` and `X-RateLimit-Remaining` for the tightest entry. A lower `Remaining` already on the response is kept.

### Events

`P4scu41\RouteThrottler\Events\RequestThrottled` is dispatched once per rejected request.

```php
use P4scu41\RouteThrottler\Events\RequestThrottled;

final class RecordThrottledRequest
{
    public function handle(RequestThrottled $event): void
    {
        logger()->warning('Request throttled', [
            'throttler' => $event->context->throttler,        // P4scu41\RouteThrottler\Support\RateLimitContext
            'path' => $event->requestContext->path,           // P4scu41\RouteThrottler\Support\RequestContext
            'route' => $event->requestContext->routeName,     // null for unnamed routes
        ]);
    }
}
```

The payload is safe to queue. `$event->requestContext->ip` is personal data; the application owns its retention and redaction.

## 8. Unlock a client

`P4scu41\RouteThrottler\Support\ThrottlerInspector` reads or clears one bucket. Restrict any route or command that clears buckets to trusted operators.

```php
$inspector = app(\P4scu41\RouteThrottler\Support\ThrottlerInspector::class);

// throttler, bucket index, host, key strategy, identifier
$inspector->inspect('login', 1, 'example.com', 'ip', '203.0.113.50');
$inspector->clear('login', 1, 'example.com', 'ip', '203.0.113.50');
```

- `inspect()` calculates `remaining` from the configured effective `max_attempts` for that entry or route override.
- Index: `1`, `2`, ... for base entries; `'1.0'`, `'1.1'`, ... for overrides.
- Strategy: `ip`, `user`, `sanctum`, or `custom:<configured class or binding>`.
- Overrides also need `routeIdentity:`, the route name, or `METHOD|uri` for unnamed routes.
- Pass `$request` to `inspect()` when the entry uses a request-dependent `MaxAttemptsResolver` or `RoutesResolver`, or when a named route is overridden by a URI or method+URI key. Otherwise `remaining` is `null` for request-dependent and unlimited limits.
- `$request` must be the throttled client's request on the matched route: its user and route select the limit, not `$host` or `routeIdentity:`. A hand-built request has no route, so route overrides give `null`.
- A route name also gives `null` when the map has `host:` keys for that host but no `host:name` key.
- A wrong argument reads an empty bucket instead of failing.

## 9. Verify

1. Run `php artisan config:cache` (then `config:clear` locally). Invalid static configuration throws `InvalidArgumentException` naming the path.
2. Add a feature test: request the route `max_attempts` times, then assert the next one returns `429`.

## Anti-patterns

- Do not use closures in configuration; use a class name or container binding.
- Do not reference the middleware class on a route, or expect a `RouteThrottler` facade; use the `route-throttler` alias.
- Do not use dots, colons, commas, whitespace, or empty strings in throttler names.
- Do not put `routes` in `defaults` or in an override entry, even as `null`.
- Do not return a flat list of override entries from a `RoutesResolver`; return the same route-keyed map as a static `routes` map.
- Do not use wildcard hosts or pattern route keys; matching is exact.
- Do not register resolver or response bindings only in a provider's `boot()`; use `register()`.
- Do not install Sanctum unless a throttler uses `key = sanctum`.
- Do not rely on host-scoped limits without restricting accepted hosts.
- Do not expose `ThrottlerInspector::clear()` to untrusted users.

## Troubleshooting

| Symptom | Check |
| --- | --- |
| `Unknown throttler` | The name is defined under `throttlers`, with the same case. If config is cached, rebuild it. |
| Limit hit sooner than expected | Another route shares the throttler. |
| All clients share one limit | Trusted proxies are not configured. |
| Override never matches | Use the route name, or the full URI with group prefix and no leading slash. |
| Class "not a valid built-in value or class/binding" | Class name, contract, and that bindings are made in `register()`. |

For anything not covered here, read `vendor/p4scu41/route-throttler/README.md`.
