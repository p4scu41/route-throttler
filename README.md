# Route Throttler

Route Throttler (`p4scu41/route-throttler`) adds named, config-driven route throttling on top of Laravel's `Illuminate\Cache\RateLimiter` with shared defaults, multi-entry limits, route overrides, contract-based extension points, custom blocked responses, queue-safe events, and boot-time validation. It uses no database tables, migrations, facade, or closures, and works with `php artisan config:cache`.

## Requirements & Installation

- **PHP:** `^8.3`
- **Laravel:** `12.x` or `13.x` (`illuminate/cache`, `illuminate/contracts`, `illuminate/http`, `illuminate/routing`, `illuminate/support` `^12.0 || ^13.0`, plus `symfony/http-foundation` `^7.2 || ^8.0`)
- **Optional:** `laravel/sanctum` (listed under `suggest`, needed only if you configure `key => 'sanctum'`; absent Sanctum causes boot failure only when a static definition resolves to `sanctum`)
- **Cache store:** any Laravel cache store; use a shared store (e.g. Redis or database cache) for multi-server deployments

```bash
composer require p4scu41/route-throttler
php artisan vendor:publish --tag=route-throttler-config # or --tag=route-throttler
```

`P4scu41\RouteThrottler\RouteThrottlerServiceProvider` is auto-discovered and registers the `route-throttler` middleware alias. The package never requires Sanctum. Install it only when using the `sanctum` key strategy:

```bash
composer require laravel/sanctum
```

## Configuration

Configuration lives in `config/route-throttler.php` under the `route-throttler` key.

- **Merge behavior (uncached):** `defaults` merges key by key (`array_replace`) with package defaults. `throttlers` defaults to `[]` and is replaced as a whole when defined by your application.
- **Cached config (`config:cache`):** merging is skipped and the cached array is used as-is.
- **Entry shapes:** a named throttler is an associative array (single entry), a sequential list (multi-entry; all entries must pass), or `[]` (single entry inheriting `defaults`). Throttler names are case-sensitive, match `^[A-Za-z0-9_-]+$`, and are looked up directly (no dot notation).
- **Env vars in package defaults:** `ROUTE_THROTTLER_KEY` (`'ip'`), `ROUTE_THROTTLER_MAX_ATTEMPTS` (`60`), `ROUTE_THROTTLER_WINDOW_SECONDS` (`60`).

### Accepted Options

Unknown options throw `InvalidArgumentException`. Closures are never allowed.

| Option | Where | Accepted Values | Default |
| --- | --- | --- | --- |
| `key` | `defaults`, base, override | `'ip'`, `'user'`, `'sanctum'`, or `KeyResolver` class-string / binding | `'ip'` |
| `max_attempts` | `defaults`, base, override | int `>= 1`, `MaxAttempts::Unlimited`, exact string `'unlimited'`, positive int string (`^[1-9][0-9]*$`), or `MaxAttemptsResolver` class-string / binding | `60` |
| `window_seconds` | `defaults`, base, override | int `>= 1`, positive int string (`^[1-9][0-9]*$`), or `WindowSecondsResolver` class-string / binding | `60` |
| `response` | `defaults`, base, override | `null`, or `RateLimitResponse` class-string / binding | `null` |
| `routes` | base entry only | `null`, static route override map, or `RoutesResolver` class-string / binding | `null` |

- Positive integer strings reject `"0"`, leading zeros, signs, decimals, exponents, and whitespace.
- `'unlimited'` normalizes to `MaxAttempts::Unlimited` and is valid only for `max_attempts`.
- `routes` is forbidden in `defaults` and in override entries (even when `null`).
- Explicit `null` counts as defined: `'response' => null` clears any inherited custom response.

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
            ['key' => 'ip', 'max_attempts' => 10, 'window_seconds' => 60],
            ['key' => 'ip', 'max_attempts' => 30, 'window_seconds' => 900],
        ],
        'health' => ['max_attempts' => MaxAttempts::Unlimited],
        'api' => [
            ['key' => 'sanctum', 'max_attempts' => 60, 'window_seconds' => 60],
            ['key' => 'user', 'max_attempts' => 1000, 'window_seconds' => 3600],
        ],
        'admin' => [
            'key' => 'user',
            'max_attempts' => 100,
            'window_seconds' => 60,
            'routes' => [
                'example.com:admin.users.index' => [['max_attempts' => 120]],
                'admin.users.show' => [['max_attempts' => MaxAttempts::Unlimited]],
                'POST_users' => [['max_attempts' => 3, 'window_seconds' => 60]],
                'parent/test2' => [['max_attempts' => 10, 'response' => null]],
            ],
        ],
    ],
];
```

## Middleware Usage & Priority

Attach the alias `route-throttler:<name>` to routes, resources, or groups (do not reference `ThrottleRouteRequests` as route config).

```php
use Illuminate\Support\Facades\Route;

