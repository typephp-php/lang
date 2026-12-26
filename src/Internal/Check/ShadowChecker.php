<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Check;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Lsp\ComposerProjectIndex;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Lsp\UriMapper;
use TypePHP\Lang\Internal\Transpiler\HierarchySymbolScanner;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Internal\Util\PathUtil;
use TypePHP\Lang\Lang;
use TypePHP\Lang\SourceMap;

/**
 * Tool-agnostic orchestrator running any `AnalyzerAdapter` against an isolated `lspMode: true`
 * shadow workspace (`tphp-check-<hash>`) and remapping findings back to exact `.tphp` paths/lines.
 *
 * @phpstan-import-type CheckDiagnostic from AnalyzerAdapter
 * @phpstan-import-type ProgressEvent from CheckProgressRenderer
 * @phpstan-import-type ShadowSourceEntry from ShadowManifest
 * @phpstan-import-type ShadowExternalAncestorEntry from ShadowManifest
 * @phpstan-import-type ShadowTrackedFileEntry from ShadowManifest
 * @phpstan-import-type ShadowResultCacheEntry from ShadowManifest
 * @phpstan-import-type ShadowManifestData from ShadowManifest
 *
 * @internal
 */
final class ShadowChecker
{
    public const CHECK_AUTOLOAD_FILENAME = '.tphp-check-autoload.php';

    private const SKIP_DIRS = [
        '.git' => true,
        'vendor' => true,
        'node_modules' => true,
        '.idea' => true,
        '.vscode' => true,
        '.phpunit.cache' => true,
        '.phpstan.cache' => true,
        '.phpstan-cache' => true,
        '.psalm.cache' => true,
        '.psalm-cache' => true,
        '.tphp-lsp' => true,
        '.tphp-check' => true,
    ];

    private const SOFT_SKIP_DIRS = [
        'build' => true,
        'dist' => true,
    ];

    private const DEFAULT_PRESERVED_SHADOW_DIR_NAMES = [
        '.phpstan.cache',
        '.phpstan-cache',
        '.psalm.cache',
        '.psalm-cache',
    ];

    private const WORKSPACE_META_FILES = [
        'composer.json',
        'composer.lock',
        'typephp.php',
        'vendor/composer/installed.json',
        'vendor/composer/autoload_psr4.php',
        'vendor/composer/autoload_classmap.php',
        'vendor/composer/autoload_files.php',
    ];

    private const SKIP_ROOT_DIRS = [
        'storage' => true,
        'var' => true,
        'cache' => true,
    ];

    private const ROOT_CONFIG_FILENAMES = [
        'psalm.xml' => true,
        'psalm.xml.dist' => true,
        'psalm.dist.xml' => true,
        'psalm-baseline.xml' => true,
        'mago.toml' => true,
    ];

    /**
     * @var list<AnalyzerAdapter>
     */
    private readonly array $adapters;

    /**
     * @param list<AnalyzerAdapter>|null $adapters
     */
    public function __construct(?array $adapters = null)
    {
        $this->adapters = $adapters ?? [
            new PhpStanAdapter(),
            new PsalmAdapter(),
        ];
    }

    /**
     * @param list<string> $paths User-supplied file/directory paths
     * @param list<string> $extraArgs Raw pass-through flags forwarded after `--`
     * @param (callable(ProgressEvent): void)|null $onProgress
     *
     * @return array{
     *     ok: bool,
     *     exitCode: int,
     *     tool: string,
     *     diagnostics: list<CheckDiagnostic>,
     *     targets: list<string>,
     *     checkedFiles: int,
     *     recompiledFiles: int,
     *     skippedFiles: int,
     *     cacheHit: bool,
     *     durationMs: int,
     *     error: ?string
     * }
     */
    public function check(
        string $projectRoot,
        string $tool = 'auto',
        array $paths = [],
        array $extraArgs = [],
        ?string $shadowDirOverride = null,
        bool $fresh = false,
        ?callable $onProgress = null,
        bool $noCache = false,
    ): array {
        $startedAt = hrtime(true);
        $elapsedMs = static fn (): int => max(0, (int) round((hrtime(true) - $startedAt) / 1_000_000));

        $realProject = realpath($projectRoot);
        $normProject = UriMapper::normalizePath($realProject !== false ? $realProject : $projectRoot);

        $resolved = $this->resolveAdapter($tool, $normProject, $extraArgs);
        if ($resolved['adapter'] === null || $resolved['binary'] === null) {
            return [
                'ok' => false,
                'exitCode' => 1,
                'tool' => $resolved['toolName'],
                'diagnostics' => [],
                'targets' => [],
                'checkedFiles' => 0,
                'recompiledFiles' => 0,
                'skippedFiles' => 0,
                'cacheHit' => false,
                'durationMs' => $elapsedMs(),
                'error' => $resolved['error'] ?? 'Could not resolve static analyzer.',
            ];
        }

        $adapter = $resolved['adapter'];
        $binary = $resolved['binary'];

        if (($paths === [] || $adapter->requiresConfig()) && ! $adapter->hasConfig($normProject, $extraArgs)) {
            $suggestedPath = is_dir($normProject . '/app') && ! is_dir($normProject . '/src') ? 'app' : 'src';

            return [
                'ok' => false,
                'exitCode' => 1,
                'tool' => $adapter->name(),
                'diagnostics' => [],
                'targets' => [],
                'checkedFiles' => 0,
                'recompiledFiles' => 0,
                'skippedFiles' => 0,
                'cacheHit' => false,
                'durationMs' => $elapsedMs(),
                'error' => $adapter->missingConfigHint($suggestedPath),
            ];
        }

        $displayTargets = $paths !== []
            ? array_values(array_filter(
                array_map(static fn (string $p): string => str_replace('\\', '/', trim($p)), $paths),
                static fn (string $p): bool => $p !== '',
            ))
            : $adapter->configuredPaths($normProject, $extraArgs);

        $missingPathError = self::validateTargetPaths($paths, $normProject);
        if ($missingPathError !== null) {
            return [
                'ok' => false,
                'exitCode' => 1,
                'tool' => $adapter->name(),
                'diagnostics' => [],
                'targets' => $displayTargets,
                'checkedFiles' => 0,
                'recompiledFiles' => 0,
                'skippedFiles' => 0,
                'cacheHit' => false,
                'durationMs' => $elapsedMs(),
                'error' => $missingPathError,
            ];
        }

        $shadowRoot = $this->resolveShadowRoot($normProject, $shadowDirOverride);
        if ($fresh && is_dir($shadowRoot) && self::isSafeShadowDeleteTarget($shadowRoot, $normProject)) {
            ShadowWorkspace::deleteDirectorySafe($shadowRoot);
        }

        $workspace = new ShadowWorkspace($normProject, $shadowRoot);
        $mapper = $workspace->uriMapper();

        $normalizedTargetAbsPaths = $this->normalizeTargetPaths($paths, $normProject);
        $syncResult = $this->syncShadowWorkspace(
            $workspace,
            $adapter,
            $normProject,
            $shadowRoot,
            $normalizedTargetAbsPaths,
            $extraArgs,
            $onProgress,
        );

        if ($syncResult['diagnostics'] !== []) {
            if ($onProgress !== null) {
                $onProgress(['phase' => 'done']);
            }

            return [
                'ok' => true,
                'exitCode' => 1,
                'tool' => $adapter->name(),
                'diagnostics' => $syncResult['diagnostics'],
                'targets' => $displayTargets,
                'checkedFiles' => $syncResult['checkedFiles'],
                'recompiledFiles' => $syncResult['recompiledFiles'],
                'skippedFiles' => $syncResult['skippedFiles'],
                'cacheHit' => false,
                'durationMs' => $elapsedMs(),
                'error' => null,
            ];
        }

        $shadowArgs = $this->mapPathsToShadowArgs($paths, $normProject, $mapper);
        $canUseResultCache = ! $fresh && ! $noCache && $adapter->isCacheableInvocation($extraArgs);
        $invocationKey = self::buildInvocationKey($adapter->name(), $shadowArgs, $extraArgs);
        $workspaceHash = self::finalizeWorkspaceHash($syncResult['workspaceHashBase'], $binary);

        if ($canUseResultCache) {
            $cachedEntry = $syncResult['manifestData']['result_cache'][$invocationKey] ?? null;
            if ($cachedEntry !== null && $cachedEntry['workspace_hash'] === $workspaceHash) {
                if ($onProgress !== null) {
                    $onProgress(['phase' => 'done']);
                }

                $cachedDiags = $cachedEntry['diagnostics'];

                return [
                    'ok' => true,
                    'exitCode' => self::hasErrorSeverity($cachedDiags) ? 1 : 0,
                    'tool' => $adapter->name(),
                    'diagnostics' => $cachedDiags,
                    'targets' => $displayTargets,
                    'checkedFiles' => $syncResult['checkedFiles'],
                    'recompiledFiles' => $syncResult['recompiledFiles'],
                    'skippedFiles' => $syncResult['skippedFiles'],
                    'cacheHit' => true,
                    'durationMs' => $elapsedMs(),
                    'error' => null,
                ];
            }
        }

        $command = $adapter->buildCommand($binary, $shadowArgs, $extraArgs);
        $extraEnv = $syncResult['shadowAutoloadPath'] !== ''
            ? ['TPHP_CHECK_AUTOLOAD' => $syncResult['shadowAutoloadPath']]
            : null;
        $procResult = $this->runProcess($command, $shadowRoot, $adapter->name(), $onProgress, $extraEnv);

        if ($procResult === null) {
            if ($onProgress !== null) {
                $onProgress(['phase' => 'done']);
            }

            return [
                'ok' => false,
                'exitCode' => 1,
                'tool' => $adapter->name(),
                'diagnostics' => [],
                'targets' => $displayTargets,
                'checkedFiles' => $syncResult['checkedFiles'],
                'recompiledFiles' => $syncResult['recompiledFiles'],
                'skippedFiles' => $syncResult['skippedFiles'],
                'cacheHit' => false,
                'durationMs' => $elapsedMs(),
                'error' => 'Failed to start analyzer process: ' . implode(' ', $command),
            ];
        }

        $parsed = $adapter->parseOutput($procResult['stdout'], $procResult['stderr'], $procResult['exitCode']);
        if (! $parsed['ok']) {
            if ($onProgress !== null) {
                $onProgress(['phase' => 'done']);
            }

            return [
                'ok' => false,
                'exitCode' => 1,
                'tool' => $adapter->name(),
                'diagnostics' => [],
                'targets' => $displayTargets,
                'checkedFiles' => $syncResult['checkedFiles'],
                'recompiledFiles' => $syncResult['recompiledFiles'],
                'skippedFiles' => $syncResult['skippedFiles'],
                'cacheHit' => false,
                'durationMs' => $elapsedMs(),
                'error' => self::scrubShadowPaths($parsed['error'], $shadowRoot),
            ];
        }

        $remapped = $this->remapDiagnostics(
            $parsed['diagnostics'],
            $normProject,
            $shadowRoot,
            $onProgress,
            $syncResult['symbolMap'],
        );

        if ($adapter->isCacheableInvocation($extraArgs)) {
            $updatedManifest = $syncResult['manifestData'];
            $resultCache = $updatedManifest['result_cache'];
            unset($resultCache[$invocationKey]);
            $resultCache[$invocationKey] = [
                'workspace_hash' => $workspaceHash,
                'diagnostics' => $remapped,
            ];
            if (\count($resultCache) > ShadowManifest::MAX_RESULT_CACHE_ENTRIES) {
                $resultCache = \array_slice($resultCache, -ShadowManifest::MAX_RESULT_CACHE_ENTRIES, null, true);
            }
            $updatedManifest['result_cache'] = $resultCache;
            ShadowManifest::save($syncResult['manifestPath'], $updatedManifest);
        }

        if ($onProgress !== null) {
            $onProgress(['phase' => 'done']);
        }

        return [
            'ok' => true,
            'exitCode' => self::hasErrorSeverity($remapped) ? 1 : 0,
            'tool' => $adapter->name(),
            'diagnostics' => $remapped,
            'targets' => $displayTargets,
            'checkedFiles' => $syncResult['checkedFiles'],
            'recompiledFiles' => $syncResult['recompiledFiles'],
            'skippedFiles' => $syncResult['skippedFiles'],
            'cacheHit' => false,
            'durationMs' => $elapsedMs(),
            'error' => null,
        ];
    }

