<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Lsp;

use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\SourceMap;

/**
 * Merges `.tphp` structural diagnostics (`TranspileError`) with syntax-only PHP parse errors
 * from the upstream PHP LSP while dropping all upstream type-inference/semantic diagnostics.
 *
 * @internal
 */
final class DiagnosticFilter
{
    private const ALLOWED_UPSTREAM_SYNTAX_CODES = [
        'syntax_error' => true,
        'syntax-error' => true,
        'parse_error' => true,
        'parse-error' => true,
        'syntax' => true,
    ];

    /**
     * Converts `TranspileError` objects into LSP `Diagnostic` payloads.
     *
     * @param list<TranspileError> $errors
     *
     * @return list<array<string, mixed>>
     */
    public static function fromTranspileErrors(array $errors, string $source): array
    {
        $lines = explode("\n", str_replace("\r\n", "\n", $source));
        /** @var list<array<string, mixed>> $diagnostics */
        $diagnostics = [];

        foreach ($errors as $error) {
            $lineIdx = max(0, ($error->sourceLine > 0 ? $error->sourceLine : $error->getLine()) - 1);
            $lineText = $lines[$lineIdx] ?? '';
            $trimmed = ltrim($lineText, " \t");
            $startCol = \strlen($lineText) - \strlen($trimmed);
            $endCol = max($startCol + 1, \strlen($lineText));

            $diagnostics[] = [
                'range' => [
                    'start' => ['line' => $lineIdx, 'character' => $startCol],
                    'end' => ['line' => $lineIdx, 'character' => $endCol],
                ],
                'severity' => 1, // Error
                'source' => 'tphp',
                'code' => 'tphp_syntax_error',
                'message' => $error->getMessage(),
            ];
        }

        return $diagnostics;
    }

    /**
     * Filters upstream LSP diagnostics down to pure PHP syntax/parse errors only, remaps
     * their ranges back into `.tphp` UTF-16 coordinates, and merges them with `.tphp` errors.
     *
     * @param list<TranspileError> $tphpErrors
     * @param list<array<string, mixed>> $upstreamDiagnostics
     *
     * @return list<array<string, mixed>>
     */
    public static function merge(
        array $tphpErrors,
        string $source,
        SourceMap $sourceMap,
        array $upstreamDiagnostics,
    ): array {
        $merged = self::fromTranspileErrors($tphpErrors, $source);

        /** @var array<int, true> $tphpErrorLines */
        $tphpErrorLines = [];
        foreach ($merged as $diag) {
            if (\is_array($diag['range'] ?? null) && \is_array($diag['range']['start'] ?? null) && \is_int($diag['range']['start']['line'] ?? null)) {
                $tphpErrorLines[$diag['range']['start']['line']] = true;
            }
        }

        foreach ($upstreamDiagnostics as $diag) {
            if (! self::isSyntaxOnlyDiagnostic($diag)) {
                continue;
            }

            $mappedRange = self::mapRangeToSource($diag['range'] ?? null, $sourceMap);
            if ($mappedRange === null) {
                continue;
            }

            $mappedLine = $mappedRange['start']['line'];
            if (isset($tphpErrorLines[$mappedLine])) {
                continue;
            }

            $message = \is_string($diag['message'] ?? null) ? $diag['message'] : 'PHP syntax error';
            $merged[] = [
                'range' => $mappedRange,
                'severity' => 1,
                'source' => 'tphp-php-syntax',
                'code' => 'syntax_error',
                'message' => $message,
            ];
        }

        return $merged;
    }

    /**
     * @param array<string, mixed> $diag
     */
    public static function isSyntaxOnlyDiagnostic(array $diag): bool
    {
        $severity = $diag['severity'] ?? 1;
        if (\is_int($severity) && $severity !== 1) {
            return false;
        }

        $code = $diag['code'] ?? null;
        if (\is_string($code) && isset(self::ALLOWED_UPSTREAM_SYNTAX_CODES[strtolower($code)])) {
            return true;
        }

        $source = $diag['source'] ?? null;
        if (\is_string($source) && (stripos($source, 'syntax') !== false || stripos($source, 'parser') !== false)) {
            return true;
        }

        // Fallback for parsers that report syntax errors without a `code` field
        $message = $diag['message'] ?? null;
        if ($code === null && \is_string($message)) {
            $lower = strtolower($message);

            return str_contains($lower, 'syntax error')
                || str_contains($lower, 'parse error')
                || str_contains($lower, 'unexpected token')
                || str_contains($lower, 'unexpected end of file')
                || str_contains($lower, 'expected `;`')
                || str_contains($lower, 'expected \';\'');
        }

        return false;
    }

    /**
     * @return array{start: array{line: int, character: int}, end: array{line: int, character: int}}|null
     */
    private static function mapRangeToSource(mixed $range, SourceMap $sourceMap): ?array
    {
        if (! \is_array($range)) {
            return null;
        }
        $start = $range['start'] ?? null;
        $end = $range['end'] ?? null;
        if (! \is_array($start) || ! \is_array($end)) {
            return null;
        }

        $sLine = $start['line'] ?? null;
        $sChar = $start['character'] ?? null;
        $eLine = $end['line'] ?? null;
        $eChar = $end['character'] ?? null;

        if (! \is_int($sLine) || ! \is_int($sChar) || ! \is_int($eLine) || ! \is_int($eChar)) {
            return null;
        }

        $mappedStart = $sourceMap->toSourcePosition($sLine, $sChar, utf16: true);
        $mappedEnd = $sourceMap->toSourcePosition($eLine, $eChar, utf16: true);

        return [
            'start' => ['line' => $mappedStart['line'], 'character' => $mappedStart['column']],
            'end' => ['line' => $mappedEnd['line'], 'character' => $mappedEnd['column']],
        ];
    }
}
