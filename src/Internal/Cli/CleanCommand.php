<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Cli;

use Throwable;
use TypePHP\Internal\Cli\CliFormatter;
use TypePHP\Lang\Internal\Build\Builder;

/**
 * `tphp clean [--out=dir]`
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
        $count = \count($args);

        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];
            if ($arg === 'clean') {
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
            $removed = Builder::clean($outDir);
        } catch (Throwable $e) {
            fwrite($errorStream, "\n  " . $c(' TPHP ', 'badge_red') . ' ' . $c('Clean Error', 'bold') . "\n\n");
            fwrite(
                $errorStream,
                '  ' . $c('✗', 'red') . ' ' . $e->getMessage() . "\n\n",
            );

            return 1;
        }

        fwrite($outputStream, "\n  " . $c(' TPHP ', 'badge') . ' ' . $c('Clean', 'bold') . "\n\n");
        fwrite(
            $outputStream,
            '  ' . $c('✓', 'green') . ' Removed ' . $c((string) $removed, 'bold') . " generated .php file(s).\n\n",
        );

        return 0;
    }
}
