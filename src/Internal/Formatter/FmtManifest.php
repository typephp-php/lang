<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Formatter;

use TypePHP\Lang\Internal\Util\PathUtil;

/**
 * Persists incremental `tphp fmt` metadata (`schema_version`, `transpiler_version`,
 * `options_hash`, `saved_at`, and per-file `mtime`/`size`/`sha1` fingerprints) inside the
 * system temp directory so unchanged already-formatted files skip tokenization, pre-passes,
 * transpilation, and AST validation without polluting the repository.
 *
 * @phpstan-type FmtManifestEntry array{
 *     mtime: int,
 *     size: int,
 *     sha1: string
 * }
 * @phpstan-type FmtManifestData array{
 *     schema_version: int,
 *     transpiler_version: string,
 *     options_hash: string,
 *     saved_at: int,
 *     files: array<string, FmtManifestEntry>
 * }
 *
 * @internal
 */
final class FmtManifest
{
    public const int SCHEMA_VERSION = 1;

    public static function resolvePath(string $projectRoot): string
    {
        $normTmp = PathUtil::canonicalize(sys_get_temp_dir());
        $normRoot = PathUtil::canonicalize($projectRoot);

        return $normTmp . '/tphp-fmt-' . substr(sha1($normRoot), 0, 12) . '.json';
    }

    /**
     * Loads and validates an existing formatter manifest, returning `null` if missing,
     * corrupt, or produced by a different schema, transpiler `CACHE_VERSION`, or options hash.
     *
     * @return FmtManifestData|null
     */
    public static function load(
        string $manifestPath,
        string $expectedTranspilerVersion,
        string $expectedOptionsHash,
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
            || ($decoded['options_hash'] ?? null) !== $expectedOptionsHash
            || ! \is_int($decoded['saved_at'] ?? null)
        ) {
            return null;
        }

        /** @var array<string, FmtManifestEntry> $files */
        $files = [];
        $rawFiles = $decoded['files'] ?? [];
        if (\is_array($rawFiles)) {
            foreach ($rawFiles as $filePath => $entry) {
                if (! \is_string($filePath) || ! \is_array($entry)) {
                    continue;
                }
                if (
                    ! \is_int($entry['mtime'] ?? null)
                    || ! \is_int($entry['size'] ?? null)
                    || ! \is_string($entry['sha1'] ?? null)
                ) {
                    continue;
                }
                $files[$filePath] = [
                    'mtime' => $entry['mtime'],
                    'size' => $entry['size'],
                    'sha1' => $entry['sha1'],
                ];
            }
        }

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'transpiler_version' => $expectedTranspilerVersion,
            'options_hash' => $expectedOptionsHash,
            'saved_at' => $decoded['saved_at'],
            'files' => $files,
        ];
    }

    /**
     * @param FmtManifestData $manifest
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

    public static function delete(string $projectRoot): void
    {
        $path = self::resolvePath($projectRoot);
        if (is_file($path)) {
            @unlink($path);
        }
    }
}
