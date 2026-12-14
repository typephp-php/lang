<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Cli;

use Throwable;
use TypePHP\Internal\Cli\CliFormatter;
use TypePHP\Lang\Internal\Build\Builder;

/**
 * `tphp build [--out=dir] [--force]`
 *
 * @internal
 */
final class BuildCommand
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
        $force = false;
        $count = \count($args);

        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];
            if ($arg === 'build') {
                continue;
            }
            if ($arg === '--force' || $arg === '-f') {
                $force = true;

                continue;
            }
            if (str_starts_with($arg, '--out=')) {
                $outDir = substr($arg, 6);

                continue;
            }
            if ($arg === '-o' && isset($args[$i + 1])) {
                $outDir = $args[$i + 1];
                $i++;

                continue;
            }
        }

        try {
            $result = Builder::build($outDir, $force);
        } catch (Throwable $e) {
            fwrite($errorStream, "\n  " . $c(' TPHP ', 'badge_red') . ' ' . $c('Build Error', 'bold') . "\n\n");
            fwrite(
                $errorStream,
                '  ' . $c('✗', 'red') . ' ' . $e->getMessage() . ' in ' . $e->getFile() . ' on line ' . $e->getLine() . "\n\n",
            );

            return 1;
        }

        fwrite($outputStream, "\n  " . $c(' TPHP ', 'badge') . ' ' . $c('AOT Build', 'bold') . "\n\n");
        fwrite($outputStream, '  ' . $c('✓ Build complete', 'green') . "\n");
        fwrite($outputStream, '    ' . $c('•', 'cyan') . ' Scanned:  ' . $c((string) $result['total'], 'bold') . " file(s)\n");
        fwrite($outputStream, '    ' . $c('•', 'cyan') . ' Compiled: ' . $c((string) $result['compiled'], 'bold') . " file(s)\n");
        fwrite($outputStream, '    ' . $c('•', 'cyan') . ' Skipped:  ' . $c((string) $result['skipped'], 'bold') . " file(s)\n\n");

        return 0;
    }
}