Route::post('/login', LoginController::class)->middleware('route-throttler:login');

Route::prefix('admin')->name('admin.')->middleware('route-throttler:admin')->group(function (): void {
    Route::get('/users', [UserController::class, 'index'])->name('users.index');
    Route::get('/users/{user}', [UserController::class, 'show'])->name('users.show');
});
```

- **Parameters:** exactly one required, case-sensitive throttler name matching `^[A-Za-z0-9_-]+$` and existing in `throttlers`. Missing, invalid, unknown, or extra parameters throw `InvalidArgumentException` before the route handler runs.
- **Idempotence:** processed throttler names are recorded on the request. Applying the same named throttler twice to one request runs it once, consumes at most one attempt per active entry, and dispatches at most one `RequestThrottled` event. Different named throttlers remain independent.
- **Default priority:** during `boot()`, `ThrottleRouteRequests` is inserted immediately after `Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests` (via `Kernel::addToMiddlewarePriorityAfter()`, falling back to `$router->middlewarePriority`; appended if the anchor is absent). Authentication runs first so `user` / `sanctum` work even when `route-throttler` is listed before `auth`, and blocked requests are rejected before `SubstituteBindings` and `Authorize`. It is never global.
- **Custom priority:** if a resolver needs route-model binding or gate/policy state, move the middleware after `SubstituteBindings` or `Authorize` in `bootstrap/app.php`. Existing priority placement is preserved.

```php
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Foundation\Configuration\Middleware;
use P4scu41\RouteThrottler\Http\Middleware\ThrottleRouteRequests;

