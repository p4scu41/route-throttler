# Route Throttler — Features

This document extracts the core features described in `spec.md`, ordered for sequential implementation. Each feature lists its current implementation status (`Pending`, `InProgress`, or `Done`), requirements, testing requirements, and acceptance criteria. Features delivered by completed PRs are `Done`; features in later PRs remain `Pending` until implemented.

## Implementation order and dependency notes

Features are ordered so each feature builds only on behavior delivered by earlier features. End-to-end test cases that exercise a combination of features are listed with the feature where the full path becomes available; complete 110-case coverage is tracked in Feature 32.

## PR and release grouping

Features are grouped into sequential pull requests. Each PR is a self-contained release unit: it depends only on earlier PRs, includes the tests and documentation updates for the behavior it adds, leaves the package in a releasable state, and passes the repository quality checks. Feature numbers and relative order remain unchanged; each PR is a contiguous slice of the implementation order. PR 7 completes the full 110-case coverage and final documentation/release artifacts.

| PR / release unit | Features | Release outcome | Depends on |
|---|---|---|---|
| PR 1 — Configuration and Validation Foundation | 1–8 | Package metadata, public contracts and value types, config publishing/merge, shared validation gate, static route override key validation, middleware alias/parameter validation, definition resolution, and boot validation. | — |
| PR 2 — Base Throttling Runtime and Middleware Priority | 9–13 | Working IP-based base throttling with normalized host bucket keys, check-then-hit request lifecycle, cache store behavior, and middleware priority registration. | PR 1 |
| PR 3 — Identity Strategies and Limit Extensions | 14–18 | Built-in user and optional Sanctum key strategies, unlimited entries, custom key/max-attempts/window resolvers, and window TTL semantics. | PR 2 |
| PR 4 — Route Overrides and Routes Resolver | 19–22 | Static route override matching/precedence, replacement/inheritance/effective order, stable override buckets and cache key encoding, and dynamic `RoutesResolver`. | PR 3 |
| PR 5 — Multi-Limit Selection, Validation, and Default HTTP Contract | 23–26 | First-exceeded blocking selection, longest-lockout `Retry-After`, integrated request-time validation, allowed headers/upstream preservation, and default blocked response/headers. | PR 4 |
| PR 6 — Custom Responses, Events, and Idempotence | 27–29 | Custom `RateLimitResponse` context/header merging, queue-safe `RequestThrottled` events, and idempotent duplicate throttler processing. | PR 5 |
| PR 7 — Integration, Documentation, and Quality Gates | 30–32 | Final service-provider integration checks, complete README/Boost skill documentation, full 110-case test suite, and all quality gates. | PR 6 |

## Clarifications applied

- **Blocking entry:** always means the first exceeded entry in effective order. `RequestThrottled`, `RateLimitContext`, and the blocked response headers `X-RateLimit-Limit`, `X-RateLimit-Remaining`, and `X-RateLimit-Reset` describe that entry only; `Retry-After` is the maximum of `1` and the `availableIn` values across all exceeded entries.
- **Effective order:** base entries in declared order, with each matched override list replacing its base entry in place, and override entries in their list order. Ties in both blocking and success header selection use the first entry in effective order.
- **Route override key validation:** syntax-only. Valid keys for unregistered routes or other hosts are accepted at boot and ignored when they do not match the request. Domain-qualified hosts are normalized to lowercase during validation, and keys that collide after normalization are invalid.
- **Validation timing:** static configuration is validated during boot, including unused throttlers and static route overrides. For `RoutesResolver` output only the matched override is validated, at request time, before any entry is checked or any bucket is changed.
- **Exceptions:** exceptions thrown by resolvers, `toResponse()`, or event listeners propagate unchanged. Only invalid resolver return values and invalid `RoutesResolver` route-key maps or override entries become `UnexpectedValueException` naming the resolver; invalid static configuration and invalid class contracts become `InvalidArgumentException` at boot.
- **Resolver binding phase:** container bindings used by static configuration must be registered before package boot validation, normally in a service provider's `register()` method; package providers boot before application providers, so bindings created only in an application provider's `boot()` are unavailable and fail boot validation as unresolved.
- **Exact patterns:** throttler names match `^[A-Za-z0-9_-]+$`; positive integer strings for `max_attempts` and `window_seconds` match `^[1-9][0-9]*$`; the exact string `unlimited` is normalized only for `max_attempts`.
- **Idempotence:** processed throttler names are recorded on the request for the rest of that request only.
- **Scope boundaries (non-goals):** v1 does not include wildcard or pattern-based route keys (including domain patterns), closure-based resolver configuration, weighted limits, quotas, billing-style counters, a database driver, a dashboard, or Artisan commands. Immediate dynamic-window changes that rewrite an existing bucket's TTL and multiple named throttlers in one middleware invocation are also out of scope.

## PR 1 — Configuration and Validation Foundation

- **Features:** 1–8
- **Release outcome:** The package exposes its public contracts/value types, publishable configuration, validators, middleware alias/parameter validation, definition resolution, and boot-time static configuration validation. Runtime rate-limit enforcement begins in PR 2.
- **Depends on:** Nothing; this is the foundational release unit.

### Feature 1: Composer Metadata and Public API Surface

- **Status:** Done
- **Description:** Composer metadata explicitly declares runtime dependencies, keeps `laravel/sanctum` optional, and removes the `RouteThrottler` facade and alias from the public API.
- **Requirements:**
  - Composer `require` explicitly declares `illuminate/cache`, `illuminate/contracts`, `illuminate/http`, `illuminate/routing`, `illuminate/support`, and `symfony/http-foundation`.
  - Each dependency supports the same Laravel versions as the package (`^12.0 || ^13.0`, following existing `composer.json` constraints).
  - The Foundation HTTP kernel is used for priority registration when available but is not a hard package dependency; the router fallback keeps the package functional without it.
  - `laravel/sanctum` must never appear in `require`; it must be in `require-dev` to exercise real Sanctum tokens and in `suggest` with a message such as `Required for the "sanctum" key strategy`.
  - Runtime code detects Sanctum with `class_exists(\Laravel\Sanctum\Sanctum::class)` and must not type-hint or extend Sanctum classes.
  - Remove the `RouteThrottler` facade and its `extra.laravel.aliases` entry; the class is not part of the public API.
  - The supported public surface is the middleware, configuration file, contracts, and `RequestThrottled` event.
- **Testing Requirements:**
  - Cover test case 78 from `spec.md` section 17 and composer metadata assertions.
  - Verify exact Composer `require`, `require-dev`, and `suggest` metadata, Laravel version constraints, absence of `laravel/sanctum` from `require`, and removal of the facade alias and facade from the public API.
  - Runtime Sanctum class-detection constraints are verified again with the Sanctum strategy tests in Feature 15.
- **Acceptance criteria:**
  - The package `require` section declares the required Illuminate components and `symfony/http-foundation` explicitly with compatible Laravel version constraints.
  - `laravel/sanctum` is in `require-dev` and `suggest`, never in `require`.
  - The `RouteThrottler` facade alias is removed from Composer metadata and the facade is not part of the public API.

### Feature 2: Public Contracts and Support Value Types

- **Status:** Done
- **Description:** The package defines the public contracts and readonly support value types used by configuration, resolvers, responses, and events.
- **Requirements:**
  - Expose contracts `KeyResolver`, `MaxAttemptsResolver`, `WindowSecondsResolver`, `RoutesResolver`, and `RateLimitResponse` with the exact signatures in `spec.md` section 11: `KeyResolver::resolve(Request $request): string`, `MaxAttemptsResolver::resolve(Request $request): int|MaxAttempts`, `WindowSecondsResolver::resolve(Request $request): int`, `RoutesResolver::resolve(Request $request): array`, and `RateLimitResponse::toResponse(Request $request, RateLimitContext $context): Response`.
  - Expose `P4scu41\RouteThrottler\Support\MaxAttempts` as a backed string enum with case `Unlimited = 'unlimited'`.
  - Expose final readonly `P4scu41\RouteThrottler\Support\RateLimitContext` with public `string $throttler`, `int $maxAttempts`, `int $remaining`, `int $retryAfter`, and `int $resetAt` properties.
  - Expose final readonly `P4scu41\RouteThrottler\Support\RequestContext` with public `string $method`, `string $path`, `?string $routeName`, `?string $routeUri`, `string $domain`, and `?string $ip` properties.
  - Expose final readonly `P4scu41\RouteThrottler\Events\RequestThrottled` with constructor properties `RequestContext $requestContext` and `RateLimitContext $context`.
  - All event payload fields must be scalar values in readonly objects, with no live HTTP request, route object, uploaded files, session data, models, closures, or response; the event must be serializable safely for queued listeners.
- **Testing Requirements:**
  - Verify contract signatures and property visibility/types in unit tests.
  - Verify `MaxAttempts::Unlimited` backed value is `unlimited`.
  - Verify context/event objects serialize and unserialize without retaining a live request object; event dispatch and populated payload assertions are exercised in Feature 28.
- **Acceptance criteria:**
  - All public contracts and readonly support types match the signatures and fields in `spec.md`.
  - The event payload is an independent, serializable snapshot safe for queued listeners.

### Feature 3: Configuration File, Publishing, and Configuration Merge

