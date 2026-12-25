# Route Throttler

Laravel package for named route throttling with shared defaults, contract-based extension points, route overrides, and strict configuration validation.

The package provides named route throttling with shared defaults, contract-based extension points, route overrides, strict configuration validation, custom blocked responses, queue-safe throttling events, and idempotent duplicate throttler processing. Available behavior includes `key = user`, optional `key = sanctum`, unlimited `max_attempts` entries, custom `KeyResolver`, `MaxAttemptsResolver`, `WindowSecondsResolver`, and `RoutesResolver` execution with per-request memoization and return-value validation, documented window TTL behavior, static route overrides with documented matching precedence and inheritance, stable bucket indices, route-specific override buckets, first-exceeded blocking selection with longest-lockout `Retry-After`, allowed/blocked rate-limit headers with stricter upstream preservation, custom `RateLimitResponse` rendering with `RateLimitContext`, `RequestThrottled` event dispatch with queue-safe contexts, and idempotent duplicate throttler application.

## Installation

### Requirements

- PHP 8.3 or newer.
- Laravel 12 or 13.
- Explicit runtime dependencies declared by the package: `illuminate/cache`, `illuminate/contracts`, `illuminate/http`, `illuminate/routing`, and `illuminate/support` (`^12.0 || ^13.0`), plus `symfony/http-foundation` (`^7.2 || ^8.0`). The package declares these explicitly instead of relying on transitive dependencies from the host application.
- Optional integration: `laravel/sanctum` for the `sanctum` key strategy. It is listed under Composer `suggest`, is required in the package's `require-dev` section only for package tests, and never appears in the package `require` section.

Install the package with Composer:

```bash
composer require p4scu41/route-throttler
```

Laravel discovers `P4scu41\RouteThrottler\RouteThrottlerServiceProvider` automatically.

`laravel/sanctum` is optional. Install and opt in only when you configure the `sanctum` key strategy:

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

The package never requires Sanctum. A static configuration that uses `key = sanctum` fails boot validation when `Laravel\Sanctum\Sanctum` is not installed; applications that do not use the strategy boot normally without it.

## Configuration

Publish the configuration file with either publish tag:

```bash
php artisan vendor:publish --tag=route-throttler-config
```

```bash
php artisan vendor:publish --tag=route-throttler
```

The package merges `config/route-throttler.php` under the `route-throttler` key. Application `defaults` are merged key by key with the package defaults, so a partial published file inherits every missing default. If the application defines `throttlers`, its array replaces the package example throttlers entirely. If the application omits `throttlers`, the package examples (`login`, `registration`, `health`, `api`, and `admin`) remain available.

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

### Accepted configuration values

A definition entry accepts `key`, `max_attempts`, `window_seconds`, `response`, and, on base entries only, `routes`.

| Option | Accepted values |
|--------|-----------------|
| `key` | `ip`, `user`, `sanctum`, or a class-string/container binding implementing `P4scu41\RouteThrottler\Contracts\KeyResolver` |
| `max_attempts` | integer `>= 1`, `MaxAttempts::Unlimited`, the exact string `unlimited`, a positive integer string, or a class-string/container binding implementing `P4scu41\RouteThrottler\Contracts\MaxAttemptsResolver` |
| `window_seconds` | integer `>= 1`, a positive integer string, or a class-string/container binding implementing `P4scu41\RouteThrottler\Contracts\WindowSecondsResolver` |
| `response` | `null` or a class-string/container binding implementing `P4scu41\RouteThrottler\Contracts\RateLimitResponse` |
| `routes` | `null` on a base entry, a static route override map, or a class-string/container binding implementing `P4scu41\RouteThrottler\Contracts\RoutesResolver` |

A positive integer string must match `^[1-9][0-9]*$`. Decimal, signed, whitespace-padded, leading-zero, and exponent forms are rejected. The exact string `unlimited` is normalized to `MaxAttempts::Unlimited` for environment variables, and unlimited is valid only for `max_attempts`.

`defaults` accepts `key`, `max_attempts`, `window_seconds`, and `response`; `routes` is invalid in `defaults` even when its value is `null`. Route override entries do not accept their own `routes` key, even when its value is `null`. An empty array for a named throttler is a single entry that inherits `defaults`.

A named throttler is either one definition entry or a list of entries that a request must all pass. Each base entry inherits missing values from `defaults` and resolves to a stable 1-based position in declared order.

### Route override keys

Static `routes` maps accept these key forms:

