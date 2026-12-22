<?php

declare(strict_types=1);

namespace Lapis\Mcp;

use function array_key_exists;
use function array_values;
use function is_array;
use function is_bool;
use function is_int;
use function is_numeric;
use function is_string;
use function max;
use function min;
use function trim;

/**
 * Typed argument helpers for MCP tool handlers. Every mismatch throws
 * `McpException::tool(...)` so the model gets a clear, actionable message.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity typed JSON Schema argument validation helpers.
final class McpArgs
{
    /**
     * Required non-empty string argument.
     *
     * @param array<string, mixed> $args
     * @throws McpException when the argument is missing or blank
     */
    public static function requiredString(array $args, string $key): string
    {
        $value = self::optionalString($args, $key);

        if (null === $value || '' === trim($value)) {
            throw McpException::tool("Missing required string argument '{$key}'.");
        }

        return trim($value);
    }

    /**
     * Optional string argument (returns null when omitted or null).
     *
     * @param array<string, mixed> $args
     * @throws McpException when the value is not a string
     */
    public static function optionalString(array $args, string $key): ?string
    {
        if (! array_key_exists($key, $args) || null === $args[$key]) {
            return null;
        }

        if (! is_string($args[$key])) {
            throw McpException::tool("Argument '{$key}' must be a string.");
        }

        return $args[$key];
    }

    /**
     * Optional integer clamped to [$min, $max].
     *
     * @param array<string, mixed> $args
     * @throws McpException when the value is not numeric
     */
    public static function int(array $args, string $key, int $default, int $min = 0, int $max = 500): int
    {
        if (! array_key_exists($key, $args) || null === $args[$key]) {
            return $default;
        }

        if (! is_int($args[$key]) && ! is_numeric($args[$key])) {
            throw McpException::tool("Argument '{$key}' must be an integer.");
        }

        return max($min, min($max, (int) $args[$key]));
    }

    /**
     * Required positive integer argument.
     *
     * @param array<string, mixed> $args
     * @throws McpException when the argument is missing or not numeric
     */
    public static function requiredInt(array $args, string $key): int
    {
        if (! array_key_exists($key, $args) || ! is_int($args[$key]) && ! is_numeric($args[$key])) {
            throw McpException::tool("Missing required integer argument '{$key}'.");
        }

        return (int) $args[$key];
    }

    /**
     * Optional boolean argument.
     *
     * @param array<string, mixed> $args
     * @throws McpException when the value is not a boolean
     */
    public static function bool(array $args, string $key, bool $default = false): bool
    {
        if (! array_key_exists($key, $args) || null === $args[$key]) {
            return $default;
        }

        if (! is_bool($args[$key])) {
            throw McpException::tool("Argument '{$key}' must be a boolean.");
        }

        return $args[$key];
    }

    /**
     * Optional associative array (object) argument.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws McpException when the value is not an object
     */
    public static function map(array $args, string $key): array
    {
        if (! array_key_exists($key, $args) || null === $args[$key]) {
            return [];
        }

        if (! is_array($args[$key])) {
            throw McpException::tool("Argument '{$key}' must be an object.");
        }

        /** @var array<string, mixed> */
        return $args[$key];
    }

    /**
     * Optional list of non-empty strings.
     *
     * @param array<string, mixed> $args
     * @return list<string>
     * @throws McpException when the value is not a string array
     */
    public static function stringList(array $args, string $key): array
    {
        if (! array_key_exists($key, $args) || null === $args[$key]) {
            return [];
        }

        if (! is_array($args[$key])) {
            throw McpException::tool("Argument '{$key}' must be an array of strings.");
        }

        $result = [];

        /** @var mixed $item */
        foreach ($args[$key] as $item) {
            if (! is_string($item) || '' === trim($item)) {
                throw McpException::tool("Every item in '{$key}' must be a non-empty string.");
            }

            $result[] = trim($item);
        }

        return array_values($result);
    }
}
