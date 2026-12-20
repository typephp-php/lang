<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Cli;

use Throwable;
use TypePHP\Internal\Cli\CliFormatter;
use TypePHP\Lang\Internal\Build\AutoloadGenerator;
use TypePHP\Lang\Internal\Build\BuildAuditor;
use TypePHP\Lang\Internal\Build\Builder;
use TypePHP\Lang\Internal\Build\Config;

/**
 * `tphp build [--out=dir] [--force] [--emit-autoload|--no-autoload] [--copy-php] [--init-bridge] [--bridge=path] [--strict]`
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
        $copyPhp = null;
        $emitAutoload = null;
        $initBridge = false;
        $bridgeOverride = null;
        $strict = false;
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
            if ($arg === '--copy-php') {
                $copyPhp = true;

                continue;
            }
            if ($arg === '--emit-autoload') {
                $emitAutoload = true;

                continue;
            }
            if ($arg === '--no-autoload') {
                $emitAutoload = false;

                continue;
            }
            if ($arg === '--init-bridge') {
                $initBridge = true;

                continue;
            }
            if ($arg === '--strict') {
                $strict = true;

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
            if (str_starts_with($arg, '--bridge=')) {
                $bridgeOverride = substr($arg, 9);
                $initBridge = true;

                continue;
            }
            if ($arg === '--bridge' && isset($args[$i + 1])) {
                $bridgeOverride = $args[$i + 1];
                $initBridge = true;
                $i++;

                continue;
            }
        }

        try {
            $result = Builder::build(
                outDirOverride: $outDir,
                force: $force,
                copyPhpOverride: $copyPhp,
                emitAutoloadOverride: $emitAutoload,
            );
        } catch (Throwable $e) {
            fwrite($errorStream, "\n  " . $c(' TPHP ', 'badge_red') . ' ' . $c('Build Error', 'bold') . "\n\n");
            fwrite(
                $errorStream,
                '  ' . $c('✗', 'red') . ' ' . $e->getMessage() . ' in ' . $e->getFile() . ' on line ' . $e->getLine() . "\n\n",
            );

            return 1;
        }

        $bridgeResult = null;
        $bridgeRegistered = true;
        $bridgeRel = '';

        if ($initBridge) {
            $projectRoot = Config::getProjectRoot();
            $bridgePath = self::resolveBridgePath($bridgeOverride, $projectRoot);
            $bridgeResult = AutoloadGenerator::writeBridge(
                $bridgePath,
                $projectRoot,
                $result['out_dir'],
                Config::getFiles(),
            );
            $bridgeRel = AutoloadGenerator::relativePath($projectRoot, $bridgeResult['path']) ?? $bridgeResult['path'];
            $bridgeRegistered = BuildAuditor::isBridgeRegisteredInComposer($projectRoot, $bridgeResult['path']);
        }

        fwrite($outputStream, "\n  " . $c(' TPHP ', 'badge') . ' ' . $c('AOT Build', 'bold') . "\n\n");
        fwrite($outputStream, '  ' . $c('✓ Build complete', 'green') . "\n");
        fwrite($outputStream, '    ' . $c('•', 'cyan') . ' Scanned:  ' . $c((string) $result['total'], 'bold') . " file(s)\n");
        fwrite($outputStream, '    ' . $c('•', 'cyan') . ' Compiled: ' . $c((string) $result['compiled'], 'bold') . " file(s)\n");
        fwrite($outputStream, '    ' . $c('•', 'cyan') . ' Skipped:  ' . $c((string) $result['skipped'], 'bold') . " file(s)\n");

        if ($result['copied'] > 0) {
            fwrite($outputStream, '    ' . $c('•', 'cyan') . ' Copied:   ' . $c((string) $result['copied'], 'bold') . " file(s)\n");
        }
        if ($result['pruned'] > 0) {
            fwrite($outputStream, '    ' . $c('•', 'cyan') . ' Pruned:   ' . $c((string) $result['pruned'], 'bold') . " orphan(s)\n");
        }
        if ($result['autoload_file'] !== null) {
            fwrite($outputStream, '    ' . $c('•', 'cyan') . ' Autoload: ' . $c($result['autoload_file'], 'bold') . "\n");
        }
        if ($bridgeResult !== null) {
            $bridgeStatus = $bridgeResult['created']
                ? 'created'
                : ($bridgeResult['updated'] ? 'updated' : 'unchanged');
            fwrite($outputStream, '    ' . $c('•', 'cyan') . ' Bridge:   ' . $c($bridgeResult['path'], 'bold') . " ({$bridgeStatus})\n");
            if (! $bridgeRegistered) {
                fwrite(
                    $outputStream,
                    '    ' . $c('!', 'yellow') . ' Register it in composer.json under "autoload.files": ["' . $bridgeRel . "\"]\n",
                );
            }
        }

        $errorCount = 0;
        if ($result['diagnostics'] !== []) {
            fwrite($outputStream, "\n");
            foreach ($result['diagnostics'] as $diag) {
                $isError = $diag['severity'] === 'error';
                if ($isError) {
                    $errorCount++;
                }
                $icon = $isError ? $c('✗', 'red') : $c('!', 'yellow');
                $location = $diag['line'] > 0 ? ($diag['file'] . ':' . $diag['line']) : $diag['file'];
                fwrite($outputStream, '  ' . $icon . ' ' . $diag['message'] . "\n");
                fwrite($outputStream, '    ' . $c($location, 'dim') . ' [' . $diag['code'] . "]\n");
            }
        }

        fwrite($outputStream, "\n");

        if ($strict && $errorCount > 0) {
            fwrite(
                $errorStream,
                '  ' . $c('✗', 'red') . " Build failed with {$errorCount} production error(s) (--strict).\n\n",
            );

            return 1;
        }

        return 0;
    }

    private static function resolveBridgePath(?string $override, string $projectRoot): string
    {
        if ($override === null || trim($override) === '') {
            return AutoloadGenerator::defaultBridgePath($projectRoot);
        }

        $norm = str_replace('\\', '/', trim($override));
        $isAbs = str_starts_with($norm, '/')
            || (\strlen($norm) >= 3 && ctype_alpha($norm[0]) && $norm[1] === ':' && $norm[2] === '/');

        return $isAbs ? $norm : (rtrim(str_replace('\\', '/', $projectRoot), '/') . '/' . ltrim($norm, '/'));
    }
}