- route name, such as `admin.users.index`;
- HTTP method, underscore, and route URI, such as `POST_users`, `POST_users/{user}`, or `GET_/` for the method-qualified root route;
- route URI only, such as `users`, `users/{user}`, or `/` for the root route;
- any of the above prefixed by a normalized request host and a colon, such as `example.com:admin.users.index` or `[::1]:users`.

Route names may contain only ASCII letters, digits, underscores, hyphens, and dots. URIs use route path segments and Laravel parameter placeholders such as `{user}` and `{user?}`, including the root route URI `/`, root method-qualified routes such as `GET_/`, `MKCOL_/`, and `M-SEARCH_/`, and embedded placeholders such as `.well-known/openid-configuration`, `users/{user}.json`, `files/{name}.{ext}`, `post-{id}`, and `@{username}`. Single-segment URIs without `/` or `{` use the stricter literal form: ASCII letters, digits, `.`, `_`, `~`, and `-`, with dots only between non-empty runs and no `@`; `@me`, `.well-known`, `foo..bar`, and `foo.` are rejected. URIs containing `/` or `{` allow segments with ASCII letters, digits, `.`, `_`, `~`, `@`, and `-`. Methods use uppercase HTTP method tokens; root method prefixes use uppercase ASCII letters, digits, and hyphens. Domain-qualified keys require a syntactically valid host, with IPv6 hosts in bracketed form and the first colon separating the host from the route component. Domain-qualified hosts are normalized to lowercase during validation, including bracketed IPv6 hosts; keys that collide after normalization are rejected with `InvalidArgumentException`. Whitespace and empty components are invalid.

Validation is syntax-only: keys for unregistered routes or other hosts are accepted and ignored. Each static override value must be a non-empty list of arrays.

### Route override matching and inheritance

For each base entry, the middleware matches the current request against its static `routes` map using the normalized request host and the matched route. The URI is Laravel's matched route URI without a leading slash and includes route group prefixes, so a route registered under `Route::prefix('parent')` matches `parent/test2`, not `test2`. Domain matching is exact; wildcard hosts and pattern keys are not supported, and bracketed IPv6 hosts such as `[::1]` must match exactly.

Matching precedence is:

1. `domain:route name`;
2. `domain:METHOD_uri`;
3. `domain:uri`;
4. exact route name;
5. `METHOD_uri`;
6. `uri`.

For `HEAD` requests, the method-qualified positions try `HEAD_uri` before `GET_uri` at both the domain-qualified and domain-agnostic levels, so `GET_` overrides also cover a `GET` route's shared `HEAD` handler when no `HEAD_` override exists. Only the first matching key is used. If no key matches, the base entry applies. A domain-qualified key applies only on its host; on another host, the matching domain-agnostic key is used instead when present.

When a route override matches, its list replaces that base entry in place for the request rather than adding to it, and the request must pass every entry in the override list. Each override entry independently inherits any value it does not define from its parent base entry, including values inherited from `defaults` and `response`, excluding `routes`. An explicit `null` counts as a defined value at every inheritance level, so `response => null` in a base entry or override entry clears an inherited custom response and selects the default exception behavior. Override entries do not accept their own `routes` key, and unlimited `max_attempts` entries are skipped using the same rule as base entries.

Effective order is the base list in declared order, with each matched override list replacing its base entry in place and override entries in their list order. Bucket indices are stable opaque tokens: a base entry uses its 1-based position in the throttler list (`1`, `2`, …), and an override entry uses its parent base position plus a zero-based sub-index (`1.0`, `1.1`, …). Changing one override list does not renumber other base entries or override lists.

A matched override uses a route-specific bucket that includes the base bucket components (named throttler, stable bucket index, normalized request host, key strategy, and identifier) plus the route identity: the route name when the matched route has a stable name that is non-empty, does not contain `generated::`, and does not end with `.`; otherwise `HTTP method + "|" + route URI`; or, if no route is available, `HTTP method + "|" + request path`. Laravel's route cache assigns names such as `generated::...`, prefixed generated names, and trailing-dot group prefix names such as `admin.` to unnamed routes; those names are ignored so cached unnamed routes keep a stable URI-based identity across cache rebuilds and independent server caches. `HEAD` is canonicalized to `GET` in route identity, so `GET` and `HEAD` requests on the same unnamed route share one route-override budget. The normalized host remains a separate component, so the same route override is isolated per host. Two different routes with overrides use separate buckets even when their override values are identical, and a route override never consumes or extends the base entry's shared budget on other routes. This also applies to a response-only override. Route-override bucket keys hash an unambiguous JSON encoding as `route-throttler:{sha1(encode([throttler, bucket-index, host, route-identity, key-strategy, identifier]))}` and never contain raw IP addresses or user identifiers.

