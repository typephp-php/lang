<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Build;

use FilesystemIterator;
use InvalidArgumentException;
use PhpToken;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use TypePHP\Internal\Util\PathMatcher;
use TypePHP\Lang\Build\AfterBuildHook;
use TypePHP\Lang\Internal\Transpiler\HierarchySymbolScanner;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\Transpiler;

/**
 * AOT compiler converting `.tphp` source files into `.php` files with incremental mtime checks,
 * static `require`/`include` rewriting, generated-artifact marking, orphan cleanup, opt-in
 * handwritten `.php` mirroring, standalone `out_dir/autoload.php` generation, and
 * `hooks.after_build` execution.
 *
 * @phpstan-type BuildDiagnostic array{
 *     severity: 'warning'|'error',
 *     code: string,
 *     file: string,
 *     line: int,
 *     message: string
 * }
 *
 * @internal
 */
final class Builder
{
    public const GENERATED_MARKER = '/* @tphp-generated */';

    /**
     * Compiles all configured `.tphp` files to `.php`, rewrites static AOT `require`/`include`
     * `.tphp` paths to `.php` when enabled, optionally mirrors handwritten `.php` files when
     * `copy_php` is enabled on an isolated `out_dir`, emits `<out_dir>/autoload.php` when
     * `emit_autoload` is enabled on an isolated `out_dir`, prunes orphaned generated artifacts
     * inside `out_dir`, and runs `hooks.after_build`.
     *
     * @return array{
     *     total: int,
     *     compiled: int,
     *     skipped: int,
     *     copied: int,
     *     pruned: int,
     *     autoload_file: ?string,
     *     emitted_files: list<string>,
     *     copied_files: list<string>,
     *     overwritten_unmarked: list<string>,
     *     diagnostics: list<BuildDiagnostic>,
     *     out_dir: ?string
     * }
     */
    public static function build(
        ?string $outDirOverride = null,
        bool $force = false,
        ?bool $copyPhpOverride = null,
        ?bool $rewriteRequiresOverride = null,
        ?bool $emitAutoloadOverride = null,
        bool $sideBySide = false,
        bool $runHooks = true,
    ): array {
        $projectRoot = Config::getProjectRoot();
        $effectiveOutDir = $sideBySide ? null : ($outDirOverride ?? Config::getOutDir());
        $resolvedOutDir = self::resolveOutDir($effectiveOutDir, $projectRoot);
        $effectiveCopyPhp = $copyPhpOverride ?? Config::shouldCopyPhp();
        $effectiveRewriteRequires = $rewriteRequiresOverride ?? Config::shouldRewriteRequires();
        $effectiveEmitAutoload = $emitAutoloadOverride ?? Config::shouldEmitAutoload();

        $sourceFiles = self::findSourceFiles($projectRoot, $resolvedOutDir);
        $total = \count($sourceFiles);
        $compiled = 0;
        $skipped = 0;
        $copied = 0;
        $pruned = 0;
        $autoloadFile = null;
        /** @var list<string> $emittedFiles */
        $emittedFiles = [];
        /** @var list<string> $copiedFiles */
        $copiedFiles = [];
        /** @var list<string> $copiedSourceFiles */
        $copiedSourceFiles = [];
        /** @var list<string> $overwrittenUnmarked */
        $overwrittenUnmarked = [];
        /** @var list<BuildDiagnostic> $diagnostics */
        $diagnostics = [];
        /** @var array<string, true> $compiledTargets */
        $compiledTargets = [];
        /** @var array<string, true> $expectedTargets */
        $expectedTargets = [];

        /** @var array<string, string> $compiledSourceMap */
        $compiledSourceMap = [];
        foreach ($sourceFiles as $sourceFile) {
            $compiledSourceMap[self::canonicalizePath($sourceFile)] = self::resolveOutputPath(
                $sourceFile,
                $resolvedOutDir,
                $projectRoot,
            );
        }

        HierarchySymbolScanner::reset();

        /** @var array<string, string> $buildSymbolMap Lowercased FQCN => canonical `.tphp` source path */
        $buildSymbolMap = [];
        /** @var array<string, list<string>> $fileDirectParents Canonical `.tphp` path => direct parent FQCNs */
        $fileDirectParents = [];
        /** @var array<string, list<string>> $externalFileParentsCache */
        $externalFileParentsCache = [];

        foreach ($sourceFiles as $sourceFile) {
            $canonicalSrc = self::canonicalizePath($sourceFile);
            $rawSrc = @file_get_contents($sourceFile);
            if (! \is_string($rawSrc) || $rawSrc === '') {
                continue;
            }

            $relations = HierarchySymbolScanner::extractFileRelations($rawSrc);
            foreach ($relations['declared'] as $fqcn) {
                $buildSymbolMap[strtolower($fqcn)] = $canonicalSrc;
            }
            if ($relations['parents'] !== []) {
                $fileDirectParents[$canonicalSrc] = $relations['parents'];
            }
        }

        HierarchySymbolScanner::setSourceOverrides($buildSymbolMap);

        try {
            foreach ($sourceFiles as $sourceFile) {
                $canonicalSrc = self::canonicalizePath($sourceFile);
                $targetPhp = self::resolveOutputPath($sourceFile, $resolvedOutDir, $projectRoot);
                $maxAncestorMtime = self::resolveMaxAncestorMtime(
                    $canonicalSrc,
                    $fileDirectParents,
                    $buildSymbolMap,
                    $externalFileParentsCache,
                );

                if (! $force && is_file($targetPhp)) {
                    clearstatcache(true, $sourceFile);
                    clearstatcache(true, $targetPhp);
                    $srcMtime = @filemtime($sourceFile);
                    $outMtime = @filemtime($targetPhp);
                    $effectiveDepMtime = $srcMtime !== false ? max($srcMtime, $maxAncestorMtime) : false;

                    if ($effectiveDepMtime !== false && $outMtime !== false && $outMtime >= $effectiveDepMtime) {
                        $needsRecompileForRequires = false;

                        if ($effectiveRewriteRequires) {
                            $existingPhp = @file_get_contents($targetPhp);
                            if (
                                \is_string($existingPhp)
                                && (stripos($existingPhp, 'require') !== false || stripos($existingPhp, 'include') !== false)
                            ) {
                                $checkRewrite = AotRequireRewriter::rewrite(
                                    php: $existingPhp,
                                    sourceFile: $sourceFile,
                                    targetPhp: $targetPhp,
                                    compiledSourceMap: $compiledSourceMap,
                                    projectRoot: $projectRoot,
                                    resolvedOutDir: $resolvedOutDir,
                                    copyPhp: $effectiveCopyPhp,
                                );

                                if ($checkRewrite['code'] !== $existingPhp) {
                                    $needsRecompileForRequires = true;
                                } else {
                                    foreach ($checkRewrite['diagnostics'] as $diag) {
                                        $diagnostics[] = $diag;
                                    }
                                }
                            }
                        }

                        if (! $needsRecompileForRequires) {
                            $skipped++;
                            $emittedFiles[] = $targetPhp;
                            $canonicalTarget = self::canonicalizePath($targetPhp);
                            $compiledTargets[$canonicalTarget] = true;
                            $expectedTargets[$canonicalTarget] = true;

                            continue;
                        }
                    }
                }

                $source = file_get_contents($sourceFile);
                if ($source === false) {
                    continue;
                }

                if ($resolvedOutDir === null && is_file($targetPhp) && ! self::hasGeneratedMarker($targetPhp)) {
                    $overwrittenUnmarked[] = $targetPhp;
                }

                $transpiled = Transpiler::transpile($source, $sourceFile);

                if ($effectiveRewriteRequires) {
                    $rewriteResult = AotRequireRewriter::rewrite(
                        php: $transpiled,
                        sourceFile: $sourceFile,
                        targetPhp: $targetPhp,
                        compiledSourceMap: $compiledSourceMap,
                        projectRoot: $projectRoot,
                        resolvedOutDir: $resolvedOutDir,
                        copyPhp: $effectiveCopyPhp,
                    );
                    $transpiled = $rewriteResult['code'];
                    foreach ($rewriteResult['diagnostics'] as $diag) {
                        $diagnostics[] = $diag;
                    }
                }

                $transpiled = self::stampGeneratedMarker($transpiled);
                $targetDir = \dirname($targetPhp);
                if (! is_dir($targetDir)) {
                    @mkdir($targetDir, 0775, true);
                }

                clearstatcache(true, $sourceFile);
                $srcMtimeAfterWrite = @filemtime($sourceFile);
                $requiredMtime = max($srcMtimeAfterWrite !== false ? $srcMtimeAfterWrite : 0, $maxAncestorMtime);
                file_put_contents($targetPhp, $transpiled);
                if ($requiredMtime > 0) {
                    clearstatcache(true, $targetPhp);
                    $outMtimeAfterWrite = @filemtime($targetPhp);
                    if ($outMtimeAfterWrite !== false && $outMtimeAfterWrite < $requiredMtime) {
                        @touch($targetPhp, $requiredMtime);
                    }
                }
                $compiled++;
                $emittedFiles[] = $targetPhp;
                $canonicalTarget = self::canonicalizePath($targetPhp);
                $compiledTargets[$canonicalTarget] = true;
                $expectedTargets[$canonicalTarget] = true;
            }
        } finally {
            HierarchySymbolScanner::setSourceOverrides([]);
        }

        if ($resolvedOutDir !== null && $effectiveCopyPhp) {
            foreach (self::findPhpFiles($projectRoot, $resolvedOutDir, includeExtensions: false) as $phpFile) {
                $targetPhp = self::resolveOutputPath($phpFile, $resolvedOutDir, $projectRoot);
                $canonicalCandidate = self::canonicalizePath($targetPhp);

                if (isset($compiledTargets[$canonicalCandidate])) {
                    continue;
                }

                if (! $force && is_file($targetPhp)) {
                    clearstatcache(true, $phpFile);
                    clearstatcache(true, $targetPhp);
                    $srcMtime = @filemtime($phpFile);
                    $outMtime = @filemtime($targetPhp);

                    if ($srcMtime !== false && $outMtime !== false && $outMtime >= $srcMtime) {
                        $copiedFiles[] = $targetPhp;
                        $copiedSourceFiles[] = self::canonicalizePath($phpFile);
                        $expectedTargets[$canonicalCandidate] = true;

                        continue;
                    }
                }

                $targetDir = \dirname($targetPhp);
                if (! is_dir($targetDir)) {
                    @mkdir($targetDir, 0775, true);
                }

                if (@copy($phpFile, $targetPhp)) {
                    $copied++;
                    $copiedFiles[] = $targetPhp;
                    $copiedSourceFiles[] = self::canonicalizePath($phpFile);
                    $expectedTargets[self::canonicalizePath($targetPhp)] = true;
                }
            }
        }

        if ($resolvedOutDir !== null && $effectiveEmitAutoload) {
            $autoloadFile = AutoloadGenerator::generateOutDirAutoloader(
                resolvedOutDir: $resolvedOutDir,
                projectRoot: $projectRoot,
                emittedFiles: $emittedFiles,
                copiedFiles: $copiedFiles,
                langFiles: Config::getFiles(),
            );
            $expectedTargets[self::canonicalizePath($autoloadFile)] = true;
        }

        if ($resolvedOutDir !== null && is_dir($resolvedOutDir) && self::isSafeCleanDir($resolvedOutDir, $projectRoot)) {
            $pruned = self::pruneOrphanGeneratedFiles($resolvedOutDir, $expectedTargets, $effectiveCopyPhp, $projectRoot);
        }

        foreach (
            BuildAuditor::audit(
                projectRoot: $projectRoot,
                resolvedOutDir: $resolvedOutDir,
                emitAutoload: $effectiveEmitAutoload,
                copyPhp: $effectiveCopyPhp,
                langFiles: Config::getFiles(),
                extensionPaths: Config::getExtensionPaths(),
                compiledSourceMap: $compiledSourceMap,
                copiedSourceFiles: $copiedSourceFiles,
                overwrittenUnmarked: $overwrittenUnmarked,
                emittedFiles: $emittedFiles,
            ) as $diag
        ) {
            $diagnostics[] = $diag;
        }

        if ($runHooks) {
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
        }

        return [
            'total' => $total,
            'compiled' => $compiled,
            'skipped' => $skipped,
            'copied' => $copied,
            'pruned' => $pruned,
            'autoload_file' => $autoloadFile,
            'emitted_files' => $emittedFiles,
            'copied_files' => $copiedFiles,
            'overwritten_unmarked' => $overwrittenUnmarked,
            'diagnostics' => $diagnostics,
            'out_dir' => $resolvedOutDir,
        ];
    }

