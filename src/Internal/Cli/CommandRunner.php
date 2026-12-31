<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Cli;

use TypePHP\Internal\Cli\CliFormatter;
use TypePHP\Internal\Cli\CommandRunner as TypePHPCommandRunner;
use TypePHP\Lang\Lang;

/**
 * CLI command router for `bin/tphp`.
 *
 * @internal
 */
final class CommandRunner
{
    private const array KNOWN_COMMANDS = [
        'run',
        'fmt',
        'check',
        'lsp',
        'config:init',
        'shim:install',
        'shim:uninstall',
        'build',
        'clean',
        'bridge:install',
        'bridge:remove',
        'cache:warm',
        'cache:clear',
        'cache:rebuild',
        'report:show',
        'report:merge',
        'report:clear',
        'help',
    ];

    private const array TYPEPHP_CACHE_COMMANDS = [
        'cache:warm' => true,
        'cache:clear' => true,
        'cache:rebuild' => true,
    ];

    private const array TYPEPHP_REPORT_COMMANDS = [
        'report' => true,
        'report:show' => true,
        'report:merge' => true,
        'report:clear' => true,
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

        if ($firstArg === 'shim:install') {
            return (new ShimInstallCommand())->execute($args, $outputStream, $errorStream);
        }

        if ($firstArg === 'shim:uninstall') {
            return (new ShimUninstallCommand())->execute($args, $outputStream, $errorStream);
        }

        if ($firstArg === 'build') {
            return (new BuildCommand())->execute($args, $outputStream, $errorStream);
        }

        if ($firstArg === 'clean') {
            return (new CleanCommand())->execute($args, $outputStream, $errorStream);
        }

        if ($firstArg === 'bridge:install') {
            return (new BridgeInstallCommand())->execute($args, $outputStream, $errorStream);
        }

        if ($firstArg === 'bridge:remove') {
            return (new BridgeRemoveCommand())->execute($args, $outputStream, $errorStream);
        }

        if ($firstArg === 'fmt') {
            return (new FmtCommand())->execute($args, $outputStream, $errorStream);
        }

        if ($firstArg === 'check') {
            return (new CheckCommand())->execute($args, $outputStream, $errorStream);
        }

        if ($firstArg === 'run') {
            return (new RunCommand())->execute($args, $outputStream, $errorStream);
        }

        if ($firstArg === 'lsp') {
            return (new LspCommand())->execute($args, $errorStream);
        }

        if (isset(self::TYPEPHP_CACHE_COMMANDS[$firstArg]) || isset(self::TYPEPHP_REPORT_COMMANDS[$firstArg])) {
            return self::proxyToTypePHP($args, $outputStream, $errorStream);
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

        fwrite($outputStream, "\n  " . $c(' TPHP ', 'badge_green') . ' ' . $c('Typed PHP (.tphp) CLI', 'bold') . "\n\n");
        fwrite($outputStream, '  ' . $c('USAGE', 'yellow') . "\n");
        fwrite($outputStream, "    tphp <command> [options]\n");
        fwrite($outputStream, "    tphp run <script.tphp>\n\n");

        fwrite($outputStream, '  ' . $c('EXECUTION & TOOLING', 'yellow') . "\n");
        fwrite($outputStream, self::formatHelpLine('run', '<script.tphp>', 'Execute a .tphp or .php script via JIT with TypePHP'));
        fwrite($outputStream, self::formatHelpLine('fmt', '[--check] [--tabs] [paths...]', 'Format .tphp files (PER-CS + .tphp syntax, --no-cache, --no-progress)'));
        fwrite($outputStream, self::formatHelpLine('check', '[--tool=phpstan|psalm] [--format=text]', 'Run static analysis (PHPStan/Psalm) with exact .tphp lines'));
        fwrite($outputStream, self::formatHelpLine('lsp', '[--backend=cmd]', 'Start the .tphp Language Server proxy (stdio)'));
        fwrite($outputStream, self::formatHelpLine('config:init', '', "Create typephp.php or append the 'lang' config section"));
        fwrite($outputStream, self::formatHelpLine('shim:install', '', 'Install global tphp launcher shim on PATH'));
        fwrite($outputStream, self::formatHelpLine('shim:uninstall', '', 'Remove globally installed tphp launcher shims'));
        fwrite($outputStream, self::formatHelpLine('help', '', 'Display this help menu'));
        fwrite($outputStream, "\n");

        fwrite($outputStream, '  ' . $c('AOT BUILD (.tphp -> .php files)', 'yellow') . "\n");
        fwrite($outputStream, self::formatHelpLine('build', '[--out=dir|--side-by-side] [--force]', 'Compile .tphp to .php (+ --check/--no-check, --exclude=glob, --copy-php, --no-autoload, --init-bridge, --strict, --no-progress)'));
        fwrite($outputStream, self::formatHelpLine('clean', '[--out=dir|--side-by-side|--shadow]', 'Remove AOT-compiled .php files or temporary shadow workspaces'));
        fwrite($outputStream, self::formatHelpLine('bridge:install', '[--bridge=path] [--out=dir]', 'Install tphp_autoload.php and register it in composer.json'));
        fwrite($outputStream, self::formatHelpLine('bridge:remove', '[--bridge=path] [--keep-file]', 'Remove tphp_autoload.php from disk and composer.json'));
        fwrite($outputStream, "\n");

        fwrite($outputStream, '  ' . $c('JIT TRANSFORM CACHE (TypePHP runtime)', 'yellow') . "\n");
        fwrite($outputStream, self::formatHelpLine('cache:warm', '', 'Pre-transform .tphp and .php files into the JIT disk cache'));
        fwrite($outputStream, self::formatHelpLine('cache:clear', '', 'Delete all files from the TypePHP JIT disk cache'));
        fwrite($outputStream, self::formatHelpLine('cache:rebuild', '', 'Clear and immediately re-warm the TypePHP JIT disk cache'));
        fwrite($outputStream, "\n");

        fwrite($outputStream, '  ' . $c('VIOLATION REPORTS (TypePHP runtime)', 'yellow') . "\n");
        fwrite($outputStream, self::formatHelpLine('report:show', '', 'Display the TypePHP violation audit report (alias: report)'));
        fwrite($outputStream, self::formatHelpLine('report:merge', '<files...> [-o file]', 'Merge multiple JSON violation reports into one file'));
        fwrite($outputStream, self::formatHelpLine('report:clear', '', 'Delete the violation report file and worker shards'));
        fwrite($outputStream, "\n");
    }

    /**
     * @param list<string> $args
     * @param resource $outputStream
     * @param resource $errorStream
     */
    private static function proxyToTypePHP(array $args, $outputStream, $errorStream): int
    {
        $firstArg = $args[0] ?? '';

        if ($firstArg === 'cache:warm' || $firstArg === 'cache:rebuild') {
            Lang::restoreEnabledForCacheWarm();
        }

        if ($firstArg === 'report:merge') {
            $errBuf = fopen('php://memory', 'r+');
            if ($errBuf !== false) {
                $exitCode = TypePHPCommandRunner::run($args, $outputStream, $errBuf);
                rewind($errBuf);
                $errText = stream_get_contents($errBuf);
                fclose($errBuf);

                if (\is_string($errText) && $errText !== '') {
                    fwrite($errorStream, str_replace('vendor/bin/typephp ', 'tphp ', $errText));
                }

                return $exitCode;
            }
        }

        return TypePHPCommandRunner::run($args, $outputStream, $errorStream);
    }

    private static function formatHelpLine(string $command, string $args, string $description): string
    {
        $c = [CliFormatter::class, 'color'];
        $suffix = $args !== '' ? ' ' . $args : '';
        $visibleLen = \strlen($command) + \strlen($suffix);
        $padding = str_repeat(' ', max(2, 37 - $visibleLen));

        return '    ' . $c($command, 'green') . $suffix . $padding . $description . "\n";
    }
}
