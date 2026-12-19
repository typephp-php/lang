<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Cli;

use TypePHP\Internal\Cli\CliFormatter;

/**
 * CLI command router for `bin/tphp`.
 *
 * @internal
 */
final class CommandRunner
{
    private const KNOWN_COMMANDS = [
        'config:init',
        'build',
        'clean',
        'fmt',
        'run',
        'lsp',
        'help',
    ];

    /**
     * @param list<string> $args
     * @param resource $outputStream
     * @param resource $errorStream
     */
    public static function run(array $args, $outputStream = \STDOUT, $errorStream = \STDERR): int
    {
        $c = [CliFormatter::class, 'color'];

        $showHelp = $args === []
            || \in_array('help', $args, true)
            || \in_array('--help', $args, true)
            || \in_array('-h', $args, true);

        if ($showHelp) {
            self::printHelp($outputStream);

            return 0;
        }

        $firstArg = $args[0];

        if ($firstArg === 'config:init' || $firstArg === 'init') {
            return (new ConfigInitCommand())->execute($args, $outputStream, $errorStream);
        }

        if ($firstArg === 'build') {
            return (new BuildCommand())->execute($args, $outputStream, $errorStream);
        }

        if ($firstArg === 'clean') {
            return (new CleanCommand())->execute($args, $outputStream, $errorStream);
        }

        if ($firstArg === 'fmt') {
            return (new FmtCommand())->execute($args, $outputStream, $errorStream);
        }

        if ($firstArg === 'run') {
            return (new RunCommand())->execute($args, $outputStream, $errorStream);
        }

        if ($firstArg === 'lsp') {
            return (new LspCommand())->execute($args, $errorStream);
        }

        $hasFileExtension = str_contains(basename($firstArg), '.');
        if (is_file($firstArg) || $hasFileExtension) {
            return (new RunCommand())->execute($args, $outputStream, $errorStream);
        }

        fwrite($errorStream, "\n  " . $c(' TPHP ', 'badge_red') . ' ' . $c('Error', 'bold') . "\n\n");
        fwrite($errorStream, '  ' . $c('✗', 'red') . ' Command ' . $c('"' . $firstArg . '"', 'bold') . " is not defined.\n\n");
        fwrite($errorStream, '  ' . $c('Available commands:', 'yellow') . "\n");
        foreach (self::KNOWN_COMMANDS as $cmd) {
            fwrite($errorStream, '    ' . $c('•', 'cyan') . ' ' . $cmd . "\n");
        }
        fwrite($errorStream, "\n");

        return 1;
    }

    /**
     * @param resource $outputStream
     */
    public static function printHelp($outputStream = \STDOUT): void
    {
        $c = [CliFormatter::class, 'color'];

        fwrite($outputStream, "\n  " . $c(' TPHP ', 'badge_green') . ' ' . $c('Typed PHP (.tphp) Transpiler & Runner', 'bold') . "\n\n");
        fwrite($outputStream, '  ' . $c('USAGE', 'yellow') . "\n");
        fwrite($outputStream, "    vendor/bin/tphp <command> [options]\n");
        fwrite($outputStream, "    vendor/bin/tphp run <script.tphp>\n\n");
        fwrite($outputStream, '  ' . $c('COMMANDS', 'yellow') . "\n");
        fwrite($outputStream, '    ' . $c('config:init', 'green') . "                  Create typephp.php or append 'lang' config section\n");
        fwrite($outputStream, '    ' . $c('build', 'green') . " [--out=dir] [--force]  Compile .tphp files to .php and run after_build hooks\n");
        fwrite($outputStream, '    ' . $c('clean', 'green') . " [--out=dir]            Remove generated .php build artifacts\n");
        fwrite($outputStream, '    ' . $c('fmt', 'green') . " [--check] [--tabs] [paths...]  Format .tphp files (PSR-12 + .tphp syntax)\n");
        fwrite($outputStream, '    ' . $c('run', 'green') . " <script.tphp>            Execute a .tphp script via JIT with TypePHP\n");
        fwrite($outputStream, '    ' . $c('lsp', 'green') . " [--backend=cmd]         Start the .tphp Language Server proxy (stdio)\n");
        fwrite($outputStream, '    ' . $c('help', 'green') . "                         Display this help menu\n\n");
    }
}