    /**
     * Remaps shadow `.php` paths, lines, and columns back to real `.tphp` / `.php` project paths
     * using lazy `SourceMap` computation only for `.tphp` files that actually reported diagnostics.
     *
     * @param list<CheckDiagnostic> $diagnostics
     * @param (callable(ProgressEvent): void)|null $onProgress
     * @param array<string, string> $symbolMap Lowercased FQCN => canonical source file path
     *
     * @return list<CheckDiagnostic>
     */
    public function remapDiagnostics(
        array $diagnostics,
        string $projectRoot,
        string $shadowRoot,
        ?callable $onProgress = null,
        array $symbolMap = [],
    ): array {
        $normProject = UriMapper::normalizePath($projectRoot);
        $realShadow = realpath($shadowRoot);
        $normShadow = UriMapper::normalizePath($realShadow !== false ? $realShadow : $shadowRoot);

        /** @var array<string, array{source: string, code: string, map: SourceMap, genLineStarts: list<int>}|null> $mapCache */
        $mapCache = [];
        /** @var list<CheckDiagnostic> $remapped */
        $remapped = [];

        if ($symbolMap !== []) {
            HierarchySymbolScanner::setSourceOverrides($symbolMap);
        }

        try {
            $totalDiags = \count($diagnostics);
            foreach ($diagnostics as $idx => $diag) {
                if ($onProgress !== null) {
                    $onProgress(['phase' => 'remap', 'done' => $idx + 1, 'total' => $totalDiags]);
                }
                $rawFile = $diag['file'];
                if ($rawFile === '') {
                    $remapped[] = $diag;

                    continue;
                }

                $normRaw = str_replace('\\', '/', $rawFile);
                if (str_starts_with($normRaw, '//?/')) {
                    $normRaw = substr($normRaw, 4);
                }

                $absFile = PathUtil::isAbsolute($normRaw) ? $normRaw : ($normShadow . '/' . ltrim($normRaw, '/'));
                $realFile = realpath($absFile);
                $normFile = UriMapper::normalizePath($realFile !== false ? $realFile : $absFile);

                $rel = UriMapper::relativePathIfInside($normFile, $normShadow);
                if ($rel === null) {
                    $relProject = UriMapper::relativePathIfInside($normFile, $normProject);
                    $diag['file'] = $relProject ?? $normFile;
                    $remapped[] = $diag;

                    continue;
                }

                if (str_ends_with(strtolower($rel), '.php')) {
                    $tphpRel = substr($rel, 0, -4) . '.tphp';
                    $tphpAbs = $normProject . '/' . $tphpRel;

                    if (is_file($tphpAbs)) {
                        if (! \array_key_exists($tphpAbs, $mapCache)) {
                            $src = @file_get_contents($tphpAbs);
                            if (\is_string($src)) {
                                $res = Lang::transpileWithMap($src, $tphpAbs, tolerant: true, lspMode: true);
                                $mapCache[$tphpAbs] = [
                                    'source' => $src,
                                    'code' => $res->code,
                                    'map' => $res->sourceMap,
                                    'genLineStarts' => self::computeLineStarts($res->code),
                                ];
                            } else {
                                $mapCache[$tphpAbs] = null;
                            }
                        }

                        $entry = $mapCache[$tphpAbs];
                        $diag['file'] = $tphpRel;

                        if ($entry !== null && $diag['line'] > 0) {
                            $mappedPos = self::remapSinglePosition(
                                $entry['map'],
                                $entry['genLineStarts'],
                                $entry['code'],
                                $diag['line'],
                                $diag['column'],
                            );
                            $diag['line'] = $mappedPos['line'];
                            $diag['column'] = $mappedPos['column'];
                        }

                        $remapped[] = $diag;

                        continue;
                    }
                }

                $diag['file'] = $rel;
                $remapped[] = $diag;
            }
        } finally {
            if ($symbolMap !== []) {
                HierarchySymbolScanner::setSourceOverrides([]);
            }
        }

        return $remapped;
    }

