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

        /** @var array<string, list<CheckDiagnostic>> $grouped */
        $grouped = [];
        $errorCount = 0;
        $warningCount = 0;

        foreach ($diagnostics as $diag) {
            if ($diag['severity'] === 'error') {
                $errorCount++;
            } else {
                $warningCount++;
            }

            $key = $diag['file'] !== '' ? $diag['file'] : '';
            $grouped[$key][] = $diag;
        }

        $general = $grouped[''] ?? null;
        unset($grouped['']);
        ksort($grouped, \SORT_NATURAL | \SORT_FLAG_CASE);
        if ($general !== null) {
            $grouped[''] = $general;
        }

        $fileCount = 0;

        foreach ($grouped as $file => $items) {
            usort(
                $items,
                static fn (array $a, array $b): int => ($a['line'] <=> $b['line'])
                    ?: ($a['column'] <=> $b['column'])
                    ?: strcmp($a['code'], $b['code']),
            );

            $fileErrors = 0;
            $fileWarnings = 0;
            $gutterWidth = 4;

            foreach ($items as $item) {
                if ($item['severity'] === 'error') {
                    $fileErrors++;
                } else {
                    $fileWarnings++;
                }

                $locLabel = self::formatLineColumn($item['line'], $item['column']);
                $labelLen = \strlen($locLabel);
                if ($labelLen > $gutterWidth) {
                    $gutterWidth = $labelLen;
                }
            }

            if ($file !== '') {
                $fileCount++;
                $headerLabel = $file;
            } else {
                $headerLabel = 'General';
            }

            $badgeParts = [];
            if ($fileErrors > 0) {
                $badgeParts[] = $fileErrors . ($fileErrors === 1 ? ' error' : ' errors');
            }
            if ($fileWarnings > 0) {
                $badgeParts[] = $fileWarnings . ($fileWarnings === 1 ? ' warning' : ' warnings');
            }

            $out .= '  ' . $c($headerLabel, 'bold') . '  ' . $c(implode(', ', $badgeParts), 'dim') . "\n";

            foreach ($items as $item) {
                $isError = $item['severity'] === 'error';
                $icon = $isError ? $c('✗', 'red') : $c('!', 'yellow');
                $locLabel = self::formatLineColumn($item['line'], $item['column']);
                $paddedLoc = str_pad($locLabel, $gutterWidth, ' ', \STR_PAD_LEFT);
                $msgLines = explode("\n", str_replace("\r\n", "\n", $item['message']));
                $continuationIndent = str_repeat(' ', 4 + $gutterWidth + 5);
                $firstLine = array_shift($msgLines);
                $codeSuffix = $item['code'] !== '' ? ('  ' . $c('[' . $item['code'] . ']', 'dim')) : '';

                $out .= '    ' . $c($paddedLoc, 'dim') . '  ' . $icon . '  ' . $firstLine;
                if ($msgLines === []) {
                    $out .= $codeSuffix . "\n";
                } else {
                    $out .= "\n";
                    $lastIdx = \count($msgLines) - 1;
                    foreach ($msgLines as $idx => $extraLine) {
                        $out .= $continuationIndent . $extraLine . ($idx === $lastIdx ? $codeSuffix : '') . "\n";
                    }
                }
            }

            $out .= "\n";
        }

        $summaryParts = [];
        if ($errorCount > 0) {
            $summaryParts[] = "{$errorCount} error(s)";
        }
        if ($warningCount > 0) {
            $summaryParts[] = "{$warningCount} warning(s)";
        }

        $scopeSuffix = $fileCount > 0
            ? ' in ' . $fileCount . ' file(s)'
            : '';

        return $out . '  ' . $c($errorCount > 0 ? '✗' : '!', $errorCount > 0 ? 'red' : 'yellow')
            . ' Found ' . implode(', ', $summaryParts) . $scopeSuffix . ".\n\n";
    }

    private static function formatLineColumn(int $line, int $column): string
    {
        if ($line <= 0) {
            return '-';
        }
        if ($column > 0) {
            return "{$line}:{$column}";
        }

        return (string) $line;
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
