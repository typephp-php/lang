<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Cli;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use TypePHP\Internal\Cli\CliFormatter;
use TypePHP\Lang\Internal\Build\Builder;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Internal\Formatter\EditorConfigReader;
use TypePHP\Lang\Internal\Formatter\FmtManifest;
use TypePHP\Lang\Internal\Formatter\FmtProgressRenderer;
use TypePHP\Lang\Internal\Formatter\Formatter;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Internal\Util\PathUtil;

/**
 * `tphp fmt [--check|--dry-run] [--tab-size=4] [--tabs] [--no-progress] [file.tphp|dir ...]`
 *
 * @phpstan-import-type FmtProgressEvent from FmtProgressRenderer
 *
 * @internal
 */
final class FmtCommand
{
    /**
     * @param list<string> $args
     * @param resource $outputStream
     * @param resource $errorStream
     * @param (callable(FmtProgressEvent): void)|null $onProgress
     */
    public function execute(
        array $args,
        $outputStream = \STDOUT,
        $errorStream = \STDERR,
        ?callable $onProgress = null,
    ): int {
        $startedAt = hrtime(true);
        $c = [CliFormatter::class, 'color'];
        $checkOnly = false;
        $noCache = false;
        $noProgress = false;
        $insertSpacesOverride = null;
        $tabSizeOverride = null;
        /** @var list<string> $targets */
        $targets = [];
        $count = \count($args);

        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];
            if ($arg === 'fmt' && $i === 0) {
                continue;
            }
            if ($arg === '--check' || $arg === '--dry-run') {
                $checkOnly = true;

                continue;
            }
            if ($arg === '--tabs') {
                $insertSpacesOverride = false;

                continue;
            }
            if ($arg === '--no-cache') {
                $noCache = true;

                continue;
            }
            if ($arg === '--no-progress') {
                $noProgress = true;

                continue;
            }
            if (str_starts_with($arg, '--tab-size=')) {
                $rawSize = substr($arg, 11);
                if (! ctype_digit($rawSize) || (int) $rawSize < 1) {
                    $this->writeError($errorStream, 'Invalid --tab-size value "' . $rawSize . '". Expected a positive integer.');

                    return 1;
                }
                $tabSizeOverride = min(16, (int) $rawSize);

                continue;
            }
            if ($arg === '--tab-size') {
                $next = $args[$i + 1] ?? null;
                if ($next === null || ! ctype_digit($next) || (int) $next < 1) {
                    $this->writeError($errorStream, 'Option --tab-size requires a positive integer value.');

                    return 1;
                }
                $tabSizeOverride = min(16, (int) $next);
                $i++;

                continue;
            }
            if (str_starts_with($arg, '-')) {
                $this->writeError($errorStream, 'Unknown option "' . $arg . '" for `tphp fmt`.');

                return 1;
            }