- **Status:** Done
- **Description:** The package ships a publishable `config/route-throttler.php` file with shared `defaults` and example named `throttlers`, and merges application configuration using the specified partial-merge rules.
- **Requirements:**
  - Ship `config/route-throttler.php` and merge it under the `route-throttler` key.
  - Applications may publish it with the `route-throttler` and `route-throttler-config` tags.
  - Ship the example throttlers `login`, `registration`, `health`, `api`, and `admin` and the documented example structure, including env-backed defaults `ROUTE_THROTTLER_KEY`, `ROUTE_THROTTLER_MAX_ATTEMPTS`, and `ROUTE_THROTTLER_WINDOW_SECONDS`.
  - Package behavior must remain compatible with Laravel route caching and `php artisan config:cache`; configuration values must not rely on closures.
  - Deep-merge the package `defaults` array with the application's `defaults` array key by key so a partial published file inherits every missing default.
  - If the application defines `throttlers`, its array replaces the package `throttlers` array entirely; definitions are not merged across sources.
  - If the application omits `throttlers`, the package example throttlers remain available.
  - Missing config values fall back to package defaults (`key = ip`, `max_attempts = 60`, `window_seconds = 60`) and the default exception response (`response = null`) before validation.
  - Configuration must work with `php artisan config:cache`.
- **Testing Requirements:**
  - Cover test cases 63 and 95 from `spec.md` section 17.
  - Verify a partially published configuration containing only `defaults` inherits every missing default.
  - Verify an application `throttlers` array replaces the package `throttlers` array entirely, while an omitted `throttlers` key keeps the package examples.
  - Verify config publishing tags and valid configuration boot under `config:cache`.
- **Acceptance criteria:**
  - A partially published `defaults` array is deep-merged with package defaults.
  - An application `throttlers` array replaces the package `throttlers` array entirely.
  - Missing values fall back to package defaults before validation, and valid configuration works with `config:cache`.

### Feature 4: Accepted Value Validation Gate and Normalization

- **Status:** Done
- **Description:** One shared validation gate defines the accepted built-in and custom forms for `key`, `max_attempts`, `window_seconds`, `response`, and `routes`, including exact numeric string grammar and unlimited normalization.
- **Requirements:**
  - Apply one validation gate to every effective value from `defaults`, throttler entries, static route override entries, and `RoutesResolver` results.
  - `key`: built-in `ip`, `user`, `sanctum`, or a class/binding implementing `KeyResolver`; `sanctum` is recognized as built-in and never resolved as a class.
  - `max_attempts`: integer `>= 1`, positive integer string matching `^[1-9][0-9]*$`, `MaxAttempts::Unlimited`, exact string `unlimited`, or a class/binding implementing `MaxAttemptsResolver`.
  - `window_seconds`: integer `>= 1`, positive integer string matching `^[1-9][0-9]*$`, or a class/binding implementing `WindowSecondsResolver`.
  - The exact string `unlimited` is normalized to `MaxAttempts::Unlimited`; unlimited is valid only for `max_attempts`.
  - Reject decimal, signed, whitespace-padded, leading-zero, and exponent numeric forms for `max_attempts` and `window_seconds`.
  - `response`: `null` selects default exception behavior; any other value must resolve to a `RateLimitResponse`.
  - `routes`: `null` or absence on a base entry selects no overrides; an array is a static route-key map; any other value must resolve to a `RoutesResolver` whose request-time result uses the same route-key map; `routes` in `defaults` or in a route override entry is invalid even when `null`.
  - A string is treated as a custom class/binding only when it is not a built-in form for that option; resolution failures, missing classes, abstract/non-instantiable classes, and objects not implementing the required contract are invalid when resolved through the gate. Closures are not accepted as configuration values.
- **Testing Requirements:**
  - Cover test cases 33, 104, and 106 from `spec.md` section 17, plus unit tests for `ThrottleValueGate`.
  - Verify every accepted built-in form and custom contract form passes the gate and invalid forms fail.
  - Verify positive integer string grammar accepts only `^[1-9][0-9]*$` and rejects decimal, signed, whitespace-padded, leading-zero, and exponent forms.
  - Verify `unlimited` normalization is valid only for `max_attempts` and `routes` validation distinguishes base-entry null from forbidden locations.
- **Acceptance criteria:**
  - The validation gate accepts exactly the documented built-in and contract forms with no separate resolver config keys.
  - Numeric strings match `^[1-9][0-9]*$`, and `unlimited` normalization applies only to `max_attempts`.
  - `routes => null` is accepted on a base entry and rejected in `defaults` and route override entries.

### Feature 5: Static Route Override Key Syntax and Structure Validation

- **Status:** Done
- **Description:** Static route override maps accept only the documented key forms and strict key grammar, plus a single entry array or a non-empty list of override entries per key. The key validator is consumed by boot and request-time validation gates.
- **Requirements:**
  - Support static route override key forms: route name (for example `admin.users.index`), HTTP method + `_` + route URI (for example `POST_users`), route URI only (for example `users`), and domain-qualified forms prefixed with a valid host and a colon (for example `example.com:admin.users.index` or `example.com:POST_users`).
  - Static keys must contain a non-empty route name or URI component.
  - Route names may contain only ASCII letters, digits, underscores, hyphens, and dots.
  - URIs may contain route path segments and Laravel parameter placeholders such as `{user}`; the root route URI `/` and root method-qualified routes such as `GET_/`, `MKCOL_/`, and `M-SEARCH_/` are valid; root method prefixes use uppercase ASCII letters, digits, and hyphens; single-segment URI components without `/` or `{` use the stricter literal form (ASCII letters, digits, `.`, `_`, `~`, and `-`, with dots only between non-empty runs and no `@`), so `@me`, `.well-known`, `foo..bar`, and `foo.` are rejected; URIs containing `/` or `{` allow broader segments with `.`, `_`, `~`, `@`, `-`, and embedded placeholders such as `.well-known/openid-configuration`, `users/{user}.json`, `files/{name}.{ext}`, `post-{id}`, and `@{username}`; whitespace and empty components are invalid.
  - Domain-qualified keys must contain a syntactically valid host; the first colon separates the host from the route component; IPv6 hosts must use bracketed form; hosts are normalized to lowercase during validation, and keys that collide after normalization are invalid.
  - Wildcard or pattern-based route keys are not supported in v1.
  - Validation is syntax-only: do not verify that a route or host is registered by the application; valid keys for other hosts or unregistered routes are accepted and ignored when they do not match a request.
  - Reject invalid static keys with `InvalidArgumentException`; boot-time execution of this rejection is wired in Feature 8 and request-time execution for `RoutesResolver` output is wired in Feature 22.
  - A static route override value is one entry array or a non-empty list of arrays; a single entry is treated as a one-entry list. Invalid structures are rejected.
  - Route override entries do not accept their own `routes` key, even when its value is `null`.
  - `routes` in `defaults` is invalid even when its value is `null`; a `routes` value of `null` is accepted on a base entry.
- **Testing Requirements:**
  - Unit-test the route override key validator / `RouteOverrideMatcher` syntax layer for each accepted key form.
  - Verify invalid forms with whitespace, empty components, bad method tokens, invalid route names, or unbracketed IPv6 are rejected with `InvalidArgumentException`.
  - Verify root and embedded-placeholder route override keys are accepted and malformed variants are rejected.
  - Verify root method tokens containing uppercase letters, digits, and hyphens are accepted while lowercase or punctuation-bearing root methods are rejected.
  - Verify single-segment URIs such as `@me`, `.well-known`, `foo..bar`, and `foo.` are rejected while multi-segment and placeholder forms are accepted.
  - Verify domain-qualified hosts normalize to lowercase, domain-agnostic components keep their case, and normalized duplicate keys are rejected by both the matcher and the validation gate.
  - Verify non-empty-list-of-arrays enforcement and rejection of `routes` in `defaults` and override entries even when null, while base-entry `routes => null` is accepted.
  - Verify syntax-only acceptance of keys for other hosts or unregistered routes; boot failure cases 58–59 and 104 and dynamic case 83 are asserted in Features 8 and 22.
- **Acceptance criteria:**
  - Static route override keys and entries pass the strict documented syntax and structure checks, including root and embedded-placeholder URIs, and invalid values are rejected with `InvalidArgumentException`.
  - Domain-qualified static override hosts normalize to lowercase; collisions after normalization are rejected.
  - The validator accepts syntax-valid keys for unregistered routes and other hosts without route/host lookup.
  - `routes => null` is accepted on a base entry and rejected in `defaults` and route override entries.

### Feature 6: Middleware Alias and Invocation Parameter Validation

- **Status:** Done
- **Description:** The package registers a `route-throttler` middleware alias that resolves and validates the named throttler parameter before delegating to the request pipeline delivered in Feature 11.
- **Requirements:**
  - Register the alias `route-throttler` for `P4scu41\RouteThrottler\Http\Middleware\ThrottleRouteRequests`.
  - Reference the middleware by alias only; referencing it by class is not part of the public API.
  - Require the throttler name as the first middleware parameter.
  - The name must exist in the `throttlers` configuration and must match `^[A-Za-z0-9_-]+$`.
  - Throttler names are case-sensitive and are looked up with direct array access, never config dot notation.
  - The throttler name is the only supported positional parameter; additional parameters throw `InvalidArgumentException`.
  - Missing, unknown, or invalid middleware throttler names throw `InvalidArgumentException` before the route handler runs.
  - After validation, pass the request to the throttling pipeline; request execution behavior is specified in Feature 11 and later features.
- **Testing Requirements:**
  - Cover test cases 1–4, 96 (middleware-name rejection), and 110 (middleware-parameter failure before the route handler) from `spec.md` section 17.
  - Verify alias usage with `->middleware('route-throttler:registration')`.
  - Verify missing, unknown, and extra parameters throw `InvalidArgumentException` before handler execution.
