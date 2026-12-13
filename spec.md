# Route Throttler — Package Specification

- **Status:** Draft
- **Package:** `p4scu41/route-throttler`
- **Namespace:** `P4scu41\RouteThrottler`
- **Framework:** Laravel 12 / 13
- **PHP:** 8.3+

## 1. Summary

Route Throttler is a small Laravel package that provides named, route-level
request throttling on top of Laravel's built-in `Illuminate\Cache\RateLimiter`.

The package exposes:

- a `route-throttler` middleware alias that selects a named throttler;
- a publishable `config/route-throttler.php` file defining shared defaults and
  named throttlers;
- optional per-route overrides configured under each throttler's `routes` key;
- built-in key strategies plus contract-based custom resolvers for key,
  maximum attempts, and window duration;
- an optional Sanctum access-token key strategy that requires
  `laravel/sanctum` only when configured;
- a `MaxAttempts::Unlimited` enum case for `max_attempts`;
- a contract-based custom routes resolver and a contract-based custom response;
- a `RequestThrottled` event dispatched whenever a request is rejected;
- fail-fast configuration validation during application boot;
- standard Laravel rate-limit behavior: `429 Too Many Attempts` responses and
  `X-RateLimit-*` / `Retry-After` headers.

The same configuration values accept either a built-in form or a class that
implements the corresponding contract. There are no separate resolver config
keys.

No database tables or migrations are required. The limiter uses the
application's configured cache store.

## 2. Goals

- Allow a route to be throttled by adding middleware with a named throttler.
- Support three built-in identity strategies: client IP, authenticated user,
  and Sanctum access token.
- Treat Sanctum as an optional integration: its classes are referenced only
  when a throttler uses `key = sanctum`, and the package never requires it.
- Define named throttler profiles and route-specific overrides in configuration.
- Allow a throttler to contain multiple limits that a request must all pass.
- Allow `max_attempts` to be set to `MaxAttempts::Unlimited` to disable that
  limit entry.
- Allow applications to replace key, max-attempts, window, route-override, and
  response behavior with contract implementations.
- Dispatch an event every time a request is rejected.
- Validate all static configuration during application boot, even when no
  request reaches a throttled route, and validate dynamic resolver results at
  request time.
- Ensure by default, through Laravel's middleware priority list, that
  authentication middleware runs before the throttler, unless the application
  defines its own priority placement.
- Reuse Laravel's `RateLimiter` and exception/response conventions.
- Keep the package small, predictable, and compatible with route/config caching.

## 3. Non-goals

The initial version does **not** include:

- wildcard or pattern-based route keys in the `routes` configuration;
- closure-based resolver configuration (custom behavior must be implemented as
  classes implementing the package contracts);
- weighted limits, quotas, or billing-style counters;
- a database driver, dashboard, or Artisan commands.

These can be added later without breaking the public API described here.

## 4. Public API

### 4.1 Middleware alias

The service provider registers the alias `route-throttler` for
`P4scu41\RouteThrottler\Http\Middleware\ThrottleRouteRequests`.

The middleware must be referenced by alias, with a throttler name:

```php
use Illuminate\Support\Facades\Route;

Route::get('/registration', RegistrationController::class)
    ->middleware('route-throttler:registration');
```

Rules:

- The throttler name is required.
- The name must exist in the `throttlers` configuration.
- The throttler name is the only supported positional parameter.
- Additional positional parameters are not supported and must throw
  `InvalidArgumentException`.
- Referencing the middleware by class is not part of the public API.

A missing name, an unknown name, or extra parameters must fail loudly before the
request reaches the route handler.

The service provider also registers the middleware in Laravel's middleware
priority list immediately after
`Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests`, so that by default
authenticated users are available to `key = user` and Sanctum tokens to
`key = sanctum` even when a route lists the throttler before its `auth`
middleware. Section 9.3 defines the ordering contract.

### 4.2 Named throttlers and per-route overrides

Named throttlers are defined under `throttlers` in the configuration file. A
throttler is either:

- one definition entry; or
- a list of definition entries that a request must all pass.

Each base definition inherits the shared `defaults` and may define its own
`routes`. Each route override is a list of one or more entries. Each resulting
finite entry has its own bucket. Route overrides are resolved independently for
each base definition.

Bucket indices are stable: a base entry uses its position in the throttler
list, and its override entries use that position plus a zero-based sub-index
(for example `1`, `1.0`, `1.1`). The effective order is the base list in
declared order, with each matched override list replacing its base entry in
place. Section 5.5 defines both rules for cache keys and tie-breaking.

```php
Route::get('/registration', RegistrationController::class)
    ->middleware('route-throttler:registration');
```

```php
Route::name('admin.')
    ->resource('users', UserController::class)
    ->middleware('route-throttler:admin');
```

In the second example, routes such as `admin.users.index` are matched against
the `admin` throttler's `routes` configuration.

#### Route override matching

A `routes` map can be keyed by:

- **route name** — for example `admin.users.index`;
- **HTTP method + `_` + route URI** — for example `POST_users`;
- **route URI only** — for example `users`.

The URI is Laravel's matched route URI (for example `users/{user}`), without a
leading slash. The HTTP method is uppercase.

Matching precedence is:

1. exact route name;
2. `METHOD_uri`;
3. `uri`.

Only the first matching key is used. If no key matches, the base definition is
used.

For example:

```php
'throttlers' => [
    'admin' => [
        'key' => 'user',
        'max_attempts' => 100,
        'window_seconds' => 60,
        'routes' => [
            'admin.users.index' => [
                [
                    'max_attempts' => 120,
                    // Inherits key and window_seconds from the parent entry.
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
```

When a route override matches, its list **replaces that base entry** for the
request. It is not added on top of the base entry. Each override entry inherits
any value it does not define from the matched base entry (including values
inherited from `defaults`). All entries in a matched override list must pass.

An explicit `null` counts as a defined value at every inheritance level. In
particular, `response => null` in a base entry or override entry clears an
inherited custom response and selects the default exception.