### Static route override example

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

The first key applies only on the `example.com` host and matches the named route; the second matches POST requests to the route URI; the third matches a route whose Laravel URI includes the `parent/` route group prefix and clears the inherited custom response with explicit `response => null`.

### `RoutesResolver`

A base entry's `routes` value may be a class-string or container binding implementing `P4scu41\RouteThrottler\Contracts\RoutesResolver`. The resolver returns a list of override entry arrays directly; it does not return a static route-key map. An empty list means no route override applies and the base entry is used. Each returned entry is merged with its parent base entry using the same inheritance rules as static overrides.

The configured resolver is resolved from the container at most once per request and memoized, so `resolve()` runs at most once per request and its result is shared across base entries in that throttler. The complete result is validated at request time before any bucket is checked or changed. Invalid result shapes, invalid override entries, unknown keys, nested `routes`, invalid values or response classes, and `key = sanctum` when Sanctum is unavailable throw `UnexpectedValueException` naming the resolver. Exceptions thrown by the resolver propagate unchanged.

### Boot validation and `config:cache`

The service provider validates all static configuration during `boot()` in every environment, including console commands, before any console-only publishing guard. Validation covers `defaults`, every named throttler, every base entry, and every static route override, including unused definitions. Invalid configuration throws `InvalidArgumentException` with the offending config path or throttler, so the application fails fast and `php artisan config:cache` fails for invalid configuration.

Class-string values are contract-checked with reflection and are never instantiated during boot. Abstract and other non-instantiable classes are invalid. Explicit container bindings are resolved at boot to verify the bound object implements the required contract, without calling request-time methods. Register those container bindings in a service provider's `register()` method (or otherwise before boot validation). Laravel boots package providers before application providers, so a binding created only in an application provider's `boot()` is not available when the package validates static configuration and fails boot as unresolved. Static configuration never relies on closures and works with `php artisan config:cache`.

## Middleware

The service provider registers the middleware alias `route-throttler` for `P4scu41\RouteThrottler\Http\Middleware\ThrottleRouteRequests` and registers it through the router.