- **Acceptance criteria:**
  - A Laravel application can reference `->middleware('route-throttler:registration')` through the registered alias.
  - Throttler names are required, case-sensitive, match `^[A-Za-z0-9_-]+$`, and are resolved with direct array access.
  - Invalid middleware parameters fail before the route handler runs.

### Feature 7: Named Throttler Definition Resolution and Defaults Inheritance

- **Status:** Done
- **Description:** Named throttlers may be one definition entry or a list of entries that a request must all pass. Each base entry inherits `defaults`, and the resolved definitions are handed to the request lifecycle.
- **Requirements:**
  - A named throttler is one definition entry or a list of definition entries that a request must all pass.
  - An empty array for a named throttler is a single entry that inherits `defaults`.
  - Each base definition inherits shared `defaults` and may define its own `routes`.
  - A base definition accepts `key`, `max_attempts`, `window_seconds`, `response`, and `routes` using the accepted forms in `spec.md` sections 6.1 and 6.4.
  - Missing values fall back to package defaults before validation; every base entry is passed through the validation gate.
  - Resolve base entries in declared order with stable 1-based base positions for later bucket indexing.
  - Route override lists may contain multiple entries; matching and inheritance behavior are specified in Features 19–20.
- **Testing Requirements:**
  - Unit-test definition resolution for single-entry throttlers, lists of entries, empty throttler arrays, and defaults inheritance.
  - Verify resolved base entry lists preserve declared order and stable 1-based positions.
  - End-to-end behavior for cases 15–18 (multi-entry all-pass/independent buckets and defaults inheritance) is verified in Feature 11 once the request lifecycle exists.
- **Acceptance criteria:**
  - Each named throttler resolves to one base entry or an ordered list of base entries that share defaults inheritance.
  - An empty throttler array resolves as a single entry inheriting `defaults`.
  - Every base entry carries its effective values and stable positional identity into the request lifecycle.

### Feature 8: Boot-Time Static Configuration Validation

- **Status:** Done
- **Description:** Every static configuration value is validated during application boot for all environments before any request is dispatched, including unused throttlers and static overrides, failing fast with `InvalidArgumentException`.
- **Requirements:**
  - Validate during `RouteThrottlerServiceProvider::boot()`, in every environment including console commands, before any console-only publishing guard.
  - Validation covers `defaults`, every named throttler, every base entry, and every static route override, including definitions that no current route references.
  - Every configured throttler name must match `^[A-Za-z0-9_-]+$` at boot, including names no route references.
  - Boot validation must not depend on the current request and must not call `resolve()` on a resolver or `toResponse()` on a response class.
  - Dynamic `RoutesResolver` results are not validated at boot; they are validated at request time.
  - Invalid configuration throws `InvalidArgumentException` during boot with a message naming the offending config path or throttler; do not silently substitute defaults for invalid explicit values; invalid config also makes `php artisan config:cache` fail.
  - Class-string values are contract-checked with reflection and never instantiated at boot; abstract classes and other non-instantiable classes are invalid.
  - Detection order for a string value: an explicit container binding wins and is resolved at boot to verify the bound object implements the required contract; otherwise an existing class name is reflected; otherwise the value is invalid.
  - Resolved container-binding objects are contract-checked at boot, including a class name explicitly bound to a different implementation, without calling the bound object's request-time methods.
  - Constructor dependencies of class-string resolvers resolve at request time, so a class with an unresolvable constructor may fail on first use.
  - Container bindings used by static configuration must be registered before boot validation, normally in a service provider's `register()` method; a binding created only in an application provider's `boot()` is unavailable because package providers boot before application providers, and validation fails as for an unresolved binding.
  - Sanctum is checked with `class_exists(\Laravel\Sanctum\Sanctum::class)` only when at least one static definition resolves `key = sanctum`, including unused definitions; keep this availability check in a shared internal collaborator reused by Feature 15.
  - Invalid configuration includes: throttler definition neither an entry nor a list of entries; non-array `defaults` or `throttlers`; empty or invalid throttler name; unknown key inside `defaults`, throttler entry, or override entry; `routes` in `defaults` or override entry even when `null`; invalid `routes` value; invalid static route override key; static route override value that is neither a single entry array nor a non-empty list of entry arrays; unknown built-in `key` not resolvable as `KeyResolver`; static `key = sanctum` when Sanctum is unavailable; non-numeric or non-class `max_attempts` or `window_seconds`; numeric values below `1`; invalid numeric string forms; invalid `response` value (not `null` and not resolving to `RateLimitResponse`); `MaxAttempts::Unlimited` or the string `unlimited` on any option other than `max_attempts`; unresolvable class/binding; abstract or non-instantiable class; resolved object missing the required contract.
- **Testing Requirements:**
  - Cover test cases 39, 58–63, 76–77, 96 (configured-name rejection), 104, 105, 106, and 110 (configured-name validation) from `spec.md` section 17.
  - Verify invalid configuration throws during boot without any request, including unused throttlers, invalid static route override keys/structures, and static route overrides.
  - Verify a resolver binding registered in an application provider's `register()` phase is available to boot validation, while a binding created only in an application provider's `boot()` is not.
  - Verify invalid contracts, non-instantiable/abstract classes, and container-bound class-name overrides fail boot; boot validation does not call resolver `resolve()` or response `toResponse()`.
  - Verify valid configuration boots normally, under `config:cache`, invalid config makes `config:cache` fail, and static `key = sanctum` fails boot when Sanctum is unavailable while unused `sanctum` boots normally.
- **Acceptance criteria:**
  - All static package configuration, including unused throttlers and static route overrides, is validated during application boot before any request is dispatched.
  - Invalid static configuration, invalid static route override keys, and class contracts fail loudly with `InvalidArgumentException` naming the offending config path or throttler.
  - Class-string resolvers are contract-checked by reflection, abstract/non-instantiable classes fail boot validation, and container binding keys are verified at boot without calling request-time methods; bindings must be registered in the `register()` phase to be available during package boot validation.

## PR 2 — Base Throttling Runtime and Middleware Priority

- **Features:** 9–13
- **Release outcome:** Routes using `route-throttler:{name}` enforce base limits through Laravel's `RateLimiter` using normalized-host buckets, with middleware priority registration and Laravel cache semantics.
- **Depends on:** PR 1.

### Feature 9: Built-in IP Key Strategy

- **Status:** Done
- **Description:** The built-in `key = ip` strategy derives bucket identity from `$request->ip()`.
- **Requirements:**
  - Recognized built-in key value `ip`.
  - Use `$request->ip()` for the resolved identifier.
  - All requests from the same IP on the same request host share the same named throttler budget, regardless of authentication state or matched route.
  - Different IP addresses have independent buckets.
- **Testing Requirements:**
  - Unit-test identity resolution for `key = ip` using `$request->ip()`.
  - End-to-end cases 9 and 12 are verified in Feature 11 once the base throttling lifecycle and buckets exist.
- **Acceptance criteria:**
  - `key = ip` resolves the identifier from `$request->ip()` and treats authenticated and guest requests from the same IP as the same identity.

### Feature 10: Request Host Normalization and Base Bucket Key Construction

- **Status:** Done
- **Description:** Base bucket keys use normalized request hosts, stable base indices, key strategy values, resolved identifiers, and an unambiguous hash input, without leaking raw identities.
- **Requirements:**
  - Base bucket components: named throttler, stable bucket index, normalized request host, resolved key strategy (`ip`, `user`, `sanctum`, or `custom:{configured-key-value}`), and resolved identifier.
  - Normalized request host is lowercased `$request->getHost()`, includes no port, and has any trailing dot removed; it follows Laravel's trusted-proxy configuration.
  - Stable base bucket index: a base entry uses its 1-based position in the throttler list (`1`, `2`, …); implementation and tests treat the index as an opaque stable token.
  - Base bucket key conceptual form: `route-throttler:{sha1(encode([throttler, bucket-index, host, key-strategy, identifier]))}`.
  - `encode()` must be an unambiguous serialization of the component list, for example `json_encode()` or a length-prefixed sequence; never concatenate components with a raw separator before hashing.
  - Buckets must not leak raw IP addresses or user identifiers into cache keys; hash the composed signature.
  - Matched route name, route URI, request path, and route group do not affect base buckets.
  - Changing the configured key resolver starts a separate bucket because the configured key value is part of the key strategy.
- **Testing Requirements:**
  - Unit-test request host normalization for lowercasing, removed ports, removed trailing dots, and trusted-proxy-derived hosts (case 107 foundation).
  - Unit-test base bucket key construction for component inclusion, stable 1-based indices, unambiguous serialization, and absence of raw identifiers or IPs.
  - End-to-end sharing, host isolation, and named-throttler/index independence (cases 14, 16, 44, 88, 107, 108) are verified in Feature 11; override bucket scope is added in Feature 21.
- **Acceptance criteria:**
  - Request host normalization produces the lowercased host with no port and no trailing dot.
  - Base bucket keys include the named throttler, stable bucket index, normalized host, key strategy, and identifier, and hash an unambiguous serialization without raw identities.
  - Base buckets never include route identity.

### Feature 11: Core Middleware Request Lifecycle and Check-Then-Hit Enforcement

