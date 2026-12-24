<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Cli;

/**
 * Shared monotonic elapsed-time and human-readable duration formatter for CLI commands.
 *
 * @internal
 */
final class DurationFormatter
{
    public static function elapsedMs(int|float $startedAtNs): int
    {
        return max(0, (int) round((hrtime(true) - $startedAtNs) / 1_000_000));
    }

    public static function format(int $durationMs): string
    {
        $safeMs = max(0, $durationMs);
        if ($safeMs < 1000) {
            return $safeMs . 'ms';
        }

        return number_format($safeMs / 1000, 2) . 's';
    }
}
