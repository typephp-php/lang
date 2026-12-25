<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Util;

/**
 * Shared cross-platform POSIX/Windows path helpers.
 *
 * @internal
 */
final class PathUtil
{
    public static function isAbsolute(string $path): bool
    {
        if (str_starts_with($path, '/') || str_starts_with($path, '\\')) {
            return true;
        }

        return \strlen($path) >= 3
            && ctype_alpha($path[0])
            && $path[1] === ':'
            && ($path[2] === '/' || $path[2] === '\\');
    }

    public static function canonicalize(string $path): string
    {
        $real = realpath($path);
        $norm = str_replace('\\', '/', $real !== false ? $real : $path);

        if ($norm === '/') {
            return '/';
        }

        $trimmed = rtrim($norm, '/');

        return $trimmed !== '' ? $trimmed : '/';
    }

    public static function resolveProjectPath(string $entry, string $projectRoot): string
    {
        $norm = str_replace('\\', '/', trim($entry));
        if ($norm !== '/') {
            $norm = rtrim($norm, '/');
        }

        if (self::isAbsolute($norm)) {
            return $norm;
        }

        $normRoot = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $rel = ltrim($norm, '/');

        return $rel === '' ? ($normRoot !== '' ? $normRoot : '/') : ($normRoot . '/' . $rel);
    }

    public static function resolveBridgePath(?string $override, string $projectRoot, string $defaultBridgePath): string
    {
        if ($override === null || trim($override) === '') {
            return $defaultBridgePath;
        }

        return self::resolveProjectPath($override, $projectRoot);
    }

    public static function pathsEqual(string $a, string $b): bool
    {
        $normA = str_replace('\\', '/', $a);
        $normB = str_replace('\\', '/', $b);

        if ($normA !== '/') {
            $normA = rtrim($normA, '/');
        }
        if ($normB !== '/') {
            $normB = rtrim($normB, '/');
        }

        if (\DIRECTORY_SEPARATOR === '\\' || self::isWindowsDrivePath($normA) || self::isWindowsDrivePath($normB)) {
            return strtolower($normA) === strtolower($normB);
        }

        return $normA === $normB;
    }

    private static function isWindowsDrivePath(string $normPath): bool
    {
        return \strlen($normPath) >= 2 && ctype_alpha($normPath[0]) && $normPath[1] === ':';
    }
}
