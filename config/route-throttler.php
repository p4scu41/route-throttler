<?php

declare(strict_types=1);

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
         * Integer >= 1, MaxAttempts::Unlimited, a positive integer string
         * matching ^[1-9][0-9]*$, or a class-string/container binding
         * implementing MaxAttemptsResolver. The string "unlimited" (for
         * example from an environment variable) is normalized to
         * MaxAttempts::Unlimited.
         */
        'max_attempts' => env('ROUTE_THROTTLER_MAX_ATTEMPTS', 60),

        /*
         * Integer >= 1, a positive integer string matching ^[1-9][0-9]*$,
         * or a class-string/container binding implementing
         * WindowSecondsResolver.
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
     * Base entries share their budget across routes on the same request host;
     * finite route overrides use route-specific buckets.
     *
     * Example:
     *
     * 'throttlers' => [
     *     'login' => [
     *         'max_attempts' => 3,
     *     ],
     *     'registration' => [
     *         'max_attempts' => 5,
     *         'window_seconds' => 120,
     *     ],
     *     'health' => [
     *         'max_attempts' => \P4scu41\RouteThrottler\Support\MaxAttempts::Unlimited,
     *     ],
     *     'api' => [
     *         // Multiple entries: a request must pass all of them.
     *         [
     *             'max_attempts' => 60,
     *             'window_seconds' => 60,
     *         ],
     *         [
     *             'key' => 'user',
     *             'max_attempts' => 1000,
     *             'window_seconds' => 3600,
     *         ],
     *     ],
     *     'admin' => [
     *         'key' => 'user',
     *         'max_attempts' => 100,
     *         'window_seconds' => 60,
     *         'routes' => [
     *             'admin.users.index' => [
     *                 [
     *                     'max_attempts' => 120,
     *                 ],
     *             ],
     *             'admin.users.show' => [
     *                 [
     *                     'max_attempts' => \P4scu41\RouteThrottler\Support\MaxAttempts::Unlimited,
     *                 ],
     *             ],
     *             'POST_users' => [
     *                 [
     *                     'max_attempts' => 3,
     *                     'window_seconds' => 60,
     *                 ],
     *             ],
     *         ],
     *     ],
     * ],
     */
    'throttlers' => [],
];