If a base definition's `routes` value is a class/container binding implementing
`RoutesResolver`, the resolver returns the override entries for the current
request instead of using a static map. Returning an empty list means the base
definition applies.

### 4.3 Configuration file

The package ships `config/route-throttler.php` and merges it under the
`route-throttler` key. Applications may publish it with the
`route-throttler-config` tag.

```php
<?php

declare(strict_types=1);

use P4scu41\RouteThrottler\Support\MaxAttempts;

return [
    /*
     * The values that every throttler entry inherits.
     */
    'defaults' => [
        /*
         * "ip", "user", "sanctum", or a class-string/container binding
         * implementing P4scu41\RouteThrottler\Contracts\KeyResolver.
         * "sanctum" requires laravel/sanctum to be installed.
         */
        'key' => env('ROUTE_THROTTLER_KEY', 'ip'),

        /*
         * Integer >= 1, MaxAttempts::Unlimited, an integer-valued numeric
         * string, or a class-string/container binding implementing
         * MaxAttemptsResolver. The string "unlimited" (for example from an
         * environment variable) is normalized to MaxAttempts::Unlimited.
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
    ],

    /*
     * The throttlers, by name. A throttler is one entry, or a list of entries
     * that a request must all pass. Each entry takes defaults and "routes".
     * Each finite "routes" entry has its own bucket.
     */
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

Applications with Sanctum can opt in by adding a token-scoped throttler to
their published configuration:

```php
'api-token' => [
    'key' => 'sanctum',
    'max_attempts' => 300,
    'window_seconds' => 60,
],
```

The package's own default configuration never contains `key = sanctum`, so
installing and booting the package does not require Sanctum.

A definition entry accepts:

| Key              | Accepted forms                                                       | Default |
|------------------|----------------------------------------------------------------------|---------|
| `key`            | `ip`, `user`, `sanctum`, or class/binding implementing `KeyResolver` | `ip`    |
| `max_attempts`   | integer `>= 1`, `MaxAttempts::Unlimited`, integer-valued numeric string, or class/binding implementing `MaxAttemptsResolver` | `60` |
| `window_seconds` | integer `>= 1`, integer-valued numeric string, or class/binding implementing `WindowSecondsResolver` | `60` |
| `response`       | `null` or class/binding implementing `RateLimitResponse`             | `null`  |
| `routes`         | array map or class/binding implementing `RoutesResolver`             | absent  |

- `defaults` accepts `key`, `max_attempts`, `window_seconds`, and `response`.
  It does not accept `routes`.
- A base entry inherits any missing values from `defaults`.
- A route override entry inherits any missing values from its base entry.
- Route override entries do not accept their own `routes` key.
- An empty array for a named throttler is a single entry that inherits
  `defaults`.
- `MaxAttempts::Unlimited` is the canonical unlimited value for `max_attempts`.
  The exact string `unlimited` is also accepted and normalized to the enum case
  for environment-variable support. The value is not valid for any other option.
- The `sanctum` key strategy is opt-in. The default configuration never uses it,
  so applications without `laravel/sanctum` are unaffected.

An entry with `max_attempts = MaxAttempts::Unlimited` is skipped entirely: it
creates no bucket, consumes no counter, contributes no rate-limit headers, and
can never cause a `RequestThrottled` event. Other entries in the same throttler
continue to apply normally.

Custom classes are resolved through Laravel's service container, so constructor
dependency injection and interface bindings are supported. The configured value
may be a concrete class name or a container binding key that resolves to an
implementation of the required contract.

The configuration must work with `php artisan config:cache`.

### 4.4 Contract-based resolvers

Custom resolvers are classes, not closures. Each resolver receives the current
`Illuminate\Http\Request`. Each configured resolver value (class-string or
binding key) is resolved from the container at most once per request, and its
result is memoized for that request.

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
use P4scu41\RouteThrottler\Support\MaxAttempts;

interface MaxAttemptsResolver
{
    public function resolve(Request $request): int|MaxAttempts;
}
```

`MaxAttempts` is a backed enum with an `Unlimited` case:

```php
namespace P4scu41\RouteThrottler\Support;

enum MaxAttempts: string
{
    case Unlimited = 'unlimited';
}
```

The enum case is the canonical unlimited value and is valid directly in
configuration:

```php
'max_attempts' => MaxAttempts::Unlimited,
```

Example:

```php
namespace App\RouteThrottling;

use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\MaxAttemptsResolver;
use P4scu41\RouteThrottler\Support\MaxAttempts;

final class PlanMaxAttemptsResolver implements MaxAttemptsResolver
{
    public function resolve(Request $request): int|MaxAttempts
    {
        if ($request->user()?->isInternal()) {
            return MaxAttempts::Unlimited;
        }

        return $request->user()?->isPro() ? 600 : 60;
    }
}
```

```php
'max_attempts' => \App\RouteThrottling\PlanMaxAttemptsResolver::class,
```

The returned value must be an integer greater than or equal to `1`, or
`MaxAttempts::Unlimited`. Returning the enum case has the same effect as using
it directly in the configuration.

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

#### Routes resolver

Contract: `P4scu41\RouteThrottler\Contracts\RoutesResolver`

```php
namespace P4scu41\RouteThrottler\Contracts;

use Illuminate\Http\Request;

interface RoutesResolver
{
    /**
     * Resolve the route-specific override entries for the request.
     *
     * Each returned entry overrides the parent base entry. An empty array
     * means no route override applies and the base entry is used.
     *
     * @return array<int, array<string, mixed>>
     */
    public function resolve(Request $request): array;
}
```

Example:

```php
namespace App\RouteThrottling;

use App\Models\RouteLimit;
use Illuminate\Http\Request;
use P4scu41\RouteThrottler\Contracts\RoutesResolver;

final class DatabaseRoutesResolver implements RoutesResolver
{
    public function resolve(Request $request): array
    {
        return RouteLimit::query()
            ->where('route_name', $request->route()?->getName())
            ->get()
            ->map(fn (RouteLimit $limit): array => [
                'max_attempts' => $limit->max_attempts,
                'window_seconds' => $limit->window_seconds,
            ])
            ->all();
    }
}
```

