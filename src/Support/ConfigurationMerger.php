<?php

declare(strict_types=1);

namespace P4scu41\RouteThrottler\Support;

final class ConfigurationMerger
{
    public const array PACKAGE_DEFAULTS = [
        'key' => 'ip',
        'max_attempts' => 60,
        'window_seconds' => 60,
        'response' => null,
    ];

    /**
     * Merge the package configuration with the application configuration.
     *
     * @param  array<string, mixed>  $package
     */
    public function merge(array $package, mixed $application): mixed
    {
        if (! is_array($application)) {
            return $application;
        }

        $merged = $application;

        $packageDefaults = is_array($package['defaults'] ?? null)
            ? $package['defaults']
            : self::PACKAGE_DEFAULTS;

        if (array_key_exists('defaults', $application)) {
            $applicationDefaults = $application['defaults'];

            $merged['defaults'] = is_array($applicationDefaults)
                ? array_replace($packageDefaults, $applicationDefaults)
                : $applicationDefaults;
        } else {
            $merged['defaults'] = $packageDefaults;
        }

        if (array_key_exists('throttlers', $application)) {
            $merged['throttlers'] = $application['throttlers'];
        } else {
            $merged['throttlers'] = $package['throttlers'] ?? [];
        }

        return $merged;
    }
}
