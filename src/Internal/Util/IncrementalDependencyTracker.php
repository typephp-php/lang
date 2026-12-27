<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Util;

use TypePHP\Lang\Internal\Build\BuildManifest;
use TypePHP\Lang\Internal\Check\ShadowManifest;
use TypePHP\Lang\Internal\Lsp\ComposerProjectIndex;
use TypePHP\Lang\Internal\Transpiler\HierarchySymbolScanner;

/**
 * Shared incremental source-state scanner, transitive ancestor content-hasher, and output
 * integrity verifier used by `Builder` (`tphp build`) and `ShadowChecker` (`tphp check`).
 *
 * @phpstan-import-type SourceManifestEntry from BuildManifest
 * @phpstan-import-type CopiedManifestEntry from BuildManifest
 * @phpstan-import-type ShadowSourceEntry from ShadowManifest
 *
 * @phpstan-type PrevSourceFingerprint array{
 *     mtime: int,
 *     size: int,
 *     sha1: string,
 *     declared: list<string>,
 *     parents: list<string>
 * }
 * @phpstan-type SourceState array{
 *     mtime: int,
 *     size: int,
 *     sha1: string,
 *     unchanged: bool,
 *     declared: list<string>,
 *     parents: list<string>,
 *     raw: ?string
 * }
 * @phpstan-type ExternalAncestorState array{
 *     mtime: int,
 *     size: int,
 *     sha1: string,
 *     parents: list<string>
 * }
 * @phpstan-type OutputFingerprint array{
 *     out_path: string,
 *     out_mtime: int,
 *     out_size: int,
 *     out_sha1: string
 * }
 *
 * @internal
 */
final class IncrementalDependencyTracker
{
    /**
     * Fingerprints all `$sourceFiles` against previous manifest entries using an mtime+size
     * fast path (guarded by `prevTimestamp - 1`) with SHA-1 fallback, collecting declared
     * symbols and direct parent links.
     *
     * @param list<string> $sourceFiles
     * @param array<string, PrevSourceFingerprint|SourceManifestEntry|ShadowSourceEntry> $prevEntries
     *
     * @return array{
     *     sourceStates: array<string, SourceState>,
     *     symbolMap: array<string, string>,
     *     fileDirectParents: array<string, list<string>>
     * }
     */
    public static function scanSources(
        array $sourceFiles,
        array $prevEntries,
        int $prevTimestamp,
        bool &$manifestDirty,
    ): array {
        /** @var array<string, string> $symbolMap */
        $symbolMap = [];
        /** @var array<string, list<string>> $fileDirectParents */
        $fileDirectParents = [];
        /** @var array<string, SourceState> $sourceStates */
        $sourceStates = [];

        foreach ($sourceFiles as $sourceFile) {
            $canonicalSrc = PathUtil::canonicalize($sourceFile);
            clearstatcache(true, $sourceFile);
            $rawMtime = @filemtime($sourceFile);
            $rawSize = @filesize($sourceFile);
            $srcMtime = $rawMtime !== false ? $rawMtime : 0;
            $srcSize = $rawSize !== false ? $rawSize : 0;

            $prevEntry = $prevEntries[$canonicalSrc] ?? null;

            if (
                $prevEntry !== null
                && $srcMtime === $prevEntry['mtime']
                && $srcSize === $prevEntry['size']
                && $srcMtime < $prevTimestamp - 1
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
                $symbolMap[strtolower($fqcn)] = $canonicalSrc;
            }
            if ($state['parents'] !== []) {
                $fileDirectParents[$canonicalSrc] = $state['parents'];
            }
        }

        return [
            'sourceStates' => $sourceStates,
            'symbolMap' => $symbolMap,
            'fileDirectParents' => $fileDirectParents,
        ];
    }

    /**
     * Computes a deterministic content-hash digest across all transitive ancestor `.tphp` and
     * external `.php` files referenced by `$canonicalSource` via `extends`, `implements`, or trait `use`.
     *
     * @param array<string, list<string>> $fileDirectParents
     * @param array<string, string> $symbolMap
     * @param array<string, SourceState> $sourceStates
     * @param array<string, ExternalAncestorState> $prevExternalAncestors
     * @param array<string, ExternalAncestorState> $externalAncestors
     */
    public static function resolveAncestorsHash(
        string $canonicalSource,
        string $projectRoot,
        array $fileDirectParents,
        array &$symbolMap,
        array $sourceStates,
        array $prevExternalAncestors,
        int $prevTimestamp,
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

            $canonicalParent = PathUtil::canonicalize($parentFile);
            if (! isset($symbolMap[$lowerFqcn])) {
                $symbolMap[$lowerFqcn] = $canonicalParent;
                HierarchySymbolScanner::setSourceOverrides($symbolMap);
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
                        && $pMtime < $prevTimestamp - 1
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
     * Verifies an emitted, copied, or shadowed `.php` output artifact still exists and matches
     * its manifest fingerprint.
     *
     * @param OutputFingerprint|SourceManifestEntry|CopiedManifestEntry|ShadowSourceEntry $entry
     */
    public static function isOutputIntact(
        string $outputFile,
        array $entry,
        int $prevTimestamp,
        bool $rejectSymlink = false,
    ): bool {
        clearstatcache(true, $outputFile);
        if (! is_file($outputFile) || ($rejectSymlink && is_link($outputFile))) {
            return false;
        }

        if (! PathUtil::pathsEqual(PathUtil::canonicalize($outputFile), PathUtil::canonicalize($entry['out_path']))) {
            return false;
        }

        $outSize = @filesize($outputFile);
        $outMtime = @filemtime($outputFile);
        if ($outSize === false || $outMtime === false || $outSize !== $entry['out_size']) {
            return false;
        }

        if ($outMtime === $entry['out_mtime'] && $outMtime < $prevTimestamp - 1) {
            return true;
        }

        $curSha1 = @sha1_file($outputFile);

        return $curSha1 !== false && $curSha1 === $entry['out_sha1'];
    }
}
