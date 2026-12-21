<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Cli;

use TypePHP\Internal\Cli\CliFormatter;

/**
 * `tphp shim:uninstall`
 *
 * Idempotently removes globally installed `tphp` (and `tphp.bat`) launcher shims.
 *
 * @internal
 */
final class ShimUninstallCommand
{
    public function __construct(
        private readonly ?string $binSourcePath = null,
    ) {
    }

    /**
     * @param list<string> $args
     * @param resource $outputStream
     * @param resource $errorStream
     */
    public function execute(array $args, $outputStream = \STDOUT, $errorStream = \STDERR): int
    {
        $c = [CliFormatter::class, 'color'];
        $count = \count($args);

        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];
            if ($arg === 'shim:uninstall' && $i === 0) {
                continue;
            }
            if (str_starts_with($arg, '-')) {
                fwrite($errorStream, "\n  " . $c(' TPHP ', 'badge_red') . ' ' . $c('Shim Error', 'bold') . "\n\n");
                fwrite($errorStream, '  ' . $c('✗', 'red') . ' Unknown option "' . $arg . "\" for `tphp shim:uninstall`.\n\n");

                return 1;
            }
        }

        $removed = ShimInstaller::uninstall($this->binSourcePath);

        fwrite($outputStream, "\n  " . $c(' TPHP ', 'badge') . ' ' . $c('Shim Uninstall', 'bold') . "\n\n");

        if ($removed === []) {
            fwrite($outputStream, '  ' . $c('•', 'cyan') . " No global `tphp` shims found.\n\n");

            return 0;
        }

        fwrite(
            $outputStream,
            '  ' . $c('✓', 'green') . ' Removed ' . $c((string) \count($removed), 'bold') . " global `tphp` shim(s):\n",
        );
        foreach ($removed as $path) {
            fwrite($outputStream, '    ' . $c('•', 'cyan') . ' ' . $path . "\n");
        }
        fwrite($outputStream, "\n");

        return 0;
    }
}