- **Status:** Done
- **Description:** For base throttler entries, the middleware resolves effective entries, checks all active limits before incrementing any counter, increments all active limits on success before running downstream, and rejects exceeded requests without consuming attempts.
- **Requirements:**
  - For each request, load the named throttler definition from Feature 7, merge base entries with `defaults`, pass effective `key`, `max_attempts`, `window_seconds`, and `response` values through the validation gate, and build one base bucket per active base entry.
  - Ask `RateLimiter::tooManyAttempts($key, $maxAttempts)` for every active base entry before incrementing any counter.
  - If any active limit is exceeded: do not increment any counter and reject the request through the default exception path; blocking-entry selection, response headers, event dispatch, and custom responses are added by Features 23, 25, 26, 27, and 28.
  - Otherwise call `RateLimiter::hit($key, $windowSeconds)` for every active entry, pass the request to the next middleware/controller, and return the response unchanged; allowed/blocked response headers are added in Features 25 and 26.
  - Counters are incremented before the downstream request runs; a failed downstream request still consumes an attempt from every active entry.
  - Rejected `429` requests do not consume an attempt and do not extend the lockout window.
  - Exactly `max_attempts` requests are allowed per window for each active entry; with `max_attempts = 5`, requests 1–5 pass and request 6 is rejected until the window expires.
  - Base entries share one budget per identity across every route on the same normalized host that applies the same named throttler, including routes in a route group and GET/POST on the same URI.
  - Different request hosts, different named throttlers, and different base entries use independent buckets; base scopes never include route identity.
  - Multiple base entries in one throttler all apply, use independent buckets, and must all pass.
  - Custom classes resolved through `RoutesResolver` and resolver memoization are added by Feature 22; unlimited-entry exclusion is added by Feature 16; window TTL behavior is added by Feature 18.
- **Testing Requirements:**
  - Cover test cases 5–6, 9, 12, 14–18, 44, 88, 107, and 108 from `spec.md` section 17.
  - Verify requests pass under the configured limit, the request at `max_attempts + 1` is rejected, and requests at `max_attempts` pass.
  - Verify all active entries are checked before any counter increments, multiple entries all apply and use independent buckets, and rejected requests do not consume attempts.
  - Verify IP identity behavior with authentication state, base budget sharing across routes/groups and GET/POST on the same URI, host normalization/isolation, and independence across throttler names and entries.
  - Verify downstream failures still consume attempts; cache failure propagation is covered in Feature 12 and window expiry in Feature 18.
- **Acceptance criteria:**
  - Exactly `max_attempts` requests are allowed per window per active limit entry.
  - Rejected requests do not consume attempts or extend lockout, and successful requests increment every active entry before running downstream.
  - A named throttler's base entries define one shared budget per identity across every route and group on the same request host that applies the throttler without a matching route override.
  - Different hosts, throttler names, and bucket indices use independent buckets and base buckets never include route identity.

### Feature 12: Cache Store Behavior and Failure Propagation

- **Status:** Done
- **Description:** The limiter uses Laravel's default cache store through `RateLimiter` check-then-hit operations, with accepted concurrent overshoot and unchanged propagation of cache failures.
- **Requirements:**
  - No database tables or migrations are required; the limiter uses the application's configured cache store.
  - Multi-server applications must configure a shared cache store such as Redis or the database cache so all nodes enforce the same limits.
  - Counters use Laravel's `RateLimiter` cache operations with the standard check-then-hit sequence; increments are atomic, but concurrent races may briefly exceed a limit, which is accepted for the initial version.
  - Cache read and write failures propagate unchanged to Laravel's exception handler; the package does not fail open or convert cache failures into throttling responses.
- **Testing Requirements:**
  - Verify cache read/write failures propagate unchanged and are not converted into throttling responses.
  - Verify the limiter uses the configured cache store with no database tables or migrations.
  - Verify window expiry/reset through a controllable clock and fresh cache/limiter reset as part of Feature 18; concurrent-request behavior remains within standard `RateLimiter` semantics.
- **Acceptance criteria:**
  - The limiter uses Laravel's default cache store and `RateLimiter` check-then-hit operations with no database tables or migrations.
  - Cache read and write failures propagate unchanged; the package does not fail open or convert them into throttling responses.

### Feature 13: Middleware Priority Registration and Application Placement

- **Status:** Done
- **Description:** The service provider inserts the middleware into Laravel's middleware priority list immediately after `AuthenticatesRequests` by default, with idempotent registration, router fallback, and preservation of application-defined placement.
- **Requirements:**
  - During `boot()`, insert `ThrottleRouteRequests` immediately after `Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests`.
  - Prefer `Illuminate\Foundation\Http\Kernel::addToMiddlewarePriorityAfter()`, which keeps kernel and router priority lists synchronized.
  - If the Foundation HTTP kernel or that method is unavailable, fall back to inserting into the router's public `$middlewarePriority` array using the same anchor.
  - Registration is idempotent: if the middleware is already present in the priority list, do not move or duplicate it.
  - If the anchor is absent from a custom application priority list, append the middleware to the end so the order is deterministic.
  - Application-defined placement via `bootstrap/app.php` `appendToPriorityList()` or `prependToPriorityList()` wins and must remain unchanged.
  - Default priority order places the middleware after `AuthenticatesRequests` and before `ThrottleRequests`, `ThrottleRequestsWithRedis`, `AuthenticatesSessions`, `SubstituteBindings`, and `Authorize`.
  - Blocked requests are rejected before model binding and authorization under default priority; custom resolvers using default priority must not depend on `SubstituteBindings` or `Authorize`, while static route overrides require only the resolved route and base buckets require only the normalized request host, both available to every route middleware.
  - Custom resolvers needing bound models or policy/gate decisions can be moved after `SubstituteBindings` or `Authorize` in `bootstrap/app.php`; moving later makes blocked requests perform that work before rejection, so applications should choose the earliest placement that satisfies their resolver's dependencies.
  - Priority ordering applies only to non-global middleware; the middleware remains opt-in and must be attached to a route or group.
  - Route override matching relies on the route being resolved, so the middleware runs after route resolution under normal Laravel route middleware behavior.
  - The middleware has no effect on console commands or queued jobs.
  - Authentication-identity consequences for `key = user` and `key = sanctum` are verified in Features 14 and 15 once those strategies exist; the authorization-dependent placement test is verified in Feature 17 once custom resolvers exist.
- **Testing Requirements:**
  - Cover test cases 64, 66–69 from `spec.md` section 17.
  - Verify insertion immediately after `AuthenticatesRequests` in the HTTP kernel priority list.
  - Verify idempotent registration does not duplicate or move existing placement, application placement after `SubstituteBindings` is preserved, and router fallback works when the Foundation HTTP kernel is unavailable.
  - Verify the middleware is not made global and routes without the alias remain unthrottled.
  - Cases 65, 79, and 85 are verified in Features 14, 15, and 17 respectively after the relevant strategies/resolvers exist.
- **Acceptance criteria:**
  - The middleware is registered immediately after `AuthenticatesRequests` by default and preserves application-defined priority placement.
  - Registration is idempotent, the router fallback registers the middleware when the Foundation HTTP kernel is unavailable, and routes without the alias remain unthrottled.
  - Priority ordering applies only to non-global, route-attached middleware and has no effect on console commands or queued jobs.

## PR 3 — Identity Strategies and Limit Extensions

- **Features:** 14–18
- **Release outcome:** Limits support authenticated-user and opt-in Sanctum token identities, unlimited entries, custom resolver contracts for key/max-attempts/window values, and documented window TTL behavior.
- **Depends on:** PR 2.

### Feature 14: Built-in User Key Strategy

- **Status:** Done
- **Description:** The built-in `key = user` strategy uses the authenticated user's identifier and falls back to the client IP for guests.
- **Requirements:**
  - Recognized built-in key value `user`.
  - Use `$request->user()?->getAuthIdentifier()` cast to a string.
  - If no authenticated user is available, or the identifier is `null` or an empty string, fall back to `$request->ip()`.
  - The IP fallback prevents guests from being unthrottled and avoids a 500 error when the middleware is placed before authentication middleware.
  - The default middleware priority placement after `Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests` (Feature 13) ensures authentication normally runs first even when `route-throttler` is listed before `auth`; the fallback still applies to guests and applications overriding priority placement.
- **Testing Requirements:**
  - Cover test cases 10–11 and 65 from `spec.md` section 17.
  - Verify authenticated users are isolated from each other and guests fall back to the IP.
  - Verify a route declaring `route-throttler` before `auth` still uses the authenticated user for `key = user`.
- **Acceptance criteria:**
  - `key = user` isolates authenticated users by identifier and falls back to the IP for guests.
  - Under the default middleware priority, `key = user` sees the authenticated user even when the throttler is listed before `auth`.

### Feature 15: Optional Sanctum Access-Token Key Strategy

