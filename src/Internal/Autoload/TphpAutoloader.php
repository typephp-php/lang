<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Autoload;

/**
 * Registers `.tphp` autoloading with PHP (`spl_autoload_register`) and exposes `findFile()`
 * for `TypePHP::registerClassLocator()` so cross-file `import type` and templates resolve cleanly.
 *
 * @internal
 */
final class TphpAutoloader
{
    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }

        spl_autoload_register([self::class, 'loadClass']);
        self::$registered = true;
    }

    public static function unregister(): void
    {
        if (! self::$registered) {
            return;
        }

        spl_autoload_unregister([self::class, 'loadClass']);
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
