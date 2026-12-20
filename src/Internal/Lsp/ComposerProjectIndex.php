<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Lsp;

use Composer\Autoload\ClassLoader;
use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use TypePHP\Lang\Internal\Autoload\ClassMapScanner;
use TypePHP\Lang\Internal\Autoload\TphpAutoloader;

/**
 * Shared mtime-cached autoload index reading both `$projectRoot/composer.json`
 * and `$projectRoot/vendor/composer/installed.json` (pure JSON, 100% regex-free).
 *
 * @phpstan-type ComposerIndex array{
 *     mtimeKey: string,
 *     psr4: array<string, list<string>>,
 *     fallback: list<string>,
 *     classmap: list<string>,
 *     files: list<string>,
 *     projectPsr4Dirs: list<string>,
 *     projectClassmapPaths: list<string>,
 *     projectFiles: list<string>
 * }
 *
 * @internal
 */
final class ComposerProjectIndex
{
    private const SKIP_DIRS = [
        '.git' => true,
        'vendor' => true,
        'node_modules' => true,
        'build' => true,
        'dist' => true,
        'storage' => true,
        'var' => true,
        'cache' => true,
        '.idea' => true,
        '.vscode' => true,
    ];

    /**
     * @var array<string, ComposerIndex>
     */
    private static array $cache = [];

    public static function reset(): void
    {
        self::$cache = [];
    }

    /**
     * @return ComposerIndex
     */
    public static function get(string $projectRoot): array
    {
        $normRoot = UriMapper::normalizePath($projectRoot);
        $composerFile = $normRoot . '/composer.json';
        $installedFile = $normRoot . '/vendor/composer/installed.json';

        clearstatcache(true, $composerFile);
        clearstatcache(true, $installedFile);
        $cMtime = is_file($composerFile) ? (@filemtime($composerFile) ?: 0) : -1;
        $iMtime = is_file($installedFile) ? (@filemtime($installedFile) ?: 0) : -1;
        $mtimeKey = $cMtime . ':' . $iMtime;

        if (isset(self::$cache[$normRoot]) && self::$cache[$normRoot]['mtimeKey'] === $mtimeKey) {
            return self::$cache[$normRoot];
        }

        /** @var array<string, list<string>> $psr4 */
        $psr4 = [];
        /** @var list<string> $fallback */
        $fallback = [];
        /** @var list<string> $classmap */
        $classmap = [];
        /** @var list<string> $files */
        $files = [];

        /** @var list<string> $projectPsr4Dirs */
        $projectPsr4Dirs = [];
        /** @var list<string> $projectClassmapPaths */
        $projectClassmapPaths = [];
        /** @var list<string> $projectFiles */
        $projectFiles = [];

        if (is_file($composerFile)) {
            $raw = @file_get_contents($composerFile);
            $decoded = \is_string($raw) ? json_decode($raw, true) : null;
            if (\is_array($decoded)) {
                foreach (['autoload', 'autoload-dev'] as $section) {
                    $sectionData = $decoded[$section] ?? null;
                    if (\is_array($sectionData)) {
                        self::mergeAutoloadSection(
                            $normRoot,
                            $sectionData,
                            $psr4,
                            $fallback,
                            $classmap,
                            $files,
                            $projectPsr4Dirs,
                            $projectClassmapPaths,
                            $projectFiles,
                        );
                    }
                }
            }
        }

        if (is_file($installedFile)) {
            $raw = @file_get_contents($installedFile);
            $decoded = \is_string($raw) ? json_decode($raw, true) : null;
            $packages = null;
            if (\is_array($decoded)) {
                $packages = \is_array($decoded['packages'] ?? null) ? $decoded['packages'] : $decoded;
            }
            if (\is_array($packages)) {
                $vendorComposerDir = $normRoot . '/vendor/composer';
                foreach ($packages as $pkg) {
                    if (! \is_array($pkg)) {
                        continue;
                    }
                    $autoload = $pkg['autoload'] ?? null;
                    if (! \is_array($autoload)) {
                        continue;
                    }
                    $pkgDir = null;
                    if (\is_string($pkg['install-path'] ?? null) && trim($pkg['install-path']) !== '') {
                        $candidate = $vendorComposerDir . '/' . str_replace('\\', '/', trim($pkg['install-path']));
                        $realPkg = realpath($candidate);
                        $pkgDir = UriMapper::normalizePath($realPkg !== false ? $realPkg : $candidate);
                    } elseif (\is_string($pkg['name'] ?? null) && trim($pkg['name']) !== '') {
                        $pkgDir = $normRoot . '/vendor/' . trim($pkg['name']);
                    }

                    if ($pkgDir !== null && is_dir($pkgDir)) {
                        self::mergeAutoloadSection($pkgDir, $autoload, $psr4, $fallback, $classmap, $files);
                    }
                }
            }
        }

        uksort($psr4, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));