- **Status:** Done
- **Description:** The built-in `key = sanctum` strategy identifies persisted Sanctum access tokens, authenticated users without persisted tokens, and guest IPs through a prefixed fallback chain, while keeping `laravel/sanctum` optional.
- **Requirements:**
  - Recognized built-in key value `sanctum`, recognized before class/binding resolution.
  - Resolve identifiers in order: persisted access token with a non-empty primary key → `token:{id}`; authenticated user without a persisted token (for example Sanctum's `TransientToken` or a user that does not expose `currentAccessToken()`) with a non-empty auth identifier → `user:{auth identifier}`; guest or missing/empty auth identifier → `ip:{ip}`.
  - Use only the token's primary key; never read, store, or include the plaintext bearer token, its hash, or its abilities in the bucket.
  - The resolved key strategy remains `sanctum` for all three cases; identifier prefixes prevent collisions.
  - Resolve the user through `$request->user()`; call `currentAccessToken()` only when the user object exposes it; read the token key through `getKey()` when the method exists; treat a null or empty key as no persisted token; cast token key and user identifier to strings.
  - Do not type-hint or extend Sanctum classes; detect Sanctum with `class_exists(\Laravel\Sanctum\Sanctum::class)` only when the strategy is configured, reusing the availability collaborator introduced in Feature 8.
  - Keep the availability check behind a small internal method or collaborator so tests can exercise installed and absent paths without uninstalling Sanctum.
  - Default configuration never uses `sanctum`; applications that never configure it do not need `laravel/sanctum`.
  - Static configuration using `key = sanctum` when `laravel/sanctum` is unavailable fails boot validation with `InvalidArgumentException` through Feature 8; a `key = sanctum` returned by `RoutesResolver` is rejected at request time in Feature 22.
- **Testing Requirements:**
  - Cover test cases 70–75, 78, and 79 from `spec.md` section 17.
  - Verify token isolation and sharing, token isolation across users, `TransientToken` and no-`currentAccessToken()` user-identifier fallback, and guest IP fallback.
  - Exercise installed and absent Sanctum availability paths; verify static `key = sanctum` fails boot when unavailable and normal boot succeeds when unused.
  - Verify `laravel/sanctum` is absent from Composer `require` and a route declaring `route-throttler` before `auth:sanctum` still resolves the token identity.
- **Acceptance criteria:**
  - `key = sanctum` isolates persisted tokens and falls back to the authenticated user or guest IP as specified.
  - `laravel/sanctum` is optional and required only when a definition uses `key = sanctum`; applications without it boot normally otherwise.
  - Under the default middleware priority, `key = sanctum` sees the authenticated request even when listed before `auth:sanctum`.

### Feature 16: Max Attempts, Numeric Strings, and Unlimited Entries

- **Status:** Done
- **Description:** `max_attempts` accepts positive integers, positive integer strings, `MaxAttempts::Unlimited` or its normalized `unlimited` string, or `MaxAttemptsResolver`. Unlimited entries are excluded from all rate-limit processing.
- **Requirements:**
  - `MaxAttempts` backed enum is provided by Feature 2; validation gate accepts integer `>= 1`, positive integer string matching `^[1-9][0-9]*$`, `MaxAttempts::Unlimited`, exact string `unlimited`, or a class/binding implementing `MaxAttemptsResolver`.
  - The exact string `unlimited` is normalized to `MaxAttempts::Unlimited` for environment-variable support; unlimited is valid only for `max_attempts`.
  - Reject decimal, signed, whitespace-padded, leading-zero, and exponent numeric forms for `max_attempts`.
  - An entry with `max_attempts = MaxAttempts::Unlimited` is skipped entirely: it creates no bucket, consumes no counter, contributes no rate-limit headers, and never causes a `RequestThrottled` event.
  - A throttler containing both finite and unlimited entries still enforces its finite entries.
  - Route override unlimited support is verified in Feature 20 and `MaxAttemptsResolver` unlimited support in Feature 17 using this same skip rule.
- **Testing Requirements:**
  - Cover test cases 33, 51, 54, 55, and 106 from `spec.md` section 17.
  - Verify unlimited configuration never rejects, mixed finite/unlimited throttlers still enforce finite entries, and `unlimited` string normalization works.
  - Verify numeric string grammar accepts only `^[1-9][0-9]*$` and rejects invalid forms.
  - End-to-end no-header/all-unlimited behavior (including case 102 upstream header preservation) and route override/resolver unlimited cases 52–53 are verified after response headers and those integrations exist in Features 25, 20, and 17.
- **Acceptance criteria:**
  - `max_attempts` accepts `MaxAttempts::Unlimited` or the normalized `unlimited` string and rejects invalid numeric string forms.
  - Unlimited entries are excluded from all rate-limit processing and do not contribute buckets, counters, headers, or events (later header/event features preserve this exclusion).

### Feature 17: Custom Resolver Contracts and Container Resolution

- **Status:** Done
- **Description:** `key`, `max_attempts`, and `window_seconds` accept contract implementations resolved from Laravel's container, with per-request memoization and request-time return-value validation.
- **Requirements:**
  - Contracts `KeyResolver`, `MaxAttemptsResolver`, and `WindowSecondsResolver` are provided by Feature 2 with the signatures in `spec.md` section 11.
  - A config value is treated as a custom resolver only when it is not one of the built-in forms for that option; built-in values are recognized first.
  - Resolve configured resolver classes or container bindings through Laravel's container, supporting constructor dependency injection and interface bindings.
  - Resolve each configured resolver value at most once per request and memoize its result so `resolve()` runs at most once per request.
  - Each resolver receives the current `Illuminate\Http\Request`.
  - The returned value replaces built-in behavior: custom `KeyResolver` returns any non-empty identity; custom `MaxAttemptsResolver` controls allowed attempts or returns `MaxAttempts::Unlimited` (using the unlimited skip rule from Feature 16); custom `WindowSecondsResolver` controls bucket window.
  - Request-time return validation: `KeyResolver::resolve()` must return a non-empty string; `MaxAttemptsResolver::resolve()` must return an integer `>= 1` or `MaxAttempts::Unlimited`; `WindowSecondsResolver::resolve()` must return an integer `>= 1`.
  - Invalid resolver return values throw `UnexpectedValueException` naming the resolver.
  - Exceptions thrown by a resolver propagate unchanged to Laravel's exception handler.
- **Testing Requirements:**
  - Cover test cases 28–32, 40, 53, 85, and 94 (resolver exceptions) from `spec.md` section 17.
  - Verify custom key, max-attempts, and window resolvers control behavior and receive container-injected constructor dependencies.
  - Verify built-in values continue to work when no custom class is configured and a `MaxAttemptsResolver` returning `MaxAttempts::Unlimited` behaves like the enum.
  - Verify invalid return values throw `UnexpectedValueException` naming the resolver, resolver exceptions propagate unchanged, and an application-defined placement after `Authorize` is preserved while supporting authorization-dependent resolvers.
- **Acceptance criteria:**
  - `key`, `max_attempts`, and `window_seconds` accept either their built-in form or a contract implementation, with no separate resolver config keys.
  - Custom resolver classes are resolved from the container and memoized per request.
  - Invalid resolver results throw `UnexpectedValueException` naming the resolver, while thrown exceptions propagate unchanged.

### Feature 18: Window Duration and TTL Semantics

- **Status:** Done
- **Description:** `window_seconds` controls the bucket decay window and may be an integer, positive integer string, or `WindowSecondsResolver`. Existing buckets retain their original TTL when a dynamic resolver changes its value.
- **Requirements:**
  - Accept an integer `>= 1`, a positive integer string matching `^[1-9][0-9]*$`, or a class/binding implementing `WindowSecondsResolver`.
  - Reject decimal, signed, whitespace-padded, leading-zero, and exponent numeric forms for `window_seconds`.
  - Pass the resolved window to `RateLimiter::hit($key, $windowSeconds)`; the window is used only when the bucket is first created.
  - Laravel's `RateLimiter` stores the decay TTL when a bucket is first created, and later hits do not rewrite it.
  - If a `WindowSecondsResolver` returns a different window while a bucket already exists, the existing bucket keeps its original TTL and the new window applies only after that bucket expires and a new one is created.
  - Immediate dynamic-window changes that rewrite an existing bucket's TTL are not supported in v1; applications needing an immediate window change must clear the bucket from the cache or use a different throttler name or key strategy.
- **Testing Requirements:**
  - Cover test cases 13, 30, 93, and 106 (window forms) from `spec.md` section 17.
  - Use a controllable clock such as `$this->travel()` for window-expiry tests and reset the rate limiter or use a fresh cache between tests.
  - Verify the window resets after `window_seconds`, a custom window resolver controls reset timing, and a changed resolver value does not rewrite an existing bucket's TTL.
- **Acceptance criteria:**
  - A changed `WindowSecondsResolver` window does not rewrite an existing bucket's TTL; the new window applies after that bucket expires.
  - Window expiry and resets match the configured or resolved duration.

## PR 4 — Route Overrides and Routes Resolver

- **Features:** 19–22
- **Release outcome:** Throttlers support static route override maps with documented precedence and inheritance, route-specific override buckets with stable indices, and dynamic `RoutesResolver` overrides.
- **Depends on:** PR 3.

### Feature 19: Route Override Matching and Precedence

- **Status:** Done
- **Description:** A throttler's static `routes` map selects the single most specific matching override key using domain-qualified-first matching precedence, group-prefixed route URIs, and exact normalized host matching.
- **Requirements:**
  - Match route override keys by route name, `METHOD_uri`, URI only, and domain-qualified forms.
  - The URI is Laravel's matched route URI without a leading slash and includes route group prefixes (for example `parent/test2`, not `test2`).
  - HTTP methods in `METHOD_uri` keys are uppercase. For `HEAD` requests, method-qualified matching tries `HEAD_uri` before `GET_uri` at both domain-qualified and domain-agnostic levels, matching Laravel's shared `GET`/`HEAD` route handler.
  - A key is domain-qualified when it starts with the current normalized request host followed by `:`; domain matching is exact in this version, with no wildcard or pattern-based route keys or domain patterns such as `*.example.com:users`.
  - Domain-qualified keys are matched before domain-agnostic keys, with precedence: `domain:route name`, `domain:METHOD_uri`, `domain:uri`, exact route name, `METHOD_uri`, `uri`; for `HEAD` requests that expands to `domain:route name`, `domain:HEAD_uri`, `domain:GET_uri`, `domain:uri`, exact route name, `HEAD_uri`, `GET_uri`, `uri`.
  - For an IPv6 host, use the bracketed form, for example `[::1]:users`.
  - Only the first matching key is used; if no key matches, the base definition is used.
  - A domain-qualified override key applies only on its host; on a different host, the matching domain-agnostic key is used instead if present.
  - Matching consumes valid static keys from Feature 5; actual middleware replacement and runtime application are completed in Feature 20.
- **Testing Requirements:**
  - Unit-test the matcher for route-name, `METHOD_uri`, URI-only, and domain-qualified keys.
  - Verify matching precedence among all six key forms, `HEAD_uri` before `GET_uri` fallback for `HEAD` requests at both levels, group-prefixed route URIs, exact host matching including bracket-form IPv6 hosts, and domain-qualified fallback to domain-agnostic keys on other hosts.
  - Cover `HEAD` fallback and `HEAD_` precedence (cases 111–112) in matcher unit tests and Feature 20 route-override tests. End-to-end cases 19–23, 97–98, 109, and 111–112 are verified in Feature 20 once matched overrides are applied to requests.
- **Acceptance criteria:**
  - The matcher selects the documented most-specific key using domain-qualified-first precedence and group-prefixed route URIs.
  - Exact normalized host matching applies, including bracketed IPv6 hosts, and no match falls back to the base definition.
  - Only the first matching key is selected.

### Feature 20: Route Override Replacement, Inheritance, and Effective Order

- **Status:** Done
- **Description:** A matched route override list replaces its base entry in place and every override entry inherits unspecified values from its parent base entry. Explicit nulls count as defined values, and effective order governs ties and bucket indices.
- **Requirements:**
  - Route overrides are resolved independently for each base definition.
  - When a route override matches through Feature 19, its list replaces that base entry for the request rather than adding to the base entry.
  - Each override entry inherits any value it does not define from the matched base entry, including values inherited from `defaults` and `response`, excluding `routes`.
  - Each override entry inherits independently; all entries in a matched override list must pass.
  - An explicit `null` counts as a defined value at every inheritance level.
  - `response => null` in a base entry or override entry clears an inherited custom response and selects the default exception behavior.
  - Route override entries do not accept their own `routes` key; `routes => null` is valid only on a base entry.
  - A route override may set `max_attempts = MaxAttempts::Unlimited` using the skip rule from Feature 16.
  - Effective order is base entries in declared order, with each matched override list replacing its base entry in place, and override entries in their list order.
  - Ties across base and override entries follow the in-place effective order.
  - Static route override values are validated by Feature 5; runtime merged entries are passed through the validation gate.
- **Testing Requirements:**
  - Cover test cases 19–25, 52, 82 (resolved explicit-null behavior), 97–98, 104, 109, and 111–112 from `spec.md` section 17.
  - Verify matching by route name, `METHOD_uri`, URI only, and domain-qualified keys end to end, including group-prefixed URIs, cross-host fallback, `HEAD` requests falling back to `GET_` overrides, and `HEAD_` precedence over `GET_`.
  - Verify replacement rather than addition, per-entry inheritance from the parent base entry, route override unlimited entries, and explicit null behavior at inheritance levels.
  - Verify effective order and unit-level tie ordering across base and override entries; blocked tie/header behavior (case 86) is verified in Feature 23, route-override bucket indices (case 80) in Feature 21, and end-to-end default exception fallback for case 82 in Feature 27.
- **Acceptance criteria:**
  - Matched route overrides replace their base entry and inherit unspecified values from the parent entry, including both override unlimited values and explicit null clearing.
  - Effective order matches the documented in-place base-plus-override ordering.

### Feature 21: Stable Bucket Indices, Route-Override Bucket Scope, and Cache Key Encoding

- **Status:** Done
- **Description:** Bucket indices remain stable across unrelated configuration changes, matched route overrides use route-specific buckets, and bucket keys hash an unambiguous serialization without leaking raw identities.
- **Requirements:**
  - Stable bucket indices: a base entry uses its 1-based position in the throttler list (`1`, `2`, …); an override entry uses its parent base position plus zero-based sub-index (`1.0`, `1.1`, …).
  - Implementation code and tests treat the bucket index as an opaque stable token, not an integer.
  - Changing one base entry's override list does not renumber another base entry's buckets or other override lists.
  - A matched route override replaces its base entry and uses a route-specific bucket for that entry, including a response-only override.
  - Route-override bucket identity: the stable route name when the matched route has a non-empty name that does not contain `generated::` and does not end with `.`; otherwise `HTTP method + "|" + route URI`; if no route is available, `HTTP method + "|" + request path`. Canonicalize `HEAD` to `GET` in route identity.
  - Ignore route-cache generated names containing `generated::` and trailing-dot group prefix names such as `admin.` so cached unnamed routes keep stable URI-based route identities across cache rebuilds and independent server caches.
  - The normalized request host remains a separate bucket component so the same route override is isolated per host.
  - Two different routes that both match overrides use separate buckets even when their override values are identical.
  - An override does not consume or extend the base entry's shared budget on other routes.
  - A domain-qualified override key applies only on its host and does not make its bucket host-agnostic.
  - Base bucket key conceptual form: `route-throttler:{sha1(encode([throttler, bucket-index, host, key-strategy, identifier]))}`.
  - Route-override bucket key conceptual form: `route-throttler:{sha1(encode([throttler, bucket-index, host, route-identity, key-strategy, identifier]))}`.
  - `encode()` must be an unambiguous serialization of the component list, for example `json_encode()` or a length-prefixed sequence; never concatenate components with a raw separator before hashing.
  - Buckets must not leak raw IP addresses or user identifiers into cache keys; hash the composed signature.
- **Testing Requirements:**
  - Cover test cases 41–43, 80, 89–91, 103, and 112–113 from `spec.md` section 17.
  - Verify named throttler and stable bucket index are included in base and override buckets.
  - Verify named and unnamed route override identity, `HEAD` sharing the `GET` identity, cached unnamed route names (`generated::...`, prefixed generated names, and trailing-dot group prefix names) falling back to route URI identity, response-only override buckets, separate buckets for different routes and hosts, and that overrides do not consume base shared budgets.
  - Verify changing one override list does not renumber unrelated base-entry buckets, and cache keys do not contain raw identities or IPs.
- **Acceptance criteria:**
  - The named throttler, stable bucket index, and normalized request host are part of the cache key, and components are serialized unambiguously before hashing.
  - Route-override buckets additionally use stable route identity (canonicalizing `HEAD` to `GET` and ignoring route-cache generated and trailing-dot names) and do not consume base shared budgets.
  - Base buckets never include route identity, and raw IP addresses or user identifiers are not leaked into cache keys.

### Feature 22: Routes Resolver Extension

- **Status:** Done
- **Description:** A base entry's `routes` value may be a class or container binding implementing `RoutesResolver`, which returns a route-keyed override map for the current request using the same shape as a static `routes` map.
- **Requirements:**
  - Contract `P4scu41\RouteThrottler\Contracts\RoutesResolver` is provided by Feature 2 with `resolve(Request $request): array`.
  - A routes resolver returns the same route-keyed map as a static `routes` map, not a flat list of override entries; keys use the same route-name, `METHOD_uri`, URI, and domain-qualified forms, and each value is one override entry or a non-empty list of entries.
  - Matching uses the same key precedence as static maps, and each matched entry is merged with its parent base entry using the same inheritance rules.
  - An empty map or a map with no matching key means no override applies and the base entry is used.
  - Resolve the configured route resolver class or binding from the container at most once per request and memoize its result for that request; `resolve()` runs at most once per request and must be deterministic for the duration of the request.
  - Reject a flat list. Match first, then validate only the matched override, before checking or changing any bucket.
  - A flat list, colliding request-host keys, or an invalid matched override fail at request time with `UnexpectedValueException` naming the resolver.
  - `RoutesResolver` matched overrides must pass the same shape and validation gate as static overrides, including unknown keys, prohibition on `routes`, invalid option values, invalid `response`, and Sanctum availability for `key = sanctum`.
  - A `key = sanctum` returned by `RoutesResolver` is rejected at request time when Sanctum is unavailable, using the shared availability collaborator from Feature 8.
  - Exceptions thrown by the resolver propagate unchanged.
- **Testing Requirements:**
  - Cover test cases 26–27, 83–84, and 94 (resolver exceptions) from `spec.md` section 17.
  - Verify matching route-key maps are used with static precedence, single-entry shorthand works, empty or unmatched maps fall back to the base entry, and results are memoized across base entries.
  - Verify malformed resolver maps, colliding request-host keys, ignored unmatched items, and in the matched override unknown keys, `routes` in override entries, invalid values, invalid response classes, and unavailable Sanctum fail at request time with `UnexpectedValueException` naming the resolver.
  - Verify resolver exceptions propagate unchanged.
- **Acceptance criteria:**
  - `routes` supports a static route-key map and a `RoutesResolver` returning the same route-key map, and accepts `null` on a base entry.
  - `RoutesResolver` output is validated at request time before any bucket is used, and invalid output throws `UnexpectedValueException` naming the resolver.

## PR 5 — Multi-Limit Selection, Validation, and Default HTTP Contract

- **Features:** 23–26
- **Release outcome:** Multi-entry throttlers select the first exceeded blocking entry and longest `Retry-After`, request-time validation is integrated end to end, and allowed/blocked responses expose the default Laravel-compatible headers and status behavior.
- **Depends on:** PR 4.

### Feature 23: Multi-Limit Blocking Entry and Retry-After Selection

- **Status:** Done
- **Description:** When multiple active limits are exceeded, the throttling flow selects the first exceeded entry in effective order as the blocking entry and calculates `Retry-After` from the longest remaining lockout across all exceeded entries.
- **Requirements:**
  - Calculate `availableIn` for every exceeded entry when any active limit is exceeded.
  - Select the first exceeded entry in effective order as the blocking entry for `RequestThrottled`, `RateLimitContext`, and blocked headers `X-RateLimit-Limit`, `X-RateLimit-Remaining`, and `X-RateLimit-Reset`.
  - Ties across base and override entries follow in-place effective order.
  - Calculate the retry-after value as the maximum of `1` and the `availableIn` values across all exceeded entries, independently of the blocking entry's delay.
  - A rejected request performs no counter increments.
  - This feature supplies selection data to Feature 26 (headers), Feature 27 (custom response context), and Feature 28 (event context).
- **Testing Requirements:**
  - Cover test case 86 from `spec.md` section 17 through unit-level selection tests; also unit-test blocking-entry selection, in-place tie behavior across base and override entries, and maximum-lockout retry-after calculation including minimum `1`.
  - End-to-end blocked header assertions for cases 56–57 are verified in Feature 26 once default blocked headers are added.
- **Acceptance criteria:**
  - The blocking entry is the first exceeded entry in effective order and ties follow in-place effective order.
  - The selected retry-after value is the maximum of `1` and `availableIn` across all exceeded entries.
  - No counter increments occur on rejection.

### Feature 24: Request-Time Validation Integration

- **Status:** Done
- **Description:** Request-time validation combines the middleware parameter checks, route override matching, dynamic resolver return validation, route resolver output validation, and Sanctum availability checks implemented by earlier features.
- **Requirements:**
  - Verify the request-time checks in `spec.md` section 13.3 are enforced using the components already delivered: verify the middleware name as present/defined/matching `^[A-Za-z0-9_-]+$` (Feature 6); reject extra parameters (Feature 6); skip already-processed throttler names (Feature 29); resolve and merge route overrides and `RoutesResolver` results including domain-qualified keys (Features 19–22); resolve non-empty `sanctum` identifiers through fallback (Feature 15).
  - Every entry of the matched `RoutesResolver` override passes through the validation gate including unknown keys, prohibition on `routes`, invalid `key`, `max_attempts`, `window_seconds`, `response` values, and Sanctum availability for `key = sanctum` (Feature 22 and Features 4–5).
  - Resolver return validation: `KeyResolver::resolve()` non-empty string; `MaxAttemptsResolver::resolve()` integer `>= 1` or `MaxAttempts::Unlimited`; `WindowSecondsResolver::resolve()` integer `>= 1`; `RoutesResolver::resolve()` route-keyed map with documented keys and one entry or non-empty list per key, with an empty or unmatched map meaning no override.
  - Invalid resolver results and flat lists or invalid matched overrides returned by `RoutesResolver` throw `UnexpectedValueException` naming the resolver; invalid middleware parameters throw `InvalidArgumentException` before the route handler runs.
  - Exceptions thrown by resolvers, custom responses, or event listeners are not caught or wrapped.
  - Matched dynamic override validation occurs before any entry is checked or any bucket is changed.
- **Testing Requirements:**
  - Cover test cases 2–4, 40, 83–84, 94, 96 (middleware-name rejection), and 110 (middleware parameter failure) from `spec.md` section 17.
  - Verify invalid middleware parameters fail with `InvalidArgumentException` before the handler runs.
  - Verify `RoutesResolver` output with a flat list, colliding request-host keys, or a matched override with invalid shapes, unknown keys, a `routes` key, invalid values, invalid response classes, or unavailable Sanctum fails at request time with `UnexpectedValueException` naming the resolver before buckets change.
  - Verify empty or unmatched resolver maps and valid single-entry shorthand, plus invalid max/window/key return values, follow the documented validation rules, and thrown exceptions propagate unchanged.
- **Acceptance criteria:**
  - All request-time validation checks in `spec.md` section 13.3 hold across the integrated middleware flow.
  - Invalid middleware parameters fail before the route handler runs with `InvalidArgumentException`, and invalid resolver output throws `UnexpectedValueException` naming the resolver before buckets change.
  - Exceptions thrown by resolvers, custom responses, or event listeners propagate unchanged.

### Feature 25: Allowed Request Rate-Limit Headers and Upstream Preservation

- **Status:** Done
- **Description:** Allowed responses are returned unchanged with package rate-limit headers, except that a lower valid upstream or stacked `X-RateLimit-Remaining` header is preserved.
- **Requirements:**
  - Return the allowed response unchanged with `X-RateLimit-Limit` and `X-RateLimit-Remaining` added.
  - `X-RateLimit-Remaining` is calculated after the current request has consumed an attempt and must never be negative.
  - An upstream or stacked limit is stricter when the downstream response already contains `X-RateLimit-Remaining`, that value is a non-negative integer, and it is lower than the package would set. `X-RateLimit-Limit` and `X-RateLimit-Reset` are optional.
  - When stricter, preserve existing downstream headers and add none of the package's own headers.
  - Compare header names case-insensitively.
  - A response without `X-RateLimit-Remaining`, or with a non-numeric, negative, equal, or higher value, is not treated as stricter; the package sets its own `X-RateLimit-Limit` and `X-RateLimit-Remaining`, replacing same-name headers already present.
  - With multiple active entries, headers represent the entry with the lowest remaining value; ties use the first entry in effective order.
  - Unlimited entries never contribute rate-limit headers; if every entry is unlimited, add no rate-limit headers and leave an existing upstream header untouched.
- **Testing Requirements:**
  - Cover test cases 8, 51, 87, and 99–102 from `spec.md` section 17.
  - Verify allowed headers and remaining calculation, multi-entry lowest-remaining selection with first-effective-order ties, and all-unlimited behavior.
  - Verify a lower non-negative upstream `X-RateLimit-Remaining` is preserved case-insensitively with or without `X-RateLimit-Reset` and `X-RateLimit-Limit`, including stacked throttlers, and missing/non-numeric/negative/equal/higher remaining values are not treated as stricter.
- **Acceptance criteria:**
  - Allowed responses contain correct `X-RateLimit-Limit` and `X-RateLimit-Remaining` headers and never negative remaining values.
  - A lower valid upstream or stacked `X-RateLimit-Remaining` is preserved without requiring other rate-limit headers, and existing headers are left untouched.
  - Other upstream remaining values are replaced with package headers.
  - Multi-entry and all-unlimited success header behavior follows the documented selection rules.

### Feature 26: Blocked Request Default Response and Headers

- **Status:** Done
- **Description:** By default, rejected requests throw Laravel's `ThrottleRequestsException` with standard `429 Too Many Attempts` behavior and rate-limit headers, with no custom error envelope.
- **Requirements:**
  - By default throw `Illuminate\Http\Exceptions\ThrottleRequestsException`, letting Laravel render the standard `429 Too Many Attempts` response for HTML and JSON clients.
  - The default package behavior must not introduce a custom error envelope for `429` responses.
  - Exception headers: `X-RateLimit-Limit`, `X-RateLimit-Remaining: 0`, `Retry-After`, and `X-RateLimit-Reset`.
  - `Retry-After` is the whole number of seconds until the longest remaining lockout across all exceeded entries, with a minimum of `1`, using the selection calculation from Feature 23.
  - `X-RateLimit-Limit`, `X-RateLimit-Remaining`, and `X-RateLimit-Reset` come from the blocking entry, the first exceeded entry in effective order.
  - `X-RateLimit-Reset` is the Unix timestamp corresponding to that entry's reset time.
  - Event dispatch before throwing is added by Feature 28; standard headers merge behavior for custom responses is added by Feature 27.
- **Testing Requirements:**
  - Cover test cases 6–7 and 56–57 from `spec.md` section 17.
  - Verify the request at `max_attempts + 1` returns `429` with all four blocked headers.
  - Verify blocked header values use the blocking entry and `Retry-After` reflects the longest lockout across all exceeded entries.
  - Verify HTML and JSON clients receive Laravel's standard response without a custom error envelope.
- **Acceptance criteria:**
  - Blocked requests contain `X-RateLimit-Limit`, `X-RateLimit-Remaining: 0`, `Retry-After`, and `X-RateLimit-Reset` with blocking-entry values and longest-lockout `Retry-After`.
  - The default `429` response uses Laravel's standard behavior with no custom error envelope.

## PR 6 — Custom Responses, Events, and Idempotence

- **Features:** 27–29
- **Release outcome:** Applications can customize blocked responses with `RateLimitResponse`/`RateLimitContext`, observe rejections through queue-safe `RequestThrottled` events, and safely apply the same named throttler more than once per request.
- **Depends on:** PR 5.

### Feature 27: Custom Blocked Responses and RateLimitContext

- **Status:** Done
- **Description:** A limit entry's `response` may resolve to a class implementing `RateLimitResponse`, which renders the blocked response using a readonly `RateLimitContext` describing the blocking entry.
- **Requirements:**
  - Contract `P4scu41\RouteThrottler\Contracts\RateLimitResponse` and readonly `RateLimitContext` are provided by Feature 2.
  - `response = null` selects the default exception behavior; any other value must resolve to a `RateLimitResponse`.
  - Resolve the custom response class from the container to serve a blocked request; boot validation may resolve a container binding to verify its contract but never calls `toResponse()`.
  - For a rejected request with multiple exceeded entries, `RateLimitContext` describes only the blocking entry: `throttler` is the middleware name, `maxAttempts` is that entry's effective limit, `remaining` is `0`, `retryAfter` is seconds until that entry's window resets with a minimum of `1`, and `resetAt` is the Unix timestamp when that bucket becomes available; the response `Retry-After` header may be longer because it reflects the longest lockout across all exceeded entries.
  - Preserve the custom response body and status; do not force status `429` (returning `429` is recommended, but another status such as a redirect or challenge page is allowed).
  - Merge the standard rate-limit headers into the response only when the custom response did not already set them; explicitly set custom values win.
  - The response for a rejected request comes from the selected blocking entry; if that entry resolves to `null`, throw the default exception even when a broader definition configured a custom response.
  - A route override may select or clear a custom response class; explicit `response => null` clears inheritance.
  - Exceptions thrown by `toResponse()` propagate unchanged.
- **Testing Requirements:**
  - Cover test cases 34–38, 81–82, and 94 (`toResponse()` exceptions) from `spec.md` section 17.
  - Verify a custom response renders the blocked response, standard headers are merged, custom-set headers are not overwritten, and non-`429` status is preserved.
  - Verify a route override selects or clears a custom response, the blocking entry supplies the response when multiple entries are exceeded, and `toResponse()` exceptions propagate unchanged.
  - Verify invalid response classes fail boot with `InvalidArgumentException` and boot validation does not call `toResponse()`.
- **Acceptance criteria:**
  - Custom responses receive a populated `RateLimitContext` and control the final response body and status, while standard headers follow documented merge rules.
  - The selected blocking entry supplies the custom response, and an explicit `response => null` selects the default exception.

### Feature 28: RequestThrottled Event and Queue-Safe Contexts

- **Status:** Done
- **Description:** Every rejected request dispatches a `RequestThrottled` event exactly once with scalar readonly `RequestContext` and `RateLimitContext` payloads, before rendering or throwing the rejection response.
- **Requirements:**
  - Event `P4scu41\RouteThrottler\Events\RequestThrottled` and `RequestContext` are provided by Feature 2.
  - `method` is the HTTP method; `path` is the request path; `routeName` is the matched route's stable non-empty name, ignoring route-cache synthetic names containing `generated::` or ending with `.`, when available; and `routeUri` is the matched route URI when available.
  - `domain` is the normalized request host (lowercased `$request->getHost()`, no port, no trailing dot); `ip` is `$request->ip()` subject to Laravel's trusted-proxy configuration.
  - Dispatch exactly once for every rejected request, after contexts are built and before the custom response is rendered or the default `ThrottleRequestsException` is thrown.
  - Dispatch for both custom response and default exception paths; never dispatch for allowed requests.
  - When multiple limit entries are exceeded, dispatch one event with the blocking entry context (first exceeded entry in effective order), using the selection from Feature 23.
  - Dispatch through Laravel's event dispatcher so `Event::fake()` and listener discovery work.
  - The event must not contain the live `Illuminate\Http\Request`, route object, uploaded files, session data, models, closures, or response; all payload fields are scalar values in readonly objects so the event can be serialized safely by queued listeners.
  - The event IP is personal data; the package does not redact or hash it, and documentation must state that applications queuing or retaining events own retention and redaction.
  - Exceptions thrown by event listeners propagate unchanged.
- **Testing Requirements:**
  - Cover test cases 45–50 and 94 (listener exceptions) from `spec.md` section 17.
  - Verify the event is dispatched exactly once on rejection, not on allowed requests, and for custom response and default exception paths.
  - Verify populated `RequestContext` and blocking `RateLimitContext`, including multiple exceeded entries and first-exceeded selection, plus cached unnamed routes ignoring synthetic `generated::` and trailing-dot route names in `routeName`.
  - Verify serialization/unserialization succeeds without the live request object and listener exceptions propagate unchanged.
- **Acceptance criteria:**
  - Every rejected request dispatches `RequestThrottled` exactly once regardless of whether a custom response or default exception handles it.
  - The event payload is an independent, serializable snapshot and never retains the live HTTP request, making it safe for queued listeners.
  - The event's client IP follows Laravel's trusted-proxy configuration, and documentation states listeners own retention and redaction.

### Feature 29: Idempotent Duplicate Throttler Processing

- **Status:** Done
- **Description:** Applying the same named throttler more than once to one request processes it once, consumes at most one attempt per active entry, and can dispatch at most one event.
- **Requirements:**
  - The middleware records processed throttler names on the request for the remainder of the request lifecycle.
  - If the same throttler name has already been processed for the current request, pass the request downstream without processing it again.
  - Duplicate application consumes at most one attempt per active entry and dispatches at most one `RequestThrottled` event using the event behavior from Feature 28.
  - Different named throttlers on the same request remain independent and are each processed.
- **Testing Requirements:**
  - Cover test case 92 from `spec.md` section 17.
  - Verify duplicate application of one named throttler consumes one attempt per active entry and dispatches at most one event.
  - Verify different named throttlers on the same request remain independent.
- **Acceptance criteria:**
  - Applying the same named throttler twice to one request is idempotent and consumes at most one attempt per active entry with at most one event.

## PR 7 — Integration, Documentation, and Quality Gates

- **Features:** 30–32
- **Release outcome:** The service provider integration is verified as a whole, README and the bundled Boost skill document the complete public API, and the full Pest/Orchestra Testbench suite plus lint, static analysis, and type-coverage gates pass.
- **Depends on:** PR 6.

### Feature 30: Service Provider Wiring

- **Status:** Done
- **Description:** `RouteThrottlerServiceProvider` wires configuration merge and publishing, boot validation, middleware alias and priority registration, container-resolved `RateLimiter`, and event dispatch through Laravel's integration points.
- **Requirements:**
  - Merge `config/route-throttler.php` under `route-throttler` with the deep-merge `defaults` and replacing `throttlers` rules delivered in Feature 3.
  - Validate all static package configuration during `boot()` for every environment, including console commands, before any console-only publishing guard, using Feature 8.
  - Publish config under the `route-throttler` and `route-throttler-config` tags.
  - Register the `route-throttler` middleware alias through the router using Feature 6.
  - Register the middleware in Laravel's middleware priority list immediately after `Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests`, using Feature 13.
  - Resolve `Illuminate\Cache\RateLimiter` from the container when handling requests, using the lifecycle from Feature 11 and Feature 12.
  - Dispatch `RequestThrottled` through Laravel's event dispatcher when a request is rejected, using Feature 28.
  - The package does not need to bind resolver and response contracts unless the application wants to use interface binding keys in config.
- **Testing Requirements:**
  - Cover integration aspects of test cases 1, 58, 63, 64, 68, and 95 from `spec.md` section 17.
  - Verify provider registration wires config merge/publishing, alias registration, priority registration, limiter resolution, and event dispatch.
  - Verify boot validation runs before console publishing guards in both web and console contexts.
- **Acceptance criteria:**
  - The service provider wires config, validation, publishing, alias registration, priority registration, limiter resolution, and event dispatch as specified.
  - Boot validation executes in both web and console contexts before any console-only publishing guard.

### Feature 31: README and Boost Skill Documentation

- **Status:** Done
- **Description:** README and the bundled Boost skill document the final public API, behavior, examples, and event privacy responsibilities, delivered in the same release as the implementation.
- **Requirements:**
  - Deliver README, the bundled Boost skill, config, provider, middleware, contracts, and event in the same release and document the final public API.
  - Document the middleware alias, configuration and defaults, route overrides including domain-qualified keys and group-prefixed URIs, built-in key strategies including optional Sanctum, custom contracts, `MaxAttempts::Unlimited`, custom responses, `RequestThrottled` event, validation failures, HTTP headers, middleware priority, and Composer requirements.
  - Include examples for static route overrides, route groups, Sanctum opt-in, custom resolvers and responses, event listener usage, and middleware priority customization.
  - Document that event `RequestContext::$ip` follows Laravel's trusted-proxy configuration and that the IP is personal data not redacted or hashed by the package, so applications queuing or retaining events own retention and redaction.
- **Testing Requirements:**
  - Verify README and Boost skill examples match the final public API and documented behavior.
  - Verify documentation covers every listed public feature, example, validation failure, and event privacy responsibility.
  - Verify docs, config, provider, middleware, contracts, and event are delivered in the same release.
- **Acceptance criteria:**
  - README and the bundled Boost skill document the final public API in the same release as config, provider, middleware, contracts, and event.
  - Event IP trusted-proxy behavior and listener retention/redaction responsibility are documented.

### Feature 32: Pest and Orchestra Testbench Test Suite and Quality Gates

- **Status:** Done
- **Description:** The package is covered by a Pest and Orchestra Testbench test suite using a controllable clock and cache isolation, following the proposed test layout, with full lint, static analysis, and type coverage checks passing.
- **Requirements:**
  - Use Pest and Orchestra Testbench, consistent with the repository.
  - Cover all 110 numbered feature test cases in `spec.md` section 17.
  - Use a controllable clock such as `$this->travel()` for window-expiry tests and reset the rate limiter or use a fresh cache between tests to prevent leakage.
  - Place tests according to the proposed layout in `spec.md` section 16: feature tests for middleware, named throttlers, route overrides, custom resolvers, custom responses, throttled events, configuration validation, middleware priority, and Sanctum keys; unit tests for rate-limit configuration, value gate, and route override matcher.
  - Full test suite, static analysis, type coverage, and lint checks pass.
- **Testing Requirements:**
  - Ensure all 110 numbered cases in `spec.md` section 17 are implemented and passing, with controllable-clock and cache-reset requirements.
  - Verify test files exist for the proposed feature and unit coverage areas.
  - Verify `composer test`, `composer lint:check`, `composer analyse`, and type coverage checks pass.
- **Acceptance criteria:**
  - The full test suite covers all specified feature behaviors, including edge cases and validation failures.
  - Full test suite, static analysis, type coverage, and lint checks pass.