            $targets[] = $arg;
        }

        $projectRoot = Config::getProjectRoot();
        $formatOptions = Config::getFormatOptions()->withIndentOverrides(
            tabSize: $tabSizeOverride,
            insertSpaces: $insertSpacesOverride,
        );

        $files = $targets === []
            ? Builder::findSourceFiles(includeExtensions: false)
            : $this->resolveTargetFiles($targets, $errorStream);

        if ($files === null) {
            return 1;
        }

        if ($formatOptions->exclude !== []) {
            $files = array_values(array_filter(
                $files,
                static fn (string $file): bool => ! $formatOptions->isPathExcluded($file, $projectRoot),
            ));
        }

        $total = \count($files);
        $unchanged = 0;
        /** @var list<string> $changedFiles */
        $changedFiles = [];

        $progress = ($onProgress === null && ! $noProgress && TerminalProgress::isSupported($errorStream))
            ? new FmtProgressRenderer($errorStream, initialDelaySec: 0.12)
            : null;
        $emitProgress = $noProgress
            ? null
            : ($onProgress ?? ($progress !== null ? $progress->handle(...) : null));

        $useCache = ! $noCache;
        $manifestPath = '';
        $optionsHash = '';
        $prevManifest = null;
        $prevSavedAt = 0;
        /** @var array<string, array{mtime: int, size: int, sha1: string}> $newManifestFiles */
        $newManifestFiles = [];
        $manifestDirty = false;

        if ($useCache && $total > 0) {
            $manifestPath = FmtManifest::resolvePath($projectRoot);
            $ecFingerprint = EditorConfigReader::fingerprintForFiles($files);
            $optionsHash = $ecFingerprint !== ''
                ? sha1($formatOptions->cacheHash() . '|' . $ecFingerprint)
                : $formatOptions->cacheHash();
            $prevManifest = FmtManifest::load($manifestPath, Transpiler::CACHE_VERSION, $optionsHash);
            $prevSavedAt = $prevManifest !== null ? $prevManifest['saved_at'] : 0;
            $newManifestFiles = ($targets !== [] && $prevManifest !== null)
                ? $prevManifest['files']
                : [];
            $manifestDirty = $prevManifest === null;
        }

        $phase = $checkOnly ? 'check' : 'format';
        $done = 0;

        try {
            foreach ($files as $file) {
                $done++;
                if ($emitProgress !== null) {
                    $emitProgress(['phase' => $phase, 'done' => $done, 'total' => $total]);
                }

                $canonicalFile = '';
                $srcMtime = 0;
                $srcSize = 0;
                $srcSha1 = '';
                $prevEntry = null;

                if ($useCache) {
                    $canonicalFile = PathUtil::canonicalize($file);
                    clearstatcache(true, $file);
                    $rawMtime = @filemtime($file);
                    $rawSize = @filesize($file);
                    $srcMtime = $rawMtime !== false ? $rawMtime : 0;
                    $srcSize = $rawSize !== false ? $rawSize : 0;
                    $prevEntry = $prevManifest['files'][$canonicalFile] ?? null;

                    if (
                        $prevEntry !== null
                        && $srcMtime === $prevEntry['mtime']
                        && $srcSize === $prevEntry['size']
                        && $srcMtime < $prevSavedAt - 1
                    ) {
                        $newManifestFiles[$canonicalFile] = $prevEntry;
                        $unchanged++;

                        continue;
                    }
                }

                $source = @file_get_contents($file);
                if ($source === false) {
                    $progress?->clear();
                    $this->writeError($errorStream, 'Could not read file "' . $file . '".');

                    return 1;
                }

                if ($useCache) {
                    $srcSha1 = sha1($source);

                    if ($prevEntry !== null && $srcSha1 === $prevEntry['sha1']) {
                        if ($srcMtime !== $prevEntry['mtime'] || $srcSize !== $prevEntry['size']) {
                            $manifestDirty = true;
                        }
                        $newManifestFiles[$canonicalFile] = [
                            'mtime' => $srcMtime,
                            'size' => $srcSize,
                            'sha1' => $srcSha1,
                        ];
                        $unchanged++;

                        continue;
                    }
                }

                $fileOptions = $formatOptions->withEditorConfigForFile($file);
                $formatted = Formatter::format($source, $file, options: $fileOptions);
                if ($formatted === $source) {
                    if ($useCache) {
                        if (
                            $prevEntry === null
                            || $prevEntry['sha1'] !== $srcSha1
                            || $prevEntry['mtime'] !== $srcMtime
                            || $prevEntry['size'] !== $srcSize
                        ) {
                            $manifestDirty = true;
                        }
                        $newManifestFiles[$canonicalFile] = [
                            'mtime' => $srcMtime,
                            'size' => $srcSize,
                            'sha1' => $srcSha1,
                        ];
                    }
                    $unchanged++;

                    continue;
                }

                if (! $checkOnly) {
                    if (@file_put_contents($file, $formatted) === false) {
                        $progress?->clear();
                        $this->writeError($errorStream, 'Could not write formatted output to "' . $file . '".');

                        return 1;
                    }

                    if ($useCache) {
                        clearstatcache(true, $file);
                        $writtenMtime = @filemtime($file);
                        $newManifestFiles[$canonicalFile] = [
                            'mtime' => $writtenMtime !== false ? $writtenMtime : 0,
                            'size' => \strlen($formatted),
                            'sha1' => sha1($formatted),
                        ];
                        $manifestDirty = true;
                    }
                } elseif ($useCache && isset($newManifestFiles[$canonicalFile])) {
                    unset($newManifestFiles[$canonicalFile]);
                    $manifestDirty = true;
                }

                $changedFiles[] = $file;
            }
        } finally {
            if ($emitProgress !== null && $total > 0) {
                $emitProgress(['phase' => 'done']);
            }
        }

        if ($useCache && $total > 0) {
            if ($targets === [] && $prevManifest !== null && \count($newManifestFiles) !== \count($prevManifest['files'])) {
                $manifestDirty = true;
            }

            if ($manifestDirty || ! is_file($manifestPath)) {
                FmtManifest::save($manifestPath, [
                    'schema_version' => FmtManifest::SCHEMA_VERSION,
                    'transpiler_version' => Transpiler::CACHE_VERSION,
                    'options_hash' => $optionsHash,
                    'saved_at' => time(),
                    'files' => $newManifestFiles,
                ]);
            }
        }

        $durationLabel = DurationFormatter::format(DurationFormatter::elapsedMs($startedAt));
        $changedCount = \count($changedFiles);
        fwrite($outputStream, "\n  " . $c(' TPHP ', 'badge') . ' ' . $c('Format', 'bold') . '  ' . $c($durationLabel, 'dim') . "\n\n");

        if ($checkOnly) {
            if ($changedCount > 0) {
                fwrite(
                    $outputStream,
                    '  ' . $c('✗', 'red') . ' ' . $c((string) $changedCount, 'bold') . ' file(s) need formatting  ' . $c("({$durationLabel})", 'dim') . ":\n",
                );
                foreach ($changedFiles as $file) {
                    fwrite($outputStream, '    ' . $c('•', 'yellow') . ' ' . $file . "\n");
                }
                fwrite($outputStream, "\n");

                return 1;
            }

            fwrite(
                $outputStream,
                '  ' . $c('✓', 'green') . ' All ' . $c((string) $total, 'bold') . ' file(s) already formatted.  ' . $c("({$durationLabel})", 'dim') . "\n\n",
            );

            return 0;
        }

        fwrite($outputStream, '  ' . $c('✓ Format complete', 'green') . '  ' . $c("({$durationLabel})", 'dim') . "\n");
        fwrite($outputStream, '    ' . $c('•', 'cyan') . ' Scanned:   ' . $c((string) $total, 'bold') . " file(s)\n");
        fwrite($outputStream, '    ' . $c('•', 'cyan') . ' Formatted: ' . $c((string) $changedCount, 'bold') . " file(s)\n");
        fwrite($outputStream, '    ' . $c('•', 'cyan') . ' Unchanged: ' . $c((string) $unchanged, 'bold') . " file(s)\n\n");

        return 0;
    }

    /**
     * @param list<string> $targets
     * @param resource $errorStream
     *
     * @return list<string>|null
     */
    private function resolveTargetFiles(array $targets, $errorStream): ?array
    {
        /** @var array<string, true> $seen */
        $seen = [];
        /** @var list<string> $files */
        $files = [];

        foreach ($targets as $target) {
            if (is_file($target)) {
                if (strtolower(pathinfo($target, PATHINFO_EXTENSION)) !== 'tphp') {
                    $this->writeError($errorStream, 'Target file "' . $target . '" must be a .tphp file.');

                    return null;
                }

                $real = realpath($target);
                $norm = str_replace('\\', '/', $real !== false ? $real : $target);
                if (! isset($seen[$norm])) {
                    $seen[$norm] = true;
                    $files[] = $norm;
                }

                continue;
            }

            if (is_dir($target)) {
                $realDir = realpath($target);
                $normDir = str_replace('\\', '/', $realDir !== false ? $realDir : $target);

                $dirIterator = new RecursiveDirectoryIterator($normDir, FilesystemIterator::SKIP_DOTS);
                $filterIterator = new RecursiveCallbackFilterIterator(
                    $dirIterator,
                    static function (mixed $current): bool {
                        if (! ($current instanceof SplFileInfo)) {
                            return false;
                        }
                        if ($current->isDir()) {
                            $name = $current->getFilename();

                            return $name !== '.git' && $name !== 'vendor';
                        }

                        return strtolower($current->getExtension()) === 'tphp';
                    },
                );

                foreach (new RecursiveIteratorIterator($filterIterator) as $fileInfo) {
                    if (! ($fileInfo instanceof SplFileInfo) || ! $fileInfo->isFile()) {
                        continue;
                    }
                    $real = $fileInfo->getRealPath();
                    $norm = str_replace('\\', '/', $real !== false ? $real : $fileInfo->getPathname());
                    if (! isset($seen[$norm])) {
                        $seen[$norm] = true;
                        $files[] = $norm;
                    }
                }

                continue;
            }

            $this->writeError($errorStream, 'Target path "' . $target . '" does not exist.');

            return null;
        }

        sort($files);

        return $files;
    }

    /**
     * @param resource $errorStream
     */
    private function writeError($errorStream, string $message): void
    {
        $c = [CliFormatter::class, 'color'];
        fwrite($errorStream, "\n  " . $c(' TPHP ', 'badge_red') . ' ' . $c('Format Error', 'bold') . "\n\n");
        fwrite($errorStream, '  ' . $c('✗', 'red') . ' ' . $message . "\n\n");
    }
}
