<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Check;

use TypePHP\Internal\Cli\CliFormatter;
use TypePHP\Lang\Internal\Cli\DurationFormatter;
use TypePHP\Lang\Internal\Cli\TerminalProgress;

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
    private const int DEFAULT_WIDTH = 100;

    private const int MIN_WIDTH = 48;

    private const int MAX_WIDTH = 120;

    private static ?int $cachedTtyWidth = null;

    private static bool $ttyWidthProbed = false;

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
        ?int $maxWidth = null,
    ): string {
        return match ($format) {
            'json' => self::formatJson($tool, $diagnostics, $ok, $error),
            'github' => self::formatGithub($diagnostics, $error),
            default => self::formatText($tool, $diagnostics, $ok, $error, $targets, $durationMs, $maxWidth),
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
        ?int $maxWidth,
    ): string {
        $c = [CliFormatter::class, 'color'];
        $termWidth = $maxWidth !== null
            ? max(self::MIN_WIDTH, $maxWidth)
            : self::detectTerminalWidth();
        $ruleWidth = max(24, min($termWidth - 4, 100));
        $contentWidth = max(24, $termWidth - 9);

        $metaParts = [];
        if ($tool !== '') {
            $metaParts[] = $tool;
        }
        if ($durationMs > 0) {
            $metaParts[] = DurationFormatter::format($durationMs);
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
        $rule = '  ' . $c(str_repeat('─', $ruleWidth), 'dim') . "\n";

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

            $countLabel = implode(', ', $countParts);
            $headerPlain = '  ╭─ ' . $headerTitle . ' · ' . $countLabel;
            if (self::displayWidth($headerPlain) <= $termWidth) {
                $out .= '  ' . $c('╭─', 'dim') . ' ' . $c($headerTitle, 'bold')
                    . $c(' · ' . $countLabel, 'dim') . "\n";
            } else {
                $out .= '  ' . $c('╭─', 'dim') . ' ' . $c($headerTitle, 'bold') . "\n"
                    . $rail . $c($countLabel, 'dim') . "\n";
            }

            foreach ($items as $item) {
                $isError = $item['severity'] === 'error';
                $icon = $isError ? $c('✗', 'red') : $c('!', 'yellow');
                $msgLines = explode("\n", str_replace("\r\n", "\n", $item['message']));
                $firstRaw = array_shift($msgLines);
                $firstWrapped = self::wrapText($firstRaw, $contentWidth);
                $firstLine = array_shift($firstWrapped);

                $out .= $rail . $icon . '  ' . $firstLine . "\n";
                foreach ($firstWrapped as $contLine) {
                    $out .= $rail . '   ' . $contLine . "\n";
                }
                foreach ($msgLines as $extraLine) {
                    foreach (self::wrapText($extraLine, $contentWidth) as $wrappedExtra) {
                        $out .= $rail . '   ' . $wrappedExtra . "\n";
                    }
                }

                $location = self::formatClickableLocation($item['file'], $item['line'], $item['column']);
                $codePlain = $item['code'] !== '' ? ('[' . $item['code'] . ']') : '';
                $codeTag = $codePlain !== '' ? $c($codePlain, 'dim') : '';

                if ($location !== '') {
                    if ($codeTag !== '' && self::displayWidth($location . '  ' . $codePlain) <= $contentWidth) {
                        $out .= $rail . '   ' . $c($location, 'cyan') . '  ' . $codeTag . "\n";
                    } else {
                        $out .= $rail . '   ' . $c($location, 'cyan') . "\n";
                        if ($codeTag !== '') {
                            $out .= $rail . '   ' . $codeTag . "\n";
                        }
                    }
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
            $footerMeta[] = DurationFormatter::format($durationMs);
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

    private static function detectTerminalWidth(): int
    {
        $envCols = getenv('COLUMNS');
        if (\is_string($envCols) && ctype_digit(trim($envCols))) {
            $cols = (int) trim($envCols);
            if ($cols > 0) {
                return max(self::MIN_WIDTH, min(self::MAX_WIDTH, $cols));
            }
        }

        if (! self::$ttyWidthProbed) {
            self::$ttyWidthProbed = true;
            if (TerminalProgress::isSupported(\STDOUT) && \function_exists('shell_exec')) {
                $cols = self::probeTtyColumns();
                if ($cols !== null && $cols > 0) {
                    self::$cachedTtyWidth = max(self::MIN_WIDTH, min(self::MAX_WIDTH, $cols));
                }
            }
        }

        return self::$cachedTtyWidth ?? self::DEFAULT_WIDTH;
    }

    private static function probeTtyColumns(): ?int
    {
        if (\DIRECTORY_SEPARATOR === '\\') {
            $output = @shell_exec('mode con 2>NUL');
            if (\is_string($output)) {
                foreach (explode("\n", str_replace("\r\n", "\n", $output)) as $line) {
                    if (stripos($line, 'Columns:') !== false) {
                        $after = trim(substr($line, (int) strpos($line, ':') + 1));
                        if (ctype_digit($after)) {
                            return (int) $after;
                        }
                    }
                }
            }

            return null;
        }

        $tput = @shell_exec('tput cols 2>/dev/null');
        if (\is_string($tput)) {
            $trimmed = trim($tput);
            if (ctype_digit($trimmed)) {
                return (int) $trimmed;
            }
        }

        $stty = @shell_exec('stty size 2>/dev/null');
        if (\is_string($stty)) {
            $parts = explode(' ', trim($stty));
            if (isset($parts[1]) && ctype_digit($parts[1])) {
                return (int) $parts[1];
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function wrapText(string $text, int $maxWidth): array
    {
        if ($text === '' || $maxWidth <= 0 || self::displayWidth($text) <= $maxWidth) {
            return [$text];
        }

        $leadingLen = strspn($text, " \t");
        $indent = substr($text, 0, $leadingLen);
        $inner = substr($text, $leadingLen);
        $indentWidth = self::displayWidth($indent);
        $usableWidth = max(16, $maxWidth - $indentWidth);

        /** @var list<string> $lines */
        $lines = [];
        $current = '';
        $currentWidth = 0;

        foreach (explode(' ', $inner) as $word) {
            if ($word === '') {
                continue;
            }

            $wordWidth = self::displayWidth($word);
            if ($current === '') {
                if ($wordWidth <= $usableWidth) {
                    $current = $word;
                    $currentWidth = $wordWidth;
                } else {
                    $chunks = self::breakLongToken($word, $usableWidth);
                    $last = array_pop($chunks) ?? '';
                    foreach ($chunks as $chunk) {
                        $lines[] = $indent . $chunk;
                    }
                    $current = $last;
                    $currentWidth = self::displayWidth($last);
                }

                continue;
            }

            if ($currentWidth + 1 + $wordWidth <= $usableWidth) {
                $current .= ' ' . $word;
                $currentWidth += 1 + $wordWidth;

                continue;
            }

            $lines[] = $indent . $current;

            if ($wordWidth <= $usableWidth) {
                $current = $word;
                $currentWidth = $wordWidth;
            } else {
                $chunks = self::breakLongToken($word, $usableWidth);
                $last = array_pop($chunks) ?? '';
                foreach ($chunks as $chunk) {
                    $lines[] = $indent . $chunk;
                }
                $current = $last;
                $currentWidth = self::displayWidth($last);
            }
        }

        if ($current !== '') {
            $lines[] = $indent . $current;
        }

        return $lines !== [] ? $lines : [$text];
    }

    /**
     * Breaks an unbroken token wider than `$maxWidth`, preferring namespace/path/shape delimiters.
     *
     * @return list<string>
     */
    private static function breakLongToken(string $token, int $maxWidth): array
    {
        $chars = self::splitUtf8Chars($token);
        /** @var list<string> $chunks */
        $chunks = [];
        $buf = '';
        $bufWidth = 0;
        $lastBreakBufLen = 0;

        foreach ($chars as $ch) {
            $chWidth = self::displayWidth($ch);
            if ($buf !== '' && $bufWidth + $chWidth > $maxWidth) {
                if ($lastBreakBufLen > 0) {
                    $chunks[] = substr($buf, 0, $lastBreakBufLen);
                    $buf = substr($buf, $lastBreakBufLen);
                    $bufWidth = self::displayWidth($buf);
                    $lastBreakBufLen = 0;
                } else {
                    $chunks[] = $buf;
                    $buf = '';
                    $bufWidth = 0;
                }
            }

            $buf .= $ch;
            $bufWidth += $chWidth;

            if ($ch === '\\' || $ch === '/' || $ch === ',' || $ch === ':' || $ch === '|' || $ch === '{' || $ch === '}' || $ch === ';') {
                $lastBreakBufLen = \strlen($buf);
            }
        }

        if ($buf !== '') {
            $chunks[] = $buf;
        }

        return $chunks !== [] ? $chunks : [$token];
    }

    private static function displayWidth(string $text): int
    {
        if (\function_exists('mb_strwidth')) {
            return mb_strwidth($text, 'UTF-8');
        }
        if (\function_exists('mb_strlen')) {
            return mb_strlen($text, 'UTF-8');
        }

        $len = \strlen($text);
        $count = 0;
        for ($i = 0; $i < $len; $i++) {
            if ((\ord($text[$i]) & 0xC0) !== 0x80) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @return list<string>
     */
    private static function splitUtf8Chars(string $text): array
    {
        $len = \strlen($text);
        /** @var list<string> $chars */
        $chars = [];
        $i = 0;

        while ($i < $len) {
            $byte = \ord($text[$i]);
            if ($byte < 0x80) {
                $step = 1;
            } elseif (($byte & 0xE0) === 0xC0) {
                $step = 2;
            } elseif (($byte & 0xF0) === 0xE0) {
                $step = 3;
            } elseif (($byte & 0xF8) === 0xF0) {
                $step = 4;
            } else {
                $step = 1;
            }
            $chars[] = substr($text, $i, $step);
            $i += $step;
        }

        return $chars;
    }
}
