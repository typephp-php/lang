<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Cli;

use Throwable;
use TypePHP\Internal\Cli\CliFormatter;
use TypePHP\Internal\Util\Config as TypePHPConfig;
use TypePHP\Internal\Util\PathMatcher;
use TypePHP\Lang\Lang;
use TypePHP\TypePHP;

/**
 * `tphp run <script.tphp>` / `tphp <script.tphp>`
 *
 * @internal
 */
final class RunCommand
{
    private const array VALID_EXTENSIONS = ['tphp', 'php', 'phtml'];

    /**
     * @param list<string> $args
     * @param resource $outputStream
     * @param resource $errorStream
     */
    public function execute(array $args, $outputStream = \STDOUT, $errorStream = \STDERR): int
    {
        $c = [CliFormatter::class, 'color'];
        $target = null;
        $candidate = null;

        foreach ($args as $arg) {
            if ($arg === 'run') {
                continue;
            }
            if (! str_starts_with($arg, '-')) {
                $candidate = $arg;
                $ext = strtolower(pathinfo($arg, PATHINFO_EXTENSION));
                if ($ext !== '' && ! \in_array($ext, self::VALID_EXTENSIONS, true)) {
                    fwrite($errorStream, "\n  " . $c(' TPHP ', 'badge_red') . ' ' . $c('Error', 'bold') . "\n\n");
                    fwrite(
                        $errorStream,
                        '  ' . $c('✗', 'red') . ' Target file ' . $c('"' . $arg . '"', 'bold') . " must be a .tphp or .php script.\n\n",
                    );

                    return 1;
                }
                if (is_file($arg)) {
                    $target = $arg;
                }

                break;
            }
        }

        if ($candidate !== null && $target === null) {
            fwrite($errorStream, "\n  " . $c(' TPHP ', 'badge_red') . ' ' . $c('Error', 'bold') . "\n\n");
            fwrite(
                $errorStream,
                '  ' . $c('✗', 'red') . ' Target script ' . $c('"' . $candidate . '"', 'bold') . " does not exist.\n\n",
            );

            return 1;
        }

        if ($target === null) {
            CommandRunner::printHelp($outputStream);

            return 1;
        }

        $prevIgnoreArgs = \ini_get('zend.exception_ignore_args');
        @ini_set('zend.exception_ignore_args', '0');
        $normalizedTarget = null;

        try {
            $realTarget = realpath($target);
            if ($realTarget !== false) {
                $normalizedTarget = str_replace('\\', '/', $realTarget);
                $currentConfig = TypePHPConfig::get();
                $includes = [];
                if (\is_array($currentConfig['include'] ?? null)) {
                    foreach ($currentConfig['include'] as $inc) {
                        if (\is_string($inc)) {
                            $includes[] = $inc;
                        }
                    }
                }
                $includes[] = $normalizedTarget;
                TypePHPConfig::set([
                    'include' => array_values(array_unique($includes)),
                ]);
            }

            Lang::boot();

            if ($realTarget !== false) {
                require $realTarget;
            }
        } catch (Throwable $e) {
            $class = $e::class;
            $file = $e->getFile();
            $line = $e->getLine();
            $msg = $e->getMessage();

            fwrite($errorStream, "Fatal error: Uncaught {$class}: {$msg} in {$file} on line {$line}\n");
            fwrite($errorStream, "Stack trace:\n");
            foreach (self::formatStackTrace($e, $normalizedTarget) as $traceLine) {
                fwrite($errorStream, $traceLine . "\n");
            }
            fwrite($errorStream, "  thrown in {$file} on line {$line}\n");

            return 255;
        } finally {
            if ($prevIgnoreArgs !== false) {
                @ini_set('zend.exception_ignore_args', $prevIgnoreArgs);
            }
        }

        return 0;
    }

    /**
     * Formats an exception stack trace while filtering out internal `TypePHP` and `bin/tphp` runner frames.
     *
     * @return list<string>
     */
    private static function formatStackTrace(Throwable $e, ?string $entryScript = null): array
    {
        /** @var list<string> $lines */
        $lines = [];
        $idx = 0;
        $reachedEntryScript = false;

        foreach ($e->getTrace() as $frame) {
            $frameFile = isset($frame['file']) && \is_string($frame['file'])
                ? str_replace('\\', '/', $frame['file'])
                : '';
            $frameClass = isset($frame['class']) && \is_string($frame['class']) ? $frame['class'] : '';
            $function = $frame['function'];

            if (
                str_starts_with($frameClass, 'TypePHP\\Lang\\Internal\\Cli\\')
                || ($frameFile !== '' && str_ends_with($frameFile, '/bin/tphp'))
            ) {
                break;
            }

            if ($reachedEntryScript && $entryScript !== null && $frameFile !== '' && $frameFile !== $entryScript) {
                break;
            }

            if (
                ($frameFile !== '' && PathMatcher::isLibraryInternal($frameFile))
                || str_starts_with($frameClass, 'TypePHP\\Internal\\')
                || str_starts_with($frameClass, 'TypePHP\\Lang\\Internal\\')
                || str_starts_with($frameClass, 'TypePHP\\Exception\\')
                || $frameClass === TypePHP::class
                || $frameClass === Lang::class
                || ($frameClass === '' && $function === '{closure}' && self::isTypePhpWrapperClosureFrame($frame['args'] ?? [], $frameFile))
            ) {
                continue;
            }

            if ($entryScript !== null && $frameFile === $entryScript) {
                $reachedEntryScript = true;
            }

            $location = $frameFile !== ''
                ? $frameFile . '(' . (isset($frame['line']) && \is_int($frame['line']) ? $frame['line'] : 0) . ')'
                : '[internal function]';

            $type = isset($frame['type']) && \is_string($frame['type']) ? $frame['type'] : '';
            $call = $frameClass . $type . $function . '(' . self::formatFrameArgs($frame['args'] ?? []) . ')';

            $lines[] = "#{$idx} {$location}: {$call}";
            $idx++;
        }

        $lines[] = "#{$idx} {main}";

        return $lines;
    }

    /**
     * Detects `TypePHP\Internal\RuntimeTypeChecker::withPendingGeneric` / `withPendingTemplateBind`
     * call frames that upstream `ErrorFactory` sanitized into `{closure}` before `RunCommand` caught `$e`.
     *
     * @param array<mixed> $args
     */
    private static function isTypePhpWrapperClosureFrame(array $args, string $frameFile): bool
    {
        if ($frameFile === '' || ! isset($args[0], $args[1], $args[2])) {
            return false;
        }

        return \is_string($args[0])
            && $args[1] instanceof \Closure
            && \is_string($args[2])
            && str_replace('\\', '/', $args[2]) === $frameFile;
    }

    /**
     * @param array<mixed> $args
     */
    private static function formatFrameArgs(array $args): string
    {
        $formatted = [];
        foreach ($args as $arg) {
            if (\is_object($arg)) {
                $formatted[] = $arg::class;
            } elseif (\is_string($arg)) {
                $short = \strlen($arg) > 15 ? (substr($arg, 0, 15) . '...') : $arg;
                $formatted[] = "'" . $short . "'";
            } elseif (\is_int($arg) || \is_float($arg)) {
                $formatted[] = (string) $arg;
            } elseif (\is_bool($arg)) {
                $formatted[] = $arg ? 'true' : 'false';
            } elseif ($arg === null) {
                $formatted[] = 'NULL';
            } elseif (\is_array($arg)) {
                $formatted[] = 'Array';
            } else {
                $formatted[] = get_debug_type($arg);
            }
        }

        return implode(', ', $formatted);
    }
}