    /**
     * Removes generated `.php` artifacts (including orphaned `@tphp-generated` files whose
     * `.tphp` source was renamed or deleted) without touching handwritten `.php` files.
     *
     * @throws InvalidArgumentException If isolated `$outDirOverride` / `out_dir` points at an unsafe directory
     */
    public static function clean(?string $outDirOverride = null, bool $sideBySide = false): int
    {
        $projectRoot = Config::getProjectRoot();
        $effectiveOutDir = $sideBySide ? null : ($outDirOverride ?? Config::getOutDir());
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
                } elseif ($item->isDir() && ! $item->isLink() && self::isDirectoryEmpty($item->getPathname())) {
                    @rmdir($item->getPathname());
                }
            }

            if (self::isDirectoryEmpty($resolvedOutDir)) {
                @rmdir($resolvedOutDir);
            }

            return $removed;
        }

        /** @var array<string, true> $removedPaths */
        $removedPaths = [];

        $sourceFiles = self::findSourceFiles($projectRoot, null);
        foreach ($sourceFiles as $sourceFile) {
            $targetPhp = self::resolveOutputPath($sourceFile, null, $projectRoot);
            $canonicalTarget = self::canonicalizePath($targetPhp);
            if (is_file($targetPhp) && @unlink($targetPhp)) {
                $removed++;
                $removedPaths[$canonicalTarget] = true;
            }
        }

        foreach (self::findPhpFiles($projectRoot, null, includeExtensions: true) as $phpFile) {
            $canonicalPhp = self::canonicalizePath($phpFile);
            if (isset($removedPaths[$canonicalPhp])) {
                continue;
            }
            if (self::hasGeneratedMarker($phpFile) && @unlink($phpFile)) {
                $removed++;
                $removedPaths[$canonicalPhp] = true;
            }
        }

        return $removed;
    }

    /**
     * Stamps pure-PHP AOT output with an inline `/* @tphp-generated *\/` marker immediately
     * after the opening `declare(strict_types=1);` statement with zero line-number drift.
     * Leaves mixed-HTML templates, short echo tags, and already-marked files untouched.
     */
    public static function stampGeneratedMarker(string $php): string
    {
        if ($php === '') {
            return '';
        }

        $semiEnd = self::findStrictDeclareSemicolonEnd($php);
        if ($semiEnd === null) {
            return $php;
        }

        $after = substr($php, $semiEnd);
        if (str_starts_with(ltrim($after, " \t"), self::GENERATED_MARKER)) {
            return $php;
        }

        $nextChar = $after !== '' ? $after[0] : '';
        $needsTrailingSpace = $nextChar !== ''
            && $nextChar !== ' '
            && $nextChar !== "\t"
            && $nextChar !== "\n"
            && $nextChar !== "\r";

        $insertion = ' ' . self::GENERATED_MARKER . ($needsTrailingSpace ? ' ' : '');

        return substr($php, 0, $semiEnd) . $insertion . $after;
    }

    /**
     * Returns `true` when `$filePath` is a `.php` file stamped with `/* @tphp-generated *\/`
     * immediately after its opening `declare(strict_types=1);` statement.
     */
    public static function hasGeneratedMarker(string $filePath): bool
    {
        if (! is_file($filePath)) {
            return false;
        }

        $head = @file_get_contents($filePath, false, null, 0, 8192);
        if ($head === false || ! str_contains($head, self::GENERATED_MARKER)) {
            return false;
        }

        $full = @file_get_contents($filePath);
        if ($full === false) {
            return false;
        }

        return self::hasGeneratedMarkerFromSource($full);
    }

    /**
     * Checks in-memory PHP source for the `/* @tphp-generated *\/` marker directly following
     * the opening `declare(strict_types=1);` statement (never matching strings or prose).
     */
    public static function hasGeneratedMarkerFromSource(string $php): bool
    {
        if (! str_contains($php, self::GENERATED_MARKER)) {
            return false;
        }

        $semiEnd = self::findStrictDeclareSemicolonEnd($php);
        if ($semiEnd === null) {
            return false;
        }

        $trimmed = ltrim(substr($php, $semiEnd), " \t");

        return str_starts_with($trimmed, self::GENERATED_MARKER);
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
        return self::findFilesByExtension('tphp', $projectRoot, $resolvedOutDir, $includeExtensions);
    }

    /**
     * Discovers all `.php` files matching configured `paths` (and optionally registered
     * extension `lang.paths`) while honoring `exclude` globs.
     *
     * @return list<string>
     */
    public static function findPhpFiles(
        ?string $projectRoot = null,
        ?string $resolvedOutDir = null,
        bool $includeExtensions = false,
    ): array {
        return self::findFilesByExtension('php', $projectRoot, $resolvedOutDir, $includeExtensions);
    }

    /**
     * @return list<string>
     */
    private static function findFilesByExtension(
        string $extension,
        ?string $projectRoot,
        ?string $resolvedOutDir,
        bool $includeExtensions,
    ): array {
        $root = $projectRoot ?? Config::getProjectRoot();
        $paths = Config::getPaths();
        $excludes = Config::getExclude();
        $canonicalOutDir = $resolvedOutDir !== null ? self::canonicalizePath($resolvedOutDir) : null;

        /** @var array<string, true> $seen */
        $seen = [];
        /** @var list<string> $matched */
        $matched = [];

        self::scanSourceGroup($paths, $excludes, $root, $canonicalOutDir, $seen, $matched, $extension);

        if ($includeExtensions) {
            $extensionPaths = Config::getExtensionPaths();
            if ($extensionPaths !== []) {
                $extensionExcludes = array_values(array_filter(
                    $excludes,
                    static fn (string $pattern): bool => ! self::isGenericVendorExclude($pattern),
                ));
                self::scanSourceGroup($extensionPaths, $extensionExcludes, $root, $canonicalOutDir, $seen, $matched, $extension);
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
        string $extension = 'tphp',
    ): void {
        $scanRoots = self::resolveScanRoots($paths, $root);
        if ($scanRoots === []) {
            return;
        }

        foreach ($scanRoots as $scanRoot) {
            if (is_file($scanRoot)) {
                if (strtolower(pathinfo($scanRoot, PATHINFO_EXTENSION)) !== $extension) {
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
                static function (mixed $current) use ($excludes, $root, $canonicalOutDir, $extension): bool {
                    if (! ($current instanceof SplFileInfo)) {
                        return false;
                    }

                    if (! $current->isDir()) {
                        return strtolower($current->getExtension()) === $extension;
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

    /**
     * Computes the newest mtime across all transitive ancestor `.tphp` / `.php` files
     * referenced by `$canonicalSource` via `extends`, `implements`, or trait `use`.
     *
     * @param array<string, list<string>> $fileDirectParents
     * @param array<string, string> $buildSymbolMap
     * @param array<string, list<string>> $externalFileParentsCache
     */
    private static function resolveMaxAncestorMtime(
        string $canonicalSource,
        array $fileDirectParents,
        array $buildSymbolMap,
        array &$externalFileParentsCache,
    ): int {
        $queue = $fileDirectParents[$canonicalSource] ?? [];
        if ($queue === []) {
            return 0;
        }

        /** @var array<string, true> $visitedFiles */
        $visitedFiles = [$canonicalSource => true];
        /** @var array<string, true> $visitedFqcns */
        $visitedFqcns = [];
        $maxMtime = 0;
        $qIdx = 0;

        while (isset($queue[$qIdx])) {
            $parentFqcn = ltrim($queue[$qIdx++], '\\');
            $lowerFqcn = strtolower($parentFqcn);
            if ($lowerFqcn === '' || isset($visitedFqcns[$lowerFqcn])) {
                continue;
            }
            $visitedFqcns[$lowerFqcn] = true;

            $parentFile = $buildSymbolMap[$lowerFqcn] ?? HierarchySymbolScanner::locateClassFile($parentFqcn);
            if ($parentFile === null || ! is_file($parentFile)) {
                continue;
            }

            $canonicalParent = self::canonicalizePath($parentFile);
            if (isset($visitedFiles[$canonicalParent])) {
                continue;
            }
            $visitedFiles[$canonicalParent] = true;

            clearstatcache(true, $canonicalParent);
            $parentMtime = @filemtime($canonicalParent);
            if ($parentMtime !== false && $parentMtime > $maxMtime) {
                $maxMtime = $parentMtime;
            }

            if (isset($fileDirectParents[$canonicalParent])) {
                $grandParents = $fileDirectParents[$canonicalParent];
            } else {
                if (! \array_key_exists($canonicalParent, $externalFileParentsCache)) {
                    $rawParent = @file_get_contents($canonicalParent);
                    $externalFileParentsCache[$canonicalParent] = \is_string($rawParent) && $rawParent !== ''
                        ? HierarchySymbolScanner::extractFileRelations($rawParent)['parents']
                        : [];
                }
                $grandParents = $externalFileParentsCache[$canonicalParent];
            }

            foreach ($grandParents as $gp) {
                $queue[] = $gp;
            }
        }

        return $maxMtime;
    }

    public static function resolveOutputPath(string $sourceFile, ?string $resolvedOutDir, string $projectRoot): string
    {
        $normSource = str_replace('\\', '/', $sourceFile);
        $lowerSource = strtolower($normSource);
        if (str_ends_with($lowerSource, '.tphp')) {
            $withoutExt = substr($normSource, 0, -5);
        } elseif (str_ends_with($lowerSource, '.php')) {
            $withoutExt = substr($normSource, 0, -4);
        } else {
            $withoutExt = $normSource;
        }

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
     * Resolves the effective absolute output directory (or `null` for side-by-side mode).
     */
    public static function resolveEffectiveOutDir(?string $outDirOverride = null, bool $sideBySide = false): ?string
    {
        $projectRoot = Config::getProjectRoot();
        $effectiveOutDir = $sideBySide ? null : ($outDirOverride ?? Config::getOutDir());

        return self::resolveOutDir($effectiveOutDir, $projectRoot);
    }

    /**
     * Deletes orphaned `/* @tphp-generated *\/` `.php` files (and deleted `copy_php` mirrors
     * matching configured `lang.paths`) inside `$resolvedOutDir` that are no longer part of
     * `$expectedTargets`, then removes empty subdirectories while leaving `$resolvedOutDir`
     * and custom `AfterBuildHook` artifacts intact.
     *
     * @param array<string, true> $expectedTargets Canonicalized target file paths
     */
    private static function pruneOrphanGeneratedFiles(
        string $resolvedOutDir,
        array $expectedTargets,
        bool $copyPhp,
        string $projectRoot,
    ): int {
        $pruned = 0;
        $normOutDir = self::canonicalizePath($resolvedOutDir);
        $normRoot = self::canonicalizePath($projectRoot);
        $paths = Config::getPaths();
        $excludes = Config::getExclude();

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($resolvedOutDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            if (! ($item instanceof SplFileInfo)) {
                continue;
            }

            if ($item->isDir() && ! $item->isLink()) {
                if (self::isDirectoryEmpty($item->getPathname())) {
                    @rmdir($item->getPathname());
                }

                continue;
            }

            if (! $item->isFile() || strtolower($item->getExtension()) !== 'php') {
                continue;
            }

            $real = $item->getRealPath();
            $canonical = self::canonicalizePath($real !== false ? $real : $item->getPathname());

            if (isset($expectedTargets[$canonical])) {
                continue;
            }

            if (self::hasGeneratedMarker($canonical)) {
                if (@unlink($item->getPathname())) {
                    $pruned++;
                }

                continue;
            }

            if ($copyPhp && str_starts_with($canonical, $normOutDir . '/')) {
                $rel = substr($canonical, \strlen($normOutDir) + 1);
                if (! str_starts_with($rel, '_external/')) {
                    $originCandidate = $normRoot . '/' . $rel;
                    if (
                        ! is_file($originCandidate)
                        && PathMatcher::isPathIncluded($originCandidate, $paths, $excludes, '', $normRoot)
                        && @unlink($item->getPathname())
                    ) {
                        $pruned++;
                    }
                }
            }
        }

        return $pruned;
    }

    private static function isDirectoryEmpty(string $dir): bool
    {
        $iterator = new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS);

        return ! $iterator->valid();
    }

    /**
     * Returns the byte offset immediately after the semicolon of the leading
     * `declare(strict_types=1);` statement (allowing a leading single-line CLI shebang),
     * or `null` for mixed-HTML templates, short echo tags, or files without `strict_types=1`.
     */
    private static function findStrictDeclareSemicolonEnd(string $php): ?int
    {
        /** @var list<PhpToken> $tokens */
        $tokens = PhpToken::tokenize($php);
        $count = \count($tokens);
        $i = 0;

        if ($count === 0) {
            return null;
        }

        if ($tokens[0]->id === \T_INLINE_HTML) {
            if (! self::isCliShebang($tokens[0]->text)) {
                return null;
            }
            $i = 1;
        }

        while ($i < $count && $tokens[$i]->id === \T_WHITESPACE) {
            $i++;
        }

        if ($i >= $count || $tokens[$i]->id !== \T_OPEN_TAG) {
            return null;
        }
        $i++;

        while ($i < $count) {
            while ($i < $count && TokenStream::isTrivia($tokens[$i])) {
                $i++;
            }

            if ($i >= $count || $tokens[$i]->id !== \T_DECLARE) {
                return null;
            }
            $i++;

            while ($i < $count && TokenStream::isTrivia($tokens[$i])) {
                $i++;
            }

            if ($i >= $count || $tokens[$i]->text !== '(') {
                return null;
            }
            $i++;

            $depth = 1;
            $hasStrictOne = false;
            $sawStrict = false;
            $sawEq = false;

            while ($i < $count) {
                $tok = $tokens[$i];
                if ($tok->text === '(') {
                    $depth++;
                } elseif ($tok->text === ')') {
                    $depth--;
                    if ($depth === 0) {
                        $i++;

                        break;
                    }
                } elseif ($depth === 1 && ! TokenStream::isTrivia($tok)) {
                    if ($tok->text === ',') {
                        $sawStrict = false;
                        $sawEq = false;
                    } elseif (! $sawStrict && strtolower($tok->text) === 'strict_types') {
                        $sawStrict = true;
                    } elseif ($sawStrict && ! $sawEq && $tok->text === '=') {
                        $sawEq = true;
                    } elseif ($sawStrict && $sawEq) {
                        if ($tok->text === '1') {
                            $hasStrictOne = true;
                        }
                        $sawStrict = false;
                        $sawEq = false;
                    }
                }
                $i++;
            }

            while ($i < $count && TokenStream::isTrivia($tokens[$i])) {
                $i++;
            }

            if ($i >= $count || $tokens[$i]->text !== ';') {
                return null;
            }

            $semiEnd = $tokens[$i]->pos + 1;
            $i++;

            if ($hasStrictOne) {
                return $semiEnd;
            }
        }

        return null;
    }

    private static function isCliShebang(string $html): bool
    {
        if (! str_starts_with($html, '#!')) {
            return false;
        }

        $trimmed = rtrim($html, "\r\n");

        return ! str_contains($trimmed, "\n") && ! str_contains($trimmed, "\r");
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

    private static function isSafeCleanDir(string $resolvedOutDir, string $projectRoot): bool
    {
        return self::unsafeCleanReason($resolvedOutDir, $projectRoot) === null;
    }

    /**
     * Prevents isolated `clean()` (and build orphan pruning) from deleting handwritten `.php` files
     * inside the filesystem root, project root, any parent directory of the project root, `vendor/`,
     * or a configured source root.
     *
     * @throws InvalidArgumentException
     */
    private static function assertSafeCleanDir(string $resolvedOutDir, string $projectRoot): void
    {
        $reason = self::unsafeCleanReason($resolvedOutDir, $projectRoot);
        if ($reason !== null) {
            throw new InvalidArgumentException($reason);
        }
    }

    private static function unsafeCleanReason(string $resolvedOutDir, string $projectRoot): ?string
    {
        $cleanTarget = self::canonicalizePath($resolvedOutDir);
        $normRoot = self::canonicalizePath($projectRoot);

        if (self::isFilesystemRoot($cleanTarget)) {
            return "Refusing to clean unsafe output directory '{$resolvedOutDir}': cannot target filesystem root";
        }

        if ($cleanTarget === $normRoot || str_starts_with($normRoot . '/', $cleanTarget . '/')) {
            return "Refusing to clean unsafe output directory '{$resolvedOutDir}': cannot target project root or a parent directory";
        }

        $vendorDir = $normRoot . '/vendor';
        if ($cleanTarget === $vendorDir || str_starts_with($cleanTarget . '/', $vendorDir . '/')) {
            return "Refusing to clean unsafe output directory '{$resolvedOutDir}': cannot target vendor/";
        }

        $protectedPatterns = array_values(array_unique([
            ...Config::getPaths(),
            ...Config::getExtensionPaths(),
        ]));

        foreach (self::resolveScanRoots($protectedPatterns, $normRoot) as $sourceRoot) {
            if ($cleanTarget === $sourceRoot || str_starts_with($sourceRoot . '/', $cleanTarget . '/')) {
                return "Refusing to clean unsafe output directory '{$resolvedOutDir}': overlaps configured source directory '{$sourceRoot}'";
            }
        }

        return null;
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
