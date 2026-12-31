<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Formatter;

/**
 * Process-local mtime-keyed cache for `FormatOptions::forProjectRoot()`.
 *
 * Kept in a dedicated helper so `FormatOptions` can be a readonly class.
 *
 * @internal
 */
final class FormatOptionsCache
{
    /**
     * @var array<string, array{
     *     mtime: int,
     *     options: FormatOptions,
     *     explicitIndentSize: bool,
     *     explicitUseTabs: bool
     * }>
     */
    private static array $entries = [];

    /**
     * @return array{
     *     mtime: int,
     *     options: FormatOptions,
     *     explicitIndentSize: bool,
     *     explicitUseTabs: bool
     * }|null
     */
    public static function get(string $normRoot): ?array
    {
        return self::$entries[$normRoot] ?? null;
    }

    /**
     * @param array{
     *     mtime: int,
     *     options: FormatOptions,
     *     explicitIndentSize: bool,
     *     explicitUseTabs: bool
     * } $entry
     */
    public static function set(string $normRoot, array $entry): void
    {
        self::$entries[$normRoot] = $entry;
    }

    public static function clear(): void
    {
        self::$entries = [];
    }
}
