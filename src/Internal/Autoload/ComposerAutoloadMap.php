<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Autoload;

use Composer\Autoload\ClassLoader;
use TypePHP\Internal\Util\Config as TypePHPConfig;

/**
 * Resolves `.tphp` class files from Composer's active PSR-4 `ClassLoader` mappings
 * (preferring `.php` when present) and `composer.json` `autoload.classmap` / `autoload-dev.classmap`.
 *
 * @internal
 */
final class ComposerAutoloadMap
{
    /**
     * Manually registered PSR-4 prefixes (primarily for custom roots and tests).
     *
     * @var array<string, list<string>>
     */
    private static array $extraPsr4 = [];

    /**
     * Manually registered fallback PSR-4 directories.
     *
     * @var list<string>
     */
    private static array $extraFallbackPsr4 = [];

    /**
     * Manually registered classmap file/directory paths.
     *
     * @var list<string>
     */
    private static array $extraClassMapPaths = [];

    private static ?string $projectRootOverride = null;

    /**
     * @var array<string, list<string>>
     */
    private static array $composerClassMapPathsCache = [];

    public static function reset(): void
    {
        self::$extraPsr4 = [];
        self::$extraFallbackPsr4 = [];
        self::$extraClassMapPaths = [];
        self::$projectRootOverride = null;
        self::$composerClassMapPathsCache = [];
        ClassMapScanner::reset();
    }

    public static function setProjectRoot(?string $projectRoot): void
    {
        self::$projectRootOverride = $projectRoot !== null && $projectRoot !== ''
            ? rtrim(str_replace('\\', '/', $projectRoot), '/')
            : null;
        self::$composerClassMapPathsCache = [];
    }

    public static function addPsr4(string $prefix, string $directory): void
    {
        $normDir = rtrim(str_replace('\\', '/', $directory), '/');
        if ($normDir === '') {
            return;
        }

        $trimmed = trim($prefix, '\\');
        if ($trimmed === '') {
            if (! \in_array($normDir, self::$extraFallbackPsr4, true)) {
                self::$extraFallbackPsr4[] = $normDir;
            }

            return;
        }

        $normPrefix = $trimmed . '\\';
        $dirs = self::$extraPsr4[$normPrefix] ?? [];
        if (! \in_array($normDir, $dirs, true)) {
            $dirs[] = $normDir;
            self::$extraPsr4[$normPrefix] = $dirs;
        }
    }

    public static function addClassMapPath(string $path): void
    {
        $norm = rtrim(str_replace('\\', '/', $path), '/');
        if ($norm !== '' && ! \in_array($norm, self::$extraClassMapPaths, true)) {
            self::$extraClassMapPaths[] = $norm;
        }
    }

    /**
     * Finds the `.tphp` file defining `$fqcn`, checking PSR-4 prefixes, fallback PSR-4 dirs,
     * and scanned classmap entries (always deferring to `.php` when a side-by-side `.php` exists).
     */
    public static function findFile(string $fqcn): ?string
    {
        $fqcn = ltrim($fqcn, '\\');
        if ($fqcn === '') {
            return null;
        }

        $psr4 = self::collectPsr4Prefixes();
        foreach ($psr4 as $prefix => $dirs) {
            if (! str_starts_with($fqcn, $prefix)) {
                continue;
            }

            $relative = str_replace('\\', '/', substr($fqcn, \strlen($prefix)));
            foreach ($dirs as $dir) {
                $base = rtrim(str_replace('\\', '/', $dir), '/') . '/' . $relative;
                if (is_file($base . '.php')) {
                    return null;
                }
                if (is_file($base . '.tphp')) {
                    $real = realpath($base . '.tphp');

                    return str_replace('\\', '/', $real !== false ? $real : ($base . '.tphp'));
                }
            }
        }

        $relativeFull = str_replace('\\', '/', $fqcn);
        foreach (self::collectFallbackPsr4Dirs() as $dir) {
            $base = rtrim(str_replace('\\', '/', $dir), '/') . '/' . $relativeFull;
            if (is_file($base . '.php')) {
                return null;
            }
            if (is_file($base . '.tphp')) {
                $real = realpath($base . '.tphp');

                return str_replace('\\', '/', $real !== false ? $real : ($base . '.tphp'));
            }
        }

        $lowerFqcn = strtolower($fqcn);
        foreach (self::collectClassMapPaths() as $scanTarget) {
            $scanned = ClassMapScanner::scanPath($scanTarget);
            if (isset($scanned[$lowerFqcn])) {
                $tphpFile = $scanned[$lowerFqcn];
                if (str_ends_with(strtolower($tphpFile), '.tphp')) {
                    $siblingPhp = substr($tphpFile, 0, -5) . '.php';
                    if (is_file($siblingPhp)) {
                        return null;
                    }
                }

                return $tphpFile;
            }
        }

        return null;
    }

