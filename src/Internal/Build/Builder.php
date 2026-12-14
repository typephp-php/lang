<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Build;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use TypePHP\Internal\Util\PathMatcher;
use TypePHP\Lang\Internal\Transpiler\Transpiler;

/**
 * AOT compiler converting `.tphp` source files into `.php` files with incremental mtime checks,
 * artifact cleanup, and `hooks.after_build` execution.
 *
 * @internal
 */
final class Builder
{
    /**
     * Compiles all configured `.tphp` files to `.php` and runs `hooks.after_build`.
     *
     * @return array{
     *     total: int,
     *     compiled: int,
     *     skipped: int,
     *     emitted_files: list<string>,
     *     out_dir: ?string
     * }
     */
    public static function build(?string $outDirOverride = null, bool $force = false): array
    {
        $projectRoot = Config::getProjectRoot();
        $effectiveOutDir = $outDirOverride ?? Config::getOutDir();
        $resolvedOutDir = self::resolveOutDir($effectiveOutDir, $projectRoot);

        $sourceFiles = self::findSourceFiles($projectRoot, $resolvedOutDir);
        $total = \count($sourceFiles);
        $compiled = 0;
        $skipped = 0;
        /** @var list<string> $emittedFiles */
        $emittedFiles = [];

        foreach ($sourceFiles as $sourceFile) {
            $targetPhp = self::resolveOutputPath($sourceFile, $resolvedOutDir, $projectRoot);

            if (! $force && is_file($targetPhp)) {
                clearstatcache(true, $sourceFile);
                clearstatcache(true, $targetPhp);
                $srcMtime = @filemtime($sourceFile);
                $outMtime = @filemtime($targetPhp);

                if ($srcMtime !== false && $outMtime !== false && $outMtime >= $srcMtime) {
                    $skipped++;
                    $emittedFiles[] = $targetPhp;

                    continue;
                }
            }

            $source = file_get_contents($sourceFile);
            if ($source === false) {
                continue;
            }

            $transpiled = Transpiler::transpile($source, $sourceFile);
            $targetDir = \dirname($targetPhp);
            if (! is_dir($targetDir)) {
                @mkdir($targetDir, 0775, true);
            }

            file_put_contents($targetPhp, $transpiled);
            $compiled++;
            $emittedFiles[] = $targetPhp;
        }

        foreach (Config::getAfterBuildHooks() as $hook) {
            $hook($emittedFiles, $resolvedOutDir);
        }

        return [
            'total' => $total,
            'compiled' => $compiled,
            'skipped' => $skipped,
            'emitted_files' => $emittedFiles,
            'out_dir' => $resolvedOutDir,
        ];
    }

