<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Cli;

use TypePHP\Internal\Cli\CliFormatter;

/**
 * `tphp shim:install`
 *
 * Idempotently installs the global `tphp` (and `tphp.bat` on Windows) launcher shim.
 *
 * @internal
 */
final class ShimInstallCommand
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
            if ($arg === 'shim:install' && $i === 0) {
                continue;
            }
            if (str_starts_with($arg, '-')) {
                fwrite($errorStream, "\n  " . $c(' TPHP ', 'badge_red') . ' ' . $c('Shim Error', 'bold') . "\n\n");
                fwrite($errorStream, '  ' . $c('✗', 'red') . ' Unknown option "' . $arg . "\" for `tphp shim:install`.\n\n");

                return 1;
            }
        }

        $installed = ShimInstaller::installWithDetails($this->binSourcePath, ignoreEnvOptOut: true);

        if ($installed === []) {
            fwrite($errorStream, "\n  " . $c(' TPHP ', 'badge_red') . ' ' . $c('Shim Error', 'bold') . "\n\n");
            fwrite(
                $errorStream,
                '  ' . $c('✗', 'red') . " Could not locate a writable user bin directory to install the global `tphp` shim.\n\n",
            );

            return 1;
        }

        $anyOnPath = false;

        fwrite($outputStream, "\n  " . $c(' TPHP ', 'badge') . ' ' . $c('Shim Install', 'bold') . "\n\n");
        fwrite(
            $outputStream,
            '  ' . $c('✓', 'green') . ' Global `tphp` shim ready (' . $c((string) \count($installed), 'bold') . " file(s)):\n",
        );

        foreach ($installed as $entry) {
            if ($entry['on_path']) {
                $anyOnPath = true;
            }

            $statusLabel = match ($entry['status']) {
                'created' => 'created',
                'updated' => 'updated',
                'unchanged' => 'already up to date',
            };

            fwrite($outputStream, '    ' . $c('•', 'cyan') . ' ' . $entry['path'] . " ({$statusLabel})\n");
        }

        if (! $anyOnPath) {
            $hintDir = \dirname($installed[0]['path']);
            fwrite(
                $outputStream,
                "\n  " . $c('!', 'yellow') . ' Add ' . $c($hintDir, 'bold') . " to your PATH to run `tphp` from any directory.\n",
            );
        }

        fwrite($outputStream, "\n");

        return 0;
    }
}
