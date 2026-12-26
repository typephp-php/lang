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
use TypePHP\Lang\Internal\Autoload\ClassMapScanner;
use TypePHP\Lang\Internal\Cli\DurationFormatter;
use TypePHP\Lang\Internal\Lsp\ComposerProjectIndex;
use TypePHP\Lang\Internal\Transpiler\HierarchySymbolScanner;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Internal\Util\PathUtil;

/**
 * AOT compiler converting `.tphp` source files into `.php` files with incremental mtime checks,
 * static `require`/`include` rewriting, generated-artifact marking, orphan cleanup, opt-in
 * handwritten `.php` mirroring, standalone `out_dir/autoload.php` generation, and
 * `hooks.after_build` execution.
 *
 * @phpstan-import-type BuildProgressEvent from BuildProgressRenderer
 * @phpstan-import-type SourceManifestEntry from BuildManifest
 * @phpstan-import-type CopiedManifestEntry from BuildManifest
 * @phpstan-import-type ExternalAncestorEntry from BuildManifest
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
     * inside `out_dir`, updates the incremental build manifest, and runs `hooks.after_build`.
     *
     * @param (callable(BuildProgressEvent): void)|null $onProgress
     * @param list<string> $extraExclude Additional unconditional exclude patterns (globs, dirs, or file paths)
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
     *     out_dir: ?string,
     *     duration_ms: int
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
        bool $incremental = true,
        ?callable $onProgress = null,
        array $extraExclude = [],
    ): array {
        $startedAt = hrtime(true);
        $projectRoot = Config::getProjectRoot();
        $effectiveOutDir = $sideBySide ? null : ($outDirOverride ?? Config::getOutDir());
        $resolvedOutDir = self::resolveOutDir($effectiveOutDir, $projectRoot);
        $effectiveCopyPhp = $copyPhpOverride ?? Config::shouldCopyPhp();
        $effectiveRewriteRequires = $rewriteRequiresOverride ?? Config::shouldRewriteRequires();
        $effectiveEmitAutoload = $emitAutoloadOverride ?? Config::shouldEmitAutoload();

        $manifestPath = BuildManifest::resolvePath($projectRoot, $resolvedOutDir);
        $prevManifest = ($incremental && ! $force)
            ? BuildManifest::load($manifestPath, Transpiler::CACHE_VERSION)
            : null;
        if ($prevManifest !== null && $prevManifest['options']['out_dir'] !== $resolvedOutDir) {
            $prevManifest = null;
        }
        $prevBuiltAt = $prevManifest !== null ? $prevManifest['built_at'] : 0;

        $sourceFiles = self::findSourceFiles($projectRoot, $resolvedOutDir, extraExclude: $extraExclude);
        $total = \count($sourceFiles);
        $compiled = 0;
        $skipped = 0;
        $copied = 0;
        $pruned = 0;
        $autoloadFile = null;
        $manifestDirty = $prevManifest === null;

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
        /** @var array<string, list<string>> $declaredSymbolsByFile */
        $declaredSymbolsByFile = [];

        /** @var array<string, string> $compiledSourceMap */
        $compiledSourceMap = [];
        foreach ($sourceFiles as $sourceFile) {
            $compiledSourceMap[PathUtil::canonicalize($sourceFile)] = self::resolveOutputPath(
                $sourceFile,
                $resolvedOutDir,
                $projectRoot,
            );
        }

        $compiledSourcesHash = self::hashCompiledSourceMap($compiledSourceMap);
        $rewriteOptionChanged = $prevManifest === null || $prevManifest['options']['rewrite_requires'] !== $effectiveRewriteRequires;
        $copyPhpOptionChanged = $prevManifest === null || $prevManifest['options']['copy_php'] !== $effectiveCopyPhp;
        $compiledSetChanged = $prevManifest === null || $prevManifest['options']['compiled_sources_hash'] !== $compiledSourcesHash;
        if ($rewriteOptionChanged || $copyPhpOptionChanged || $compiledSetChanged) {
            $manifestDirty = true;
        }

        $compileDone = 0;

        try {
            HierarchySymbolScanner::reset();

            /** @var array<string, string> $buildSymbolMap Lowercased FQCN => canonical `.tphp` source path */
            $buildSymbolMap = [];
            /** @var array<string, list<string>> $fileDirectParents Canonical `.tphp` path => direct parent FQCNs */
            $fileDirectParents = [];
            /**
             * @var array<string, array{
             *     mtime: int,
             *     size: int,
             *     sha1: string,
             *     unchanged: bool,
             *     declared: list<string>,
             *     parents: list<string>,
             *     raw: ?string
             * }> $sourceStates
             */
            $sourceStates = [];

            foreach ($sourceFiles as $sourceFile) {
                $canonicalSrc = PathUtil::canonicalize($sourceFile);
                clearstatcache(true, $sourceFile);
                $rawMtime = @filemtime($sourceFile);
                $rawSize = @filesize($sourceFile);
                $srcMtime = $rawMtime !== false ? $rawMtime : 0;
                $srcSize = $rawSize !== false ? $rawSize : 0;

                $prevEntry = $prevManifest['files'][$canonicalSrc] ?? null;

                if (
                    $prevEntry !== null
                    && $srcMtime === $prevEntry['mtime']
                    && $srcSize === $prevEntry['size']
                    && $srcMtime < $prevBuiltAt - 1
                ) {
                    $state = [
                        'mtime' => $srcMtime,
                        'size' => $srcSize,
                        'sha1' => $prevEntry['sha1'],
                        'unchanged' => true,
                        'declared' => $prevEntry['declared'],
                        'parents' => $prevEntry['parents'],
                        'raw' => null,
                    ];
                } else {
                    $rawSrc = @file_get_contents($sourceFile);
                    $srcStr = \is_string($rawSrc) ? $rawSrc : '';
                    $srcSha1 = sha1($srcStr);

                    if ($prevEntry !== null && $srcSha1 === $prevEntry['sha1']) {
                        if ($srcMtime !== $prevEntry['mtime']) {
                            $manifestDirty = true;
                        }
                        $state = [
                            'mtime' => $srcMtime,
                            'size' => $srcSize,
                            'sha1' => $srcSha1,
                            'unchanged' => true,
                            'declared' => $prevEntry['declared'],
                            'parents' => $prevEntry['parents'],
                            'raw' => $srcStr,
                        ];
                    } else {
                        $relations = $srcStr !== ''
                            ? HierarchySymbolScanner::extractFileRelations($srcStr)
                            : ['declared' => [], 'parents' => []];
                        $state = [
                            'mtime' => $srcMtime,
                            'size' => $srcSize,
                            'sha1' => $srcSha1,
                            'unchanged' => false,
                            'declared' => $relations['declared'],
                            'parents' => $relations['parents'],
                            'raw' => $srcStr,
                        ];
                    }
                }

                $sourceStates[$canonicalSrc] = $state;

                foreach ($state['declared'] as $fqcn) {
                    $buildSymbolMap[strtolower($fqcn)] = $canonicalSrc;
                }
                if ($state['parents'] !== []) {
                    $fileDirectParents[$canonicalSrc] = $state['parents'];
                }
            }

            /** @var array<string, ExternalAncestorEntry> $externalAncestors */
            $externalAncestors = [];
            /** @var array<string, SourceManifestEntry> $newManifestFiles */
            $newManifestFiles = [];
            /** @var array<string, CopiedManifestEntry> $newCopiedManifest */
            $newCopiedManifest = [];

            HierarchySymbolScanner::setSourceOverrides($buildSymbolMap);

            try {
                foreach ($sourceFiles as $sourceFile) {
                    $compileDone++;
                    if ($onProgress !== null) {
                        $onProgress(['phase' => 'compile', 'done' => $compileDone, 'total' => $total]);
                    }
                    $canonicalSrc = PathUtil::canonicalize($sourceFile);
                    $targetPhp = $compiledSourceMap[$canonicalSrc];
                    $srcState = $sourceStates[$canonicalSrc];
                    $prevEntry = $prevManifest['files'][$canonicalSrc] ?? null;

                    $ancestorsHash = self::resolveAncestorsHash(
                        $canonicalSrc,
                        $projectRoot,
                        $fileDirectParents,
                        $buildSymbolMap,
                        $sourceStates,
                        $prevManifest !== null ? $prevManifest['external_ancestors'] : [],
                        $prevBuiltAt,
                        $externalAncestors,
                        $manifestDirty,
                    );

                    $canSkip = $incremental
                        && ! $force
                        && $prevEntry !== null
                        && $srcState['unchanged']
                        && $ancestorsHash === $prevEntry['ancestors_hash']
                        && ! ($rewriteOptionChanged && $prevEntry['has_require'])
                        && ! ($effectiveRewriteRequires && $prevEntry['has_require'] && ($compiledSetChanged || $copyPhpOptionChanged))
                        && self::isOutputIntact($targetPhp, $prevEntry, $prevBuiltAt);

                    if ($canSkip) {
                        $needsRecompileForRequires = false;
                        $cachedRequireDiags = $prevEntry['require_diagnostics'];

                        if ($effectiveRewriteRequires && $prevEntry['has_require'] && $cachedRequireDiags !== []) {
                            $existingPhp = @file_get_contents($targetPhp);
                            if (\is_string($existingPhp)) {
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
                                    if ($checkRewrite['diagnostics'] !== $cachedRequireDiags) {
                                        $manifestDirty = true;
                                    }
                                    $cachedRequireDiags = $checkRewrite['diagnostics'];
                                }
                            }
                        } elseif (! $effectiveRewriteRequires) {
                            $cachedRequireDiags = [];
                        }

                        if (! $needsRecompileForRequires) {
                            foreach ($cachedRequireDiags as $diag) {
                                $diagnostics[] = $diag;
                            }

                            clearstatcache(true, $targetPhp);
                            $curOutMtime = @filemtime($targetPhp);
                            $outMtimeInt = $curOutMtime !== false ? $curOutMtime : $prevEntry['out_mtime'];
                            if ($outMtimeInt !== $prevEntry['out_mtime']) {
                                $manifestDirty = true;
                            }

                            $canonicalTarget = PathUtil::canonicalize($targetPhp);
                            $skipped++;
                            $emittedFiles[] = $targetPhp;
                            $compiledTargets[$canonicalTarget] = true;
                            $expectedTargets[$canonicalTarget] = true;
                            $declaredSymbolsByFile[$canonicalTarget] = $srcState['declared'];

                            $newManifestFiles[$canonicalSrc] = [
                                'mtime' => $srcState['mtime'],
                                'size' => $srcState['size'],
                                'sha1' => $srcState['sha1'],
                                'out_path' => $canonicalTarget,
                                'out_mtime' => $outMtimeInt,
                                'out_size' => $prevEntry['out_size'],
                                'out_sha1' => $prevEntry['out_sha1'],
                                'declared' => $srcState['declared'],
                                'parents' => $srcState['parents'],
                                'ancestors_hash' => $ancestorsHash,
                                'has_require' => $prevEntry['has_require'],
                                'require_diagnostics' => $cachedRequireDiags,
                            ];

                            continue;
                        }
                    }

                    $source = $srcState['raw'] ?? @file_get_contents($sourceFile);
                    if (! \is_string($source)) {
                        continue;
                    }

                    if ($resolvedOutDir === null && is_file($targetPhp) && ! self::hasGeneratedMarker($targetPhp)) {
                        $overwrittenUnmarked[] = $targetPhp;
                    }

                    $transpiled = Transpiler::transpile($source, $sourceFile);
                    $hasRequire = stripos($transpiled, 'require') !== false || stripos($transpiled, 'include') !== false;
                    /** @var list<BuildDiagnostic> $fileRequireDiags */
                    $fileRequireDiags = [];

                    if ($effectiveRewriteRequires && $hasRequire) {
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
                        $fileRequireDiags = $rewriteResult['diagnostics'];
                        foreach ($fileRequireDiags as $diag) {
                            $diagnostics[] = $diag;
                        }
                    }

                    $transpiled = self::stampGeneratedMarker($transpiled);
                    $targetDir = \dirname($targetPhp);
                    if (! is_dir($targetDir)) {
                        @mkdir($targetDir, 0775, true);
                    }

                    file_put_contents($targetPhp, $transpiled);
                    clearstatcache(true, $targetPhp);
                    $outMtimeAfterWrite = @filemtime($targetPhp);
                    $outMtimeInt = $outMtimeAfterWrite !== false ? $outMtimeAfterWrite : 0;

                    $canonicalTarget = PathUtil::canonicalize($targetPhp);
                    $compiled++;
                    $manifestDirty = true;
                    $emittedFiles[] = $targetPhp;
                    $compiledTargets[$canonicalTarget] = true;
                    $expectedTargets[$canonicalTarget] = true;
                    $declaredSymbolsByFile[$canonicalTarget] = $srcState['declared'];

                    $newManifestFiles[$canonicalSrc] = [
                        'mtime' => $srcState['mtime'],
                        'size' => $srcState['size'],
                        'sha1' => $srcState['sha1'],
                        'out_path' => $canonicalTarget,
                        'out_mtime' => $outMtimeInt,
                        'out_size' => \strlen($transpiled),
                        'out_sha1' => sha1($transpiled),
                        'declared' => $srcState['declared'],
                        'parents' => $srcState['parents'],
                        'ancestors_hash' => $ancestorsHash,
                        'has_require' => $hasRequire,
                        'require_diagnostics' => $fileRequireDiags,
                    ];
                }
            } finally {
                HierarchySymbolScanner::setSourceOverrides([]);
            }

            if ($resolvedOutDir !== null && $effectiveCopyPhp) {
                $phpCandidates = self::findPhpFiles(
                    $projectRoot,
                    $resolvedOutDir,
                    includeExtensions: false,
                    extraExclude: $extraExclude,
                );
                $copyTotal = \count($phpCandidates);
                $copyDone = 0;

                foreach ($phpCandidates as $phpFile) {
                    $copyDone++;
                    if ($onProgress !== null) {
                        $onProgress(['phase' => 'copy', 'done' => $copyDone, 'total' => $copyTotal]);
                    }
                    $canonicalSrcPhp = PathUtil::canonicalize($phpFile);
                    $targetPhp = self::resolveOutputPath($phpFile, $resolvedOutDir, $projectRoot);
                    $canonicalCandidate = PathUtil::canonicalize($targetPhp);

                    if (isset($compiledTargets[$canonicalCandidate])) {
                        continue;
                    }

                    clearstatcache(true, $phpFile);
                    $rawMtime = @filemtime($phpFile);
                    $rawSize = @filesize($phpFile);
                    $srcMtime = $rawMtime !== false ? $rawMtime : 0;
                    $srcSize = $rawSize !== false ? $rawSize : 0;
                    $prevCopy = $prevManifest['copied_files'][$canonicalSrcPhp] ?? null;

                    $copySrcUnchanged = false;
                    $copySha1 = '';
                    $rawPhp = null;

                    if (
                        $incremental
                        && ! $force
                        && $prevCopy !== null
                        && $srcMtime === $prevCopy['mtime']
                        && $srcSize === $prevCopy['size']
                        && $srcMtime < $prevBuiltAt - 1
                    ) {
                        $copySrcUnchanged = true;
                        $copySha1 = $prevCopy['sha1'];
                    } else {
                        $rawPhp = @file_get_contents($phpFile);
                        if (! \is_string($rawPhp)) {
                            continue;
                        }
                        $copySha1 = sha1($rawPhp);
                        if ($incremental && ! $force && $prevCopy !== null && $copySha1 === $prevCopy['sha1']) {
                            $copySrcUnchanged = true;
                            if ($srcMtime !== $prevCopy['mtime']) {
                                $manifestDirty = true;
                            }
                        }
                    }

                    if (
                        $copySrcUnchanged
                        && $prevCopy !== null
                        && self::isOutputIntact($targetPhp, $prevCopy, $prevBuiltAt)
                    ) {
                        clearstatcache(true, $targetPhp);
                        $curOutMtime = @filemtime($targetPhp);
                        $outMtimeInt = $curOutMtime !== false ? $curOutMtime : $prevCopy['out_mtime'];
                        if ($outMtimeInt !== $prevCopy['out_mtime']) {
                            $manifestDirty = true;
                        }

                        $copiedFiles[] = $targetPhp;
                        $copiedSourceFiles[] = $canonicalSrcPhp;
                        $expectedTargets[$canonicalCandidate] = true;
                        $declaredSymbolsByFile[$canonicalCandidate] = $prevCopy['declared'];
                        $newCopiedManifest[$canonicalSrcPhp] = [
                            'mtime' => $srcMtime,
                            'size' => $srcSize,
                            'sha1' => $copySha1,
                            'out_path' => $canonicalCandidate,
                            'out_mtime' => $outMtimeInt,
                            'out_size' => $prevCopy['out_size'],
                            'out_sha1' => $prevCopy['out_sha1'],
                            'declared' => $prevCopy['declared'],
                        ];

                        continue;
                    }

                    $targetDir = \dirname($targetPhp);
                    if (! is_dir($targetDir)) {
                        @mkdir($targetDir, 0775, true);
                    }

                    if (@copy($phpFile, $targetPhp)) {
                        clearstatcache(true, $targetPhp);
                        $outMtime = @filemtime($targetPhp);
                        $outMtimeInt = $outMtime !== false ? $outMtime : 0;
                        $phpContent = \is_string($rawPhp) ? $rawPhp : (string) @file_get_contents($targetPhp);
                        $copyDeclared = $phpContent !== '' ? ClassMapScanner::extractDeclaredSymbols($phpContent) : [];

                        $canonicalWritten = PathUtil::canonicalize($targetPhp);
                        $copied++;
                        $manifestDirty = true;
                        $copiedFiles[] = $targetPhp;
                        $copiedSourceFiles[] = $canonicalSrcPhp;
                        $expectedTargets[$canonicalWritten] = true;
                        $declaredSymbolsByFile[$canonicalWritten] = $copyDeclared;

                        $newCopiedManifest[$canonicalSrcPhp] = [
                            'mtime' => $srcMtime,
                            'size' => $srcSize,
                            'sha1' => $copySha1,
                            'out_path' => $canonicalWritten,
                            'out_mtime' => $outMtimeInt,
                            'out_size' => \strlen($phpContent),
                            'out_sha1' => $copySha1,
                            'declared' => $copyDeclared,
                        ];
                    }
                }
            }

            if ($resolvedOutDir !== null && $effectiveEmitAutoload) {
                if ($onProgress !== null) {
                    $onProgress(['phase' => 'autoload']);
                }
                $autoloadFile = AutoloadGenerator::generateOutDirAutoloader(
                    resolvedOutDir: $resolvedOutDir,
                    projectRoot: $projectRoot,
                    emittedFiles: $emittedFiles,
                    copiedFiles: $copiedFiles,
                    langFiles: Config::getFiles(),
                    declaredSymbolsByFile: $declaredSymbolsByFile,
                );
                $expectedTargets[PathUtil::canonicalize($autoloadFile)] = true;
            }

            if ($resolvedOutDir !== null && is_dir($resolvedOutDir) && self::isSafeCleanDir($resolvedOutDir, $projectRoot)) {
                $pruned = self::pruneOrphanGeneratedFiles($resolvedOutDir, $expectedTargets, $effectiveCopyPhp, $projectRoot);
            }

            if ($incremental) {
                $manifestCountChanged = $prevManifest === null
                    || \count($newManifestFiles) !== \count($prevManifest['files'])
                    || \count($newCopiedManifest) !== \count($prevManifest['copied_files'])
                    || \count($externalAncestors) !== \count($prevManifest['external_ancestors']);

                if ($manifestDirty || $compiled > 0 || $copied > 0 || $pruned > 0 || $manifestCountChanged || ! is_file($manifestPath)) {
                    BuildManifest::save($manifestPath, [
                        'schema_version' => BuildManifest::SCHEMA_VERSION,
                        'transpiler_version' => Transpiler::CACHE_VERSION,
                        'built_at' => time(),
                        'options' => [
                            'out_dir' => $resolvedOutDir,
                            'rewrite_requires' => $effectiveRewriteRequires,
                            'copy_php' => $effectiveCopyPhp,
                            'compiled_sources_hash' => $compiledSourcesHash,
                        ],
                        'files' => $newManifestFiles,
                        'copied_files' => $newCopiedManifest,
                        'external_ancestors' => $externalAncestors,
                    ]);
                }
            }

            if ($onProgress !== null) {
                $onProgress(['phase' => 'audit']);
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
                    declaredSymbolsByFile: $declaredSymbolsByFile,
                ) as $diag
            ) {
                $diagnostics[] = $diag;
            }

            if ($runHooks) {
                $hooks = Config::getAfterBuildHooks();
                if ($hooks !== []) {
                    $hookStart = microtime(true);
                    foreach ($hooks as $hook) {
                        if ($onProgress !== null) {
                            $onProgress(['phase' => 'hooks', 'elapsed' => microtime(true) - $hookStart]);
                        }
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
            }
        } finally {
            if ($onProgress !== null) {
                $onProgress(['phase' => 'done']);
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
            'duration_ms' => DurationFormatter::elapsedMs($startedAt),
        ];
    }

    /**
     * Removes generated `.php` artifacts (including orphaned `@tphp-generated` files whose
     * `.tphp` source was renamed or deleted) and the build manifest without touching handwritten `.php` files.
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

            BuildManifest::delete($projectRoot, $resolvedOutDir);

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

        BuildManifest::delete($projectRoot, null);

        /** @var array<string, true> $removedPaths */
        $removedPaths = [];

        $sourceFiles = self::findSourceFiles($projectRoot, null);
        foreach ($sourceFiles as $sourceFile) {
            $targetPhp = self::resolveOutputPath($sourceFile, null, $projectRoot);
            $canonicalTarget = PathUtil::canonicalize($targetPhp);
            if (is_file($targetPhp) && @unlink($targetPhp)) {
                $removed++;
                $removedPaths[$canonicalTarget] = true;
            }
        }

        foreach (self::findPhpFiles($projectRoot, null, includeExtensions: true) as $phpFile) {
            $canonicalPhp = PathUtil::canonicalize($phpFile);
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
     * extension `lang.paths`) while honoring `exclude` globs and `$extraExclude`.
     *
     * @param list<string> $extraExclude
     *
     * @return list<string>
     */
    public static function findSourceFiles(
        ?string $projectRoot = null,
        ?string $resolvedOutDir = null,
        bool $includeExtensions = true,
        array $extraExclude = [],
    ): array {
        return self::findFilesByExtension('tphp', $projectRoot, $resolvedOutDir, $includeExtensions, $extraExclude);
    }

    /**
     * Discovers all `.php` files matching configured `paths` (and optionally registered
     * extension `lang.paths`) while honoring `exclude` globs and `$extraExclude`.
     *
     * @param list<string> $extraExclude
     *
     * @return list<string>
     */
    public static function findPhpFiles(
        ?string $projectRoot = null,
        ?string $resolvedOutDir = null,
        bool $includeExtensions = false,
        array $extraExclude = [],
    ): array {
        return self::findFilesByExtension('php', $projectRoot, $resolvedOutDir, $includeExtensions, $extraExclude);
    }

    /**
     * @param list<string> $extraExclude
     *
     * @return list<string>
     */
    private static function findFilesByExtension(
        string $extension,
        ?string $projectRoot,
        ?string $resolvedOutDir,
        bool $includeExtensions,
        array $extraExclude = [],
    ): array {
        $root = $projectRoot ?? Config::getProjectRoot();
        $paths = Config::getPaths();
        $configExcludes = Config::getExclude();
        $normalizedExtra = self::mergeExcludes([], $extraExclude, $root);
        $excludes = self::mergeExcludes($configExcludes, $normalizedExtra, $root);
        $canonicalOutDir = $resolvedOutDir !== null ? PathUtil::canonicalize($resolvedOutDir) : null;

        /** @var array<string, true> $seen */
        $seen = [];
        /** @var list<string> $matched */
        $matched = [];

        self::scanSourceGroup($paths, $excludes, $root, $canonicalOutDir, $seen, $matched, $extension, $normalizedExtra);

        if ($includeExtensions) {
            $extensionPaths = Config::getExtensionPaths();
            if ($extensionPaths !== []) {
                $baseExtensionExcludes = array_values(array_filter(
                    $configExcludes,
                    static fn (string $pattern): bool => ! self::isGenericVendorExclude($pattern),
                ));
                $extensionExcludes = self::mergeExcludes($baseExtensionExcludes, $normalizedExtra, $root);
                self::scanSourceGroup($extensionPaths, $extensionExcludes, $root, $canonicalOutDir, $seen, $matched, $extension, $normalizedExtra);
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
     * @param list<string> $extraExcludes
     */
    private static function scanSourceGroup(
        array $paths,
        array $excludes,
        string $root,
        ?string $canonicalOutDir,
        array &$seen,
        array &$matched,
        string $extension = 'tphp',
        array $extraExcludes = [],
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
                $normFile = PathUtil::canonicalize($scanRoot);
                if (
                    ! isset($seen[$normFile])
                    && PathMatcher::isPathIncluded($normFile, $paths, $excludes, '', $root)
                    && ($extraExcludes === [] || PathMatcher::isPathIncluded($normFile, ['**'], $extraExcludes, '', $root))
                ) {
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
                static function (mixed $current) use ($excludes, $extraExcludes, $root, $canonicalOutDir, $extension): bool {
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

                    if ($extraExcludes !== [] && ! PathMatcher::isPathIncluded($normDir . '/__tphp_probe__/__tphp_probe__', ['**'], $extraExcludes, '', $root)) {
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

                if (
                    ! isset($seen[$normFile])
                    && PathMatcher::isPathIncluded($normFile, $paths, $excludes, '', $root)
                    && ($extraExcludes === [] || PathMatcher::isPathIncluded($normFile, ['**'], $extraExcludes, '', $root))
                ) {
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
     * @param list<string> $base
     * @param list<string> $extra
     *
     * @return list<string>
     */
    private static function mergeExcludes(array $base, array $extra, string $projectRoot): array
    {
        if ($extra === []) {
            return $base;
        }

        $merged = $base;
        foreach ($extra as $pattern) {
            $normalized = self::normalizeExcludePattern($pattern, $projectRoot);
            if ($normalized !== '' && ! \in_array($normalized, $merged, true)) {
                $merged[] = $normalized;
            }
        }

        return $merged;
    }

    private static function normalizeExcludePattern(string $pattern, string $projectRoot): string
    {
        $norm = str_replace('\\', '/', trim($pattern));
        if ($norm === '') {
            return '';
        }

        if (str_ends_with($norm, '/') && $norm !== '/') {
            return $norm . '**';
        }

        if (! str_contains($norm, '*')) {
            $abs = PathUtil::resolveProjectPath($norm, $projectRoot);
            if (is_dir($abs)) {
                return rtrim($norm, '/') . '/**';
            }
        }

        return $norm;
    }

    /**
     * Computes a deterministic content-hash digest across all transitive ancestor `.tphp` and
     * external `.php` files referenced by `$canonicalSource` via `extends`, `implements`, or trait `use`.
     *
     * @param array<string, list<string>> $fileDirectParents
     * @param array<string, string> $buildSymbolMap
     * @param array<string, array{
     *     mtime: int,
     *     size: int,
     *     sha1: string,
     *     unchanged: bool,
     *     declared: list<string>,
     *     parents: list<string>,
     *     raw: ?string
     * }> $sourceStates
     * @param array<string, ExternalAncestorEntry> $prevExternalAncestors
     * @param array<string, ExternalAncestorEntry> $externalAncestors
     */
    private static function resolveAncestorsHash(
        string $canonicalSource,
        string $projectRoot,
        array $fileDirectParents,
        array &$buildSymbolMap,
        array $sourceStates,
        array $prevExternalAncestors,
        int $prevBuiltAt,
        array &$externalAncestors,
        bool &$manifestDirty,
    ): string {
        $queue = $fileDirectParents[$canonicalSource] ?? [];
        if ($queue === []) {
            return '';
        }

        /** @var array<string, true> $visitedFiles */
        $visitedFiles = [$canonicalSource => true];
        /** @var array<string, true> $visitedFqcns */
        $visitedFqcns = [];
        /** @var array<string, string> $ancestorHashes */
        $ancestorHashes = [];
        $qIdx = 0;

        while (isset($queue[$qIdx])) {
            $parentFqcn = ltrim($queue[$qIdx++], '\\');
            $lowerFqcn = strtolower($parentFqcn);
            if ($lowerFqcn === '' || isset($visitedFqcns[$lowerFqcn])) {
                continue;
            }
            $visitedFqcns[$lowerFqcn] = true;

            $parentFile = $buildSymbolMap[$lowerFqcn]
                ?? ComposerProjectIndex::locateClassFile($parentFqcn, $projectRoot)
                ?? HierarchySymbolScanner::locateClassFile($parentFqcn);
            if ($parentFile === null || ! is_file($parentFile)) {
                $ancestorHashes['missing:' . $lowerFqcn] = '';

                continue;
            }

            $canonicalParent = PathUtil::canonicalize($parentFile);
            if (! isset($buildSymbolMap[$lowerFqcn])) {
                $buildSymbolMap[$lowerFqcn] = $canonicalParent;
                HierarchySymbolScanner::setSourceOverrides($buildSymbolMap);
            }
            if (isset($visitedFiles[$canonicalParent])) {
                continue;
            }
            $visitedFiles[$canonicalParent] = true;

            if (isset($sourceStates[$canonicalParent])) {
                $ancestorHashes[$canonicalParent] = $sourceStates[$canonicalParent]['sha1'];
                $grandParents = $fileDirectParents[$canonicalParent] ?? [];
            } else {
                if (! isset($externalAncestors[$canonicalParent])) {
                    clearstatcache(true, $canonicalParent);
                    $rawMtime = @filemtime($canonicalParent);
                    $rawSize = @filesize($canonicalParent);
                    $pMtime = $rawMtime !== false ? $rawMtime : 0;
                    $pSize = $rawSize !== false ? $rawSize : 0;
                    $prevExt = $prevExternalAncestors[$canonicalParent] ?? null;

                    if (
                        $prevExt !== null
                        && $pMtime === $prevExt['mtime']
                        && $pSize === $prevExt['size']
                        && $pMtime < $prevBuiltAt - 1
                    ) {
                        $externalAncestors[$canonicalParent] = $prevExt;
                    } else {
                        $rawParent = @file_get_contents($canonicalParent);
                        $parentStr = \is_string($rawParent) ? $rawParent : '';
                        $pSha1 = sha1($parentStr);

                        if ($prevExt !== null && $pSha1 === $prevExt['sha1']) {
                            if ($pMtime !== $prevExt['mtime']) {
                                $manifestDirty = true;
                            }
                            $externalAncestors[$canonicalParent] = [
                                'mtime' => $pMtime,
                                'size' => $pSize,
                                'sha1' => $pSha1,
                                'parents' => $prevExt['parents'],
                            ];
                        } else {
                            $manifestDirty = true;
                            $externalAncestors[$canonicalParent] = [
                                'mtime' => $pMtime,
                                'size' => $pSize,
                                'sha1' => $pSha1,
                                'parents' => $parentStr !== ''
                                    ? HierarchySymbolScanner::extractFileRelations($parentStr)['parents']
                                    : [],
                            ];
                        }
                    }
                }

                $ancestorHashes[$canonicalParent] = $externalAncestors[$canonicalParent]['sha1'];
                $grandParents = $externalAncestors[$canonicalParent]['parents'];
            }

            foreach ($grandParents as $gp) {
                $queue[] = $gp;
            }
        }

        if ($ancestorHashes === []) {
            return '';
        }

        ksort($ancestorHashes);
        $parts = [];
        foreach ($ancestorHashes as $path => $hash) {
            $parts[] = $path . '=' . $hash;
        }

        return sha1(implode("\n", $parts));
    }

    /**
     * Verifies an emitted or copied `.php` output artifact still exists and matches its manifest fingerprint.
     *
     * @param SourceManifestEntry|CopiedManifestEntry $entry
     */
    private static function isOutputIntact(string $targetPhp, array $entry, int $prevBuiltAt): bool
    {
        clearstatcache(true, $targetPhp);
        if (! is_file($targetPhp)) {
            return false;
        }

        if (PathUtil::canonicalize($targetPhp) !== $entry['out_path']) {
            return false;
        }

        $outSize = @filesize($targetPhp);
        $outMtime = @filemtime($targetPhp);
        if ($outSize === false || $outMtime === false || $outSize !== $entry['out_size']) {
            return false;
        }

        if ($outMtime === $entry['out_mtime'] && $outMtime < $prevBuiltAt - 1) {
            return true;
        }

        $curSha1 = @sha1_file($targetPhp);

        return $curSha1 !== false && $curSha1 === $entry['out_sha1'];
    }

    /**
     * @param array<string, string> $compiledSourceMap
     */
    private static function hashCompiledSourceMap(array $compiledSourceMap): string
    {
        $parts = [];
        foreach ($compiledSourceMap as $src => $dst) {
            $parts[] = $src . '=>' . $dst;
        }

        return sha1(implode("\n", $parts));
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
            $canonicalRoot = PathUtil::canonicalize($projectRoot);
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
        $normOutDir = PathUtil::canonicalize($resolvedOutDir);
        $normRoot = PathUtil::canonicalize($projectRoot);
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
            $canonical = PathUtil::canonicalize($real !== false ? $real : $item->getPathname());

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

            $full = PathUtil::isAbsolute($norm) ? $norm : ($root . '/' . ltrim($norm, '/'));

            $starPos = strpos($full, '*');
            if ($starPos === false) {
                if (is_dir($full) || is_file($full)) {
                    $scanRoots[] = PathUtil::canonicalize($full);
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
                $scanRoots[] = PathUtil::canonicalize($dirCandidate);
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
        $cleanTarget = PathUtil::canonicalize($resolvedOutDir);
        $normRoot = PathUtil::canonicalize($projectRoot);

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

        return PathUtil::isAbsolute($norm)
            ? $norm
            : (rtrim(str_replace('\\', '/', $projectRoot), '/') . '/' . ltrim($norm, '/'));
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
}
