<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Cli;

use TypePHP\Lang\Internal\Lsp\BackendInstaller;
use TypePHP\Lang\Internal\Lsp\BackendLocator;
use TypePHP\Lang\Internal\Lsp\ProxyServer;

/**
 * `tphp lsp [--backend=/path/to/phpantom_lsp] [--shadow-dir=/tmp/...] [--install-backend] [--no-auto-install]`
 *
 * @internal
 */
final class LspCommand
{
    /**
     * @param list<string> $args
     * @param resource $errorStream
     */
    public function execute(array $args, $errorStream = \STDERR): int
    {
        $backendOverride = null;
        $shadowDir = null;
        $installOnly = false;
        $allowAutoInstall = true;
        $count = \count($args);

        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];
            if ($arg === 'lsp') {
                continue;
            }
            if ($arg === '--install-backend') {
                $installOnly = true;

                continue;
            }
            if ($arg === '--no-auto-install') {
                $allowAutoInstall = false;

                continue;
            }
            if (str_starts_with($arg, '--backend=')) {
                $backendOverride = substr($arg, 10);

                continue;
            }
            if ($arg === '--backend' && isset($args[$i + 1])) {
                $backendOverride = $args[$i + 1];
                $i++;

                continue;
            }
            if (str_starts_with($arg, '--shadow-dir=')) {
                $shadowDir = substr($arg, 13);

                continue;
            }
        }

        if ($installOnly) {
            $installed = BackendInstaller::install();
            if ($installed === null) {
                fwrite($errorStream, "Error: Failed to download phpantom_lsp.\n");

                return 1;
            }
            fwrite($errorStream, "[typephp] phpantom_lsp ready at {$installed}\n");

            return 0;
        }

        $backendCommand = BackendLocator::resolve($backendOverride);
        if ($backendCommand === null && $backendOverride === null && $allowAutoInstall && ! BackendInstaller::isAutoDownloadDisabled()) {
            fwrite($errorStream, "[typephp] phpantom_lsp not found locally; downloading automatically...\n");
            $installed = BackendInstaller::install();
            if ($installed !== null) {
                fwrite($errorStream, "[typephp] Installed phpantom_lsp to {$installed}\n");
                $backendCommand = [$installed];
            }
        }

        if ($backendCommand === null) {
            fwrite(
                $errorStream,
                "Error: Could not locate `phpantom_lsp` on PATH or in ~/.cache/tphp/bin.\n"
                . "Run `tphp lsp --install-backend` or pass --backend=/path/to/phpantom_lsp.\n",
            );

            return 1;
        }

        @ini_set('display_errors', '0');

        return ProxyServer::runStdio($backendCommand, $shadowDir);
    }
}
