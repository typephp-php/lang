<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Check;

use TypePHP\Internal\Cli\CliFormatter;

/**
 * Formats normalized `tphp check` diagnostics as modern grouped TUI text (with clickable
 * `file:line[:col]` links), JSON, or GitHub Actions annotations.
 *
 * @phpstan-import-type CheckDiagnostic from AnalyzerAdapter
 *
 * @internal
 */
final class CheckOutputFormatter
{
    private const RULE_WIDTH = 68;

    /**
     * @param list<CheckDiagnostic> $diagnostics
     * @param list<string> $targets Explicit CLI target paths passed by the user
     */
    public static function format(
        string $format,
        string $tool,
        array $diagnostics,
        bool $ok,
        ?string $error = null,
        array $targets = [],
        int $durationMs = 0,
    ): string {
        return match ($format) {
            'json' => self::formatJson($tool, $diagnostics, $ok, $error),
            'github' => self::formatGithub($diagnostics, $error),
            default => self::formatText($tool, $diagnostics, $ok, $error, $targets, $durationMs),
        };
    }

    /**
     * @param list<CheckDiagnostic> $diagnostics
     * @param list<string> $targets
     */
    private static function formatText(
        string $tool,
        array $diagnostics,
        bool $ok,
        ?string $error,
        array $targets,
        int $durationMs,
    ): string {
        $c = [CliFormatter::class, 'color'];

        $metaParts = [];
        if ($tool !== '') {
            $metaParts[] = $tool;
        }
        if ($durationMs > 0) {
            $metaParts[] = self::formatDuration($durationMs);
        }
        $meta = $metaParts !== [] ? ('  ' . $c(implode(' · ', $metaParts), 'dim')) : '';
        $pathsLine = $targets !== []
            ? ('  ' . $c('Paths', 'dim') . '  ' . implode(', ', $targets) . "\n")
            : '';

        if (! $ok && $error !== null) {
            $errLines = explode("\n", str_replace("\r\n", "\n", trim($error)));
            $firstErr = array_shift($errLines);
            $errOut = "\n  " . $c(' TPHP ', 'badge_red') . ' ' . $c('Check', 'bold') . $meta . "\n"
                . $pathsLine . "\n"
                . '  ' . $c('✗', 'red') . ' ' . $firstErr . "\n";
            foreach ($errLines as $extraErrLine) {
                $errOut .= '    ' . $extraErrLine . "\n";
            }

            return $errOut . "\n";
        }

        $out = "\n  " . $c(' TPHP ', 'badge') . ' ' . $c('Check', 'bold') . $meta . "\n"
            . $pathsLine . "\n";
        $rule = '  ' . $c(str_repeat('─', self::RULE_WIDTH), 'dim') . "\n";

        if ($diagnostics === []) {
            $summary = $metaParts !== [] ? ('  ' . $c('(' . implode(' · ', $metaParts) . ')', 'dim')) : '';

            return $out . $rule
                . '  ' . $c(' PASS ', 'badge_green') . ' No errors found.' . $summary . "\n\n";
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

            $grouped[$diag['file']][] = $diag;
        }

        $general = $grouped[''] ?? null;
        unset($grouped['']);
        ksort($grouped, \SORT_NATURAL | \SORT_FLAG_CASE);
        if ($general !== null) {
            $grouped[''] = $general;
        }

        $rail = '  ' . $c('│', 'dim') . '  ';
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
            foreach ($items as $item) {
                if ($item['severity'] === 'error') {
                    $fileErrors++;
                } else {
                    $fileWarnings++;
                }
            }

            if ($file !== '') {
                $fileCount++;
                $headerTitle = $file;
            } else {
                $headerTitle = 'General';
            }

            $countParts = [];
            if ($fileErrors > 0) {
                $countParts[] = $fileErrors . ($fileErrors === 1 ? ' error' : ' errors');
            }
            if ($fileWarnings > 0) {
                $countParts[] = $fileWarnings . ($fileWarnings === 1 ? ' warning' : ' warnings');
            }

            $out .= '  ' . $c('╭─', 'dim') . ' ' . $c($headerTitle, 'bold')
                . $c(' · ' . implode(', ', $countParts), 'dim') . "\n";

            foreach ($items as $item) {
                $isError = $item['severity'] === 'error';
                $icon = $isError ? $c('✗', 'red') : $c('!', 'yellow');
                $msgLines = explode("\n", str_replace("\r\n", "\n", $item['message']));
                $firstLine = array_shift($msgLines);

                $out .= $rail . $icon . '  ' . $firstLine . "\n";
                foreach ($msgLines as $extraLine) {
                    $out .= $rail . '   ' . $extraLine . "\n";
                }

                $location = self::formatClickableLocation($item['file'], $item['line'], $item['column']);
                $codeTag = $item['code'] !== '' ? $c('[' . $item['code'] . ']', 'dim') : '';

                if ($location !== '') {
                    $out .= $rail . '   ' . $c($location, 'cyan')
                        . ($codeTag !== '' ? ('  ' . $codeTag) : '') . "\n";
                } elseif ($codeTag !== '') {
                    $out .= $rail . '   ' . $codeTag . "\n";
                }
            }

            $out .= '  ' . $c('╰─', 'dim') . "\n\n";
        }

        $summaryParts = [];
        if ($errorCount > 0) {
            $summaryParts[] = $errorCount . ($errorCount === 1 ? ' error' : ' errors');
        }
        if ($warningCount > 0) {
            $summaryParts[] = $warningCount . ($warningCount === 1 ? ' warning' : ' warnings');
        }

        $scopeSuffix = $fileCount > 0
            ? ' in ' . $fileCount . ($fileCount === 1 ? ' file' : ' files')
            : '';

        $badge = $errorCount > 0 ? $c(' FAIL ', 'badge_red') : $c(' WARN ', 'badge');
        $footerMeta = [];
        if ($tool !== '') {
            $footerMeta[] = $tool;
        }
        if ($durationMs > 0) {
            $footerMeta[] = self::formatDuration($durationMs);
        }
        $metaSuffix = $footerMeta !== [] ? ('  ' . $c('(' . implode(' · ', $footerMeta) . ')', 'dim')) : '';

        return $out . $rule
            . '  ' . $badge . ' ' . implode(', ', $summaryParts) . $scopeSuffix . $metaSuffix . "\n\n";
    }

    private static function formatClickableLocation(string $file, int $line, int $column): string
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

    private static function formatDuration(int $durationMs): string
    {
        if ($durationMs < 1000) {
            return $durationMs . 'ms';
        }

        return number_format($durationMs / 1000, 2) . 's';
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