```php
'routes' => \App\RouteThrottling\DatabaseRoutesResolver::class,
```

A routes resolver returns the override entries directly; it does not return the
static route-key map. Each returned entry is merged with the parent base entry
using the same inheritance rules as static overrides.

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
        public string $throttler,
        public int $maxAttempts,
        public int $remaining,
        public int $retryAfter,
        public int $resetAt,
    ) {}
}
```

- `throttler` is the name passed to the middleware.
- `maxAttempts` is the effective limit of the entry that blocked the request.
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
            'throttler' => $context->throttler,
            'retry_after' => $context->retryAfter,
        ], 429);
    }
}
```

```php
'response' => \App\RouteThrottling\JsonRateLimitResponse::class,
```

Behavior:

- The custom response class is resolved from the container to serve a blocked
  request. Boot validation may also resolve a container binding to verify its
  contract, but never calls `toResponse()`.
- The returned response body and status are preserved.
- The package merges the standard rate-limit headers into the response only
  when the custom response did not already set them; custom values win.
- The package does not force status `429`. Returning `429` is recommended, but
  a custom response may return another status (for example a redirect or a
  challenge page).
- If `response` is `null`, the middleware throws
  `Illuminate\Http\Exceptions\ThrottleRequestsException`, preserving Laravel's
  default HTML/JSON `429` behavior.

The effective response class can come from `defaults`, a throttler entry, or a
route override entry. For a rejected request, the response comes from the
selected blocking entry defined in section 7.2. If that entry resolves to
`null`, the middleware throws the default exception even when a broader
definition configured a custom response.

### 4.6 Rejected request event

Every rejected request dispatches a Laravel event:

`P4scu41\RouteThrottler\Events\RequestThrottled`

```php
namespace P4scu41\RouteThrottler\Events;

use P4scu41\RouteThrottler\Support\RateLimitContext;
use P4scu41\RouteThrottler\Support\RequestContext;

final readonly class RequestThrottled
{
    public function __construct(
        public RequestContext $requestContext,
        public RateLimitContext $context,
    ) {}
}
```

`RequestContext` is a queue-safe snapshot of the request:

```php
namespace P4scu41\RouteThrottler\Support;

final readonly class RequestContext
{
    public function __construct(
        public string $method,
        public string $path,
        public ?string $routeName,
        public ?string $routeUri,
        public ?string $domain,
        public ?string $ip,
    ) {}
}
```

- `method` is the HTTP method.
- `path` is the request path.
- `routeName` is the matched route name, if any.
- `routeUri` is the matched route URI, if any.
- `domain` is the matched route domain, if any.
- `ip` is the client IP.

The event intentionally does **not** contain the live
`Illuminate\Http\Request`, the route object, uploaded files, session data,
models, closures, or the response. All event payload fields are scalar values in
readonly objects, so the event can be serialized safely by queued listeners.

Behavior:

- The event is dispatched exactly once for every request that is rejected by
  a rate limit.
- It is dispatched after the `RateLimitContext` and `RequestContext` are built
  and before the custom response is rendered or the default
  `ThrottleRequestsException` is thrown.
- It is dispatched for both the custom response path and the default exception
  path.
- It is not dispatched for allowed requests.
- When multiple limit entries are exceeded, one event is dispatched with the
  context of the blocking entry selected in section 6: the entry with the
  greatest `availableIn` (the one that becomes available last). Ties use the
  first entry in the effective order defined in section 5.5.
- The event is dispatched through Laravel's event dispatcher, so it works with
  `Event::fake()` and listener discovery.
- Queued listeners may safely serialize the event.

Example listener:

```php
namespace App\Listeners;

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

When using `key = user`, the middleware is registered after
`Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests` in Laravel's
middleware priority list (section 9.3). By default, authentication therefore
runs first even when a route lists `route-throttler` before `auth`, and
`$request->user()` is populated. The IP fallback still applies to guests and to
applications that override the default priority placement.

### 5.3 Built-in `key = sanctum`

Use the Sanctum access token when one authenticated the request, with a
fallback chain:

1. **Persisted access token** — when the authenticated user's
   `currentAccessToken()` returns an object with a non-empty primary key:
   identifier `token:{id}`.
2. **Authenticated user without a persisted token** — for example Sanctum's
   `TransientToken` used by SPA cookie authentication, or any user model that
   does not expose `currentAccessToken()`: identifier
   `user:{auth identifier}`.
3. **Guest** — identifier `ip:{ip}`.

Only the token's primary key is used. The plaintext bearer token, its hash, and
its abilities are never read by the package, stored, or included in the bucket.

The resolved key strategy is `sanctum` for all three cases. The identifier
prefix (`token:`, `user:`, `ip:`) keeps the fallback modes from producing
colliding identifiers.

Implementation rules:

- `sanctum` is recognized as a built-in key value before class/binding
  resolution.
- The strategy must not type-hint or extend Sanctum classes. Detect the package
  with `class_exists(\Laravel\Sanctum\Sanctum::class)` only when the strategy is
  actually configured.
- Resolve the user through `$request->user()`. Call `currentAccessToken()` only
  when the user object exposes that method.
- Read the token key through `getKey()` when the method exists; treat a null or
  empty key as "no persisted token".
- Cast the token key and the user identifier to strings.
- Keep the availability check behind a small internal method or collaborator so
  tests can exercise both the installed and absent paths without uninstalling
  Sanctum.

Authentication middleware must run before this strategy. The package's default
priority placement after `AuthenticatesRequests` (section 9.3) covers
`auth:sanctum` and any other guard implementing the contract.

If static configuration uses `key = sanctum` and `laravel/sanctum` is not
installed, boot validation fails with `InvalidArgumentException`. A
`key = sanctum` returned by a `RoutesResolver` is rejected at request time.
Applications that never configure `sanctum` do not need the package.

### 5.4 Custom key resolver

When `key` is a class or container binding that resolves to a `KeyResolver`, the
middleware resolves the identity through that class.

Rules:

- The resolver result must be a non-empty string.
- The custom resolver replaces the built-in `ip` / `user` / `sanctum`
  behavior.
- The resolver may return any identity (user ID, tenant ID, API-token hash,
  etc.). Do not return a full cache key; the package hashes and scopes it.

### 5.5 Route identity and bucket scope

Limits are scoped to the matched route and the named throttler, not globally to
the application.

#### Route identity

The route identity used in the cache key is:

1. the route name, when the matched route has one;
2. otherwise, `HTTP method + "|" + route URI`.

If no route is available, use `HTTP method + "|" + request path`.

Examples:

- named route: `admin.users.index`;
- unnamed route: `GET|users/{user}`.

#### Effective order and bucket index

The effective order of limit entries for a throttler is:

1. base entries in their declared order;
2. each matched override list replacing its base entry in place;
3. override entries in their list order.

The bucket index is stable across unrelated configuration changes:

- a base entry uses its 1-based position in the throttler list (`1`, `2`, …);
- an override entry uses its parent base position plus a zero-based sub-index
  (`1.0`, `1.1`, …).

Changing one base entry's override list therefore does not renumber another
base entry's buckets. Implementation code and tests must treat the index as an
opaque stable token, not as an integer.

#### Bucket key

The bucket is derived from:

- named throttler;
- stable bucket index of the effective limit entry;
- route domain (empty string when the route has no domain);
- route identity;
- resolved key strategy (`ip`, `user`, `sanctum`, or
  `custom:{configured-key-value}`);
- resolved identifier.

Conceptual cache key:

```text
route-throttler:{sha1(throttler|bucket-index|domain|route-identity|key-strategy|identifier)}
```

The named throttler is always part of the cache key, so two throttlers applied
to the same route never share a bucket. The bucket index separates multiple
entries within one throttler, including overrides. The route domain keeps
identical paths on different domains isolated.

Consequences:

- `GET /users/1` and `GET /users/2` share a bucket for the same client.
- `GET /users/1` and `POST /users/1` are separate buckets.
- The same path on different domains uses separate buckets.
- Two named throttlers never share a bucket, even on the same route.
- Changing the configured key resolver starts a separate bucket, because the
  configured key value is part of the key strategy.
- A Sanctum token and the same user's session authentication use different
  identifier prefixes, so their buckets never collide.
- Adding or removing an entry in one override list does not change the bucket
  index of unrelated base entries or of other override lists.

Buckets must not leak raw IP addresses or user identifiers into cache keys;
hash the composed signature.

## 6. Request lifecycle

For each request passing through the middleware:

1. Read the throttler name from the middleware parameter.
   - Missing, unknown, or extra parameters are invalid.
2. Load the named throttler definition and merge every base entry with
   `defaults`.
3. For each base entry, validate its `routes` form through the validation gate
   described in section 8, then resolve its effective limit set:
   - if `routes` is an array, find the most specific matching route key;
   - if `routes` is a `RoutesResolver`, resolve the override entries;
   - if a non-empty override list is returned, use it instead of the base entry;
   - otherwise use the base entry.
4. Merge each override entry with its parent base entry, excluding `routes`.
5. Pass every effective `key`, `max_attempts`, `window_seconds`, and `response`
   value through the same validation gate.
6. Remove entries whose effective `max_attempts` is unlimited from the active
   limit set. If no active entries remain, pass the request downstream without
   rate-limit processing or headers.
7. Build one bucket per active limit entry:
   - include the throttler name;
   - include the stable bucket index defined in section 5.5;
   - include the route domain;
   - include the route identity;
   - include the key strategy and resolved identifier.
8. Ask `RateLimiter::tooManyAttempts($key, $maxAttempts)` for every active entry
   before incrementing any counter.
9. If any active limit is exceeded:
   - do **not** increment any counter;
   - calculate `availableIn` for every exceeded entry;
   - select the blocking entry with the greatest `availableIn` (the one that
     becomes available last); ties use the first entry in effective order;
   - calculate `$retryAfter = max(1, $availableIn)` for the selected entry;
   - build a `RateLimitContext` and a `RequestContext` for the selected entry;
   - dispatch `P4scu41\RouteThrottler\Events\RequestThrottled` exactly once;
   - if the selected entry has a custom `RateLimitResponse`, render it and
     merge the headers from section 7.2 into that response, then return it;
   - otherwise, merge the headers from section 7.2 into the
     `ThrottleRequestsException` and throw it.
10. Otherwise call `RateLimiter::hit($key, $windowSeconds)` for every active
    entry.
11. Pass the request to the next middleware/controller.
12. Add success rate-limit headers for the active entries to the response.

Each configured resolver value is resolved from the container at most once per
request, and its result is memoized for that request, including
`RoutesResolver` output shared across base entries. A resolver must be
deterministic for the duration of that request. The middleware therefore calls
each configured resolver at most once.

The counters are incremented **before** the downstream request runs, matching
Laravel's throttle middleware semantics. A failed downstream request still
consumes an attempt from every active entry. Requests rejected with `429` do not
consume an attempt and therefore do not extend the lockout window.

Exactly `max_attempts` requests are allowed per window for each active limit
entry. For example, with `max_attempts = 5`, requests 1–5 pass and request 6 is
rejected until the window expires.

An unlimited entry is not an "active" entry: it creates no bucket, consumes no
counter, adds no headers, and can never dispatch a rejection event. If a
throttler contains both finite and unlimited entries, only the finite entries
are enforced.

The `RequestThrottled` event is dispatched for both response strategies and is
never dispatched for allowed requests. It is also not dispatched when the
throttler configuration itself is invalid, because no request is rejected by a
rate limit in that case. The event holds only the serializable
`RequestContext` and `RateLimitContext`; it never holds the live HTTP request
object.

## 7. HTTP contract

### 7.1 Allowed requests

The response is returned unchanged, with these headers added. If the response
already has an `X-RateLimit-Remaining` header whose value is lower than the
package would set, an upstream limit is stricter: the existing
`X-RateLimit-Limit`, `X-RateLimit-Remaining`, and `X-RateLimit-Reset` headers
are preserved and the package does not add its own. Otherwise, the package sets
its headers, replacing same-name headers already present.

```http
X-RateLimit-Limit: 5
X-RateLimit-Remaining: 4
```

`X-RateLimit-Remaining` is calculated after the current request has consumed
an attempt and must never be negative.

When a throttler has multiple active limit entries, the headers represent the
most restrictive entry, i.e. the entry with the lowest remaining value. Ties
use the first entry in effective order, as defined in section 5.5. Unlimited
entries never contribute rate-limit headers. If every entry is unlimited, no
rate-limit headers are added.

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

- The header values come from the blocking entry that will become available
  last (the entry with the greatest `availableIn`). Ties use the first entry in
  effective order, as defined in section 5.5.
- `Retry-After` is the whole number of seconds until that bucket resets, with a
  minimum of `1`.
- `X-RateLimit-Reset` is the Unix timestamp at which that bucket becomes
  available again.

When multiple limits are exceeded, `Retry-After` must reflect the longest
remaining lockout across all exceeded entries. Using the first blocking entry
could advertise a shorter delay, causing the client to retry while another
bucket is still blocked and immediately receive another `429`.

When the selected blocking entry has a custom `RateLimitResponse`, its response
replaces the exception. The middleware merges the same standard headers into
that response when they are not already present. Header values explicitly set
by the custom response take precedence.

In both cases, the middleware dispatches `RequestThrottled` before returning
the response or throwing the exception.

The default package behavior must not introduce a custom error envelope for
`429` responses.

## 8. Validation gate

Every effective `key`, `max_attempts`, `window_seconds`, `response`, and
`routes` value passes through one validation gate, regardless of whether it came
from `defaults`, a throttler entry, a static route override entry, or a
`RoutesResolver` result. Section 8.1 defines the accepted forms; section 8.2
applies the gate to static configuration at boot, and section 8.3 applies it to
resolver output at request time.

### 8.1 Accepted values

| Option           | Built-in form                                                                 | Custom form                                      |
|------------------|-------------------------------------------------------------------------------|--------------------------------------------------|
| `key`            | `ip`, `user`, `sanctum`                                                       | class/binding implementing `KeyResolver`         |
| `max_attempts`   | integer `>= 1`, integer-valued numeric string, `MaxAttempts::Unlimited`, or the string `unlimited` | class/binding implementing `MaxAttemptsResolver` |
| `window_seconds` | integer `>= 1` or integer-valued numeric string                               | class/binding implementing `WindowSecondsResolver` |

A string is treated as a custom class/binding only when it is not one of the
built-in forms for that option. `sanctum` is recognized as a built-in key value
and is never resolved as a class. `MaxAttempts::Unlimited` is recognized
directly. The exact string `unlimited` is normalized to the enum case for
environment variable support. Unlimited is valid only for `max_attempts`.
Resolution failures, missing classes, and objects that do not implement the
required contract are invalid.

For `response`:

- `null` selects the default exception behavior;
- any other value must resolve to a `RateLimitResponse`.

For `routes`:

- `null` or absence selects no overrides;
- an array is a static route-key map;
- any other value must resolve to a `RoutesResolver`.

### 8.2 Boot-time static configuration validation

The package validates all static package configuration during
`RouteThrottlerServiceProvider::boot()`, before any request is dispatched.

- Validation covers `defaults`, every named throttler, every base entry, and
  every static route override, including definitions that no current route
  references.
- Dynamic `RoutesResolver` results cannot be validated at boot. They are
  validated at request time through the same gate described in section 8.3.
- Invalid configuration throws `InvalidArgumentException` during boot, causing
  the application to fail fast. This also makes `php artisan config:cache` fail
  when the configuration is invalid.
- Boot validation must not depend on the current request. It must not call
  `resolve()` on a resolver or `toResponse()` on a response class.
- Class-string values are contract-checked without invoking them. Container
  binding keys are resolved at boot to verify the bound object implements the
  required contract; the resolved object's request-time methods are not called.
- Missing config values fall back to the package defaults (`ip`, `60`, `60`)
  and the default exception response before validation.
- Sanctum is optional. Boot validation checks for
  `Laravel\Sanctum\Sanctum` only when at least one static definition resolves
  `key = sanctum`. References from named throttlers that no route currently
  uses still count, because all static definitions are validated. A
  `RoutesResolver` can return `key = sanctum` at runtime; that case is checked
  by request-time validation.

Invalid configuration includes:

- a throttler definition that is neither an entry nor a list of entries;
- an unknown key inside `defaults`, a throttler entry, or an override entry;
- `routes` in `defaults` or in a route override entry;
- a `routes` value that is neither an array nor a class/binding implementing
  `RoutesResolver`;
- a static route override value that is not a non-empty list of arrays;
- an unknown built-in `key` value that cannot be resolved as a `KeyResolver`;
- `key = sanctum` in static configuration when `Laravel\Sanctum\Sanctum` is not
  installed;
- non-numeric, non-class values for `max_attempts` or `window_seconds`;
- numeric values below `1`;
- `MaxAttempts::Unlimited` or the string `unlimited` on any option other than
  `max_attempts`;
- a class/binding that cannot be resolved;
- a resolved object that does not implement the required contract.

For invalid configuration or class contracts, throw `InvalidArgumentException`
with a message naming the offending config path or throttler. Do not silently
substitute defaults for invalid explicit values.

Response classes are contract-checked at boot but never invoked during boot.
`toResponse()` is called only when a request is blocked. Boot validation may
resolve a container binding to verify its contract; class-string response
configs are checked without instantiation.

### 8.3 Request-time validation

The following checks happen while handling a request:

- the throttler name must be present and defined;
- extra middleware parameters are rejected;
- route overrides and custom `RoutesResolver` results are matched and merged;
- a `sanctum` key resolves a non-empty identifier through its fallback chain;
- every `RoutesResolver` override entry passes through the same validation gate
  as a static route override, including unknown keys, the prohibition on
  `routes`, invalid `key`, `max_attempts`, `window_seconds`, and `response`
  values, and Sanctum availability for `key = sanctum`;
- resolver return values are validated:
  - `KeyResolver::resolve()` must return a non-empty string;
  - `MaxAttemptsResolver::resolve()` must return an integer `>= 1` or
    `MaxAttempts::Unlimited`;
  - `WindowSecondsResolver::resolve()` must return an integer `>= 1`;
  - `RoutesResolver::resolve()` must return a list of override arrays; an empty
    list means no override applies.

Invalid resolver results throw `UnexpectedValueException` naming the resolver.
An override entry returned by `RoutesResolver` that fails the validation gate is
an invalid resolver result and also throws `UnexpectedValueException` naming the
resolver. Native return types enforce scalar result types.

## 9. Laravel integration

### 9.1 Service provider

`RouteThrottlerServiceProvider` must:

- merge `config/route-throttler.php` under `route-throttler`;
- validate all static package configuration during `boot()` for every
  environment, including console commands;
- publish the config under the existing `route-throttler` and
  `route-throttler-config` tags;
- register the `route-throttler` middleware alias through the router;
- register the middleware in Laravel's middleware priority list immediately
  after `Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests`, as
  described in section 9.3;
- resolve `Illuminate\Cache\RateLimiter` from the container when handling
  requests;
- dispatch `RequestThrottled` through Laravel's event dispatcher when a request
  is rejected.

Boot validation must run before any console-only publishing guard so it
executes in both web and console contexts.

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

### 9.3 Middleware ordering and priority

Laravel resolves middleware order from the route's middleware list unless the
middleware appears in the application's priority list. Registering only the
middleware alias is therefore not enough to ensure by default that `auth` runs
before the throttler when a route declares them in the opposite order. The
service provider must also register the middleware in Laravel's middleware
priority list.

Registration rules:

- During `boot()`, insert `ThrottleRouteRequests` immediately after
  `Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests`.
- Prefer
  `Illuminate\Foundation\Http\Kernel::addToMiddlewarePriorityAfter()`, which
  keeps the kernel and router priority lists synchronized.
- If the Foundation HTTP kernel or that method is unavailable, fall back to
  inserting into the router's public `$middlewarePriority` array using the same
  anchor.
- Registration is idempotent. If the middleware is already present in the
  priority list, the provider must not move or duplicate it.
- If the anchor is absent from a custom application priority list, append the
  middleware to the end of the list so the resulting order is deterministic.
- Application-defined placement wins. If the application places the middleware
  in `bootstrap/app.php` with `appendToPriorityList()` or
  `prependToPriorityList()`, the provider must leave that placement unchanged.

The default priority order becomes:

```text
Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests
P4scu41\RouteThrottler\Http\Middleware\ThrottleRouteRequests
Illuminate\Routing\Middleware\ThrottleRequests
Illuminate\Routing\Middleware\ThrottleRequestsWithRedis
Illuminate\Contracts\Session\Middleware\AuthenticatesSessions
Illuminate\Routing\Middleware\SubstituteBindings
Illuminate\Auth\Middleware\Authorize
```

Consequences:

- With the default priority, `key = user` and `key = sanctum` see the
  authenticated user even when the route lists `route-throttler` before `auth`.
- With the default priority, blocked requests are rejected before model binding
  and authorization, so a throttled request does not perform binding or policy
  work.
- Route identity and static route overrides require only the resolved route,
  which is available to every route middleware. Custom resolvers configured
  with the default priority must not depend on `SubstituteBindings` or
  `Authorize` having run.
- A custom resolver that needs bound route models can opt out of the default
  position by placing the middleware after `SubstituteBindings` in
  `bootstrap/app.php`:

```php
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Routing\Middleware\SubstituteBindings;
use P4scu41\RouteThrottler\Http\Middleware\ThrottleRouteRequests;