    /**
     * Removes generated `.php` artifacts without touching handwritten `.php` files.
     */
    public static function clean(?string $outDirOverride = null): int
    {
        $projectRoot = Config::getProjectRoot();
        $effectiveOutDir = $outDirOverride ?? Config::getOutDir();
        $resolvedOutDir = self::resolveOutDir($effectiveOutDir, $projectRoot);

        $removed = 0;

        if ($resolvedOutDir !== null) {
            if (! is_dir($resolvedOutDir)) {
                return 0;
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($resolvedOutDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );

            foreach ($iterator as $item) {
                if (! ($item instanceof SplFileInfo)) {
                    continue;
                }
                if ($item->isFile() && strtolower($item->getExtension()) === 'php') {
                    if (@unlink($item->getPathname())) {
                        $removed++;
                    }
                } elseif ($item->isDir()) {
                    @rmdir($item->getPathname());
                }
            }

            @rmdir($resolvedOutDir);

            return $removed;
        }

        // Side-by-side mode: only remove `.php` files that have a paired `.tphp` source file
        $sourceFiles = self::findSourceFiles($projectRoot, null);
        foreach ($sourceFiles as $sourceFile) {
            $targetPhp = self::resolveOutputPath($sourceFile, null, $projectRoot);
            if (is_file($targetPhp) && @unlink($targetPhp)) {
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * Discovers all `.tphp` files matching configured `paths` and `exclude` globs.
     *
     * @return list<string>
     */
    public static function findSourceFiles(?string $projectRoot = null, ?string $resolvedOutDir = null): array
    {
        $root = $projectRoot ?? Config::getProjectRoot();
        $paths = Config::getPaths();
        $excludes = Config::getExclude();

        /** @var list<string> $scanRoots */
        $scanRoots = [];
        foreach ($paths as $pattern) {
            $norm = str_replace('\\', '/', trim($pattern));
            if ($norm === '') {
                continue;
            }
            $isAbs = str_starts_with($norm, '/') || preg_match('#^[a-zA-Z]:/#', $norm) === 1;
            $full = $isAbs ? $norm : ($root . '/' . ltrim($norm, '/'));
            $prefix = str_contains($full, '*')
                ? rtrim(explode('*', $full, 2)[0], '/')
                : $full;

            if ($prefix !== '' && (is_dir($prefix) || is_file($prefix))) {
                $scanRoots[] = $prefix;
            } elseif (is_dir($root)) {
                $scanRoots[] = $root;
            }
        }

        if ($scanRoots === [] && is_dir($root)) {
            $scanRoots[] = $root;
        }

        /** @var array<string, true> $seen */
        $seen = [];
        /** @var list<string> $matched */
        $matched = [];

        foreach (array_unique($scanRoots) as $scanRoot) {
            if (is_file($scanRoot)) {
                if (strtolower(pathinfo($scanRoot, PATHINFO_EXTENSION)) !== 'tphp') {
                    continue;
                }
                $real = realpath($scanRoot);
                $normFile = str_replace('\\', '/', $real !== false ? $real : $scanRoot);
                if (! isset($seen[$normFile]) && PathMatcher::isPathIncluded($normFile, $paths, $excludes, '', $root)) {
                    $seen[$normFile] = true;
                    $matched[] = $normFile;
                }

                continue;
            }

            if (! is_dir($scanRoot)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($scanRoot, FilesystemIterator::SKIP_DOTS),
            );

            foreach ($iterator as $fileInfo) {
                if (! ($fileInfo instanceof SplFileInfo) || ! $fileInfo->isFile()) {
                    continue;
                }
                if (strtolower($fileInfo->getExtension()) !== 'tphp') {
                    continue;
                }

                $real = $fileInfo->getRealPath();
                $normFile = str_replace('\\', '/', $real !== false ? $real : $fileInfo->getPathname());

                if ($resolvedOutDir !== null && str_starts_with($normFile, $resolvedOutDir . '/')) {
                    continue;
                }

                if (! isset($seen[$normFile]) && PathMatcher::isPathIncluded($normFile, $paths, $excludes, '', $root)) {
                    $seen[$normFile] = true;
                    $matched[] = $normFile;
                }
            }
        }

        sort($matched);

        return $matched;
    }

    public static function resolveOutputPath(string $sourceFile, ?string $resolvedOutDir, string $projectRoot): string
    {
        $normSource = str_replace('\\', '/', $sourceFile);
        $withoutExt = str_ends_with(strtolower($normSource), '.tphp')
            ? substr($normSource, 0, -5)
            : $normSource;

        if ($resolvedOutDir === null) {
            return $withoutExt . '.php';
        }

        $normRoot = rtrim(str_replace('\\', '/', $projectRoot), '/');
        if (str_starts_with($withoutExt, $normRoot . '/')) {
            $rel = substr($withoutExt, \strlen($normRoot) + 1);
        } else {
            $rel = basename($withoutExt);
        }

        return rtrim($resolvedOutDir, '/') . '/' . $rel . '.php';
    }

    private static function resolveOutDir(?string $outDir, string $projectRoot): ?string
    {
        if ($outDir === null || trim($outDir) === '') {
            return null;
        }

        $norm = rtrim(str_replace('\\', '/', trim($outDir)), '/');
        $isAbs = str_starts_with($norm, '/') || preg_match('#^[a-zA-Z]:/#', $norm) === 1;

        return $isAbs ? $norm : (rtrim(str_replace('\\', '/', $projectRoot), '/') . '/' . ltrim($norm, '/'));
    }
}