    /**
     * @param list<int> $genLineStarts
     *
     * @return array{line: int, column: int}
     */
    private static function remapSinglePosition(
        SourceMap $map,
        array $genLineStarts,
        string $genCode,
        int $line1,
        int $col1,
    ): array {
        $genLine0 = max(0, $line1 - 1);

        if ($col1 <= 0) {
            $relPos = self::findRelocationSourcePosition($map, $genLineStarts, $genCode, $genLine0);
            if ($relPos !== null) {
                return [
                    'line' => $relPos['line'] + 1,
                    'column' => 0,
                ];
            }

            $mapped = $map->toSourcePosition($genLine0, 0, utf16: false);

            return [
                'line' => $mapped['line'] + 1,
                'column' => 0,
            ];
        }

        $genOffset = $map->generatedPositionToOffset($genLine0, $col1 - 1, utf16: false);
        if ($map->isSyntheticInsertion($genOffset, $genOffset)) {
            $relPos = self::findRelocationSourcePosition($map, $genLineStarts, $genCode, $genLine0);
            if ($relPos !== null) {
                return [
                    'line' => $relPos['line'] + 1,
                    'column' => $relPos['column'] + 1,
                ];
            }
        }

        $mapped = $map->toSourcePosition($genLine0, $col1 - 1, utf16: false);

        return [
            'line' => $mapped['line'] + 1,
            'column' => $mapped['column'] + 1,
        ];
    }

    /**
     * When an analyzer omits columns (PHPStan), checks whether a generated PHPDoc tag line
     * holds a relocated span and maps directly to that span's original `.tphp` line.
     *
     * @param list<int> $genLineStarts
     *
     * @return array{line: int, column: int}|null
     */
    private static function findRelocationSourcePosition(
        SourceMap $map,
        array $genLineStarts,
        string $genCode,
        int $genLine0,
    ): ?array {
        if (! isset($genLineStarts[$genLine0])) {
            return null;
        }

        $lineStart = $genLineStarts[$genLine0];
        $lineEnd = $genLineStarts[$genLine0 + 1] ?? \strlen($genCode);
        $lineText = substr($genCode, $lineStart, max(0, $lineEnd - $lineStart));
        $trimmed = ltrim($lineText, " \t/*");

        if (! str_starts_with($trimmed, '@')) {
            return null;
        }

        foreach ($map->relocations() as $rel) {
            if ($rel['genStart'] >= $lineStart && $rel['genStart'] < $lineEnd) {
                return $map->toSourcePosition($genLine0, $rel['genStart'] - $lineStart, utf16: false);
            }
        }

        return null;
    }

