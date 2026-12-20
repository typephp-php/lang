<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Build;

use FilesystemIterator;
use InvalidArgumentException;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use TypePHP\Internal\Util\PathMatcher;
use TypePHP\Lang\Build\AfterBuildHook;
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
            if ($hook instanceof AfterBuildHook) {
                $hook->afterBuild($emittedFiles, $resolvedOutDir);
            } elseif (\is_callable($hook)) {
                $hook($emittedFiles, $resolvedOutDir);
            } else {
                $instance = new $hook();
                $instance->afterBuild($emittedFiles, $resolvedOutDir);
            }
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
     *
     * @throws InvalidArgumentException If isolated `$outDirOverride` / `out_dir` points at an unsafe directory
     */
    public static function clean(?string $outDirOverride = null): int
    {
        $projectRoot = Config::getProjectRoot();
        $effectiveOutDir = $outDirOverride ?? Config::getOutDir();
        $resolvedOutDir = self::resolveOutDir($effectiveOutDir, $projectRoot);

        $removed = 0;

        if ($resolvedOutDir !== null) {
            self::assertSafeCleanDir($resolvedOutDir, $projectRoot);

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
     * Discovers all `.tphp` files matching configured `paths` (and optionally registered
     * extension `lang.paths`) while honoring `exclude` globs.
     *
     * @return list<string>
     */
    public static function findSourceFiles(
        ?string $projectRoot = null,
        ?string $resolvedOutDir = null,
        bool $includeExtensions = true,
    ): array {
        $root = $projectRoot ?? Config::getProjectRoot();
        $paths = Config::getPaths();
        $excludes = Config::getExclude();
        $canonicalOutDir = $resolvedOutDir !== null ? self::canonicalizePath($resolvedOutDir) : null;

        /** @var array<string, true> $seen */
        $seen = [];
        /** @var list<string> $matched */
        $matched = [];

        self::scanSourceGroup($paths, $excludes, $root, $canonicalOutDir, $seen, $matched);

        if ($includeExtensions) {
            $extensionPaths = Config::getExtensionPaths();
            if ($extensionPaths !== []) {
                $extensionExcludes = array_values(array_filter(
                    $excludes,
                    static fn (string $pattern): bool => ! self::isGenericVendorExclude($pattern),
                ));
                self::scanSourceGroup($extensionPaths, $extensionExcludes, $root, $canonicalOutDir, $seen, $matched);
            }
        }

        sort($matched);

        return $matched;
    }

    /**
     * @param list<string> $paths
     * @param list<string> $excludes
     * @param array<string, true> $seen
     * @param list<string> $matched
     */
    private static function scanSourceGroup(
        array $paths,
        array $excludes,
        string $root,
        ?string $canonicalOutDir,
        array &$seen,
        array &$matched,
    ): void {
        $scanRoots = self::resolveScanRoots($paths, $root);
        if ($scanRoots === []) {
            return;
        }

        foreach ($scanRoots as $scanRoot) {
            if (is_file($scanRoot)) {
                if (strtolower(pathinfo($scanRoot, PATHINFO_EXTENSION)) !== 'tphp') {
                    continue;
                }
                $normFile = self::canonicalizePath($scanRoot);
                if (! isset($seen[$normFile]) && PathMatcher::isPathIncluded($normFile, $paths, $excludes, '', $root)) {
                    $seen[$normFile] = true;
                    $matched[] = $normFile;
                }

                continue;
            }

            if (! is_dir($scanRoot)) {
                continue;
            }

            $dirIterator = new RecursiveDirectoryIterator($scanRoot, FilesystemIterator::SKIP_DOTS);
            $filterIterator = new RecursiveCallbackFilterIterator(
                $dirIterator,
                static function (mixed $current) use ($excludes, $root, $canonicalOutDir): bool {
                    if (! ($current instanceof SplFileInfo)) {
                        return false;
                    }

                    if (! $current->isDir()) {
                        return strtolower($current->getExtension()) === 'tphp';
                    }

                    if ($current->getFilename() === '.git') {
                        return false;
                    }

                    $real = $current->getRealPath();
                    $normDir = str_replace('\\', '/', $real !== false ? $real : $current->getPathname());

                    if ($canonicalOutDir !== null && ($normDir === $canonicalOutDir || str_starts_with($normDir, $canonicalOutDir . '/'))) {
                        return false;
                    }

                    if ($excludes !== [] && ! PathMatcher::isPathIncluded($normDir . '/__tphp_probe__/__tphp_probe__', ['**'], $excludes, '', $root)) {
                        return false;
                    }

                    return true;
                },
            );

            foreach (new RecursiveIteratorIterator($filterIterator) as $fileInfo) {
                if (! ($fileInfo instanceof SplFileInfo) || ! $fileInfo->isFile()) {
                    continue;
                }

                $real = $fileInfo->getRealPath();
                $normFile = str_replace('\\', '/', $real !== false ? $real : $fileInfo->getPathname());

                if ($canonicalOutDir !== null && str_starts_with($normFile, $canonicalOutDir . '/')) {
                    continue;
                }

                if (! isset($seen[$normFile]) && PathMatcher::isPathIncluded($normFile, $paths, $excludes, '', $root)) {
                    $seen[$normFile] = true;
                    $matched[] = $normFile;
                }
            }
        }
    }

    private static function isGenericVendorExclude(string $pattern): bool
    {
        $norm = trim(str_replace('\\', '/', $pattern));

        return $norm === 'vendor' || $norm === 'vendor/' || $norm === 'vendor/**' || $norm === 'vendor/*';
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
            $canonicalRoot = self::canonicalizePath($projectRoot);
            if ($canonicalRoot !== '/' && str_starts_with($withoutExt, $canonicalRoot . '/')) {
                $rel = substr($withoutExt, \strlen($canonicalRoot) + 1);
            } else {
                $rel = self::mapExternalRelativePath($withoutExt);
            }
        }

        return rtrim($resolvedOutDir, '/') . '/' . $rel . '.php';
    }

    /**
     * Maps a source path located outside `$projectRoot` (such as a symlinked Composer path repo)
     * into a collision-free relative path strictly inside `$resolvedOutDir` while preserving its
     * full directory structure and neutralizing drive colons and `..` segments.
     */
    private static function mapExternalRelativePath(string $withoutExt): string
    {
        $normalized = str_replace('\\', '/', $withoutExt);

        if (\strlen($normalized) >= 2 && ctype_alpha($normalized[0]) && $normalized[1] === ':') {
            $normalized = $normalized[0] . '/' . ltrim(substr($normalized, 2), '/');
        } else {
            $normalized = ltrim($normalized, '/');
        }

        /** @var list<string> $safeSegments */
        $safeSegments = [];
        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($safeSegments);

                continue;
            }
            $safeSegments[] = $segment;
        }

        return '_external/' . ($safeSegments !== [] ? implode('/', $safeSegments) : 'file');
    }

    /**
     * Resolves existing file or directory roots for configured `paths` globs without falling back
     * to the project root when a concrete path prefix does not exist.
     *
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private static function resolveScanRoots(array $paths, string $root): array
    {
        /** @var list<string> $scanRoots */
        $scanRoots = [];

        foreach ($paths as $pattern) {
            $norm = str_replace('\\', '/', trim($pattern));
            if ($norm === '') {
                continue;
            }

            $full = self::isAbsolutePath($norm) ? $norm : ($root . '/' . ltrim($norm, '/'));

            $starPos = strpos($full, '*');
            if ($starPos === false) {
                if (is_dir($full) || is_file($full)) {
                    $scanRoots[] = self::canonicalizePath($full);
                }

                continue;
            }

            $beforeStar = substr($full, 0, $starPos);
            $dirCandidate = str_ends_with($beforeStar, '/')
                ? rtrim($beforeStar, '/')
                : \dirname($beforeStar);

            if ($dirCandidate === '') {
                $dirCandidate = '/';
            }

            if (is_dir($dirCandidate)) {
                $scanRoots[] = self::canonicalizePath($dirCandidate);
            }
        }

        return array_values(array_unique($scanRoots));
    }

    /**
     * Prevents isolated `clean()` from deleting handwritten `.php` files inside the filesystem root,
     * project root, any parent directory of the project root, `vendor/`, or a configured source root.
     *
     * @throws InvalidArgumentException
     */
    private static function assertSafeCleanDir(string $resolvedOutDir, string $projectRoot): void
    {
        $cleanTarget = self::canonicalizePath($resolvedOutDir);
        $normRoot = self::canonicalizePath($projectRoot);

        if (self::isFilesystemRoot($cleanTarget)) {
            throw new InvalidArgumentException("Refusing to clean unsafe output directory '{$resolvedOutDir}': cannot target filesystem root");
        }

        if ($cleanTarget === $normRoot || str_starts_with($normRoot . '/', $cleanTarget . '/')) {
            throw new InvalidArgumentException("Refusing to clean unsafe output directory '{$resolvedOutDir}': cannot target project root or a parent directory");
        }

        $vendorDir = $normRoot . '/vendor';
        if ($cleanTarget === $vendorDir || str_starts_with($cleanTarget . '/', $vendorDir . '/')) {
            throw new InvalidArgumentException("Refusing to clean unsafe output directory '{$resolvedOutDir}': cannot target vendor/");
        }

        $protectedPatterns = array_values(array_unique([
            ...Config::getPaths(),
            ...Config::getExtensionPaths(),
        ]));

        foreach (self::resolveScanRoots($protectedPatterns, $normRoot) as $sourceRoot) {
            if ($cleanTarget === $sourceRoot || str_starts_with($sourceRoot . '/', $cleanTarget . '/')) {
                throw new InvalidArgumentException("Refusing to clean unsafe output directory '{$resolvedOutDir}': overlaps configured source directory '{$sourceRoot}'");
            }
        }
    }

    private static function resolveOutDir(?string $outDir, string $projectRoot): ?string
    {
        if ($outDir === null || trim($outDir) === '') {
            return null;
        }

        $norm = rtrim(str_replace('\\', '/', trim($outDir)), '/');

        return self::isAbsolutePath($norm)
            ? $norm
            : (rtrim(str_replace('\\', '/', $projectRoot), '/') . '/' . ltrim($norm, '/'));
    }

    private static function isAbsolutePath(string $path): bool
    {
        if (str_starts_with($path, '/')) {
            return true;
        }

        return \strlen($path) >= 3
            && ctype_alpha($path[0])
            && $path[1] === ':'
            && $path[2] === '/';
    }

    private static function isFilesystemRoot(string $normalizedPath): bool
    {
        if ($normalizedPath === '' || $normalizedPath === '/') {
            return true;
        }

        return \strlen($normalizedPath) >= 2
            && \strlen($normalizedPath) <= 3
            && ctype_alpha($normalizedPath[0])
            && $normalizedPath[1] === ':'
            && (\strlen($normalizedPath) === 2 || $normalizedPath[2] === '/');
    }

    private static function canonicalizePath(string $path): string
    {
        $real = realpath($path);
        $norm = str_replace('\\', '/', $real !== false ? $real : $path);

        if ($norm === '/') {
            return '/';
        }

        $trimmed = rtrim($norm, '/');

        return $trimmed !== '' ? $trimmed : '/';
    }
}
