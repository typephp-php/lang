<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Cli;

use TypePHP\Lang\Internal\Lsp\BackendLocator;
use TypePHP\Lang\Internal\Lsp\ProxyServer;

/**
 * `tphp lsp [--backend=/path/to/phpantom_lsp] [--shadow-dir=/tmp/...]`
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
        $count = \count($args);

        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];
            if ($arg === 'lsp') {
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

        $backendCommand = BackendLocator::resolve($backendOverride);
        if ($backendCommand === null) {
            fwrite(
                $errorStream,
                "Error: Could not locate `phpantom_lsp` on PATH or in ~/.local/bin.\n"
                . "Install PHPantom (https://github.com/PHPantom-dev/phpantom_lsp/releases) or pass --backend=/path/to/phpantom_lsp.\n",
            );

            return 1;
        }

        @ini_set('display_errors', '0');

        return ProxyServer::runStdio($backendCommand, $shadowDir);
    }
}