        return self::$cache[$normRoot] = [
            'mtimeKey' => $mtimeKey,
            'psr4' => $psr4,
            'fallback' => $fallback,
            'classmap' => $classmap,
            'files' => $files,
            'projectPsr4Dirs' => $projectPsr4Dirs,
            'projectClassmapPaths' => $projectClassmapPaths,
            'projectFiles' => $projectFiles,
        ];
    }

    /**
     * Locates the `.tphp` (preferred) or `.php` file declaring `$fqcn` using project + vendor
     * `installed.json` mappings, `TphpAutoloader`, and active Composer `ClassLoader`s.
     */
    public static function locateClassFile(string $fqcn, ?string $projectRoot): ?string
    {
        $clean = ltrim($fqcn, '\\');
        if ($clean === '') {
            return null;
        }

        if ($projectRoot !== null && $projectRoot !== '') {
            $composer = self::get($projectRoot);
            $relative = str_replace('\\', '/', $clean);

            foreach ($composer['psr4'] as $prefix => $dirs) {
                if (! str_starts_with($clean, $prefix)) {
                    continue;
                }
                $relSub = str_replace('\\', '/', substr($clean, \strlen($prefix)));
                foreach ($dirs as $dir) {
                    $base = $dir . '/' . $relSub;
                    if (is_file($base . '.tphp')) {
                        return $base . '.tphp';
                    }
                    if (is_file($base . '.php')) {
                        return $base . '.php';
                    }
                }
            }

            foreach ($composer['fallback'] as $dir) {
                $base = $dir . '/' . $relative;
                if (is_file($base . '.tphp')) {
                    return $base . '.tphp';
                }
                if (is_file($base . '.php')) {
                    return $base . '.php';
                }
            }

            $lowerFqcn = strtolower($clean);
            foreach ($composer['classmap'] as $scanTarget) {
                $tphpMap = ClassMapScanner::scanPath($scanTarget);
                if (isset($tphpMap[$lowerFqcn])) {
                    return $tphpMap[$lowerFqcn];
                }
            }
        }

        $tphpFile = TphpAutoloader::findFile($clean);
        if ($tphpFile !== null && is_file($tphpFile)) {
            return $tphpFile;
        }

        foreach (spl_autoload_functions() as $autoloader) {
            if (\is_array($autoloader) && $autoloader[0] instanceof ClassLoader) {
                $phpFile = $autoloader[0]->findFile($clean);
                if (\is_string($phpFile) && $phpFile !== '' && is_file($phpFile)) {
                    return $phpFile;
                }
            }
        }

        return null;
    }

    /**
     * Returns all autoloaded `files` entries across the project and `vendor/composer/installed.json`.
     *
     * @return list<string>
     */
    public static function listAutoloadFiles(string $projectRoot): array
    {
        if ($projectRoot === '') {
            return [];
        }

        return self::get($projectRoot)['files'];
    }

    /**
     * Lists project-owned `.tphp` and `.php` files configured under `composer.json`
     * `autoload` / `autoload-dev` (never crawls `vendor/`).
     *
     * @return list<string>
     */
    public static function listProjectSourceFiles(string $projectRoot): array
    {
        if ($projectRoot === '') {
            return [];
        }

        $index = self::get($projectRoot);
        /** @var array<string, true> $seen */
        $seen = [];
        /** @var list<string> $files */
        $files = [];

        foreach ($index['projectFiles'] as $file) {
            $norm = UriMapper::normalizePath($file);
            if (! isset($seen[$norm]) && is_file($norm)) {
                $seen[$norm] = true;
                $files[] = $norm;
            }
        }

        $targets = [...$index['projectPsr4Dirs'], ...$index['projectClassmapPaths']];
        foreach ($targets as $target) {
            if (is_file($target)) {
                $ext = strtolower(pathinfo($target, PATHINFO_EXTENSION));
                if ($ext === 'tphp' || $ext === 'php') {
                    $norm = UriMapper::normalizePath($target);
                    if (! isset($seen[$norm])) {
                        $seen[$norm] = true;
                        $files[] = $norm;
                    }
                }

                continue;
            }

            if (! is_dir($target)) {
                continue;
            }

            $dirIter = new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS);
            $filterIter = new RecursiveCallbackFilterIterator(
                $dirIter,
                static function (mixed $current): bool {
                    if (! ($current instanceof SplFileInfo)) {
                        return false;
                    }
                    if ($current->isDir()) {
                        return ! isset(self::SKIP_DIRS[$current->getFilename()]);
                    }

                    $ext = strtolower($current->getExtension());

                    return $ext === 'tphp' || $ext === 'php';
                },
            );

            foreach (new RecursiveIteratorIterator($filterIter) as $fileInfo) {
                if (! ($fileInfo instanceof SplFileInfo) || ! $fileInfo->isFile()) {
                    continue;
                }
                $real = $fileInfo->getRealPath();
                $norm = UriMapper::normalizePath($real !== false ? $real : $fileInfo->getPathname());
                if (! isset($seen[$norm])) {
                    $seen[$norm] = true;
                    $files[] = $norm;
                }
            }
        }

        sort($files);

        return $files;
    }

    /**
     * @param array<mixed, mixed> $section
     * @param array<string, list<string>> $psr4
     * @param list<string> $fallback
     * @param list<string> $classmap
     * @param list<string> $files
     * @param list<string> $projectPsr4Dirs
     * @param list<string> $projectClassmapPaths
     * @param list<string> $projectFiles
     */
    private static function mergeAutoloadSection(
        string $baseDir,
        array $section,
        array &$psr4,
        array &$fallback,
        array &$classmap,
        array &$files,
        array &$projectPsr4Dirs = [],
        array &$projectClassmapPaths = [],
        array &$projectFiles = [],
    ): void {
        $rawPsr4 = $section['psr-4'] ?? null;
        if (\is_array($rawPsr4)) {
            foreach ($rawPsr4 as $prefix => $paths) {
                if (! \is_string($prefix)) {
                    continue;
                }
                $pathList = \is_array($paths) ? $paths : [$paths];
                foreach ($pathList as $p) {
                    if (! \is_string($p) || trim($p) === '') {
                        continue;
                    }
                    $absDir = self::joinPath($baseDir, $p);
                    if (! \in_array($absDir, $projectPsr4Dirs, true)) {
                        $projectPsr4Dirs[] = $absDir;
                    }
                    $trimmedPrefix = trim($prefix, '\\');
                    if ($trimmedPrefix === '') {
                        if (! \in_array($absDir, $fallback, true)) {
                            $fallback[] = $absDir;
                        }
                    } else {
                        $normPrefix = $trimmedPrefix . '\\';
                        $existing = $psr4[$normPrefix] ?? [];
                        if (! \in_array($absDir, $existing, true)) {
                            $existing[] = $absDir;
                            $psr4[$normPrefix] = $existing;
                        }
                    }
                }
            }
        }

        $rawClassmap = $section['classmap'] ?? null;
        if (\is_array($rawClassmap)) {
            foreach ($rawClassmap as $entry) {
                if (\is_string($entry) && trim($entry) !== '') {
                    $abs = self::joinPath($baseDir, $entry);
                    if (! \in_array($abs, $classmap, true)) {
                        $classmap[] = $abs;
                    }
                    if (! \in_array($abs, $projectClassmapPaths, true)) {
                        $projectClassmapPaths[] = $abs;
                    }
                }
            }
        }

        $rawFiles = $section['files'] ?? null;
        if (\is_array($rawFiles)) {
            foreach ($rawFiles as $entry) {
                if (\is_string($entry) && trim($entry) !== '') {
                    $abs = self::joinPath($baseDir, $entry);
                    if (is_file($abs)) {
                        if (! \in_array($abs, $files, true)) {
                            $files[] = $abs;
                        }
                        if (! \in_array($abs, $projectFiles, true)) {
                            $projectFiles[] = $abs;
                        }
                    }
                }
            }
        }
    }

    private static function joinPath(string $baseDir, string $entry): string
    {
        $normEntry = rtrim(str_replace('\\', '/', trim($entry)), '/');
        $isAbs = str_starts_with($normEntry, '/')
            || (\strlen($normEntry) >= 3 && ctype_alpha($normEntry[0]) && $normEntry[1] === ':' && $normEntry[2] === '/');

        if ($isAbs) {
            return $normEntry;
        }

        $rel = ltrim($normEntry, '/');

        return $rel === '' ? $baseDir : ($baseDir . '/' . $rel);
    }
}