// bootstrap/app.php
->withMiddleware(function (Middleware $middleware): void {
    $middleware->appendToPriorityList(
        SubstituteBindings::class,
        ThrottleRouteRequests::class,
    );
})
```

- A custom resolver that needs a policy or gate decision made by `Authorize`
  must be placed after `Authorize` (or the application's equivalent
  authorization middleware):

```php
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Foundation\Configuration\Middleware;
use P4scu41\RouteThrottler\Http\Middleware\ThrottleRouteRequests;

// bootstrap/app.php
->withMiddleware(function (Middleware $middleware): void {
    $middleware->appendToPriorityList(
        Authorize::class,
        ThrottleRouteRequests::class,
    );
})
```

- Moving the middleware later makes blocked requests perform that binding or
  authorization work before rejection. Applications should choose the earliest
  placement that satisfies their resolver's dependencies.

- Priority ordering applies only to non-global middleware. The middleware is
  still opt-in and must be attached to a route or route group.
- The middleware may be applied to individual routes or route groups.
- Route override matching relies on the route being resolved, so the middleware
  must run after route resolution (normal Laravel route middleware behavior).
- The middleware has no effect on console commands or queued jobs.

### 9.4 Composer requirements

The implementation uses classes from:

- `illuminate/cache` — `RateLimiter`;
- `illuminate/contracts` — `AuthenticatesRequests` priority anchor;
- `illuminate/http` — `Request` and `ThrottleRequestsException`;
- `illuminate/routing` — middleware alias registration, router priority list,
  and the priority-list fallback;
- `illuminate/support` — service provider integration;
- `symfony/http-foundation` — `Response` return type for custom responses.

The Foundation HTTP kernel is used for priority registration when it is
available, as it is in every Laravel application. It must not become a hard
package dependency: the router fallback in section 9.3 keeps the package
functional when the concrete kernel class is absent.

`laravel/sanctum` is an optional integration and must never appear in the
package's `require` section. It may be installed as a `require-dev` dependency
so the package test suite can exercise real Sanctum tokens, and may be listed
under `suggest` with a message such as `Required for the "sanctum" key
strategy`. Runtime code must detect it with
`class_exists(\Laravel\Sanctum\Sanctum::class)` and must not type-hint or extend
Sanctum classes.

Each dependency must support the same Laravel versions as the package
(`^12.0 || ^13.0`, following the existing `composer.json` constraints).

## 10. Proposed file layout

```text
config/
  route-throttler.php
