<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Check;

use TypePHP\Lang\Internal\Lsp\UriMapper;

/**
 * Persists incremental `tphp check` shadow-sync metadata (`schema_version`, `transpiler_version`,
 * `project_root`, per-file SHA-1 fingerprints, cached symbols/parents, output integrity hashes,
 * cached `TranspileError` diagnostics, external `.php` ancestor hashes, tracked non-`.tphp`
 * fingerprints, and whole-workspace static-analysis result cache) inside `$shadowRoot`.
 *
 * @phpstan-import-type CheckDiagnostic from AnalyzerAdapter
 *
 * @phpstan-type ShadowSourceEntry array{
 *     mtime: int,
 *     size: int,
 *     sha1: string,
 *     out_path: string,
 *     out_mtime: int,
 *     out_size: int,
 *     out_sha1: string,
 *     declared: list<string>,
 *     parents: list<string>,
 *     ancestors_hash: string,
 *     transpile_errors: list<CheckDiagnostic>
 * }
 * @phpstan-type ShadowExternalAncestorEntry array{
 *     mtime: int,
 *     size: int,
 *     sha1: string,
 *     parents: list<string>
 * }
 * @phpstan-type ShadowTrackedFileEntry array{
 *     mtime: int,
 *     size: int,
 *     sha1: string
 * }
 * @phpstan-type ShadowResultCacheEntry array{
 *     workspace_hash: string,
 *     diagnostics: list<CheckDiagnostic>
 * }
 * @phpstan-type ShadowManifestData array{
 *     schema_version: int,
 *     transpiler_version: string,
 *     project_root: string,
 *     synced_at: int,
 *     files: array<string, ShadowSourceEntry>,
 *     external_ancestors: array<string, ShadowExternalAncestorEntry>,
 *     tracked_files: array<string, ShadowTrackedFileEntry>,
 *     result_cache: array<string, ShadowResultCacheEntry>
 * }
 *
 * @internal
 */
final class ShadowManifest
{
    public const int SCHEMA_VERSION = 3;

    public const string FILENAME = '.tphp-check-manifest.json';

    public const int MAX_RESULT_CACHE_ENTRIES = 8;

    public static function resolvePath(string $shadowRoot): string
    {
        return UriMapper::normalizePath($shadowRoot) . '/' . self::FILENAME;
    }

    /**
     * Loads and validates an existing shadow sync manifest, returning `null` if missing,
     * corrupt, or produced by a different schema, project root, or transpiler `CACHE_VERSION`.
     *
     * @return ShadowManifestData|null
     */
    public static function load(
        string $manifestPath,
        string $expectedTranspilerVersion,
        string $expectedProjectRoot,
    ): ?array {
        if (! is_file($manifestPath)) {
            return null;
        }

        $raw = @file_get_contents($manifestPath);
        if (! \is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (! \is_array($decoded)) {
            return null;
        }

        if (
            ($decoded['schema_version'] ?? null) !== self::SCHEMA_VERSION
            || ($decoded['transpiler_version'] ?? null) !== $expectedTranspilerVersion
            || ! \is_string($decoded['project_root'] ?? null)
            || ! UriMapper::pathsEqual($decoded['project_root'], $expectedProjectRoot)
            || ! \is_int($decoded['synced_at'] ?? null)
        ) {
            return null;
        }

        /** @var array<string, ShadowSourceEntry> $files */
        $files = [];
        $rawFiles = $decoded['files'] ?? [];
        if (\is_array($rawFiles)) {
            foreach ($rawFiles as $srcPath => $entry) {
                if (! \is_string($srcPath) || ! \is_array($entry)) {
                    continue;
                }
                $parsed = self::parseSourceEntry($entry);
                if ($parsed !== null) {
                    $files[$srcPath] = $parsed;
                }
            }
        }

        /** @var array<string, ShadowExternalAncestorEntry> $externalAncestors */
        $externalAncestors = [];
        $rawExternal = $decoded['external_ancestors'] ?? [];
        if (\is_array($rawExternal)) {
            foreach ($rawExternal as $ancPath => $entry) {
                if (! \is_string($ancPath) || ! \is_array($entry)) {
                    continue;
                }
                $parsed = self::parseExternalAncestorEntry($entry);
                if ($parsed !== null) {
                    $externalAncestors[$ancPath] = $parsed;
                }
            }
        }

        /** @var array<string, ShadowTrackedFileEntry> $trackedFiles */
        $trackedFiles = [];
        $rawTracked = $decoded['tracked_files'] ?? [];
        if (\is_array($rawTracked)) {
            foreach ($rawTracked as $filePath => $entry) {
                if (! \is_string($filePath) || ! \is_array($entry)) {
                    continue;
                }
                $parsed = self::parseTrackedFileEntry($entry);
                if ($parsed !== null) {
                    $trackedFiles[$filePath] = $parsed;
                }
            }
        }

        /** @var array<string, ShadowResultCacheEntry> $resultCache */
        $resultCache = [];
        $rawResults = $decoded['result_cache'] ?? [];
        if (\is_array($rawResults)) {
            foreach ($rawResults as $invKey => $entry) {
                if (! \is_string($invKey) || ! \is_array($entry)) {
                    continue;
                }
                $parsed = self::parseResultCacheEntry($entry);
                if ($parsed !== null) {
                    $resultCache[$invKey] = $parsed;
                }
            }
        }

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'transpiler_version' => $expectedTranspilerVersion,
            'project_root' => $decoded['project_root'],
            'synced_at' => $decoded['synced_at'],
            'files' => $files,
            'external_ancestors' => $externalAncestors,
            'tracked_files' => $trackedFiles,
            'result_cache' => $resultCache,
        ];
    }

