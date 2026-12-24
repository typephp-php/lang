<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Autoload;

use Closure;

/**
 * Registers `.tphp` autoloading with PHP (`spl_autoload_register`) and exposes `findFile()`
 * for `TypePHP::registerClassLocator()` so cross-file `import type` and templates resolve cleanly.
 *
 * @internal
 */
final class TphpAutoloader
{
    private static bool $registered = false;

    private static bool $loadingStale = false;

    /**
     * @var (Closure(string): void)|null
     */
    private static ?Closure $staleClassMapCallback = null;

    /**
     * @var (Closure(string): void)|null
     */
    private static ?Closure $autoloadCallback = null;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }

        class_exists(ComposerAutoloadMap::class);

        self::$staleClassMapCallback = static function (string $fqcn): void {
            self::loadStaleClassMapClass($fqcn);
        };
        spl_autoload_register(self::$staleClassMapCallback, prepend: true);

        self::$autoloadCallback = static function (string $fqcn): void {
            self::loadClass($fqcn);
        };
        spl_autoload_register(self::$autoloadCallback);
        self::$registered = true;
    }

    public static function unregister(): void
    {
        if (! self::$registered) {
            return;
        }

        if (self::$staleClassMapCallback !== null) {
            spl_autoload_unregister(self::$staleClassMapCallback);
            self::$staleClassMapCallback = null;
        }
        if (self::$autoloadCallback !== null) {
            spl_autoload_unregister(self::$autoloadCallback);
            self::$autoloadCallback = null;
        }
        self::$registered = false;
    }

    public static function isRegistered(): bool
    {
        return self::$registered;
    }

    public static function findFile(string $fqcn): ?string
    {
        return ComposerAutoloadMap::findFile($fqcn);
    }

    public static function loadClass(string $fqcn): void
    {
        $file = self::findFile($fqcn);
        if ($file !== null && is_file($file)) {
            require_once $file;
        }
    }

    private static function loadStaleClassMapClass(string $fqcn): void
    {
        if (self::$loadingStale) {
            return;
        }

        self::$loadingStale = true;

        try {
            $file = ComposerAutoloadMap::findStaleClassMapTphpFile($fqcn);
        } finally {
            self::$loadingStale = false;
        }

        if ($file !== null && is_file($file)) {
            require_once $file;
        }
    }

    public static function addPsr4(string $prefix, string $directory): void
    {
        ComposerAutoloadMap::addPsr4($prefix, $directory);
    }

    public static function addClassMapPath(string $path): void
    {
        ComposerAutoloadMap::addClassMapPath($path);
    }

    public static function setProjectRoot(?string $projectRoot): void
    {
        ComposerAutoloadMap::setProjectRoot($projectRoot);
    }

    public static function reset(): void
    {
        ComposerAutoloadMap::reset();
    }
}
