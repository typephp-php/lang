<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Check;

use TypePHP\Internal\Cli\CliFormatter;

/**
 * Formats normalized `tphp check` diagnostics as human-readable text, JSON, or GitHub Actions annotations.
 *
 * @phpstan-import-type CheckDiagnostic from AnalyzerAdapter
 *
 * @internal
 */
final class CheckOutputFormatter
{
    /**
     * @param list<CheckDiagnostic> $diagnostics
     */
    public static function format(
        string $format,
        string $tool,
        array $diagnostics,
        bool $ok,
        ?string $error = null,
    ): string {
        return match ($format) {
            'json' => self::formatJson($tool, $diagnostics, $ok, $error),
            'github' => self::formatGithub($diagnostics, $error),
            default => self::formatText($tool, $diagnostics, $ok, $error),
        };
    }

    /**
     * @param list<CheckDiagnostic> $diagnostics
     */
    private static function formatText(
        string $tool,
        array $diagnostics,
        bool $ok,
        ?string $error,
    ): string {
        $c = [CliFormatter::class, 'color'];
        $title = $tool !== '' ? "Static Analysis ({$tool})" : 'Static Analysis';

        if (! $ok && $error !== null) {
            return "\n  " . $c(' TPHP ', 'badge_red') . ' ' . $c($title, 'bold') . "\n\n"
                . '  ' . $c('✗', 'red') . ' ' . $error . "\n\n";
        }

        $out = "\n  " . $c(' TPHP ', 'badge') . ' ' . $c($title, 'bold') . "\n\n";

        if ($diagnostics === []) {
            return $out . '  ' . $c('✓', 'green') . " No errors found.\n\n";
        }

        $errorCount = 0;
        $warningCount = 0;

        foreach ($diagnostics as $diag) {
            $isError = $diag['severity'] === 'error';
            if ($isError) {
                $errorCount++;
            } else {
                $warningCount++;
            }

            $icon = $isError ? $c('✗', 'red') : $c('!', 'yellow');
            $location = self::formatLocation($diag['file'], $diag['line'], $diag['column']);

            $out .= '  ' . $icon . ' ' . $diag['message'] . "\n";
            if ($location !== '') {
                $out .= '    ' . $c($location, 'dim') . ' [' . $diag['code'] . "]\n";
            } else {
                $out .= '    [' . $diag['code'] . "]\n";
            }
        }

        $summaryParts = [];
        if ($errorCount > 0) {
            $summaryParts[] = "{$errorCount} error(s)";
        }
        if ($warningCount > 0) {
            $summaryParts[] = "{$warningCount} warning(s)";
        }

        $out .= "\n  " . $c($errorCount > 0 ? '✗' : '!', $errorCount > 0 ? 'red' : 'yellow')
            . ' Found ' . implode(', ', $summaryParts) . ".\n\n";

        return $out;
    }

    /**
     * @param list<CheckDiagnostic> $diagnostics
     */
    private static function formatJson(
        string $tool,
        array $diagnostics,
        bool $ok,
        ?string $error,
    ): string {
        $payload = [
            'tool' => $tool,
            'ok' => $ok && $diagnostics === [],
            'diagnostics' => $diagnostics,
        ];

        if ($error !== null) {
            $payload['error'] = $error;
        }

        $json = json_encode($payload, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);

        return ($json !== false ? $json : '{}') . "\n";
    }

    /**
     * @param list<CheckDiagnostic> $diagnostics
     */
    private static function formatGithub(array $diagnostics, ?string $error): string
    {
        $lines = [];

        if ($error !== null && $error !== '') {
            $lines[] = '::error::' . self::escapeGithubMessage($error);
        }

        foreach ($diagnostics as $diag) {
            $level = $diag['severity'] === 'error' ? 'error' : 'warning';
            $props = [];

            if ($diag['file'] !== '') {
                $props[] = 'file=' . self::escapeGithubProperty($diag['file']);
            }
            if ($diag['line'] > 0) {
                $props[] = 'line=' . $diag['line'];
            }
            if ($diag['column'] > 0) {
                $props[] = 'col=' . $diag['column'];
            }
            if ($diag['code'] !== '') {
                $props[] = 'title=' . self::escapeGithubProperty($diag['code']);
            }

            $propStr = $props !== [] ? (' ' . implode(',', $props)) : '';
            $lines[] = "::{$level}{$propStr}::" . self::escapeGithubMessage($diag['message']);
        }

        return $lines !== [] ? (implode("\n", $lines) . "\n") : '';
    }

    private static function formatLocation(string $file, int $line, int $column): string
    {
        if ($file === '') {
            return '';
        }
        if ($line <= 0) {
            return $file;
        }
        if ($column > 0) {
            return "{$file}:{$line}:{$column}";
        }

        return "{$file}:{$line}";
    }

    private static function escapeGithubProperty(string $value): string
    {
        return str_replace(
            ['%', "\r", "\n", ':', ','],
            ['%25', '%0D', '%0A', '%3A', '%2C'],
            $value,
        );
    }

    private static function escapeGithubMessage(string $value): string
    {
        return str_replace(
            ['%', "\r", "\n"],
            ['%25', '%0D', '%0A'],
            $value,
        );
    }
}
