<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Cli;

use TypePHP\Internal\Cli\CliFormatter;
use TypePHP\Lang\Internal\Build\AutoloadGenerator;
use TypePHP\Lang\Internal\Build\BuildAuditor;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Internal\Util\PathUtil;

/**
 * `tphp bridge:install [--bridge=path] [--out=dir|-o dir|--side-by-side] [--no-composer-update] [--force]`
 *
 * Idempotently creates or updates `tphp_autoload.php` and registers it in `composer.json`
 * under `"autoload.files"`.
 *
 * @internal
 */
final class BridgeInstallCommand
{
    public function __construct(
        private readonly ?string $projectRoot = null,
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
        $bridgeOverride = null;
        $outDirOverride = null;
        $sideBySide = false;
        $updateComposer = true;
        $force = false;
        $count = \count($args);

        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];
            if ($arg === 'bridge:install' && $i === 0) {
                continue;
            }
            if ($arg === '--side-by-side') {
                $sideBySide = true;

                continue;
            }
            if ($arg === '--no-composer-update') {
                $updateComposer = false;

                continue;
            }
            if ($arg === '--force' || $arg === '-f') {
                $force = true;

                continue;
            }
            if (str_starts_with($arg, '--bridge=')) {
                $val = trim(substr($arg, 9));
                if ($val === '') {
                    $this->writeError($errorStream, 'Option --bridge requires a non-empty file path.');

                    return 1;
                }
                $bridgeOverride = $val;

                continue;
            }
            if ($arg === '--bridge') {
                $next = $args[$i + 1] ?? null;
                if ($next === null || trim($next) === '' || str_starts_with($next, '-')) {
                    $this->writeError($errorStream, 'Option --bridge requires a file path.');

                    return 1;
                }
                $bridgeOverride = trim($next);
                $i++;

                continue;
            }
            if (str_starts_with($arg, '--out=')) {
                $val = trim(substr($arg, 6));
                if ($val === '') {
                    $this->writeError($errorStream, 'Option --out requires a non-empty directory path.');

                    return 1;
                }
                $outDirOverride = $val;

                continue;
            }
            if ($arg === '-o') {
                $next = $args[$i + 1] ?? null;
                if ($next === null || trim($next) === '' || str_starts_with($next, '-')) {
                    $this->writeError($errorStream, 'Option -o requires a directory path.');

                    return 1;
                }
                $outDirOverride = trim($next);
                $i++;

                continue;
            }
            if (str_starts_with($arg, '-')) {
                $this->writeError($errorStream, 'Unknown option "' . $arg . '" for `tphp bridge:install`.');

                return 1;
            }
        }

        if ($sideBySide && $outDirOverride !== null) {
            $this->writeError($errorStream, 'Cannot combine --side-by-side with --out/-o.');

            return 1;
        }

        $rawRoot = $this->projectRoot !== null && $this->projectRoot !== ''
            ? $this->projectRoot
            : Config::getProjectRoot();
        $realRoot = realpath($rawRoot);
        $canonicalRoot = rtrim(str_replace('\\', '/', $realRoot !== false ? $realRoot : $rawRoot), '/');

        $bridgePath = PathUtil::resolveBridgePath($bridgeOverride, $canonicalRoot, AutoloadGenerator::defaultBridgePath($canonicalRoot));
        $bridgeRel = AutoloadGenerator::relativePath($canonicalRoot, $bridgePath) ?? $bridgePath;

        if (! $force && file_exists($bridgePath)) {
            if (is_link($bridgePath) || ! is_file($bridgePath) || ! AutoloadGenerator::isManagedBridgeFile($bridgePath)) {
                $this->writeError(
                    $errorStream,
                    "Refusing to overwrite '{$bridgeRel}': file does not look like a generated TypePHP bridge (pass --force to overwrite).",
                );

                return 1;
            }
        }

        [$configuredOutDir, $langFiles] = $this->resolveProjectLangSettings($canonicalRoot);
        $effectiveOutDir = $sideBySide ? null : ($outDirOverride ?? $configuredOutDir);
        $resolvedOutDir = null;
        if ($effectiveOutDir !== null && trim($effectiveOutDir) !== '') {
            $normOut = rtrim(str_replace('\\', '/', trim($effectiveOutDir)), '/');
            $resolvedOutDir = PathUtil::isAbsolute($normOut)
                ? $normOut
                : ($canonicalRoot . '/' . ltrim($normOut, '/'));
        }

        $bridgeResult = AutoloadGenerator::writeBridge($bridgePath, $canonicalRoot, $resolvedOutDir, $langFiles);
        $composerResult = null;

        if ($updateComposer) {
            $composerResult = AutoloadGenerator::registerBridgeInComposer($canonicalRoot, $bridgeResult['path']);
            if ($composerResult['status'] === 'invalid_json' || $composerResult['status'] === 'write_failed') {
                if ($bridgeResult['created']) {
                    @unlink($bridgeResult['path']);
                }
                $this->writeError(
                    $errorStream,
                    $composerResult['status'] === 'invalid_json'
                        ? 'Could not parse composer.json; bridge was not installed.'
                        : 'Could not update composer.json; bridge was not installed.',
                );

                return 1;
            }
        }

        $bridgeStatus = $bridgeResult['created']
            ? 'created'
            : ($bridgeResult['updated'] ? 'updated' : 'unchanged');

        fwrite($outputStream, "\n  " . $c(' TPHP ', 'badge') . ' ' . $c('Bridge Install', 'bold') . "\n\n");
        fwrite(
            $outputStream,
            '  ' . $c('✓', 'green') . ' Bridge ' . $c('"' . $bridgeRel . '"', 'bold') . " ({$bridgeStatus}).\n",
        );

        if ($composerResult !== null) {
            if ($composerResult['status'] === 'registered') {
                fwrite(
                    $outputStream,
                    '  ' . $c('✓', 'green') . ' Registered ' . $c('"' . $composerResult['entry'] . '"', 'bold') . ' in composer.json "autoload.files" (run `composer dump-autoload` to activate).' . "\n",
                );
            } elseif ($composerResult['status'] === 'already_registered') {
                fwrite(
                    $outputStream,
                    '  ' . $c('•', 'cyan') . ' ' . $c('"' . $composerResult['entry'] . '"', 'bold') . ' is already registered in composer.json "autoload.files".' . "\n",
                );
            } elseif ($composerResult['status'] === 'missing_composer') {
                fwrite(
                    $outputStream,
                    '  ' . $c('!', 'yellow') . ' No composer.json found; register "' . $bridgeRel . '" under "autoload.files" if using Composer.' . "\n",
                );
            }
        } elseif (! BuildAuditor::isBridgeRegisteredInComposer($canonicalRoot, $bridgeResult['path'])) {
            fwrite(
                $outputStream,
                '  ' . $c('!', 'yellow') . ' Register "' . $bridgeRel . '" in composer.json under "autoload.files" and run `composer dump-autoload`.' . "\n",
            );
        }

        fwrite($outputStream, "\n");

        return 0;
    }

    /**
     * @return array{0: ?string, 1: list<string>}
     */
    private function resolveProjectLangSettings(string $canonicalRoot): array
    {
        if ($this->projectRoot === null || $this->projectRoot === '') {
            return [Config::getOutDir(), Config::getFiles()];
        }

        $outDirRaw = 'dist';
        /** @var list<string> $langFiles */
        $langFiles = [];
        $configFile = $canonicalRoot . '/typephp.php';

        if (is_file($configFile)) {
            $loaded = @include $configFile;
            if (\is_array($loaded) && \is_array($loaded['lang'] ?? null)) {
                $langSection = $loaded['lang'];
                if (\array_key_exists('out_dir', $langSection)) {
                    $rawOut = $langSection['out_dir'];
                    $outDirRaw = (\is_string($rawOut) && trim($rawOut) !== '') ? trim($rawOut) : null;
                }
                if (isset($langSection['files']) && \is_array($langSection['files'])) {
                    foreach ($langSection['files'] as $item) {
                        if (\is_string($item) && trim($item) !== '') {
                            $langFiles[] = str_replace('\\', '/', trim($item));
                        }
                    }
                }
            }
        }

        return [$outDirRaw, $langFiles];
    }

    /**
     * @param resource $errorStream
     */
    private function writeError($errorStream, string $message): void
    {
        $c = [CliFormatter::class, 'color'];
        fwrite($errorStream, "\n  " . $c(' TPHP ', 'badge_red') . ' ' . $c('Bridge Error', 'bold') . "\n\n");
        fwrite($errorStream, '  ' . $c('✗', 'red') . ' ' . $message . "\n\n");
    }
}