    /**
     * Resolves a `.tphp` file when Composer's optimized classmap holds a stale entry
     * pointing to a `.php` file that was renamed to `.tphp` (before `composer dump-autoload`).
     */
    public static function findStaleClassMapTphpFile(string $fqcn): ?string
    {
        $fqcn = ltrim($fqcn, '\\');
        if ($fqcn === '') {
            return null;
        }

        foreach (self::getComposerLoaders() as $loader) {
            $classMap = $loader->getClassMap();
            if (! isset($classMap[$fqcn])) {
                continue;
            }

            $mapped = $classMap[$fqcn];
            if (is_file($mapped)) {
                return null;
            }

            if (str_ends_with(strtolower($mapped), '.php')) {
                $tphpSibling = substr($mapped, 0, -4) . '.tphp';
                if (is_file($tphpSibling)) {
                    $real = realpath($tphpSibling);

                    return str_replace('\\', '/', $real !== false ? $real : $tphpSibling);
                }
            }

            return self::findFile($fqcn);
        }

        return null;
    }

    /**
     * @return array<string, list<string>>
     */
    private static function collectPsr4Prefixes(): array
    {
        /** @var array<string, list<string>> $merged */
        $merged = self::$extraPsr4;

        foreach (self::getComposerLoaders() as $loader) {
            foreach ($loader->getPrefixesPsr4() as $prefix => $dirs) {
                $existing = $merged[$prefix] ?? [];
                foreach ($dirs as $dir) {
                    if (\is_string($dir) && ! \in_array($dir, $existing, true)) {
                        $existing[] = $dir;
                    }
                }
                $merged[$prefix] = $existing;
            }
        }

        uksort($merged, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));

        return $merged;
    }

    /**
     * @return list<string>
     */
    private static function collectFallbackPsr4Dirs(): array
    {
        $dirs = self::$extraFallbackPsr4;

        foreach (self::getComposerLoaders() as $loader) {
            foreach ($loader->getFallbackDirsPsr4() as $dir) {
                if (\is_string($dir) && ! \in_array($dir, $dirs, true)) {
                    $dirs[] = $dir;
                }
            }
        }

        return $dirs;
    }

    /**
     * @return list<string>
     */
    private static function collectClassMapPaths(): array
    {
        $paths = self::$extraClassMapPaths;
        $projectRoot = self::$projectRootOverride ?? rtrim(str_replace('\\', '/', TypePHPConfig::getProjectRoot()), '/');

        if (! isset(self::$composerClassMapPathsCache[$projectRoot])) {
            self::$composerClassMapPathsCache[$projectRoot] = self::readComposerJsonClassMapPaths($projectRoot);
        }

        foreach (self::$composerClassMapPathsCache[$projectRoot] as $path) {
            if (! \in_array($path, $paths, true)) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * @return list<string>
     */
    private static function readComposerJsonClassMapPaths(string $projectRoot): array
    {
        $composerFile = $projectRoot . '/composer.json';
        if (! is_file($composerFile)) {
            return [];
        }

        $raw = @file_get_contents($composerFile);
        if ($raw === false || ! str_contains($raw, 'classmap')) {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (! \is_array($decoded)) {
            return [];
        }

        /** @var list<string> $resolved */
        $resolved = [];

        foreach (['autoload', 'autoload-dev'] as $section) {
            $sectionData = $decoded[$section] ?? null;
            if (! \is_array($sectionData)) {
                continue;
            }

            $classmap = $sectionData['classmap'] ?? null;
            if (! \is_array($classmap)) {
                continue;
            }

            foreach ($classmap as $entry) {
                if (! \is_string($entry) || trim($entry) === '') {
                    continue;
                }

                $normEntry = str_replace('\\', '/', trim($entry));
                $isAbs = str_starts_with($normEntry, '/') || preg_match('#^[a-zA-Z]:/#', $normEntry) === 1;
                $full = $isAbs ? $normEntry : ($projectRoot . '/' . ltrim($normEntry, '/'));
                $full = rtrim($full, '/');

                if (! \in_array($full, $resolved, true)) {
                    $resolved[] = $full;
                }
            }
        }

        return $resolved;
    }

    /**
     * @return list<ClassLoader>
     */
    private static function getComposerLoaders(): array
    {
        /** @var list<ClassLoader> $loaders */
        $loaders = [];

        if (class_exists(ClassLoader::class, false)) {
            foreach (ClassLoader::getRegisteredLoaders() as $loader) {
                $loaders[] = $loader;
            }
        }

        foreach (spl_autoload_functions() as $autoloader) {
            if (\is_array($autoloader) && $autoloader[0] instanceof ClassLoader && ! \in_array($autoloader[0], $loaders, true)) {
                $loaders[] = $autoloader[0];
            }
        }

        return $loaders;
    }
}