src/
  Contracts/
    KeyResolver.php
    MaxAttemptsResolver.php
    WindowSecondsResolver.php
    RoutesResolver.php
    RateLimitResponse.php
  Events/
    RequestThrottled.php
  Http/
    Middleware/
      ThrottleRouteRequests.php
  Support/
    MaxAttempts.php              # MaxAttempts::Unlimited enum case
    RateLimitContext.php
    RequestContext.php           # queue-safe request snapshot
    RateLimitKey.php             # "ip" | "user" | "sanctum" enum/helper
    SanctumKey.php               # optional Sanctum token identity + fallbacks
    ThrottleValueGate.php        # built-in vs class/binding validation
    RouteOverrideMatcher.php     # route name / METHOD_uri / uri matching
    ThrottlerDefinition.php      # resolved effective limit entry
    MiddlewarePriority.php       # after-auth kernel/router priority registration
  RouteThrottlerServiceProvider.php
tests/
  Feature/
    ThrottleRouteRequestsTest.php
    NamedThrottlersTest.php
    RouteOverridesTest.php
    CustomResolversTest.php
    CustomResponseTest.php
    ThrottledEventTest.php
    ConfigurationValidationTest.php
    MiddlewarePriorityTest.php
    SanctumKeyTest.php
  Unit/
    RateLimitConfigurationTest.php
    ThrottleValueGateTest.php
    RouteOverrideMatcherTest.php
