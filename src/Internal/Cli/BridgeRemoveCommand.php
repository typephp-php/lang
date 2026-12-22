<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Cli;

use TypePHP\Internal\Cli\CliFormatter;
use TypePHP\Lang\Internal\Build\AutoloadGenerator;
use TypePHP\Lang\Internal\Build\BuildAuditor;
use TypePHP\Lang\Internal\Build\Config;

/**
 * `tphp bridge:remove [--bridge=path] [--no-composer-update] [--keep-file]`
 *
 * Idempotently unregisters `tphp_autoload.php` from `composer.json` `autoload.files`
 * and removes the generated bridge file from disk.
 *
 * @internal
 */
final class BridgeRemoveCommand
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
        $updateComposer = true;
        $keepFile = false;
        $count = \count($args);

        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];
            if ($arg === 'bridge:remove' && $i === 0) {
                continue;
            }
            if ($arg === '--no-composer-update') {
                $updateComposer = false;

                continue;
            }
            if ($arg === '--keep-file') {
                $keepFile = true;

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
            if (str_starts_with($arg, '-')) {
                $this->writeError($errorStream, 'Unknown option "' . $arg . '" for `tphp bridge:remove`.');

                return 1;
            }
        }

        $rawRoot = $this->projectRoot !== null && $this->projectRoot !== ''
            ? $this->projectRoot
            : Config::getProjectRoot();
        $realRoot = realpath($rawRoot);
        $canonicalRoot = rtrim(str_replace('\\', '/', $realRoot !== false ? $realRoot : $rawRoot), '/');
        $bridgePath = self::resolveBridgePath($bridgeOverride, $canonicalRoot);
        $bridgeRel = AutoloadGenerator::relativePath($canonicalRoot, $bridgePath) ?? $bridgePath;

        if (! $keepFile && file_exists($bridgePath)) {
            if (is_link($bridgePath) || ! is_file($bridgePath) || ! self::isManagedBridgeFile($bridgePath)) {
                $this->writeError(
                    $errorStream,
                    "Refusing to remove '{$bridgeRel}': file does not look like a generated TypePHP bridge (pass --keep-file to only unregister it from composer.json).",
                );

                return 1;
            }
        }

        $composerResult = null;
        if ($updateComposer) {
            $composerResult = AutoloadGenerator::unregisterBridgeFromComposer($canonicalRoot, $bridgePath);
            if ($composerResult['status'] === 'invalid_json') {
                $this->writeError($errorStream, 'Could not parse composer.json; bridge file was left untouched.');

                return 1;
            }
            if ($composerResult['status'] === 'write_failed') {
                $this->writeError($errorStream, 'Could not update composer.json; bridge file was left untouched.');

                return 1;
            }
        }

        $fileRemoved = false;
        if (! $keepFile && ! is_link($bridgePath) && is_file($bridgePath)) {
            if (! @unlink($bridgePath)) {
                $this->writeError($errorStream, "Could not remove bridge file '{$bridgeRel}'.");

                return 1;
            }
            $fileRemoved = true;
        }

        $unregistered = $composerResult !== null && $composerResult['status'] === 'removed';
        $stillRegistered = ! $updateComposer && BuildAuditor::isBridgeRegisteredInComposer($canonicalRoot, $bridgePath);

        fwrite($outputStream, "\n  " . $c(' TPHP ', 'badge') . ' ' . $c('Bridge Remove', 'bold') . "\n\n");

        if (! $unregistered && ! $fileRemoved) {
            fwrite($outputStream, '  ' . $c('•', 'cyan') . " No TypePHP bridge file or composer.json entry found.\n\n");

            return 0;
        }

        if ($unregistered) {
            fwrite(
                $outputStream,
                '  ' . $c('✓', 'green') . ' Removed "' . $composerResult['entry'] . '" from composer.json "autoload.files" (run `composer dump-autoload` to activate).' . "\n",
            );
        }

        if ($fileRemoved) {
            fwrite(
                $outputStream,
                '  ' . $c('✓', 'green') . ' Removed bridge file ' . $c('"' . $bridgeRel . '"', 'bold') . ".\n",
            );
        }

        if ($stillRegistered) {
            fwrite(
                $outputStream,
                '  ' . $c('!', 'yellow') . ' Remove "' . $bridgeRel . '" from composer.json "autoload.files" and run `composer dump-autoload`.' . "\n",
            );
        }

        fwrite($outputStream, "\n");

        return 0;
    }

    private static function isManagedBridgeFile(string $path): bool
    {
        $contents = @file_get_contents($path);

        return \is_string($contents)
            && str_contains($contents, 'TphpAutoloader::isRegistered')
            && str_contains($contents, 'Bridge autoloader for TypePHP');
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
