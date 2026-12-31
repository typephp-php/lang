<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Build;

use TypePHP\Lang\Internal\Util\PathUtil;

/**
 * Persists incremental AOT build metadata (`schema_version`, `transpiler_version`, build options,
 * per-file content fingerprints, cached symbols/parents, output integrity hashes, and external
 * ancestor hashes) so `Builder::build()` handles transpiler upgrades, git checkouts, same-second
 * edits, tampered outputs, and option toggles reliably without redundant full-project tokenizing.
 *
 * @phpstan-import-type BuildDiagnostic from AotRequireRewriter
 *
 * @phpstan-type SourceManifestEntry array{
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
 *     has_require: bool,
 *     require_diagnostics: list<BuildDiagnostic>
 * }
 * @phpstan-type CopiedManifestEntry array{
 *     mtime: int,
 *     size: int,
 *     sha1: string,
 *     out_path: string,
 *     out_mtime: int,
 *     out_size: int,
 *     out_sha1: string,
 *     declared: list<string>
 * }
 * @phpstan-type ExternalAncestorEntry array{
 *     mtime: int,
 *     size: int,
 *     sha1: string,
 *     parents: list<string>
 * }
 * @phpstan-type BuildManifestData array{
 *     schema_version: int,
 *     transpiler_version: string,
 *     built_at: int,
 *     options: array{
 *         out_dir: ?string,
 *         rewrite_requires: bool,
 *         copy_php: bool,
 *         compiled_sources_hash: string
 *     },
 *     files: array<string, SourceManifestEntry>,
 *     copied_files: array<string, CopiedManifestEntry>,
 *     external_ancestors: array<string, ExternalAncestorEntry>
 * }
 *
 * @internal
 */
final class BuildManifest
{
    public const int SCHEMA_VERSION = 1;

    public const string FILENAME = '.tphp-build-manifest.json';

    public static function resolvePath(string $projectRoot, ?string $resolvedOutDir): string
    {
        if ($resolvedOutDir !== null && trim($resolvedOutDir) !== '') {
            return rtrim(str_replace('\\', '/', $resolvedOutDir), '/') . '/' . self::FILENAME;
        }

        $normTmp = PathUtil::canonicalize(sys_get_temp_dir());
        $normRoot = PathUtil::canonicalize($projectRoot);

        return $normTmp . '/tphp-build-' . substr(sha1($normRoot), 0, 12) . '.json';
    }

    /**
     * Loads and validates an existing build manifest, returning `null` if missing,
     * corrupt, or produced by a different schema or transpiler `CACHE_VERSION`.
     *
     * @return BuildManifestData|null
     */
    public static function load(string $manifestPath, string $expectedTranspilerVersion): ?array
    {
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
            || ! \is_int($decoded['built_at'] ?? null)
            || ! \is_array($decoded['options'] ?? null)
        ) {
            return null;
        }

        $opts = $decoded['options'];
        $rawOutDir = $opts['out_dir'] ?? null;
        if (
            ($rawOutDir !== null && ! \is_string($rawOutDir))
            || ! \is_bool($opts['rewrite_requires'] ?? null)
            || ! \is_bool($opts['copy_php'] ?? null)
            || ! \is_string($opts['compiled_sources_hash'] ?? null)
        ) {
            return null;
        }

        /** @var array<string, SourceManifestEntry> $files */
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

        /** @var array<string, CopiedManifestEntry> $copiedFiles */
        $copiedFiles = [];
        $rawCopied = $decoded['copied_files'] ?? [];
        if (\is_array($rawCopied)) {
            foreach ($rawCopied as $srcPath => $entry) {
                if (! \is_string($srcPath) || ! \is_array($entry)) {
                    continue;
                }
                $parsed = self::parseCopiedEntry($entry);
                if ($parsed !== null) {
                    $copiedFiles[$srcPath] = $parsed;
                }
            }
        }

        /** @var array<string, ExternalAncestorEntry> $externalAncestors */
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

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'transpiler_version' => $expectedTranspilerVersion,
            'built_at' => $decoded['built_at'],
            'options' => [
                'out_dir' => $rawOutDir,
                'rewrite_requires' => $opts['rewrite_requires'],
                'copy_php' => $opts['copy_php'],
                'compiled_sources_hash' => $opts['compiled_sources_hash'],
            ],
            'files' => $files,
            'copied_files' => $copiedFiles,
            'external_ancestors' => $externalAncestors,
        ];
    }

    /**
     * @param BuildManifestData $manifest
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

    public static function delete(string $projectRoot, ?string $resolvedOutDir): void
    {
        $path = self::resolvePath($projectRoot, $resolvedOutDir);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * @param array<mixed, mixed> $entry
     *
     * @return SourceManifestEntry|null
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
            || ! \is_bool($entry['has_require'] ?? null)
            || ! \is_array($entry['require_diagnostics'] ?? null)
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
            'has_require' => $entry['has_require'],
            'require_diagnostics' => self::parseDiagnostics($entry['require_diagnostics']),
        ];
    }

    /**
     * @param array<mixed, mixed> $entry
     *
     * @return CopiedManifestEntry|null
     */
    private static function parseCopiedEntry(array $entry): ?array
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
        ];
    }

    /**
     * @param array<mixed, mixed> $entry
     *
     * @return ExternalAncestorEntry|null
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
     * @return list<BuildDiagnostic>
     */
    private static function parseDiagnostics(array $items): array
    {
        /** @var list<BuildDiagnostic> $out */
        $out = [];
        foreach ($items as $item) {
            if (! \is_array($item)) {
                continue;
            }
            $sev = $item['severity'] ?? null;
            if (
                ($sev !== 'warning' && $sev !== 'error')
                || ! \is_string($item['code'] ?? null)
                || ! \is_string($item['file'] ?? null)
                || ! \is_int($item['line'] ?? null)
                || ! \is_string($item['message'] ?? null)
            ) {
                continue;
            }
            $out[] = [
                'severity' => $sev,
                'code' => $item['code'],
                'file' => $item['file'],
                'line' => $item['line'],
                'message' => $item['message'],
            ];
        }

        return $out;
    }
}
