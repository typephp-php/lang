<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Cli;

/**
 * Shared TTY and environment checks for transient ANSI progress indicators.
 *
 * @internal
 */
final class TerminalProgress
{
    /**
     * @param resource $stream
     */
    public static function isSupported($stream): bool
    {
        if (filter_var(getenv('CI'), \FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }

        if (strtolower((string) getenv('TERM')) === 'dumb') {
            return false;
        }

        if (! \function_exists('stream_isatty') || ! @stream_isatty($stream)) {
            return false;
        }

        if (\DIRECTORY_SEPARATOR === '\\' && \function_exists('sapi_windows_vt100_support')) {
            return @sapi_windows_vt100_support($stream, true) || @sapi_windows_vt100_support($stream);
        }

        return true;
    }
}
