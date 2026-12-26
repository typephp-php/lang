<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Cli;

use TypePHP\Internal\Cli\CliFormatter;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Internal\Check\CheckOutputFormatter;
use TypePHP\Lang\Internal\Check\CheckProgressRenderer;
use TypePHP\Lang\Internal\Check\ShadowChecker;

/**
 * `tphp check [--tool=auto|phpstan|psalm] [--format=text|json|github] [--shadow-dir=dir] [--fresh] [paths...] [-- <extra-args>]`
 *
 * @internal
 */
final class CheckCommand
{
    private const VALID_FORMATS = ['text', 'json', 'github'];

    public function __construct(
        private readonly ?string $projectRoot = null,
        private readonly ?ShadowChecker $checker = null,
    ) {
    }

    /**
     * @param list<string> $args
     * @param resource $outputStream
     * @param resource $errorStream
     */
    public function execute(array $args, $outputStream = \STDOUT, $errorStream = \STDERR): int
    {
        $toolOverride = null;
        $format = 'text';
        $shadowDir = null;
        $fresh = false;
        $noCache = false;
        $noProgress = false;
        /** @var list<string> $paths */
        $paths = [];
        /** @var list<string> $extraArgs */
        $extraArgs = [];
        $afterDoubleDash = false;
        $count = \count($args);

        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];
            if ($arg === 'check' && $i === 0) {
                continue;
            }
            if ($afterDoubleDash) {
                $extraArgs[] = $arg;

                continue;
            }
            if ($arg === '--') {
                $afterDoubleDash = true;

                continue;
            }
            if ($arg === '--fresh') {
                $fresh = true;

                continue;
            }
            if ($arg === '--no-cache') {
                $noCache = true;

                continue;
            }
            if ($arg === '--no-progress') {
                $noProgress = true;

                continue;
            }
            if (str_starts_with($arg, '--tool=')) {
                $val = trim(substr($arg, 7));
                if ($val === '') {
                    $this->writeError($errorStream, 'Option --tool requires a non-empty analyzer name.');

                    return 1;
                }
                $toolOverride = $val;

                continue;
            }
            if ($arg === '--tool') {
                $next = $args[$i + 1] ?? null;
                if ($next === null || trim($next) === '' || str_starts_with($next, '-')) {
                    $this->writeError($errorStream, 'Option --tool requires an analyzer name.');

                    return 1;
                }
                $toolOverride = trim($next);
                $i++;

                continue;
            }
            if (str_starts_with($arg, '--format=')) {
                $val = strtolower(trim(substr($arg, 9)));
                if (! \in_array($val, self::VALID_FORMATS, true)) {
                    $this->writeError($errorStream, 'Invalid --format value "' . $val . '". Expected: text, json, github.');

                    return 1;
                }
                $format = $val;

                continue;
            }
            if ($arg === '--format') {
                $next = $args[$i + 1] ?? null;
                $val = $next !== null ? strtolower(trim($next)) : '';
                if (! \in_array($val, self::VALID_FORMATS, true)) {
                    $this->writeError($errorStream, 'Option --format requires one of: text, json, github.');

                    return 1;
                }
                $format = $val;
                $i++;

                continue;
            }
            if (str_starts_with($arg, '--shadow-dir=')) {
                $val = trim(substr($arg, 13));
                if ($val === '') {
                    $this->writeError($errorStream, 'Option --shadow-dir requires a non-empty directory path.');

                    return 1;
                }
                $shadowDir = $val;

                continue;
            }
            if ($arg === '--shadow-dir') {
                $next = $args[$i + 1] ?? null;
                if ($next === null || trim($next) === '' || str_starts_with($next, '-')) {
                    $this->writeError($errorStream, 'Option --shadow-dir requires a directory path.');

                    return 1;
                }
                $shadowDir = trim($next);
                $i++;

                continue;
            }
            if (str_starts_with($arg, '-')) {
                $this->writeError($errorStream, 'Unknown option "' . $arg . '" for `tphp check`.');

                return 1;
            }

            $paths[] = $arg;
        }

        $root = $this->projectRoot !== null && $this->projectRoot !== ''
            ? $this->projectRoot
            : Config::getProjectRoot();

        $tool = $toolOverride ?? $this->resolveDefaultTool($root);

        $checker = $this->checker ?? new ShadowChecker();
        $progress = (! $noProgress && $format === 'text' && TerminalProgress::isSupported($errorStream))
            ? new CheckProgressRenderer($errorStream)
            : null;

        try {
            $result = $checker->check(
                projectRoot: $root,
                tool: $tool,
                paths: $paths,
                extraArgs: $extraArgs,
                shadowDirOverride: $shadowDir,
                fresh: $fresh,
                onProgress: $progress !== null ? $progress->handle(...) : null,
                noCache: $noCache,
            );
        } finally {
            $progress?->clear();
        }

        $rendered = CheckOutputFormatter::format(
            format: $format,
            tool: $result['tool'],
            diagnostics: $result['diagnostics'],
            ok: $result['ok'],
            error: $result['error'],
            targets: $result['targets'],
            durationMs: $result['durationMs'],
        );

        $stream = (! $result['ok'] && $format === 'text') ? $errorStream : $outputStream;
        fwrite($stream, $rendered);

        return $result['exitCode'];
    }

    private function resolveDefaultTool(string $projectRoot): string
    {
        if ($this->projectRoot === null || $this->projectRoot === '') {
            return Config::getCheckTool();
        }

        $configFile = rtrim(str_replace('\\', '/', $projectRoot), '/') . '/typephp.php';
        if (is_file($configFile)) {
            $loaded = @include $configFile;
            if (\is_array($loaded) && \is_array($loaded['lang'] ?? null) && \is_array($loaded['lang']['check'] ?? null)) {
                $rawTool = $loaded['lang']['check']['tool'] ?? null;
                if (\is_string($rawTool) && trim($rawTool) !== '') {
                    return strtolower(trim($rawTool));
                }
            }
        }

        return 'auto';
    }

    /**
     * @param resource $errorStream
     */
    private function writeError($errorStream, string $message): void
    {
        $c = [CliFormatter::class, 'color'];
        fwrite($errorStream, "\n  " . $c(' TPHP ', 'badge_red') . ' ' . $c('Check Error', 'bold') . "\n\n");
        fwrite($errorStream, '  ' . $c('✗', 'red') . ' ' . $message . "\n\n");
    }
}