```php
use Illuminate\Support\Facades\Route;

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

The throttler name is required, must exist in `throttlers`, and must match `^[A-Za-z0-9_-]+$`. Names are case-sensitive and are looked up with direct array access, never config dot notation. The throttler name is the only supported positional parameter; extra parameters throw `InvalidArgumentException`. Missing, unknown, or invalid middleware parameters fail with `InvalidArgumentException` before the route handler runs. Referencing the middleware by class is not part of the public API.

### Request throttling runtime

For each request, the middleware resolves the named throttler's effective entries after defaults inheritance and route override matching. Every active entry is checked with `RateLimiter::tooManyAttempts()` before any counter is incremented. If any active limit is exceeded, the request is rejected and no counter is incremented, so a rejected `429` response does not consume or extend the lockout. The blocking entry is the first exceeded entry in effective order; blocked headers `X-RateLimit-Limit`, `X-RateLimit-Remaining: 0`, and `X-RateLimit-Reset` describe that entry, while `Retry-After` is the maximum of `1` and the `availableIn` values across all exceeded entries. By default the middleware throws `Illuminate\Http\Exceptions\ThrottleRequestsException`, so Laravel renders its standard `429` response for HTML and JSON clients without a custom error envelope. Otherwise every active entry is incremented with `RateLimiter::hit()` before the downstream request runs; a failed downstream request still consumes its attempts.

Allowed responses are returned with `X-RateLimit-Limit` and `X-RateLimit-Remaining` based on the entry with the lowest remaining value after the current request consumed an attempt; ties use the first entry in effective order, and remaining never goes below zero. Unlimited entries never contribute headers, and an all-unlimited throttler leaves the downstream response untouched. When the downstream response already contains `X-RateLimit-Remaining` (matched case-insensitively) whose value is a non-negative integer lower than the package would set, the middleware treats it as stricter and preserves existing headers without adding any of its own; `X-RateLimit-Limit` and `X-RateLimit-Reset` are optional, which also preserves tighter inner throttler headers when throttlers are stacked. Missing, non-numeric, negative, equal, or higher upstream remaining values are not treated as stricter, so the package sets its own `X-RateLimit-Limit` and `X-RateLimit-Remaining`, replacing same-name headers already present.

Exactly `max_attempts` requests are allowed per window for each active entry. Base buckets use the named throttler, the stable 1-based base entry position, the normalized request host, the resolved key strategy, and the resolved identifier. The request host is `$request->getHost()` lowercased with any port removed and any trailing dot stripped, following Laravel's trusted-proxy configuration. Bucket keys hash an unambiguous JSON encoding as `route-throttler:{sha1(...)}` and never contain raw IP addresses or user identifiers. Base buckets do not include route identity, so every route and route group on the same host that applies the same named throttler shares one base budget per identity, including `GET` and `POST` on the same URI. Different hosts, throttler names, and base entries keep independent buckets.

The request host is client-controlled unless your application restricts it. Because the host is part of every base bucket, a client that can send arbitrary `Host` headers can obtain a fresh budget for each host, including for login throttling. Restrict accepted hosts before relying on host-scoped buckets, for example with Laravel's `$middleware->trustHosts(...)` in `bootstrap/app.php` or a web-server host allowlist.

### Custom blocked responses

A `response` class-string or container binding implementing `P4scu41\RouteThrottler\Contracts\RateLimitResponse` is resolved from the container to serve a blocked request. The selected blocking entry supplies the response; if that entry resolves to `null`, the middleware throws the default `ThrottleRequestsException` even when a broader definition configured a custom response. A matched route override may select or clear an inherited custom response, and explicit `response => null` clears it.

`toResponse(Request $request, RateLimitContext $context)` receives a `RateLimitContext` describing only the blocking entry: `throttler` is the middleware name, `maxAttempts` is that entry's effective limit, `remaining` is `0`, `retryAfter` is seconds until that entry's window resets with a minimum of `1`, and `resetAt` is the Unix timestamp when that bucket becomes available. The blocked response `Retry-After` header can be longer because it reflects the longest lockout across all exceeded entries. The returned response body and status are preserved without forcing status `429`; returning `429` is recommended, but another status such as a redirect or challenge page is allowed. The package merges `X-RateLimit-Limit`, `X-RateLimit-Remaining`, `Retry-After`, and `X-RateLimit-Reset` only when the custom response did not already set them, so explicitly set custom headers win. Exceptions thrown by `toResponse()` propagate unchanged. Boot validation verifies the response contract without calling `toResponse()`.

### Events

Every rejected request dispatches `P4scu41\RouteThrottler\Events\RequestThrottled` exactly once through Laravel's event dispatcher, after building `RequestContext` and `RateLimitContext` and before rendering a custom response or throwing the default `ThrottleRequestsException`. It is dispatched for both custom response and default exception paths, never for allowed requests, and one event is dispatched when multiple limit entries are exceeded using the blocking entry context. Listener exceptions propagate unchanged.

The event contains scalar readonly snapshots and never contains the live HTTP request, route object, uploaded files, session data, models, closures, or response, so queued listeners can serialize it safely. `RequestContext` exposes the HTTP method, request path, matched route's stable name and URI when available, normalized request host, and client IP resolved through `$request->ip()`, which follows Laravel's trusted-proxy configuration. Synthetic route-cache names assigned to unnamed routes that contain `generated::` or end with `.` are ignored and reported as `null` in `routeName`. The client IP is personal data and is not redacted or hashed by the package; applications that queue or retain events own their retention and redaction policy.

### Identity strategies and limit extensions

`key = ip` identifies requests by client IP and treats authenticated and guest requests from the same IP as the same identity. `key = user` uses the authenticated user's auth identifier cast to a string and falls back to the client IP for guests or when the identifier is `null` or an empty string. `key = sanctum` checks the authenticated user's current access token and, when it has a non-empty primary key, uses `token:{id}`; users without a persisted token (such as Sanctum's `TransientToken` or users without `currentAccessToken()`) use `user:{auth identifier}` when the identifier is non-empty, and fall back to `ip:{ip}` when it is `null` or empty; guests use `ip:{ip}`. The token's plaintext bearer token, hash, and abilities are never used or stored in the bucket. Sanctum support remains optional and is required only when configuration uses `key = sanctum`.

An entry with `max_attempts = MaxAttempts::Unlimited` or the normalized string `unlimited` is skipped entirely: it creates no bucket and consumes no counter. A throttler containing both finite and unlimited entries still enforces its finite entries.

Custom `KeyResolver`, `MaxAttemptsResolver`, `WindowSecondsResolver`, and `RoutesResolver` class-strings or container bindings are resolved through Laravel's container with constructor dependency injection. Each configured resolver is resolved and its `resolve()` method is called at most once per request, memoizing the result for repeated entries or throttlers. Resolver return values are validated at request time: a `KeyResolver` must return a non-empty string, a `MaxAttemptsResolver` must return an integer `>= 1` or `MaxAttempts::Unlimited`, a `WindowSecondsResolver` must return an integer `>= 1`, and a `RoutesResolver` must return a list of override entry arrays. Invalid return values throw `UnexpectedValueException` naming the resolver, and exceptions thrown by a resolver propagate unchanged.

`window_seconds` controls the bucket decay TTL and may be a positive integer, positive integer string, or `WindowSecondsResolver`. Laravel's `RateLimiter` stores the decay TTL when a bucket is first created, and later hits do not rewrite it. If a `WindowSecondsResolver` returns a different value while a bucket already exists, the existing bucket keeps its original TTL and the new window applies only after that bucket expires and a new one is created. Immediate dynamic-window changes are not supported; clear the bucket from the cache or use a different throttler name or key strategy when an immediate change is required.

Rejected requests dispatch `RequestThrottled` exactly once and may render a custom `RateLimitResponse`; both behaviors are described below. The middleware records processed throttler names on the request for the remainder of its lifecycle, so applying the same named throttler twice to one request processes it once, consumes at most one attempt per active entry, and dispatches at most one `RequestThrottled` event. Different named throttlers on the same request remain independent and are each processed. The limiter uses Laravel's default cache store through `RateLimiter` with no tables or migrations; configure a shared cache store such as Redis or the database cache for multi-server applications. Cache read and write failures propagate unchanged, and the standard check-then-hit sequence accepts brief concurrent overshoot.

### Middleware priority

During `boot()`, the service provider inserts `ThrottleRouteRequests` immediately after `Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests` in Laravel's middleware priority list, using `Illuminate\Foundation\Http\Kernel::addToMiddlewarePriorityAfter()` when available and falling back to the router's public `$middlewarePriority` array otherwise. Registration is idempotent, appends the middleware when the anchor is absent from a custom priority list, and preserves application-defined placement from `appendToPriorityList()` or `prependToPriorityList()`.

By default the middleware is ordered before `ThrottleRequests`, `ThrottleRequestsWithRedis`, `AuthenticatesSessions`, `SubstituteBindings`, and `Authorize`, so authentication runs first and blocked requests are rejected before model binding and authorization. Applications can move the middleware after `Authorize` when a custom resolver depends on authorization state; the service provider preserves that placement. Priority ordering applies only to non-global middleware; the middleware remains opt-in and must be attached to a route or route group. Routes without the alias remain unthrottled, and the middleware has no effect on console commands or queued jobs.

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

You can also provide the complete list with `$middleware->priority([...])` or call `$kernel->addToMiddlewarePriorityAfter(...)` from an application kernel hook.

## Public API

The package's public surface is the middleware, configuration file, contracts, support value objects, and the `RequestThrottled` event. There is no facade.

### Contracts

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

Resolver and response values are configured by class-string or container binding key and are resolved through Laravel's service container. Closures are not accepted as configuration values.

### Custom resolver and response examples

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

### Support value types

- `P4scu41\RouteThrottler\Support\MaxAttempts` is a backed string enum with `MaxAttempts::Unlimited = 'unlimited'`.
- `P4scu41\RouteThrottler\Support\RateLimitContext` is a final readonly class with public `string $throttler`, `int $maxAttempts`, `int $remaining`, `int $retryAfter`, and `int $resetAt` properties.
- `P4scu41\RouteThrottler\Support\RequestContext` is a final readonly class with public `string $method`, `string $path`, `?string $routeName`, `?string $routeUri`, `string $domain`, and `?string $ip` properties.

### Event

`P4scu41\RouteThrottler\Events\RequestThrottled` is a final readonly event with public `RequestContext $requestContext` and `RateLimitContext $context` properties.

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

Every rejected request dispatches the event exactly once through Laravel's event dispatcher before the custom response is rendered or the default exception is thrown; allowed requests never dispatch it. The event is a queue-safe scalar snapshot; it never contains the live HTTP request, route object, uploaded files, session data, models, closures, or response. The event IP follows Laravel's trusted-proxy configuration and is personal data that is not redacted or hashed by the package. Applications that queue or retain the event own their retention and redaction policy.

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
