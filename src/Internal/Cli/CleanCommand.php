<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Cli;

use Throwable;
use TypePHP\Internal\Cli\CliFormatter;
use TypePHP\Lang\Internal\Build\Builder;

/**
 * `tphp clean [--out=dir|--side-by-side]`
 *
 * @internal
 */
final class CleanCommand
{
    /**
     * @param list<string> $args
     * @param resource $outputStream
     * @param resource $errorStream
     */
    public function execute(array $args, $outputStream = \STDOUT, $errorStream = \STDERR): int
    {
        $c = [CliFormatter::class, 'color'];
        $outDir = null;
        $sideBySide = false;
        $count = \count($args);

        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];
            if ($arg === 'clean') {
                continue;
            }
            if ($arg === '--side-by-side') {
                $sideBySide = true;

                continue;
            }
            if (str_starts_with($arg, '--out=')) {
                $val = trim(substr($arg, 6));
                if ($val === '') {
                    $this->writeCliError($errorStream, 'Option --out requires a non-empty directory path.');

                    return 1;
                }
                $outDir = $val;

                continue;
            }
            if ($arg === '-o') {
                $next = $args[$i + 1] ?? null;
                if ($next === null || trim($next) === '' || str_starts_with($next, '-')) {
                    $this->writeCliError($errorStream, 'Option -o requires a directory path.');

                    return 1;
                }
                $outDir = trim($next);
                $i++;

                continue;
            }
        }

        if ($sideBySide && $outDir !== null) {
            $this->writeCliError($errorStream, 'Cannot combine --side-by-side with --out/-o.');

            return 1;
        }

        try {
            $removed = Builder::clean($outDir, $sideBySide);
        } catch (Throwable $e) {
            $this->writeCliError($errorStream, $e->getMessage());

            return 1;
        }

        fwrite($outputStream, "\n  " . $c(' TPHP ', 'badge') . ' ' . $c('Clean', 'bold') . "\n\n");
        fwrite(
            $outputStream,
            '  ' . $c('✓', 'green') . ' Removed ' . $c((string) $removed, 'bold') . " generated .php file(s).\n\n",
        );

        return 0;
    }

    /**
     * @param resource $errorStream
     */
    private function writeCliError($errorStream, string $message): void
    {
        $c = [CliFormatter::class, 'color'];
        fwrite($errorStream, "\n  " . $c(' TPHP ', 'badge_red') . ' ' . $c('Clean Error', 'bold') . "\n\n");
        fwrite($errorStream, '  ' . $c('✗', 'red') . ' ' . $message . "\n\n");
    }
}