    /**
     * Synchronizes composer entries, root/nested analyzer configs, `.stub` files, handwritten `.php`
     * symlinks, and `lspMode: true` `.tphp` -> `.php` outputs using a content-hashed `ShadowManifest`
     * with transitive ancestor invalidation and orphan pruning.
     *
     * @param list<string>|null $targetAbsPaths Null means check all project `.tphp` files
     * @param list<string> $extraArgs Raw pass-through CLI flags after `--`
     * @param (callable(ProgressEvent): void)|null $onProgress
     *
     * @return array{
     *     diagnostics: list<CheckDiagnostic>,
     *     checkedFiles: int,
     *     recompiledFiles: int,
     *     skippedFiles: int,
     *     shadowAutoloadPath: string,
     *     symbolMap: array<string, string>,
     *     manifestPath: string,
     *     manifestData: ShadowManifestData,
     *     workspaceHashBase: string
     * }
     */
    private function syncShadowWorkspace(
        ShadowWorkspace $workspace,
        AnalyzerAdapter $adapter,
        string $projectRoot,
        string $shadowRoot,
        ?array $targetAbsPaths,
        array $extraArgs = [],
        ?callable $onProgress = null,
    ): array {
        if (! is_dir($shadowRoot)) {
            @mkdir($shadowRoot, 0775, true);
        }

        [$preservedProjectDirs, $preservedShadowDirs] = self::resolvePreservedDirs(
            $adapter,
            $projectRoot,
            $shadowRoot,
            $extraArgs,
        );
        $explicitTargets = self::resolveExplicitTargets(
            $adapter,
            $projectRoot,
            $targetAbsPaths,
            $extraArgs,
        );

        $workspace->syncTopLevelComposerEntries();

        $versionFile = $shadowRoot . '/' . ShadowWorkspace::VERSION_FILENAME;
        $forceRecompile = ! is_file($versionFile)
            || trim((string) @file_get_contents($versionFile)) !== Transpiler::CACHE_VERSION;

        $manifestPath = ShadowManifest::resolvePath($shadowRoot);
        $prevManifest = ! $forceRecompile
            ? ShadowManifest::load($manifestPath, Transpiler::CACHE_VERSION, $projectRoot)
            : null;
        $prevSyncedAt = $prevManifest !== null ? $prevManifest['synced_at'] : 0;
        $manifestDirty = $prevManifest === null;

        /** @var list<string> $tphpFiles */
        $tphpFiles = [];
        /** @var list<string> $phpFiles */
        $phpFiles = [];
        /** @var list<string> $copyConfigFiles */
        $copyConfigFiles = [];

        $dirIter = new RecursiveDirectoryIterator($projectRoot, FilesystemIterator::SKIP_DOTS);
        $filterIter = new RecursiveCallbackFilterIterator(
            $dirIter,
            static function (mixed $current) use ($projectRoot, $preservedProjectDirs, $explicitTargets): bool {
                if (! ($current instanceof SplFileInfo)) {
                    return false;
                }

                if ($current->isDir()) {
                    $name = $current->getFilename();
                    if (isset(self::SKIP_DIRS[$name])) {
                        return false;
                    }

                    $realDir = $current->getRealPath();
                    $normDir = UriMapper::normalizePath($realDir !== false ? $realDir : $current->getPathname());
                    if (self::isPreservedOrInside($normDir, $preservedProjectDirs)) {
                        return false;
                    }

                    if (self::isInsideSoftSkippedDir($normDir, $projectRoot)) {
                        return self::isPreservedOrInside($normDir, $explicitTargets)
                            || self::isAncestorOfPreserved($normDir, $explicitTargets);
                    }

                    return true;
                }

                $filename = $current->getFilename();
                $lower = strtolower($filename);
                $ext = strtolower($current->getExtension());

                $isRelevant = $ext === 'tphp'
                    || $ext === 'php'
                    || $ext === 'stub'
                    || $ext === 'phpstub'
                    || $ext === 'stubphp'
                    || str_ends_with($lower, '.neon')
                    || str_ends_with($lower, '.neon.dist');

                if (! $isRelevant) {
                    $parent = UriMapper::normalizePath($current->getPath());
                    $isRelevant = UriMapper::pathsEqual($parent, $projectRoot) && isset(self::ROOT_CONFIG_FILENAMES[$lower]);
                }

                if (! $isRelevant) {
                    return false;
                }

                $realFile = $current->getRealPath();
                $normFile = UriMapper::normalizePath($realFile !== false ? $realFile : $current->getPathname());
                $normParent = UriMapper::normalizePath(\dirname($normFile));

                if (self::isInsideSoftSkippedDir($normParent, $projectRoot)) {
                    return self::isPreservedOrInside($normFile, $explicitTargets);
                }

                return true;
            },
        );

        foreach (new RecursiveIteratorIterator($filterIter) as $fileInfo) {
            if (! ($fileInfo instanceof SplFileInfo) || ! $fileInfo->isFile()) {
                continue;
            }
            $real = $fileInfo->getRealPath();
            $norm = UriMapper::normalizePath($real !== false ? $real : $fileInfo->getPathname());
            $ext = strtolower($fileInfo->getExtension());

            if ($ext === 'tphp') {
                $tphpFiles[] = $norm;
            } elseif ($ext === 'php') {
                $phpFiles[] = $norm;
            } else {
                $copyConfigFiles[] = $norm;
            }
        }

        /** @var array<string, true> $knownProjectFiles */
        $knownProjectFiles = [];
        foreach ($tphpFiles as $f) {
            $knownProjectFiles[$f] = true;
        }
        foreach ($phpFiles as $f) {
            $knownProjectFiles[$f] = true;
        }
        foreach ($copyConfigFiles as $f) {
            $knownProjectFiles[$f] = true;
        }

        /** @var list<string> $expectedShadowDirs */
        $expectedShadowDirs = [];

        foreach ($adapter->extraShadowFiles($projectRoot, $extraArgs) as $extraEntry) {
            $real = realpath($extraEntry);
            $norm = UriMapper::normalizePath($real !== false ? $real : $extraEntry);
            $relExtra = UriMapper::relativePathIfInside($norm, $projectRoot);
            if ($relExtra === null || str_starts_with(strtolower($relExtra), 'vendor/')) {
                continue;
            }

            if (is_dir($norm)) {
                $shadowExtraDir = $shadowRoot . '/' . $relExtra;
                if (! is_dir($shadowExtraDir)) {
                    @mkdir($shadowExtraDir, 0775, true);
                }
                if (! \in_array($shadowExtraDir, $expectedShadowDirs, true)) {
                    $expectedShadowDirs[] = $shadowExtraDir;
                }

                continue;
            }

            if (isset($knownProjectFiles[$norm]) || ! is_file($norm)) {
                continue;
            }
            $knownProjectFiles[$norm] = true;
            $copyConfigFiles[] = $norm;
        }

        /** @var array<string, true> $expectedShadowFiles */
        $expectedShadowFiles = [];
        /** @var array<string, true> $shadowedPhpTargets */
        $shadowedPhpTargets = [];
        /** @var array<string, string> $symbolMap */
        $symbolMap = [];
        /** @var array<string, list<string>> $fileDirectParents */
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

        foreach ($tphpFiles as $tphpFile) {
            clearstatcache(true, $tphpFile);
            $rawMtime = @filemtime($tphpFile);
            $rawSize = @filesize($tphpFile);
            $srcMtime = $rawMtime !== false ? $rawMtime : 0;
            $srcSize = $rawSize !== false ? $rawSize : 0;
            $prevEntry = $prevManifest['files'][$tphpFile] ?? null;

            if (
                $prevEntry !== null
                && $srcMtime === $prevEntry['mtime']
                && $srcSize === $prevEntry['size']
                && $srcMtime < $prevSyncedAt - 1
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
                $rawSrc = @file_get_contents($tphpFile);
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

            $sourceStates[$tphpFile] = $state;

            foreach ($state['declared'] as $fqcn) {
                $symbolMap[strtolower($fqcn)] = $tphpFile;
            }
            if ($state['parents'] !== []) {
                $fileDirectParents[$tphpFile] = $state['parents'];
            }
        }

        HierarchySymbolScanner::reset();
        HierarchySymbolScanner::setSourceOverrides($symbolMap);

        /** @var array<string, ShadowExternalAncestorEntry> $externalAncestors */
        $externalAncestors = [];
        /** @var array<string, ShadowSourceEntry> $newManifestFiles */
        $newManifestFiles = [];
        /** @var list<CheckDiagnostic> $transpileErrors */
        $transpileErrors = [];

        $totalSyncFiles = \count($tphpFiles) + \count($phpFiles);
        $syncedCount = 0;
        $checkedFiles = 0;
        $recompiledFiles = 0;
        $skippedFiles = 0;

        try {
            foreach ($tphpFiles as $tphpFile) {
                $shadowPhp = $workspace->uriMapper()->toShadowPath($tphpFile);
                $shadowedPhpTargets[$shadowPhp] = true;
                $expectedShadowFiles[$shadowPhp] = true;

                $isCheckedTarget = $targetAbsPaths === null || self::matchesTargetPath($tphpFile, $targetAbsPaths);
                if ($isCheckedTarget) {
                    $checkedFiles++;
                }
                $syncedCount++;
                if ($onProgress !== null) {
                    $onProgress(['phase' => 'sync', 'done' => $syncedCount, 'total' => $totalSyncFiles]);
                }

                $srcState = $sourceStates[$tphpFile];
                $prevEntry = $prevManifest['files'][$tphpFile] ?? null;

                $ancestorsHash = self::resolveAncestorsHash(
                    $tphpFile,
                    $projectRoot,
                    $fileDirectParents,
                    $symbolMap,
                    $sourceStates,
                    $prevManifest !== null ? $prevManifest['external_ancestors'] : [],
                    $prevSyncedAt,
                    $externalAncestors,
                    $manifestDirty,
                );

                $canSkip = ! $forceRecompile
                    && $prevEntry !== null
                    && $srcState['unchanged']
                    && $ancestorsHash === $prevEntry['ancestors_hash']
                    && self::isOutputIntact($shadowPhp, $prevEntry, $prevSyncedAt);

                if ($canSkip) {
                    if ($isCheckedTarget && $prevEntry['transpile_errors'] !== []) {
                        foreach ($prevEntry['transpile_errors'] as $cachedErr) {
                            $transpileErrors[] = $cachedErr;
                        }
                    }

                    clearstatcache(true, $shadowPhp);
                    $curOutMtime = @filemtime($shadowPhp);
                    $outMtimeInt = $curOutMtime !== false ? $curOutMtime : $prevEntry['out_mtime'];
                    if ($outMtimeInt !== $prevEntry['out_mtime']) {
                        $manifestDirty = true;
                    }

                    $skippedFiles++;
                    $newManifestFiles[$tphpFile] = [
                        'mtime' => $srcState['mtime'],
                        'size' => $srcState['size'],
                        'sha1' => $srcState['sha1'],
                        'out_path' => $prevEntry['out_path'],
                        'out_mtime' => $outMtimeInt,
                        'out_size' => $prevEntry['out_size'],
                        'out_sha1' => $prevEntry['out_sha1'],
                        'declared' => $srcState['declared'],
                        'parents' => $srcState['parents'],
                        'ancestors_hash' => $ancestorsHash,
                        'transpile_errors' => $prevEntry['transpile_errors'],
                    ];

                    continue;
                }

                $source = $srcState['raw'] ?? @file_get_contents($tphpFile);
                if (! \is_string($source)) {
                    continue;
                }

                $result = Lang::transpileWithMap($source, $tphpFile, tolerant: true, lspMode: true);
                /** @var list<CheckDiagnostic> $fileErrors */
                $fileErrors = [];
                if ($result->diagnostics !== []) {
                    $relPath = UriMapper::relativePathIfInside($tphpFile, $projectRoot) ?? $tphpFile;
                    foreach ($result->diagnostics as $error) {
                        $diag = self::transpileErrorToDiagnostic($error, $source, $relPath);
                        $fileErrors[] = $diag;
                        if ($isCheckedTarget) {
                            $transpileErrors[] = $diag;
                        }
                    }
                }

                $written = $workspace->writeShadowFile($tphpFile, $result->code);
                clearstatcache(true, $written);
                $writtenMtime = @filemtime($written);
                $outMtimeInt = $writtenMtime !== false ? $writtenMtime : 0;

                $recompiledFiles++;
                $manifestDirty = true;
                $newManifestFiles[$tphpFile] = [
                    'mtime' => $srcState['mtime'],
                    'size' => $srcState['size'],
                    'sha1' => $srcState['sha1'],
                    'out_path' => UriMapper::normalizePath($written),
                    'out_mtime' => $outMtimeInt,
                    'out_size' => \strlen($result->code),
                    'out_sha1' => sha1($result->code),
                    'declared' => $srcState['declared'],
                    'parents' => $srcState['parents'],
                    'ancestors_hash' => $ancestorsHash,
                    'transpile_errors' => $fileErrors,
                ];
            }
        } finally {
            HierarchySymbolScanner::setSourceOverrides([]);
        }

        $expectedShadowFiles[$versionFile] = true;
        $expectedShadowFiles[$manifestPath] = true;

        if ($forceRecompile && is_dir($shadowRoot)) {
            @file_put_contents($versionFile, Transpiler::CACHE_VERSION);
        }

        $prevTrackedFiles = $prevManifest !== null ? $prevManifest['tracked_files'] : [];
        $prevResultCache = $prevManifest !== null ? $prevManifest['result_cache'] : [];
        /** @var array<string, ShadowTrackedFileEntry> $newTrackedFiles */
        $newTrackedFiles = [];
        /** @var array<string, string> $workspaceFingerprints */
        $workspaceFingerprints = [];

        foreach ($newManifestFiles as $srcFile => $entry) {
            $rel = UriMapper::relativePathIfInside($srcFile, $projectRoot) ?? $srcFile;
            $workspaceFingerprints['tphp:' . $rel] = $entry['sha1'] . ':' . $entry['out_sha1'] . ':' . $entry['ancestors_hash'];
        }

        foreach ($phpFiles as $phpFile) {
            $shadowPhp = $workspace->uriMapper()->toShadowPath($phpFile);
            if (isset($shadowedPhpTargets[$shadowPhp])) {
                continue;
            }
            if ($targetAbsPaths === null || self::matchesTargetPath($phpFile, $targetAbsPaths)) {
                $checkedFiles++;
            }
            $syncedCount++;
            if ($onProgress !== null) {
                $onProgress(['phase' => 'sync', 'done' => $syncedCount, 'total' => $totalSyncFiles]);
            }
            $expectedShadowFiles[$shadowPhp] = true;
            $workspace->syncPhpFile($phpFile, 2, allowSkippedDirs: true);

            $phpTracked = self::fingerprintTrackedFile($phpFile, $prevTrackedFiles, $prevSyncedAt, $manifestDirty);
            $newTrackedFiles[$phpFile] = $phpTracked;
            $phpRel = UriMapper::relativePathIfInside($phpFile, $projectRoot) ?? $phpFile;
            $workspaceFingerprints['php:' . $phpRel] = $phpTracked['sha1'];
        }

        foreach ($copyConfigFiles as $cfgFile) {
            $rel = UriMapper::relativePathIfInside($cfgFile, $projectRoot);
            if ($rel === null) {
                continue;
            }
            $dst = $shadowRoot . '/' . $rel;
            $expectedShadowFiles[$dst] = true;
            self::copyIfChanged(
                $cfgFile,
                $dst,
                static fn (string $content): string => $adapter->prepareConfigContent($rel, $content),
            );

            $cfgTracked = self::fingerprintTrackedFile($cfgFile, $prevTrackedFiles, $prevSyncedAt, $manifestDirty);
            $newTrackedFiles[$cfgFile] = $cfgTracked;
            $workspaceFingerprints['cfg:' . $rel] = $cfgTracked['sha1'];
        }

        foreach (self::WORKSPACE_META_FILES as $metaRel) {
            $metaAbs = $projectRoot . '/' . $metaRel;
            if (! is_file($metaAbs)) {
                continue;
            }
            $realMeta = realpath($metaAbs);
            $normMeta = UriMapper::normalizePath($realMeta !== false ? $realMeta : $metaAbs);
            $metaTracked = self::fingerprintTrackedFile($normMeta, $prevTrackedFiles, $prevSyncedAt, $manifestDirty);
            $newTrackedFiles[$normMeta] = $metaTracked;
            $workspaceFingerprints['meta:' . $metaRel] = $metaTracked['sha1'];
        }

        ksort($workspaceFingerprints);
        $fpParts = [];
        foreach ($workspaceFingerprints as $k => $v) {
            $fpParts[] = $k . '=' . $v;
        }
        $workspaceHashBase = sha1(implode("\n", $fpParts));

        $manifestCountChanged = $prevManifest === null
            || \count($newManifestFiles) !== \count($prevManifest['files'])
            || \count($externalAncestors) !== \count($prevManifest['external_ancestors'])
            || \count($newTrackedFiles) !== \count($prevTrackedFiles);

        $manifestData = [
            'schema_version' => ShadowManifest::SCHEMA_VERSION,
            'transpiler_version' => Transpiler::CACHE_VERSION,
            'project_root' => $projectRoot,
            'synced_at' => ($manifestDirty || $recompiledFiles > 0 || $manifestCountChanged || $prevManifest === null)
                ? time()
                : $prevManifest['synced_at'],
            'files' => $newManifestFiles,
            'external_ancestors' => $externalAncestors,
            'tracked_files' => $newTrackedFiles,
            'result_cache' => $prevResultCache,
        ];

        if ($manifestDirty || $recompiledFiles > 0 || $manifestCountChanged || ! is_file($manifestPath)) {
            ShadowManifest::save($manifestPath, $manifestData);
        }

        /** @var array<string, string> $shadowClassMap Lowercased FQCN => absolute shadow .php path */
        $shadowClassMap = [];
        foreach ($newManifestFiles as $entry) {
            foreach ($entry['declared'] as $fqcn) {
                $shadowClassMap[strtolower($fqcn)] = $entry['out_path'];
            }
        }

        $shadowAutoloadPath = $shadowRoot . '/' . self::CHECK_AUTOLOAD_FILENAME;
        if ($shadowClassMap !== []) {
            self::writeCheckAutoloader($shadowAutoloadPath, $shadowClassMap);
            $expectedShadowFiles[$shadowAutoloadPath] = true;
        } else {
            if (is_file($shadowAutoloadPath)) {
                @unlink($shadowAutoloadPath);
            }
            $shadowAutoloadPath = '';
        }

        foreach ($explicitTargets as $targetAbs) {
            if (! is_dir($targetAbs)) {
                continue;
            }
            $relTarget = UriMapper::relativePathIfInside($targetAbs, $projectRoot);
            if ($relTarget === null) {
                continue;
            }
            $shadowDirTarget = $shadowRoot . '/' . $relTarget;
            if (! is_dir($shadowDirTarget)) {
                @mkdir($shadowDirTarget, 0775, true);
            }
            if (! \in_array($shadowDirTarget, $expectedShadowDirs, true)) {
                $expectedShadowDirs[] = $shadowDirTarget;
            }
        }

        self::pruneStaleShadowFiles($shadowRoot, $expectedShadowFiles, $preservedShadowDirs, $expectedShadowDirs);

        return [
            'diagnostics' => $transpileErrors,
            'checkedFiles' => $checkedFiles,
            'recompiledFiles' => $recompiledFiles,
            'skippedFiles' => $skippedFiles,
            'shadowAutoloadPath' => $shadowAutoloadPath,
            'symbolMap' => $symbolMap,
            'manifestPath' => $manifestPath,
            'manifestData' => $manifestData,
            'workspaceHashBase' => $workspaceHashBase,
        ];
    }

    /**
     * @param array<string, list<string>> $fileDirectParents
     * @param array<string, string> $symbolMap
     * @param array<string, array{
     *     mtime: int,
     *     size: int,
     *     sha1: string,
     *     unchanged: bool,
     *     declared: list<string>,
     *     parents: list<string>,
     *     raw: ?string
     * }> $sourceStates
     * @param array<string, ShadowExternalAncestorEntry> $prevExternalAncestors
     * @param array<string, ShadowExternalAncestorEntry> $externalAncestors
     */
    private static function resolveAncestorsHash(
        string $canonicalSource,
        string $projectRoot,
        array $fileDirectParents,
        array &$symbolMap,
        array $sourceStates,
        array $prevExternalAncestors,
        int $prevSyncedAt,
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

            $parentFile = $symbolMap[$lowerFqcn]
                ?? ComposerProjectIndex::locateClassFile($parentFqcn, $projectRoot)
                ?? HierarchySymbolScanner::locateClassFile($parentFqcn);

            if ($parentFile === null || ! is_file($parentFile)) {
                $ancestorHashes['missing:' . $lowerFqcn] = '';

                continue;
            }

            $realParent = realpath($parentFile);
            $normParent = UriMapper::normalizePath($realParent !== false ? $realParent : $parentFile);
            if (! isset($symbolMap[$lowerFqcn])) {
                $symbolMap[$lowerFqcn] = $normParent;
                HierarchySymbolScanner::setSourceOverrides($symbolMap);
            }
            if (isset($visitedFiles[$normParent])) {
                continue;
            }
            $visitedFiles[$normParent] = true;

            if (isset($sourceStates[$normParent])) {
                $ancestorHashes[$normParent] = $sourceStates[$normParent]['sha1'];
                $grandParents = $fileDirectParents[$normParent] ?? [];
            } else {
                if (! isset($externalAncestors[$normParent])) {
                    clearstatcache(true, $normParent);
                    $rawMtime = @filemtime($normParent);
                    $rawSize = @filesize($normParent);
                    $pMtime = $rawMtime !== false ? $rawMtime : 0;
                    $pSize = $rawSize !== false ? $rawSize : 0;
                    $prevExt = $prevExternalAncestors[$normParent] ?? null;

                    if (
                        $prevExt !== null
                        && $pMtime === $prevExt['mtime']
                        && $pSize === $prevExt['size']
                        && $pMtime < $prevSyncedAt - 1
                    ) {
                        $externalAncestors[$normParent] = $prevExt;
                    } else {
                        $rawParent = @file_get_contents($normParent);
                        $parentStr = \is_string($rawParent) ? $rawParent : '';
                        $pSha1 = sha1($parentStr);

                        if ($prevExt !== null && $pSha1 === $prevExt['sha1']) {
                            if ($pMtime !== $prevExt['mtime']) {
                                $manifestDirty = true;
                            }
                            $externalAncestors[$normParent] = [
                                'mtime' => $pMtime,
                                'size' => $pSize,
                                'sha1' => $pSha1,
                                'parents' => $prevExt['parents'],
                            ];
                        } else {
                            $manifestDirty = true;
                            $externalAncestors[$normParent] = [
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

                $ancestorHashes[$normParent] = $externalAncestors[$normParent]['sha1'];
                $grandParents = $externalAncestors[$normParent]['parents'];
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
     * @param ShadowSourceEntry $entry
     */
    private static function isOutputIntact(string $shadowPhp, array $entry, int $prevSyncedAt): bool
    {
        clearstatcache(true, $shadowPhp);
        if (! is_file($shadowPhp) || is_link($shadowPhp)) {
            return false;
        }

        if (! UriMapper::pathsEqual($shadowPhp, $entry['out_path'])) {
            return false;
        }

        $outSize = @filesize($shadowPhp);
        $outMtime = @filemtime($shadowPhp);
        if ($outSize === false || $outMtime === false || $outSize !== $entry['out_size']) {
            return false;
        }

        if ($outMtime === $entry['out_mtime'] && $outMtime < $prevSyncedAt - 1) {
            return true;
        }

        $curSha1 = @sha1_file($shadowPhp);

        return $curSha1 !== false && $curSha1 === $entry['out_sha1'];
    }

    /**
     * @param array<string, true> $expectedShadowFiles
     * @param list<string> $preservedShadowDirs
     * @param list<string> $expectedShadowDirs
     */
    private static function pruneStaleShadowFiles(
        string $shadowRoot,
        array $expectedShadowFiles,
        array $preservedShadowDirs = [],
        array $expectedShadowDirs = [],
    ): void {
        if (! is_dir($shadowRoot)) {
            return;
        }

        $topItems = new FilesystemIterator($shadowRoot, FilesystemIterator::SKIP_DOTS);
        foreach ($topItems as $item) {
            if (! ($item instanceof SplFileInfo)) {
                continue;
            }
            $name = $item->getFilename();
            if (
                $name === 'vendor'
                || $name === 'composer.json'
                || $name === 'composer.lock'
                || $name === ShadowWorkspace::VERSION_FILENAME
                || $name === ShadowManifest::FILENAME
                || $name === self::CHECK_AUTOLOAD_FILENAME
            ) {
                continue;
            }

            $topNorm = UriMapper::normalizePath($item->getPathname());
            if (self::isPreservedOrInside($topNorm, $preservedShadowDirs)) {
                continue;
            }

            if (! $item->isDir() || $item->isLink()) {
                if (! isset($expectedShadowFiles[$topNorm])) {
                    @unlink($item->getPathname());
                }

                continue;
            }

            $iter = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($item->getPathname(), FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );

            foreach ($iter as $child) {
                if (! ($child instanceof SplFileInfo)) {
                    continue;
                }
                $childNorm = UriMapper::normalizePath($child->getPathname());
                if (self::isPreservedOrInside($childNorm, $preservedShadowDirs)) {
                    continue;
                }
                if ($child->isDir() && ! $child->isLink()) {
                    if (
                        self::isAncestorOfPreserved($childNorm, $preservedShadowDirs)
                        || self::isPreservedOrInside($childNorm, $expectedShadowDirs)
                        || self::isAncestorOfPreserved($childNorm, $expectedShadowDirs)
                    ) {
                        continue;
                    }
                    $empty = ! (new FilesystemIterator($child->getPathname(), FilesystemIterator::SKIP_DOTS))->valid();
                    if ($empty) {
                        @rmdir($child->getPathname());
                    }

                    continue;
                }
                if (! isset($expectedShadowFiles[$childNorm])) {
                    @unlink($child->getPathname());
                }
            }

            if (
                ! self::isAncestorOfPreserved($topNorm, $preservedShadowDirs)
                && ! self::isPreservedOrInside($topNorm, $expectedShadowDirs)
                && ! self::isAncestorOfPreserved($topNorm, $expectedShadowDirs)
            ) {
                $topEmpty = ! (new FilesystemIterator($item->getPathname(), FilesystemIterator::SKIP_DOTS))->valid();
                if ($topEmpty) {
                    @rmdir($item->getPathname());
                }
            }
        }
    }

    /**
     * @param array<string, ShadowTrackedFileEntry> $prevTracked
     *
     * @return ShadowTrackedFileEntry
     */
    private static function fingerprintTrackedFile(
        string $normPath,
        array $prevTracked,
        int $prevSyncedAt,
        bool &$manifestDirty,
    ): array {
        clearstatcache(true, $normPath);
        $rawMtime = @filemtime($normPath);
        $rawSize = @filesize($normPath);
        $mtime = $rawMtime !== false ? $rawMtime : 0;
        $size = $rawSize !== false ? $rawSize : 0;
        $prev = $prevTracked[$normPath] ?? null;

        if (
            $prev !== null
            && $mtime === $prev['mtime']
            && $size === $prev['size']
            && $mtime < $prevSyncedAt - 1
        ) {
            return $prev;
        }

        $rawSha1 = @sha1_file($normPath);
        $sha1 = \is_string($rawSha1) ? $rawSha1 : '';

        if ($prev === null || $sha1 !== $prev['sha1'] || $mtime !== $prev['mtime'] || $size !== $prev['size']) {
            $manifestDirty = true;
        }

        return [
            'mtime' => $mtime,
            'size' => $size,
            'sha1' => $sha1,
        ];
    }

    /**
     * @param list<string> $shadowArgs
     * @param list<string> $extraArgs
     */
    private static function buildInvocationKey(string $toolName, array $shadowArgs, array $extraArgs): string
    {
        $encoded = json_encode([
            'tool' => $toolName,
            'paths' => $shadowArgs,
            'extra_args' => $extraArgs,
        ]);

        return sha1($encoded !== false ? $encoded : $toolName);
    }

    private static function finalizeWorkspaceHash(string $workspaceHashBase, string $binary): string
    {
        $realBin = realpath($binary);
        $normBin = UriMapper::normalizePath($realBin !== false ? $realBin : $binary);
        clearstatcache(true, $normBin);
        $binMtime = @filemtime($normBin);
        $binSize = @filesize($normBin);

        return sha1(
            $workspaceHashBase
            . '|bin=' . $normBin
            . '|bm=' . ($binMtime !== false ? $binMtime : 0)
            . '|bs=' . ($binSize !== false ? $binSize : 0)
            . '|php=' . \PHP_VERSION_ID
            . '|tv=' . Transpiler::CACHE_VERSION,
        );
    }

    /**
     * @param list<CheckDiagnostic> $diagnostics
     */
    private static function hasErrorSeverity(array $diagnostics): bool
    {
        foreach ($diagnostics as $diag) {
            if ($diag['severity'] === 'error') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $extraArgs
     *
     * @return array{0: list<string>, 1: list<string>} [preservedProjectDirs, preservedShadowDirs]
     */
    private static function resolvePreservedDirs(
        AnalyzerAdapter $adapter,
        string $projectRoot,
        string $shadowRoot,
        array $extraArgs,
    ): array {
        /** @var list<string> $projectDirs */
        $projectDirs = [];
        /** @var list<string> $shadowDirs */
        $shadowDirs = [];

        foreach (self::DEFAULT_PRESERVED_SHADOW_DIR_NAMES as $name) {
            $shadowDirs[] = $shadowRoot . '/' . $name;
        }

        foreach ($adapter->preservedShadowDirs($projectRoot, $extraArgs) as $rawDir) {
            $norm = self::normalizeLogicalPath($rawDir);
            if ($norm === '' || $norm === '/') {
                continue;
            }

            $relProject = UriMapper::relativePathIfInside($norm, $projectRoot);
            if ($relProject !== null) {
                $projectDirs[] = $norm;
                $mapped = $shadowRoot . '/' . $relProject;
                if (! \in_array($mapped, $shadowDirs, true)) {
                    $shadowDirs[] = $mapped;
                }

                continue;
            }

            if (UriMapper::relativePathIfInside($norm, $shadowRoot) !== null && ! \in_array($norm, $shadowDirs, true)) {
                $shadowDirs[] = $norm;
            }
        }

        return [$projectDirs, $shadowDirs];
    }

    /**
     * @param list<string> $preservedDirs
     */
    private static function isPreservedOrInside(string $normPath, array $preservedDirs): bool
    {
        foreach ($preservedDirs as $dir) {
            if (UriMapper::pathsEqual($normPath, $dir) || UriMapper::relativePathIfInside($normPath, $dir) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $preservedDirs
     */
    private static function isAncestorOfPreserved(string $normDir, array $preservedDirs): bool
    {
        foreach ($preservedDirs as $dir) {
            if (UriMapper::relativePathIfInside($dir, $normDir) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string>|null $targetAbsPaths
     * @param list<string> $extraArgs
     *
     * @return list<string>
     */
    private static function resolveExplicitTargets(
        AnalyzerAdapter $adapter,
        string $projectRoot,
        ?array $targetAbsPaths,
        array $extraArgs,
    ): array {
        /** @var list<string> $targets */
        $targets = [];
        /** @var array<string, true> $seen */
        $seen = [];

        $addTarget = static function (string $absPath) use ($projectRoot, &$targets, &$seen): void {
            $real = realpath($absPath);
            $norm = $real !== false
                ? UriMapper::normalizePath($real)
                : self::normalizeLogicalPath($absPath);
            if (UriMapper::relativePathIfInside($norm, $projectRoot) === null) {
                return;
            }
            $key = \DIRECTORY_SEPARATOR === '\\' ? strtolower($norm) : $norm;
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $targets[] = $norm;
            }
        };

        foreach ($adapter->configuredPaths($projectRoot, $extraArgs) as $cfgPath) {
            $normCfg = str_replace('\\', '/', trim($cfgPath));
            if ($normCfg === '' || $normCfg === '.') {
                continue;
            }
            $abs = (PathUtil::isAbsolute($normCfg) && file_exists($normCfg))
                ? $normCfg
                : ($projectRoot . '/' . ltrim($normCfg, '/'));
            $addTarget($abs);
        }

        if ($targetAbsPaths !== null) {
            foreach ($targetAbsPaths as $absTarget) {
                $addTarget($absTarget);
            }
        }

        return $targets;
    }

    private static function isInsideSoftSkippedDir(string $normPath, string $projectRoot): bool
    {
        $rel = UriMapper::relativePathIfInside($normPath, $projectRoot);
        if ($rel === null) {
            return false;
        }

        $segments = explode('/', $rel);
        if (isset(self::SKIP_ROOT_DIRS[$segments[0]])) {
            return true;
        }

        foreach ($segments as $seg) {
            if (isset(self::SOFT_SKIP_DIRS[$seg])) {
                return true;
            }
        }

        return false;
    }

    private static function normalizeLogicalPath(string $path): string
    {
        $norm = str_replace('\\', '/', trim($path));
        $prefix = '';
        if (\strlen($norm) >= 2 && ctype_alpha($norm[0]) && $norm[1] === ':') {
            $prefix = substr($norm, 0, 2);
            $norm = substr($norm, 2);
        }

        $isAbs = str_starts_with($norm, '/');
        /** @var list<string> $parts */
        $parts = [];
        foreach (explode('/', $norm) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                if ($parts !== []) {
                    array_pop($parts);
                }

                continue;
            }
            $parts[] = $seg;
        }

        $joined = implode('/', $parts);

        return $isAbs ? ($prefix . '/' . $joined) : ($prefix . $joined);
    }

    /**
     * @param (callable(string): string)|null $transform
     */
    private static function copyIfChanged(string $src, string $dst, ?callable $transform = null): void
    {
        $srcContent = @file_get_contents($src);
        if (! \is_string($srcContent)) {
            return;
        }

        $targetContent = $transform !== null ? $transform($srcContent) : $srcContent;

        if (is_link($dst)) {
            @unlink($dst);
        } elseif (is_file($dst) && @file_get_contents($dst) === $targetContent) {
            return;
        }

        $dir = \dirname($dst);
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        @file_put_contents($dst, $targetContent);
    }

    /**
     * @return CheckDiagnostic
     */
    private static function transpileErrorToDiagnostic(TranspileError $error, string $source, string $relPath): array
    {
        if ($error->startOffset >= 0) {
            $prefix = substr($source, 0, min($error->startOffset, \strlen($source)));
            $line = substr_count($prefix, "\n") + 1;
            $lastNl = strrpos($prefix, "\n");
            $col = ($lastNl !== false ? \strlen($prefix) - $lastNl - 1 : \strlen($prefix)) + 1;
        } else {
            $line = $error->sourceLine > 0 ? $error->sourceLine : $error->getLine();
            $col = 0;
        }

        return [
            'file' => $relPath,
            'line' => max(1, $line),
            'column' => $col,
            'severity' => 'error',
            'code' => $error->errorCode,
            'source' => 'tphp',
            'message' => $error->getMessage(),
        ];
    }

    /**
     * @param list<string> $extraArgs
     *
     * @return array{adapter: ?AnalyzerAdapter, binary: ?string, toolName: string, error: ?string}
     */
    private function resolveAdapter(string $tool, string $projectRoot, array $extraArgs = []): array
    {
        $lowerTool = strtolower(trim($tool));

        if ($lowerTool !== '' && $lowerTool !== 'auto') {
            foreach ($this->adapters as $adapter) {
                if (strtolower($adapter->name()) !== $lowerTool) {
                    continue;
                }
                $bin = $adapter->detectBinary($projectRoot);
                if ($bin === null) {
                    return [
                        'adapter' => null,
                        'binary' => null,
                        'toolName' => $adapter->name(),
                        'error' => "Could not locate '{$adapter->name()}'. Install it with: {$adapter->installHint()}",
                    ];
                }

                return [
                    'adapter' => $adapter,
                    'binary' => $bin,
                    'toolName' => $adapter->name(),
                    'error' => null,
                ];
            }

            $supported = implode(', ', array_map(static fn (AnalyzerAdapter $a): string => $a->name(), $this->adapters));

            return [
                'adapter' => null,
                'binary' => null,
                'toolName' => $lowerTool,
                'error' => "Unknown analyzer '{$tool}'. Supported tools: {$supported}.",
            ];
        }

        foreach ($this->adapters as $adapter) {
            if ($adapter->hasConfig($projectRoot, $extraArgs)) {
                $bin = $adapter->detectBinary($projectRoot);
                if ($bin !== null) {
                    return [
                        'adapter' => $adapter,
                        'binary' => $bin,
                        'toolName' => $adapter->name(),
                        'error' => null,
                    ];
                }
            }
        }

        foreach ($this->adapters as $adapter) {
            $bin = $adapter->detectBinary($projectRoot);
            if ($bin !== null) {
                return [
                    'adapter' => $adapter,
                    'binary' => $bin,
                    'toolName' => $adapter->name(),
                    'error' => null,
                ];
            }
        }

        $hints = implode(' or ', array_map(static fn (AnalyzerAdapter $a): string => $a->installHint(), $this->adapters));

        return [
            'adapter' => null,
            'binary' => null,
            'toolName' => '',
            'error' => "No supported static analyzer found. Install one with: {$hints}",
        ];
    }

    /**
     * Verifies all explicit user-supplied target paths exist before syncing or invoking the analyzer.
     *
     * @param list<string> $paths
     */
    private static function validateTargetPaths(array $paths, string $projectRoot): ?string
    {
        foreach ($paths as $raw) {
            $normRaw = str_replace('\\', '/', trim($raw));
            if ($normRaw === '') {
                continue;
            }

            $abs = PathUtil::isAbsolute($normRaw) ? $normRaw : ($projectRoot . '/' . ltrim($normRaw, '/'));
            if (! file_exists($abs)) {
                return "Target path '{$normRaw}' does not exist.";
            }
        }

        return null;
    }

    /**
     * Strips internal temporary shadow directory prefixes from raw analyzer error messages.
     */
    private static function scrubShadowPaths(?string $message, string $shadowRoot): ?string
    {
        if ($message === null || $message === '') {
            return $message;
        }

        $candidates = [UriMapper::normalizePath($shadowRoot)];
        $realShadow = realpath($shadowRoot);
        if ($realShadow !== false) {
            $normReal = UriMapper::normalizePath($realShadow);
            if (! \in_array($normReal, $candidates, true)) {
                $candidates[] = $normReal;
            }
        }

        $cleaned = $message;
        foreach ($candidates as $prefix) {
            if (\DIRECTORY_SEPARATOR === '\\') {
                $winPrefix = str_replace('/', '\\', $prefix);
                $cleaned = str_ireplace(
                    [$winPrefix . '\\', $winPrefix . '/', $prefix . '/', $prefix . '\\', $winPrefix, $prefix],
                    ['', '', '', '', '.', '.'],
                    $cleaned,
                );
            } else {
                $cleaned = str_replace([$prefix . '/', $prefix], ['', '.'], $cleaned);
            }
        }

        return $cleaned;
    }

    /**
     * @param list<string> $paths
     *
     * @return list<string>|null
     */
    private function normalizeTargetPaths(array $paths, string $projectRoot): ?array
    {
        if ($paths === []) {
            return null;
        }

        /** @var list<string> $resolved */
        $resolved = [];
        foreach ($paths as $raw) {
            $normRaw = str_replace('\\', '/', trim($raw));
            if ($normRaw === '') {
                continue;
            }
            $abs = PathUtil::isAbsolute($normRaw) ? $normRaw : ($projectRoot . '/' . ltrim($normRaw, '/'));
            $real = realpath($abs);
            $resolved[] = UriMapper::normalizePath($real !== false ? $real : $abs);
        }

        return $resolved !== [] ? $resolved : null;
    }

    /**
     * @param list<string> $targetAbsPaths
     */
    private static function matchesTargetPath(string $filePath, array $targetAbsPaths): bool
    {
        foreach ($targetAbsPaths as $target) {
            if (UriMapper::pathsEqual($filePath, $target) || UriMapper::relativePathIfInside($filePath, $target) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private function mapPathsToShadowArgs(array $paths, string $projectRoot, UriMapper $mapper): array
    {
        if ($paths === []) {
            return [];
        }

        /** @var list<string> $mapped */
        $mapped = [];
        $shadowRoot = $mapper->shadowRoot();

        foreach ($paths as $raw) {
            $normRaw = str_replace('\\', '/', trim($raw));
            if ($normRaw === '') {
                continue;
            }
            $abs = PathUtil::isAbsolute($normRaw) ? $normRaw : ($projectRoot . '/' . ltrim($normRaw, '/'));
            $real = realpath($abs);
            $normAbs = UriMapper::normalizePath($real !== false ? $real : $abs);

            $relInside = UriMapper::relativePathIfInside($normAbs, $projectRoot);
            if ($relInside !== null) {
                $mapped[] = UriMapper::isTphpPath($relInside)
                    ? (substr($relInside, 0, -5) . '.php')
                    : $relInside;

                continue;
            }

            if (UriMapper::pathsEqual($normAbs, $projectRoot)) {
                $mapped[] = '.';

                continue;
            }

            $shadowPath = $mapper->toShadowPath($normAbs);
            $relShadow = UriMapper::relativePathIfInside($shadowPath, $shadowRoot);
            $mapped[] = $relShadow ?? $shadowPath;
        }

        return $mapped;
    }

    /**
     * Writes an idempotent standalone autoloader mapping declared `.tphp` FQCNs directly to
     * freshly transpiled shadow `.php` files (`prepend: true`) so framework bootstraps like
     * Larastan never hit stale Composer classmaps or raw `.tphp` files.
     *
     * @param array<string, string> $classMap Lowercased FQCN => absolute shadow `.php` path
     */
    private static function writeCheckAutoloader(string $shadowAutoloadPath, array $classMap): void
    {
        ksort($classMap);

        $lines = [
            '<?php',
            '',
            'declare(strict_types=1);',
            '',
            '// Shadow classmap autoloader generated by `tphp check`.',
            '',
            '$__tphpCheckClassMap = [',
        ];

        foreach ($classMap as $lowerFqcn => $shadowPath) {
            $lines[] = '    ' . var_export($lowerFqcn, true) . ' => ' . var_export($shadowPath, true) . ',';
        }

        $lines[] = '];';
        $lines[] = '';
        $lines[] = 'spl_autoload_register(';
        $lines[] = '    static function (string $class) use ($__tphpCheckClassMap): void {';
        $lines[] = '        $key = strtolower($class);';
        $lines[] = '        if (isset($__tphpCheckClassMap[$key]) && is_file($__tphpCheckClassMap[$key])) {';
        $lines[] = '            require_once $__tphpCheckClassMap[$key];';
        $lines[] = '        }';
        $lines[] = '    },';
        $lines[] = '    prepend: true,';
        $lines[] = ');';
        $lines[] = '';
        $lines[] = 'unset($__tphpCheckClassMap);';

        $payload = implode("\n", $lines) . "\n";
        if (is_file($shadowAutoloadPath) && @file_get_contents($shadowAutoloadPath) === $payload) {
            return;
        }

        @file_put_contents($shadowAutoloadPath, $payload);
    }

    /**
     * @param list<string> $command
     * @param array<string, string>|null $extraEnv
     * @param (callable(ProgressEvent): void)|null $onProgress
     *
     * @return array{stdout: string, stderr: string, exitCode: int}|null
     */
    private function runProcess(
        array $command,
        string $cwd,
        string $toolName = '',
        ?callable $onProgress = null,
        ?array $extraEnv = null,
    ): ?array {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $env = null;
        if ($extraEnv !== null && $extraEnv !== []) {
            $currentEnv = getenv();
            $env = \is_array($currentEnv) ? $currentEnv : [];
            foreach ($extraEnv as $k => $v) {
                $env[$k] = $v;
            }
        }

        $proc = @proc_open($command, $descriptors, $pipes, $cwd, $env);
        if (! \is_resource($proc)) {
            return null;
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $analyzeStart = microtime(true);

        if ($onProgress !== null) {
            $onProgress(['phase' => 'analyze', 'tool' => $toolName, 'elapsed' => 0.0]);
        }

        while (true) {
            $read = [];
            if (! feof($pipes[1])) {
                $read[] = $pipes[1];
            }
            if (! feof($pipes[2])) {
                $read[] = $pipes[2];
            }
            if ($read === []) {
                break;
            }

            $write = null;
            $except = null;
            $changed = @stream_select($read, $write, $except, 0, 100_000);
            if ($changed === false) {
                break;
            }

            if ($onProgress !== null) {
                $onProgress(['phase' => 'analyze', 'tool' => $toolName, 'elapsed' => microtime(true) - $analyzeStart]);
            }

            foreach ($read as $stream) {
                $chunk = @fread($stream, 65536);
                if (! \is_string($chunk) || $chunk === '') {
                    continue;
                }
                if ($stream === $pipes[1]) {
                    $stdout .= $chunk;
                } else {
                    $stderr .= $chunk;
                }
            }
        }

        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        return [
            'stdout' => $stdout,
            'stderr' => $stderr,
            'exitCode' => $exitCode,
        ];
    }

    private function resolveShadowRoot(string $normProject, ?string $shadowDirOverride): string
    {
        if ($shadowDirOverride !== null && trim($shadowDirOverride) !== '') {
            return UriMapper::normalizePath(trim($shadowDirOverride));
        }

        return ShadowWorkspace::defaultShadowRoot($normProject, 'tphp-check-');
    }

    private static function isSafeShadowDeleteTarget(string $shadowRoot, string $projectRoot): bool
    {
        $realShadow = realpath($shadowRoot);
        $normShadow = UriMapper::normalizePath($realShadow !== false ? $realShadow : $shadowRoot);
        if ($normShadow === '' || $normShadow === '/' || (\strlen($normShadow) <= 3 && ctype_alpha($normShadow[0]) && $normShadow[1] === ':')) {
            return false;
        }

        if (UriMapper::pathsEqual($normShadow, $projectRoot)) {
            return false;
        }

        return UriMapper::relativePathIfInside($projectRoot, $normShadow) === null;
    }

    /**
     * @return list<int>
     */
    private static function computeLineStarts(string $text): array
    {
        /** @var list<int> $starts */
        $starts = [0];
        $offset = 0;

        while (($nlPos = strpos($text, "\n", $offset)) !== false) {
            $starts[] = $nlPos + 1;
            $offset = $nlPos + 1;
        }

        return $starts;
    }
}
