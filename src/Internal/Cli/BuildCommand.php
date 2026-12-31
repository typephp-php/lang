<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Cli;

use Throwable;
use TypePHP\Internal\Cli\CliFormatter;
use TypePHP\Lang\Internal\Build\AutoloadGenerator;
use TypePHP\Lang\Internal\Build\BuildAuditor;
use TypePHP\Lang\Internal\Build\Builder;
use TypePHP\Lang\Internal\Build\BuildProgressRenderer;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Internal\Check\CheckOutputFormatter;
use TypePHP\Lang\Internal\Check\CheckProgressRenderer;
use TypePHP\Lang\Internal\Check\ShadowChecker;
use TypePHP\Lang\Internal\Util\PathUtil;

/**
 * `tphp build [--out=dir|--side-by-side] [--force] [--check|--no-check] [--emit-autoload|--no-autoload] [--copy-php] [--init-bridge] [--bridge=path] [--no-composer-update] [--strict] [--no-progress]`
 *
 * @internal
 */
final readonly class BuildCommand
{
    public function __construct(
        private ?ShadowChecker $checker = null,
    ) {
    }

    /**
     * @param list<string> $args
     * @param resource $outputStream
     * @param resource $errorStream
     */
    public function execute(array $args, $outputStream = \STDOUT, $errorStream = \STDERR): int
    {
        $startedAt = hrtime(true);
        $c = [CliFormatter::class, 'color'];
        $outDir = null;
        $sideBySide = false;
        $force = false;
        $copyPhp = null;
        $emitAutoload = null;
        $initBridge = false;
        $bridgeOverride = null;
        $updateComposer = true;
        $strict = false;
        $checkBeforeBuild = null;
        $runHooks = true;
        $incremental = true;
        $noProgress = false;
        /** @var list<string> $excludes */
        $excludes = [];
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
            if ($arg === '--side-by-side') {
                $sideBySide = true;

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
            if ($arg === '--no-composer-update') {
                $updateComposer = false;

                continue;
            }
            if ($arg === '--strict') {
                $strict = true;

                continue;
            }
            if ($arg === '--check') {
                $checkBeforeBuild = true;

                continue;
            }
            if ($arg === '--no-check') {
                $checkBeforeBuild = false;

                continue;
            }
            if ($arg === '--no-hooks') {
                $runHooks = false;

                continue;
            }
            if ($arg === '--no-incremental') {
                $incremental = false;

                continue;
            }
            if ($arg === '--no-progress') {
                $noProgress = true;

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
            if (str_starts_with($arg, '--exclude=')) {
                $val = trim(substr($arg, 10));
                if ($val === '') {
                    $this->writeCliError($errorStream, 'Option --exclude requires a non-empty path or glob pattern.');

                    return 1;
                }
                $excludes[] = $val;

                continue;
            }
            if ($arg === '--exclude') {
                $next = $args[$i + 1] ?? null;
                if ($next === null || trim($next) === '' || str_starts_with($next, '-')) {
                    $this->writeCliError($errorStream, 'Option --exclude requires a path or glob pattern.');

                    return 1;
                }
                $excludes[] = trim($next);
                $i++;

                continue;
            }
            if (str_starts_with($arg, '--bridge=')) {
                $val = trim(substr($arg, 9));
                if ($val === '') {
                    $this->writeCliError($errorStream, 'Option --bridge requires a non-empty file path.');

                    return 1;
                }
                $bridgeOverride = $val;
                $initBridge = true;

                continue;
            }
            if ($arg === '--bridge') {
                $next = $args[$i + 1] ?? null;
                if ($next === null || trim($next) === '' || str_starts_with($next, '-')) {
                    $this->writeCliError($errorStream, 'Option --bridge requires a file path.');

                    return 1;
                }
                $bridgeOverride = trim($next);
                $initBridge = true;
                $i++;

                continue;
            }
        }

        if ($sideBySide && $outDir !== null) {
            $this->writeCliError($errorStream, 'Cannot combine --side-by-side with --out/-o.');

            return 1;
        }

        $effectiveCheck = $checkBeforeBuild ?? Config::shouldCheckBeforeBuild();
        $checkSummary = null;

        if ($effectiveCheck) {
            $projectRoot = Config::getProjectRoot();
            $checker = $this->checker ?? new ShadowChecker();
            $checkProgress = (! $noProgress && TerminalProgress::isSupported($errorStream))
                ? new CheckProgressRenderer($errorStream)
                : null;

            try {
                $checkResult = $checker->check(
                    projectRoot: $projectRoot,
                    tool: 'auto',
                    onProgress: $checkProgress !== null ? $checkProgress->handle(...) : null,
                );
            } finally {
                $checkProgress?->clear();
            }

            if ($checkResult['exitCode'] !== 0) {
                $rendered = CheckOutputFormatter::format(
                    format: 'text',
                    tool: $checkResult['tool'],
                    diagnostics: $checkResult['diagnostics'],
                    ok: $checkResult['ok'],
                    error: $checkResult['error'],
                    targets: $checkResult['targets'],
                    durationMs: $checkResult['durationMs'],
                );
                fwrite($checkResult['ok'] ? $outputStream : $errorStream, $rendered);

                if ($checkResult['ok']) {
                    fwrite($errorStream, '  ' . $c('✗', 'red') . " Build aborted due to static analysis errors.\n\n");
                }

                return 1;
            }

            $checkSummary = ['tool' => $checkResult['tool'], 'durationMs' => $checkResult['durationMs']];
        }

        $bridgeResult = null;
        $composerRegistration = null;
        $bridgeRegistered = true;
        $bridgeRel = '';

        if ($initBridge) {
            $projectRoot = Config::getProjectRoot();
            $realRoot = realpath($projectRoot);
            $canonicalRoot = str_replace('\\', '/', $realRoot !== false ? $realRoot : $projectRoot);
            $resolvedOutDirForBridge = Builder::resolveEffectiveOutDir($outDir, $sideBySide);
            $bridgePath = PathUtil::resolveBridgePath($bridgeOverride, $canonicalRoot, AutoloadGenerator::defaultBridgePath($canonicalRoot));
            $bridgeResult = AutoloadGenerator::writeBridge(
                $bridgePath,
                $canonicalRoot,
                $resolvedOutDirForBridge,
                Config::getFiles(),
            );
            $bridgeRel = AutoloadGenerator::relativePath($canonicalRoot, $bridgeResult['path']) ?? $bridgeResult['path'];

            if ($updateComposer) {
                $composerRegistration = AutoloadGenerator::registerBridgeInComposer($canonicalRoot, $bridgeResult['path']);
                $bridgeRegistered = $composerRegistration['status'] === 'registered'
                    || $composerRegistration['status'] === 'already_registered';
            } else {
                $bridgeRegistered = BuildAuditor::isBridgeRegisteredInComposer($canonicalRoot, $bridgeResult['path']);
            }
        }

        $progress = (! $noProgress && TerminalProgress::isSupported($errorStream))
            ? new BuildProgressRenderer($errorStream, initialDelaySec: 0.12)
            : null;

        try {
            $result = Builder::build(
                outDirOverride: $outDir,
                force: $force,
                copyPhpOverride: $copyPhp,
                emitAutoloadOverride: $emitAutoload,
                sideBySide: $sideBySide,
                runHooks: $runHooks,
                incremental: $incremental,
                onProgress: $progress !== null ? $progress->handle(...) : null,
                extraExclude: $excludes,
            );
        } catch (Throwable $e) {
            $progress?->clear();
            $this->writeCliError(
                $errorStream,
                $e->getMessage() . ' in ' . $e->getFile() . ' on line ' . $e->getLine(),
            );

            return 1;
        } finally {
            $progress?->clear();
        }

        $totalDurationLabel = DurationFormatter::format(DurationFormatter::elapsedMs($startedAt));
        fwrite($outputStream, "\n  " . $c(' TPHP ', 'badge') . ' ' . $c('AOT Build', 'bold') . '  ' . $c($totalDurationLabel, 'dim') . "\n\n");

        if ($checkSummary !== null) {
            $checkMeta = [];
            if ($checkSummary['tool'] !== '') {
                $checkMeta[] = $checkSummary['tool'];
            }
            $checkMeta[] = DurationFormatter::format($checkSummary['durationMs']);
            fwrite(
                $outputStream,
                '  ' . $c('✓ Check passed', 'green') . '  ' . $c('(' . implode(' · ', $checkMeta) . ')', 'dim') . "\n",
            );
        }

        $buildDurationLabel = $checkSummary !== null
            ? DurationFormatter::format($result['duration_ms'])
            : $totalDurationLabel;
        fwrite($outputStream, '  ' . $c('✓ Build complete', 'green') . '  ' . $c("({$buildDurationLabel})", 'dim') . "\n");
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

            if ($composerRegistration !== null && $composerRegistration['status'] === 'registered') {
                fwrite(
                    $outputStream,
                    '    ' . $c('✓', 'green') . ' Registered "' . $composerRegistration['entry'] . '" in composer.json "autoload.files" (run `composer dump-autoload` to activate)' . "\n",
                );
            } elseif (! $bridgeRegistered) {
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

    /**
     * @param resource $errorStream
     */
    private function writeCliError($errorStream, string $message): void
    {
        $c = [CliFormatter::class, 'color'];
        fwrite($errorStream, "\n  " . $c(' TPHP ', 'badge_red') . ' ' . $c('Build Error', 'bold') . "\n\n");
        fwrite($errorStream, '  ' . $c('✗', 'red') . ' ' . $message . "\n\n");
    }
}
