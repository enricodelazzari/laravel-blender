<?php

declare(strict_types=1);

namespace Maize\Blender\Support;

use Maize\Blender\Exceptions\InvalidConfiguration;

/**
 * Typed access to configuration values (and other loosely typed option arrays).
 *
 * Values coming from env() are often strings ("600", "true", ""), so numeric and
 * boolean strings are accepted; anything else of the wrong type throws instead
 * of being silently cast.
 *
 * @internal
 */
final class ConfigValue
{
    /**
     * @param  array<array-key, mixed>  $values
     */
    public static function string(array $values, string $key, string $default): string
    {
        $value = $values[$key] ?? null;

        return match (true) {
            $value === null, $value === '' => $default,
            is_string($value) => $value,
            default => throw InvalidConfiguration::forKey($key, 'a string', $value),
        };
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    public static function nullableString(array $values, string $key): ?string
    {
        $value = $values[$key] ?? null;

        return match (true) {
            $value === null, $value === '' => null,
            is_string($value) => $value,
            default => throw InvalidConfiguration::forKey($key, 'a string or null', $value),
        };
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    public static function nullableInt(array $values, string $key): ?int
    {
        $value = $values[$key] ?? null;

        return match (true) {
            $value === null, $value === '' => null,
            is_int($value) => $value,
            is_string($value) && preg_match('/^-?\d+$/', $value) === 1 => (int) $value,
            default => throw InvalidConfiguration::forKey($key, 'an integer or null', $value),
        };
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    public static function int(array $values, string $key, int $default): int
    {
        return self::nullableInt($values, $key) ?? $default;
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    public static function nullableFloat(array $values, string $key): ?float
    {
        $value = $values[$key] ?? null;

        return match (true) {
            $value === null, $value === '' => null,
            is_int($value), is_float($value) && is_finite($value) => (float) $value,
            is_string($value) && is_numeric($value) && is_finite((float) $value) => (float) $value,
            default => throw InvalidConfiguration::forKey($key, 'a number or null', $value),
        };
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    public static function float(array $values, string $key, float $default): float
    {
        return self::nullableFloat($values, $key) ?? $default;
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    public static function nullableBool(array $values, string $key): ?bool
    {
        $value = $values[$key] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_string($value)) {
            $bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ($bool !== null) {
                return $bool;
            }
        }

        throw InvalidConfiguration::forKey($key, 'a boolean or null', $value);
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    public static function bool(array $values, string $key, bool $default): bool
    {
        return self::nullableBool($values, $key) ?? $default;
    }

    /**
     * Environment variables: a map of names to string values (false unsets a variable).
     *
     * @param  array<array-key, mixed>  $values
     * @return array<string, string|false>
     */
    public static function environment(array $values, string $key): array
    {
        $value = $values[$key] ?? [];

        if (! is_array($value)) {
            throw InvalidConfiguration::forKey($key, 'an array of environment variables', $value);
        }

        $environment = [];

        foreach ($value as $name => $variable) {
            if (! is_string($name) || ! (is_string($variable) || $variable === false || is_int($variable))) {
                throw InvalidConfiguration::forKey("{$key}.{$name}", 'a string', $variable);
            }

            $environment[$name] = is_int($variable) ? (string) $variable : $variable;
        }

        return $environment;
    }

    /**
     * Keep only the string keys of an array (e.g. the `blender` config repository value).
     *
     * @return array<string, mixed>
     */
    public static function stringKeyed(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_filter($value, is_string(...), ARRAY_FILTER_USE_KEY);
    }
}
