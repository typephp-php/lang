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
use TypePHP\Lang\Internal\Formatter\Formatter;

/**
 * `tphp fmt [--check|--dry-run] [--tab-size=4] [--tabs] [file.tphp|dir ...]`
 *
 * @internal
 */
final class FmtCommand
{
    /**
     * @param list<string> $args
     * @param resource $outputStream
     * @param resource $errorStream
     */
    public function execute(array $args, $outputStream = \STDOUT, $errorStream = \STDERR): int
    {
        $c = [CliFormatter::class, 'color'];
        $checkOnly = false;
        $insertSpaces = true;
        $tabSize = 4;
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
                $insertSpaces = false;

                continue;
            }
            if (str_starts_with($arg, '--tab-size=')) {
                $rawSize = substr($arg, 11);
                if (! ctype_digit($rawSize) || (int) $rawSize < 1) {
                    $this->writeError($errorStream, 'Invalid --tab-size value "' . $rawSize . '". Expected a positive integer.');

                    return 1;
                }
                $tabSize = min(16, (int) $rawSize);

                continue;
            }
            if ($arg === '--tab-size') {
                $next = $args[$i + 1] ?? null;
                if ($next === null || ! ctype_digit($next) || (int) $next < 1) {
                    $this->writeError($errorStream, 'Option --tab-size requires a positive integer value.');

                    return 1;
                }
                $tabSize = min(16, (int) $next);
                $i++;

                continue;
            }
            if (str_starts_with($arg, '-')) {
                $this->writeError($errorStream, 'Unknown option "' . $arg . '" for `tphp fmt`.');

                return 1;
            }

            $targets[] = $arg;
        }

        $files = $targets === []
            ? Builder::findSourceFiles(includeExtensions: false)
            : $this->resolveTargetFiles($targets, $errorStream);

        if ($files === null) {
            return 1;
        }

        $total = \count($files);
        $unchanged = 0;
        /** @var list<string> $changedFiles */
        $changedFiles = [];

        foreach ($files as $file) {
            $source = @file_get_contents($file);
            if ($source === false) {
                $this->writeError($errorStream, 'Could not read file "' . $file . '".');

                return 1;
            }

            $formatted = Formatter::format($source, $file, $tabSize, $insertSpaces);
            if ($formatted === $source) {
                $unchanged++;

                continue;
            }

            if (! $checkOnly && @file_put_contents($file, $formatted) === false) {
                $this->writeError($errorStream, 'Could not write formatted output to "' . $file . '".');

                return 1;
            }

            $changedFiles[] = $file;
        }

        $changedCount = \count($changedFiles);
        fwrite($outputStream, "\n  " . $c(' TPHP ', 'badge') . ' ' . $c('Format', 'bold') . "\n\n");

        if ($checkOnly) {
            if ($changedCount > 0) {
                fwrite(
                    $outputStream,
                    '  ' . $c('✗', 'red') . ' ' . $c((string) $changedCount, 'bold') . " file(s) need formatting:\n",
                );
                foreach ($changedFiles as $file) {
                    fwrite($outputStream, '    ' . $c('•', 'yellow') . ' ' . $file . "\n");
                }
                fwrite($outputStream, "\n");

                return 1;
            }

            fwrite(
                $outputStream,
                '  ' . $c('✓', 'green') . ' All ' . $c((string) $total, 'bold') . " file(s) already formatted.\n\n",
            );

            return 0;
        }

        fwrite($outputStream, '  ' . $c('✓ Format complete', 'green') . "\n");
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