->withMiddleware(function (Middleware $middleware): void {
    $middleware->appendToPriorityList(Authorize::class, ThrottleRouteRequests::class);
})
```

## Identity Strategies & Host Scoping

| `key` | Resolved Identifier | Fallback |
| --- | --- | --- |
| `'ip'` | `(string) $request->ip()` | Guests and authenticated users on the same IP share a bucket. |
| `'user'` | Authenticated user's `getAuthIdentifier()` cast to string | Falls back to `(string) $request->ip()` for guests or `null`/empty identifiers. |
| `'sanctum'` | `'token:<id>'` when `currentAccessToken()->getKey()` is non-empty | `'user:<authId>'` for transient tokens or users without `currentAccessToken()`; `'ip:<ip>'` for guests or empty identifiers. Never reads plaintext token, hash, or abilities. |
| `KeyResolver` | Return value of `resolve(Request $request)` | Must be a non-empty string (`UnexpectedValueException` otherwise). |

Every bucket includes the normalized request host (`$request->getHost()`, lowercased, port removed, trailing dot stripped). Configure `$middleware->trustHosts(...)` (or a reverse-proxy host allowlist) and Laravel's trusted-proxy settings so clients cannot spoof `Host` headers to obtain fresh budgets.

## Unlimited Entries & Window TTL

- **`MaxAttempts::Unlimited` / `'unlimited'`:** skips the entry completely (no bucket, no counter, no headers, no event). Finite entries in the same throttler still run; an all-unlimited throttler leaves the downstream response untouched.
- **Window TTL:** `window_seconds` is written via `RateLimiter::hit($key, $windowSeconds)` only when a bucket is first created. If a `WindowSecondsResolver` returns a new value for an existing bucket, the original TTL remains until the bucket expires. Clear the bucket or change the throttler/key name for an immediate change.

## Route Overrides

A base entry's `routes` option can be a static array map or a `RoutesResolver` class-string / binding. Both use the same route-keyed map shape: keys identify routes and each value is one entry or a list of entries. Matched overrides **replace that base entry in place**; all entries in the override list must pass, and each entry independently inherits omitted options from its parent base entry (including `defaults` and `response`).

### Map Key Syntax & Precedence

Static map keys are syntax-validated at boot (unregistered routes/hosts are allowed and ignored at runtime). Whitespace and empty components are rejected. Each value is one entry array, or a non-empty list of entry arrays that must all pass (`['max_attempts' => 2]` is the same as `[['max_attempts' => 2]]`).

1. **Key forms:** route name (`admin.users.index`), `METHOD_uri` (`POST_users`, `POST_users/{user}`, `GET_/`), URI only (`users`, `users/{user}`, `/`), or any of these prefixed with `host:` (`example.com:admin.users.index`, `[::1]:users`).
2. **Grammar notes:**
   - Route names allow ASCII letters, digits, `_`, `-`, and `.`.
   - URIs omit the leading slash (except `/`) and include group prefixes (`parent/test2`, not `test2`).
   - Root keys match `^(?:[A-Z][A-Z0-9-]*_)?/$` (e.g. `GET_/`, `MKCOL_/`, `M-SEARCH_/`). Uppercase method enforcement applies unambiguously to root keys because non-root URI segments may contain lowercase letters and `_` (e.g. `admin_panel/users`).
   - Single-segment URIs without `/` or `{` allow only dot-separated runs of `[A-Za-z0-9_~-]` and reject `@me`, `.well-known`, `foo..bar`, `foo.`. URIs containing `/` or `{` allow `[A-Za-z0-9._~@-]` and placeholders like `{user}` / `{user?}` (e.g. `.well-known/openid-configuration`, `users/{user}.json`, `post-{id}`, `@{username}`).
   - Hosts are exact DNS hostnames (max 253 chars, no wildcards, no trailing dot) or bracketed IPv6 literals, normalized to lowercase. Keys colliding after normalization are rejected (`InvalidArgumentException` for static maps; for dynamic output, only the request host's keys are checked, with `UnexpectedValueException`).

Matching checks candidate keys in this order and uses the first match:

1. `host:routeName`
2. `host:METHOD_routeUri` (`HEAD` tries `HEAD_uri`, then `GET_uri`)
3. `host:routeUri`
4. `routeName`
5. `METHOD_routeUri` (`HEAD` tries `HEAD_uri`, then `GET_uri`)
6. `routeUri`

### Bucket Scoping & Keys

Bucket keys are `route-throttler:{sha1(encode($components))}` using JSON encoding (length-prefixed fallback if JSON fails), so raw IPs and user IDs never appear in cache keys.

- **Base entries:** stable 1-based index (`1`, `2`, ...); hashes `[throttler, bucketIndex, host, keyStrategy, identifier]`. Shares one budget across all routes/methods/groups on the same host for that named throttler.
- **Route overrides:** stable index `<parent>.<sub-index>` (`1.0`, `1.1`, ...); hashes `[throttler, bucketIndex, host, routeIdentity, keyStrategy, identifier]`. Isolated per route and per host, never sharing or draining the base budget (including response-only overrides). Changing one override list does not renumber other entries.
- **`routeIdentity`:** stable route name (ignoring empty names, names containing `generated::`, or names ending with `.`), otherwise `METHOD|routeUri` (or `METHOD|requestPath` if unmatched) with `HEAD` canonicalized to `GET`.

### Dynamic Overrides (`RoutesResolver`)

Assign a `RoutesResolver` class-string/binding to a base entry's `routes` key. `resolve(Request $request): array` returns the same route-keyed map as a static `routes` map, using the same key forms, matching precedence, single-entry shorthand, inheritance, and entry validation. Returning `[]` or a map with no key matching the current request keeps the base entry. Only the override that matches the request is validated, before any bucket is checked, so large maps stay cheap; other keys and values are ignored. A flat list, keys for the request host that collide after lowercasing, or a matched override with invalid shapes, unknown options, nested `routes`, invalid values/classes, or unavailable `sanctum` throw `UnexpectedValueException` naming the resolver.

```php
use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\RoutesResolver;
use P4scu41\RouteThrottler\Support\MaxAttempts;

final class UserRoutesResolver implements RoutesResolver
{
    public function resolve(Request $request): array
    {
        return [
            'users.index' => [['max_attempts' => MaxAttempts::Unlimited]],
            'users.show' => [['max_attempts' => 2]],
            'POST_api/users' => [
                [
                    'key' => CustomKeyResolver::class,
                    'max_attempts' => CustomMaxAttemptsResolver::class,
                    'window_seconds' => CustomWindowSecondsResolver::class,
                    'response' => CustomRateLimitResponse::class,
                ],
            ],
        ];
    }
}
```

## Runtime Behavior, Headers & Responses

1. Resolve effective entries and skip unlimited ones.
2. Check **all** active buckets with `RateLimiter::tooManyAttempts()` before incrementing any counter.
3. If **any** bucket is exceeded: increment nothing (lockouts do not extend), select the **first exceeded entry in effective order** as the blocking entry, dispatch `RequestThrottled` once, then render the blocking entry's `RateLimitResponse` or throw `ThrottleRequestsException`.
4. Otherwise: call `RateLimiter::hit($key, $windowSeconds)` for every active bucket before running the route (downstream errors still consume attempts), then apply allowed headers.

Note: check-then-hit allows brief concurrent overshoot under heavy parallel load, matching Laravel's `RateLimiter`. Cache exceptions propagate unchanged.

| Response Type | Headers Set |
| --- | --- |
| **Allowed** | `X-RateLimit-Limit` and `X-RateLimit-Remaining` from the bucket with the lowest remaining count (ties keep first in effective order). No `X-RateLimit-Reset` or `Retry-After`. If the downstream response already has a case-insensitive `X-RateLimit-Remaining` matching `^[0-9]+$` strictly lower than this middleware's value, existing headers are preserved untouched. |
| **Blocked** | `X-RateLimit-Limit` (blocking entry), `X-RateLimit-Remaining: 0`, `X-RateLimit-Reset` (blocking entry Unix reset timestamp), and `Retry-After` (max of `1` and `availableIn` across **all** exceeded entries). |

Default blocked behavior throws `Illuminate\Http\Exceptions\ThrottleRequestsException('Too Many Attempts.', null, $headers)` (Laravel renders standard HTML/JSON `429`).

For custom responses, implement `RateLimitResponse::toResponse(Request $request, RateLimitContext $context): Response`. The blocking entry determines which response runs (`null` throws the default exception even if another entry sets a custom response). `$context` describes only the blocking entry, so the `Retry-After` header may be longer than `$context->retryAfter`. Status and body are preserved as returned (non-`429` is allowed), standard headers are merged only when missing, and exceptions propagate unchanged.

## Inspecting & Clearing Buckets (`ThrottlerInspector`)

`P4scu41\RouteThrottler\Support\ThrottlerInspector` computes, reads, and clears a single bucket, for example to unlock a client after a support request. Resolve it from the container:

```php
use P4scu41\RouteThrottler\Support\ThrottlerInspector;

$inspector = app(ThrottlerInspector::class);

// First entry of the "login" throttler, keyed by client IP.
$state = $inspector->inspect('login', 1, 'example.com', 'ip', '203.0.113.50');
// ['key' => 'route-throttler:...', 'attempts' => 2, 'remaining' => 8, 'available_in' => 60]

$inspector->clear('login', 1, 'example.com', 'ip', '203.0.113.50');

// Route override "1.0" of the "admin" throttler, for user 42.
$inspector->clear('admin', '1.0', 'example.com', 'user', '42', routeIdentity: 'admin.users.index');
```

| Method | Returns |
| --- | --- |
| `key(...)` | The cache key of the bucket. |
| `inspect(..., ?Request $request = null)` | `key`, `attempts`, `remaining`, and `available_in` (seconds). Reading does not consume an attempt. `remaining` is calculated from the configured effective `max_attempts` of the matching entry or route override. |
| `clear(...)` | Resets the bucket's counter and timer, and returns its key. |

All three take `$throttler`, `$bucketIndex`, `$host`, `$keyStrategy`, `$identifier`, and an optional `$routeIdentity`. They must match the values the middleware used, as described in [Bucket Scoping & Keys](#bucket-scoping--keys):

- **`$bucketIndex`:** `1`, `2`, ... for base entries, or `'1.0'`, `'1.1'`, ... for route overrides.
- **`$host`:** the request host without a port. It is lowercased and its trailing dot is removed.
- **`$keyStrategy`:** `'ip'`, `'user'`, `'sanctum'`, or `'custom:<configured class or binding>'`.
- **`$identifier`:** the resolved identity. For `sanctum`, include the prefix (`token:<id>`, `user:<id>`, or `ip:<ip>`).
- **`$routeIdentity`:** pass it only for route overrides. Use the route name, or `METHOD|routeUri` for unnamed routes (`HEAD` counts as `GET`).
- **`$request` (`inspect()` only):** needed for a request-dependent `MaxAttemptsResolver` or `RoutesResolver`, and for a named route overridden by a URI or method+URI key. Without it, static limits are read from configuration and request-dependent limits leave `remaining` as `null`. So does a route name when the map has `host:` keys for that host but no `host:name` key.

The request must represent the **throttled client on the matched route**:

- Resolvers read its user and input, so passing an admin's own request can apply the admin's limit to another user's bucket.
- A hand-built `Request::create()` has no route, so static and `RoutesResolver` route overrides do not match and `remaining` is `null`.
- With a request, `$host` and `$routeIdentity` still select the bucket, but the request alone selects the limit. Keep them consistent.

The inspector calculates `remaining` from your configuration and performs no authorization. `remaining` is `null` for unlimited entries and when a configured limit cannot be resolved; a mismatched argument points to a different (usually empty) bucket without an error and leaves `remaining` as `null` when it does not match a configured entry. Any endpoint or command that calls `clear()` should be restricted to trusted operators.

## Events

Every rejected request dispatches `P4scu41\RouteThrottler\Events\RequestThrottled` once after building contexts and before rendering a custom response or throwing `ThrottleRequestsException` (never on allowed requests; listener exceptions propagate unchanged). The payload contains immutable scalar snapshots safe for queued listeners—never the live `Request`, `Route`, models, session, files, closures, or `Response`:

- `$event->requestContext` (`RequestContext`): `method`, `path`, `routeName` (`null` if unnamed or synthetic `generated::` / trailing `.`), `routeUri`, `domain`, `ip` (from `$request->ip()`, **unredacted personal data**—listeners own retention and redaction).
- `$event->context` (`RateLimitContext`): `throttler`, `maxAttempts`, `remaining` (`0`), `retryAfter` (blocking entry, min `1`), `resetAt`.

```php
use Illuminate\Contracts\Queue\ShouldQueue;
use P4scu41\RouteThrottler\Events\RequestThrottled;

final class RecordThrottledRequest implements ShouldQueue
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

## Extension Points & Container Bindings

The contracts are:

- `P4scu41\RouteThrottler\Contracts\KeyResolver`
- `P4scu41\RouteThrottler\Contracts\MaxAttemptsResolver`
- `P4scu41\RouteThrottler\Contracts\WindowSecondsResolver`
- `P4scu41\RouteThrottler\Contracts\RoutesResolver`
- `P4scu41\RouteThrottler\Contracts\RateLimitResponse`

```php
use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\{KeyResolver, MaxAttemptsResolver, RateLimitResponse, RoutesResolver, WindowSecondsResolver};
use P4scu41\RouteThrottler\Support\{MaxAttempts, RateLimitContext};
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

final class TenantRoutesResolver implements RoutesResolver
{
    public function resolve(Request $request): array
    {
        return $request->is('exports/*')
            ? ['exports/report' => ['max_attempts' => 2, 'window_seconds' => 300]]
            : [];
    }
}

final class JsonRateLimitResponse implements RateLimitResponse
{
    public function toResponse(Request $request, RateLimitContext $context): Response
    {
        return response()->json([
            'message' => 'Too many requests.',
            'throttler' => $context->throttler,
            'retry_after' => $context->retryAfter,
        ], 429);
    }
}
```

- **DI & memoization:** resolvers/responses are resolved via Laravel's container. Each configured resolver is instantiated and `resolve()` is called **at most once per request**, memoized across entries/throttlers sharing that key.
- **Validation & exceptions:** return values must be non-empty `string` (`KeyResolver`), `int >= 1` or `MaxAttempts::Unlimited` (`MaxAttemptsResolver`), `int >= 1` (`WindowSecondsResolver`), or a route-keyed override map (`RoutesResolver`); invalid results throw `UnexpectedValueException` naming the resolver. Exceptions thrown inside resolvers/responses propagate unchanged.
- **Container binding timing:** Laravel boots package providers before application providers. Register custom container bindings in a provider's `register()` method, not `boot()`, so boot validation can verify them.

## Boot Validation

During `boot()` in both web and console contexts (including `config:cache`), the service provider validates `defaults`, every named throttler, every base entry, and every static route override—including unused ones. Class-strings are checked via reflection (must exist, be instantiable, and implement the contract) without instantiating them. Explicit container bindings are resolved once to check their contract without calling `resolve()` or `toResponse()`. Any failure throws `InvalidArgumentException` naming the offending path or throttler.

## Troubleshooting

| Symptom / Exception | Cause | Fix |
| --- | --- | --- |
| `InvalidArgumentException`: `"sanctum" key strategy requires laravel/sanctum` | Static entry/override resolves to `key => 'sanctum'` without Sanctum | Install `laravel/sanctum` or switch `key` |
| `InvalidArgumentException`: `not a valid built-in value or class/binding` | Typo, missing contract, non-instantiable class, or binding registered in `boot()` | Verify FQCN/contract; move binding to `register()` |
| `InvalidArgumentException`: `positive integer strings must match ^[1-9][0-9]*$` | `"0"`, leading zero, sign, decimal, exponent, or whitespace | Use integer `>= 1`, `"60"`, or `"unlimited"` (`max_attempts` only) |
| `InvalidArgumentException`: `[routes] option is not allowed here` | `routes` placed in `defaults` or an override entry (even `null`) | Move `routes` to base entries under `throttlers` |
| `InvalidArgumentException`: `duplicate route override key` | Host keys collide after lowercasing | Remove the duplicate key |
| `InvalidArgumentException`: `Unknown throttler` / `only one throttler name` | Missing/mis-cased name, bad chars, or `route-throttler:api,60` | Use exact `^[A-Za-z0-9_-]+$` name defined under `throttlers` |
| `UnexpectedValueException`: `...Resolver [...] must return ...` | Invalid resolver return value or override entry | Match the contract return type and allowed entry options |
| Grouped route override never matches | Missing group prefix or leading slash | Use full matched URI without leading slash (e.g. `parent/test2`) or route name |
| Dynamic window change has no immediate effect | `RateLimiter` sets TTL only on bucket creation | Wait for expiry, clear cache, or rename throttler/key |
| Custom `response` skipped on multi-entry block | First exceeded entry has `response => null` | Set `response` on `defaults` or on every entry that should use it |
| `Host` spoofing bypasses limits | Host is part of every bucket key | Restrict hosts with `$middleware->trustHosts(...)` or proxy allowlist |
| Resolver misses gate/policy state | Default priority runs before `Authorize` | Move `ThrottleRouteRequests` after `Authorize` in `bootstrap/app.php` |
| `config:cache` fails | Closure or invalid static config | Replace closures with contract classes; fix reported config path |

## Public API Reference

- **Provider:** `P4scu41\RouteThrottler\RouteThrottlerServiceProvider`
- **Middleware alias:** `route-throttler` (`P4scu41\RouteThrottler\Http\Middleware\ThrottleRouteRequests`)
- **Config / tags:** `route-throttler` (`config/route-throttler.php`), tags `route-throttler`, `route-throttler-config`
- **Contracts (`P4scu41\RouteThrottler\Contracts`):** `KeyResolver`, `MaxAttemptsResolver`, `WindowSecondsResolver`, `RoutesResolver`, `RateLimitResponse`
- **Support (`P4scu41\RouteThrottler\Support`):** `MaxAttempts` (`Unlimited = 'unlimited'`), `P4scu41\RouteThrottler\Support\RateLimitContext`, `P4scu41\RouteThrottler\Support\RequestContext`, `ThrottlerInspector`
- **Event:** `P4scu41\RouteThrottler\Events\RequestThrottled`

## Testing

Run the full validation suite:

```bash
composer test
```

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Contributing

Contributions are welcome. Please run `composer test` before opening a pull request.

## Security Vulnerabilities

Please review [our security policy](.github/SECURITY.md) on how to report security vulnerabilities.

## Credits

- [Pascual Perez](https://github.com/p4scu41)
- [All Contributors](../../contributors)

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