    /**
     * @param ShadowManifestData $manifest
     */
    public static function save(string $manifestPath, array $manifest): void
    {
        $encoded = json_encode($manifest, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            return;
        }
        $payload = $encoded . "\n";

        $dir = \dirname($manifestPath);
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $tmpPath = $manifestPath . '.tmp-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmpPath, $payload) !== false) {
            if (@rename($tmpPath, $manifestPath)) {
                return;
            }
            @unlink($tmpPath);
        }

        @file_put_contents($manifestPath, $payload);
    }

    /**
     * @param array<mixed, mixed> $entry
     *
     * @return ShadowSourceEntry|null
     */
    private static function parseSourceEntry(array $entry): ?array
    {
        if (
            ! \is_int($entry['mtime'] ?? null)
            || ! \is_int($entry['size'] ?? null)
            || ! \is_string($entry['sha1'] ?? null)
            || ! \is_string($entry['out_path'] ?? null)
            || ! \is_int($entry['out_mtime'] ?? null)
            || ! \is_int($entry['out_size'] ?? null)
            || ! \is_string($entry['out_sha1'] ?? null)
            || ! \is_array($entry['declared'] ?? null)
            || ! \is_array($entry['parents'] ?? null)
            || ! \is_string($entry['ancestors_hash'] ?? null)
            || ! \is_array($entry['transpile_errors'] ?? null)
        ) {
            return null;
        }

        return [
            'mtime' => $entry['mtime'],
            'size' => $entry['size'],
            'sha1' => $entry['sha1'],
            'out_path' => $entry['out_path'],
            'out_mtime' => $entry['out_mtime'],
            'out_size' => $entry['out_size'],
            'out_sha1' => $entry['out_sha1'],
            'declared' => self::filterStringList($entry['declared']),
            'parents' => self::filterStringList($entry['parents']),
            'ancestors_hash' => $entry['ancestors_hash'],
            'transpile_errors' => self::parseDiagnostics($entry['transpile_errors']),
        ];
    }

    /**
     * @param array<mixed, mixed> $entry
     *
     * @return ShadowExternalAncestorEntry|null
     */
    private static function parseExternalAncestorEntry(array $entry): ?array
    {
        if (
            ! \is_int($entry['mtime'] ?? null)
            || ! \is_int($entry['size'] ?? null)
            || ! \is_string($entry['sha1'] ?? null)
            || ! \is_array($entry['parents'] ?? null)
        ) {
            return null;
        }

        return [
            'mtime' => $entry['mtime'],
            'size' => $entry['size'],
            'sha1' => $entry['sha1'],
            'parents' => self::filterStringList($entry['parents']),
        ];
    }

    /**
     * @param array<mixed, mixed> $entry
     *
     * @return ShadowTrackedFileEntry|null
     */
    private static function parseTrackedFileEntry(array $entry): ?array
    {
        if (
            ! \is_int($entry['mtime'] ?? null)
            || ! \is_int($entry['size'] ?? null)
            || ! \is_string($entry['sha1'] ?? null)
        ) {
            return null;
        }

        return [
            'mtime' => $entry['mtime'],
            'size' => $entry['size'],
            'sha1' => $entry['sha1'],
        ];
    }

    /**
     * @param array<mixed, mixed> $entry
     *
     * @return ShadowResultCacheEntry|null
     */
    private static function parseResultCacheEntry(array $entry): ?array
    {
        if (
            ! \is_string($entry['workspace_hash'] ?? null)
            || ! \is_array($entry['diagnostics'] ?? null)
        ) {
            return null;
        }

        return [
            'workspace_hash' => $entry['workspace_hash'],
            'diagnostics' => self::parseDiagnostics($entry['diagnostics']),
        ];
    }

    /**
     * @param array<mixed, mixed> $items
     *
     * @return list<string>
     */
    private static function filterStringList(array $items): array
    {
        /** @var list<string> $out */
        $out = [];
        foreach ($items as $item) {
            if (\is_string($item) && $item !== '') {
                $out[] = $item;
            }
        }

        return $out;
    }

    /**
     * @param array<mixed, mixed> $items
     *
     * @return list<CheckDiagnostic>
     */
    private static function parseDiagnostics(array $items): array
    {
        /** @var list<CheckDiagnostic> $out */
        $out = [];
        foreach ($items as $item) {
            if (! \is_array($item)) {
                continue;
            }
            $sev = $item['severity'] ?? null;
            if (
                ($sev !== 'error' && $sev !== 'warning')
                || ! \is_string($item['file'] ?? null)
                || ! \is_int($item['line'] ?? null)
                || ! \is_int($item['column'] ?? null)
                || ! \is_string($item['code'] ?? null)
                || ! \is_string($item['source'] ?? null)
                || ! \is_string($item['message'] ?? null)
            ) {
                continue;
            }
            $out[] = [
                'file' => $item['file'],
                'line' => $item['line'],
                'column' => $item['column'],
                'severity' => $sev,
                'code' => $item['code'],
                'source' => $item['source'],
                'message' => $item['message'],
            ];
        }

        return $out;
    }
}