```

The existing `RouteThrottler` class and facade may remain, but they are not part
of the v1 public API. The middleware, configuration file, contracts, and
`RequestThrottled` event are the supported surface.

## 11. Testing requirements

Feature tests must cover at least:

1. The middleware alias works with `->middleware('route-throttler:registration')`.
2. A missing throttler name throws `InvalidArgumentException`.
3. An unknown throttler name throws `InvalidArgumentException`.
4. Extra middleware parameters throw `InvalidArgumentException`.
5. Request passes while under the configured limit.
6. The request at `max_attempts + 1` returns `429`.
7. A blocked request includes `X-RateLimit-Limit`, `X-RateLimit-Remaining: 0`,
   `Retry-After`, and `X-RateLimit-Reset`.
8. A successful request includes `X-RateLimit-Limit` and the correct
   `X-RateLimit-Remaining`.
9. Different IP addresses have independent buckets.
10. `key = user` isolates authenticated users from each other.
11. `key = user` falls back to the IP for guests.
12. `key = ip` treats authenticated and guest requests from the same IP as the
    same identity.
13. The window resets after `window_seconds` elapse.
14. Different named throttlers on the same route have independent buckets.
15. Multiple entries in one throttler all apply and all must pass.
16. Multiple entries in one throttler use independent buckets.
17. A throttler with a single entry inherits missing values from `defaults`.
18. A list of throttler entries each inherits missing values from `defaults`.
19. A route override keyed by route name is used.
20. A route override keyed by `METHOD_uri` is used.
21. A route override keyed by URI only is used.
22. Route-name matching takes precedence over `METHOD_uri` and URI matching.
23. `METHOD_uri` matching takes precedence over URI-only matching.
24. A matching route override replaces, rather than adds to, the base entry.
25. A route override inherits unspecified values from its parent entry.
26. A `RoutesResolver` returns override entries for the request.
27. A `RoutesResolver` returning an empty list falls back to the base entry.
28. Setting `key` to a `KeyResolver` class uses the custom identity.
29. Setting `max_attempts` to a `MaxAttemptsResolver` class controls how many
    requests are allowed.
30. Setting `window_seconds` to a `WindowSecondsResolver` class controls when
    the bucket resets.
31. Custom resolvers may receive constructor dependencies from the container.
32. Built-in values continue to work when no custom class is configured.
33. Integer-valued numeric strings are accepted for max attempts and window
    seconds.
34. A custom `RateLimitResponse` renders the blocked response.
35. Standard rate-limit headers are merged into the custom response.
36. Headers explicitly set by the custom response are not overwritten.
37. A custom response may return a status other than `429`.
38. A route override can select a custom response class.
39. Invalid custom resolver, routes resolver, or response classes throw
    `InvalidArgumentException`.
40. A resolver returning an empty key, or a max/window value below `1`, throws
    `UnexpectedValueException`.
41. The bucket key includes the named throttler and the stable bucket index.
42. An unnamed route uses method and route URI as its route identity.
43. A named route uses its route name as its route identity.
44. The same route URI on different domains uses independent buckets.
45. `RequestThrottled` is dispatched exactly once when a request is rejected.
46. `RequestThrottled` is not dispatched for allowed requests.
47. The event exposes a populated `RequestContext` and the blocking
    `RateLimitContext`.
48. The event is dispatched when a custom `RateLimitResponse` handles the
    rejection.
49. Multiple exceeded limit entries dispatch one event with the context of the
    blocking entry that becomes available last.
50. `RequestThrottled` can be serialized and unserialized without containing the
    live HTTP request object.
51. `max_attempts = MaxAttempts::Unlimited` never rejects, adds no rate-limit
    headers, and dispatches no event.
52. A route override can set `max_attempts = MaxAttempts::Unlimited`.
53. A `MaxAttemptsResolver` returning `MaxAttempts::Unlimited` behaves like the
    enum in configuration.
54. A throttler containing both finite and unlimited entries still enforces the
    finite entries.
55. The exact string `unlimited` is normalized to `MaxAttempts::Unlimited` for
    environment-variable config.
56. When multiple limits are exceeded, `Retry-After` is the greatest remaining
    lockout across all exceeded entries.
57. Equal remaining lockouts use the first entry in effective order.
58. Invalid configuration throws during application boot without any request
    being made.
59. An invalid unused throttler or route override also fails boot validation.
60. Invalid resolver, routes resolver, or response class contracts fail boot
    validation.
61. Container-bound resolver classes are contract-checked during boot.
62. Boot validation does not call resolver `resolve()` or response
    `toResponse()` methods.
63. A valid configuration boots normally, including under `config:cache`.
64. The service provider inserts `ThrottleRouteRequests` immediately after
    `AuthenticatesRequests` in the HTTP kernel priority list.
65. A route declaring `route-throttler` before `auth` still uses the
    authenticated user for `key = user`.
66. Priority registration does not duplicate or move a middleware entry that
    the application already placed.
67. An application-defined placement after `SubstituteBindings` is preserved.
68. The router priority list contains the middleware when the Foundation HTTP
    kernel is unavailable, using the fallback.
69. Priority ordering does not make the middleware global: routes without the
    alias remain unthrottled.
70. `key = sanctum` isolates two tokens belonging to the same user.
71. `key = sanctum` shares a bucket for repeated requests using the same token.
72. `key = sanctum` isolates tokens belonging to different users.
73. `key = sanctum` uses the user identifier for Sanctum's `TransientToken`
    (SPA cookie authentication).
74. `key = sanctum` uses the user identifier when the authenticated user has no
    `currentAccessToken()` API.
75. `key = sanctum` falls back to the IP for guests.
76. An application with the Sanctum availability check reporting absent boots
    normally when no definition uses `key = sanctum`.
77. Boot validation throws `InvalidArgumentException` when the availability
    check reports Sanctum absent and a throttler or route override uses
    `key = sanctum`.
78. `laravel/sanctum` is absent from the package's Composer `require` section.
79. A route declaring `route-throttler` before `auth:sanctum` still resolves the
    Sanctum token identity.
80. Multiple override entries use stable base-plus-sub-index buckets; changing
    one override list does not renumber another base entry's bucket.
81. The selected blocking entry supplies the custom response when multiple
    entries are exceeded, even if another exceeded entry has a different
    response.
82. An explicit `response => null` on a route override clears an inherited
    custom response and uses the default exception.
83. `RoutesResolver` output with an unknown key, a `routes` key, an invalid
    value, or an invalid response class throws `UnexpectedValueException` at
    request time rather than boot.
84. `RoutesResolver` output using `key = sanctum` fails at request time when
    Sanctum is unavailable.
85. An application-defined placement after `Authorize` is preserved and supports
    authorization-dependent resolvers.
86. Ties across base and override entries follow the in-place effective order.
87. An existing lower upstream `X-RateLimit-Remaining` preserves the upstream
    rate-limit headers.

Tests should use Pest and Orchestra Testbench, consistent with the repository.
Use a controllable clock (for example `$this->travel()`) for window-expiry tests.
Reset the rate limiter or use a fresh cache between tests to prevent leakage.

## 12. Acceptance criteria

The package is complete when:

- a Laravel application can throttle a route with
  `->middleware('route-throttler:registration')`;
- the middleware is registered in Laravel's middleware priority list
  immediately after `AuthenticatesRequests` by default, so `key = user` and
  `key = sanctum` see the authenticated request even when a route lists the
  throttler before `auth`;
- application-defined priority placement is preserved and registration is
  idempotent;
- throttler names are required and resolved from the `throttlers` config;
- each named throttler can be one entry or a list of entries that must all pass;
- `defaults` are inherited by throttler entries and route overrides;
- route overrides are selected by route name, `METHOD_uri`, or URI, with the
  documented precedence;
- `routes` supports both a static map and a `RoutesResolver` implementation;
- route overrides use stable bucket indices, so changing one override list does
  not renumber unrelated base-entry buckets;
- `key`, `max_attempts`, and `window_seconds` accept either their built-in form
  or a contract implementation, with no separate resolver config keys;
- `max_attempts` accepts `MaxAttempts::Unlimited` (or the normalized
  `unlimited` environment string) or a `MaxAttempts::Unlimited` result from a
  custom resolver, and unlimited entries are excluded from all rate-limit
  processing;
- the named throttler, stable bucket index, and route domain are part of the
  cache key;
- route identity uses the route name when available, otherwise HTTP method and
  route URI;
- IP and authenticated-user keys behave as specified, including the guest
  fallback;
- `key = sanctum` isolates persisted Sanctum access tokens and falls back to
  the authenticated user or the guest IP as specified;
- `laravel/sanctum` is optional and is required only when a definition uses
  `key = sanctum`; applications without it boot normally otherwise;
- custom key, max-attempts, window, routes, and response classes are resolved
  from the container;
- custom responses receive a populated `RateLimitContext` and control the final
  response body and status, while standard headers follow the documented merge
  rules;
- the selected blocking entry supplies the custom response, and an explicit
  `response => null` selects the default exception;
- allowed and blocked responses contain the expected headers and status;
- when multiple limits are exceeded, `Retry-After` reflects the longest
  remaining lockout across all exceeded entries;
- every rejected request dispatches `RequestThrottled` exactly once, regardless
  of whether the default exception or a custom response handles it;
- the event payload is an independent, serializable snapshot and never retains
  the live HTTP request, making it safe for queued listeners;
- all static package configuration, including unused throttlers and static route
  overrides, is validated during application boot before any request is
  dispatched, and dynamic `RoutesResolver` output is validated at request time
  before any bucket is used;
- invalid configuration and invalid resolver results fail loudly with the
  specified exceptions;
- the full test suite, static analysis, type coverage, and lint checks pass;
- README and the bundled Boost skill document the final public API and usage.

## 13. Future considerations

Potential follow-up features that must not change the v1 behavior:

- wildcard or pattern-based route override keys;
- closure-based resolver configuration;
- multiple named throttlers passed in one middleware invocation;
- weighted limits.
