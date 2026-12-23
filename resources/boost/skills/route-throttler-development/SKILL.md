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
- find the routes that need named throttlers and the users, tokens, or IPs that should have independent budgets
- check whether the app already uses Sanctum and needs the `sanctum` key strategy

### 2. Install and publish configuration

Install the package:

```bash
composer require p4scu41/route-throttler
```

Install `laravel/sanctum` only when a throttler uses `key = sanctum`; the package never requires it.

Publish the configuration with either tag:

```bash
php artisan vendor:publish --tag=route-throttler-config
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

A named throttler is one entry or a list of entries that must all pass. An empty array is a single entry inheriting `defaults`. A base entry may add a `routes` map of overrides; each override value is a non-empty list of entry arrays.

Use `key = sanctum` only when Sanctum is installed. Boot validation checks Sanctum availability only when a static definition resolves `key = sanctum`.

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

Throttler names are required, case-sensitive, and must match `^[A-Za-z0-9_-]+$`. Missing, unknown, or extra middleware parameters throw `InvalidArgumentException` before the route handler runs. Do not reference the middleware by class; only the alias is public API.

The base throttling runtime resolves each active base entry, checks all of them with `RateLimiter::tooManyAttempts()` before incrementing any counter, rejects exceeded requests with `ThrottleRequestsException` without consuming attempts, and otherwise increments every active entry with `RateLimiter::hit()` before running downstream middleware. The downstream response is returned unchanged, and a failed downstream request still consumes its attempts. Exactly `max_attempts` requests are allowed per window. Base buckets are shared across all routes and route groups on the same normalized request host that apply the same named throttler, include the stable 1-based base entry position, and never include route identity. The request host is lowercased with any port and trailing dot removed and follows Laravel's trusted-proxy configuration; different hosts, throttler names, and base entries use independent buckets.

The request host comes from the client's `Host` header and is part of every base bucket. Restrict accepted hosts before relying on host-scoped budgets, for example with Laravel's `$middleware->trustHosts(...)` in `bootstrap/app.php` or a web-server host allowlist; otherwise changing the header yields a fresh budget for each host.

This release unit enforces finite base entries with `key = ip` and rejects entries that configure `routes` or a custom `response` at request time until later release units support them.

The service provider registers the middleware in Laravel's priority list immediately after `Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests` during boot, is idempotent, preserves application-defined `appendToPriorityList()` or `prependToPriorityList()` placement, and falls back to the router priority list when the Foundation HTTP kernel is unavailable. The middleware is not global; attach it only to routes or groups that need throttling.

The limiter uses Laravel's configured default cache store through `RateLimiter`, requires no database tables or migrations, and propagates cache read and write failures unchanged. Use a shared cache store such as Redis or the database cache for multi-server applications.

### 5. Configure route overrides and extension points

Use static route override keys in one of these forms: route name (`admin.users.index`), method plus route URI (`POST_users`, `POST_users/{user}`, `GET_/`, `MKCOL_/`, or `M-SEARCH_/`), route URI (`users/{user}` or `/`), or a domain-qualified host prefix (`example.com:admin.users.index` or `[::1]:users`). Root and multi-segment or embedded-placeholder URIs such as `/`, `GET_/`, `MKCOL_/`, `M-SEARCH_/`, `.well-known/openid-configuration`, `users/{user}.json`, `files/{name}.{ext}`, `post-{id}`, and `@{username}` are valid. Single-segment URIs without `/` or `{` use the stricter literal form (dot-separated runs of ASCII letters, digits, `_`, `~`, and `-`; no `@`), so `@me`, `.well-known`, `foo..bar`, and `foo.` are rejected. Root method prefixes use uppercase ASCII letters, digits, and hyphens. Domain-qualified hosts are normalized to lowercase during validation, including bracketed IPv6 hosts; keys that collide after normalization are invalid. Key grammar is strict and syntax-only; do not use wildcard hosts or pattern keys.

Configure custom behavior by class-string or container binding key that implements one of the contracts:

- `P4scu41\RouteThrottler\Contracts\KeyResolver` returns a non-empty identity string.
- `P4scu41\RouteThrottler\Contracts\MaxAttemptsResolver` returns an integer or `MaxAttempts::Unlimited`.
- `P4scu41\RouteThrottler\Contracts\WindowSecondsResolver` returns an integer.
- `P4scu41\RouteThrottler\Contracts\RoutesResolver` returns override entry arrays.
- `P4scu41\RouteThrottler\Contracts\RateLimitResponse` builds the custom blocked response.

Accepted values are declared in configuration with exact rules: `max_attempts` and `window_seconds` accept integers `>= 1` or positive integer strings matching `^[1-9][0-9]*$`; decimal, signed, whitespace-padded, leading-zero, and exponent forms are invalid. The exact string `unlimited` is accepted only for `max_attempts` and normalizes to `MaxAttempts::Unlimited`.

### 6. Listen for the event when needed

Handle `P4scu41\RouteThrottler\Events\RequestThrottled` to record rejected requests. Its readonly payload contains `RequestContext` and `RateLimitContext` scalar snapshots and never contains the live HTTP request. Listeners own retention and redaction of the client IP.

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
- do not install or require Sanctum unless the application uses `key = sanctum`
- do not register resolver or response container bindings only in an application provider's `boot()`: package boot validation runs before application providers boot, so register them during `register()`
- do not document package internals here; keep the skill focused on adoption in Laravel apps
