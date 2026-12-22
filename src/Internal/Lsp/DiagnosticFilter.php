<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Lsp;

use PhpToken;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Transpiler\NativeTypeLowerer;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\SourceMap;

/**
 * Merges `.tphp` structural diagnostics (`TranspileError`) with syntax-only PHP parse errors (red)
 * and undefined symbol checks (variables, classes, functions, methods/properties — yellow) from the
 * upstream PHP LSP while dropping all upstream type-inference diagnostics.
 *
 * Magic methods (`__get`, `__set`, `__call`, `__callStatic`) and `@property`/`@method` annotations
 * are respected natively by `phpantom_lsp`.
 *
 * @internal
 */
final class DiagnosticFilter
{
    private const UNKNOWN_CLASS_CODES = [
        'unknown_class' => true,
        'unknown-class' => true,
        'undefined_class' => true,
        'undefined-class' => true,
    ];

    private const CLASS_ONLY_PRECEDING_TOKENS = [
        \T_NEW => true,
        \T_INSTANCEOF => true,
        \T_EXTENDS => true,
        \T_IMPLEMENTS => true,
        \T_DOUBLE_COLON => true,
    ];

    private const ALLOWED_UPSTREAM_SYNTAX_CODES = [
        'syntax_error' => true,
        'syntax-error' => true,
        'parse_error' => true,
        'parse-error' => true,
        'syntax' => true,
    ];

    private const ALLOWED_STRUCTURAL_ERROR_CODES = [
        'argument_count' => true,
        'argument-count' => true,
        'argument_count_mismatch' => true,
        'argument-count-mismatch' => true,
        'too_few_arguments' => true,
        'too-few-arguments' => true,
        'missing_argument' => true,
        'missing-argument' => true,
        'missing_arguments' => true,
        'missing-arguments' => true,
        'unknown_named_argument' => true,
        'unknown-named-argument' => true,
        'unknown_named_parameter' => true,
        'unknown-named-parameter' => true,
        'invalid_named_argument' => true,
        'invalid-named-argument' => true,
        'missing_method' => true,
        'missing-method' => true,
        'implementation_error' => true,
        'implementation-error' => true,
    ];

    private const ALLOWED_UNDEFINED_SYMBOL_CODES = [
        'undefined_variable' => true,
        'undefined-variable' => true,
        'unknown_variable' => true,
        'unknown-variable' => true,
        'unknown_class' => true,
        'unknown-class' => true,
        'undefined_class' => true,
        'undefined-class' => true,
        'unknown_function' => true,
        'unknown-function' => true,
        'undefined_function' => true,
        'undefined-function' => true,
        'unknown_member' => true,
        'unknown-member' => true,
        'undefined_member' => true,
        'undefined-member' => true,
        'unknown_method' => true,
        'unknown-method' => true,
        'undefined_method' => true,
        'undefined-method' => true,
        'unknown_property' => true,
        'unknown-property' => true,
        'undefined_property' => true,
        'undefined-property' => true,
    ];

    private const EXTRA_TPHP_KEYWORDS = [
        'truthy' => true,
        'falsy' => true,
        'falsey' => true,
        'new' => true,
    ];

    private const SYMBOL_INTRO_WORDS = [
        'class' => true,
        'interface' => true,
        'trait' => true,
        'enum' => true,
        'type' => true,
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
            if ($error->startOffset >= 0 && $error->endOffset > $error->startOffset) {
                $startPos = self::byteOffsetToUtf16Position($source, $error->startOffset);
                $endPos = self::byteOffsetToUtf16Position($source, $error->endOffset);
                $range = [
                    'start' => ['line' => $startPos['line'], 'character' => $startPos['column']],
                    'end' => ['line' => $endPos['line'], 'character' => $endPos['column']],
                ];
            } else {
                $lineIdx = max(0, ($error->sourceLine > 0 ? $error->sourceLine : $error->getLine()) - 1);
                $lineText = $lines[$lineIdx] ?? '';
                $trimmed = ltrim($lineText, " \t");
                $startCol = \strlen($lineText) - \strlen($trimmed);
                $endCol = max($startCol + 1, \strlen($lineText));
                $range = [
                    'start' => ['line' => $lineIdx, 'character' => $startCol],
                    'end' => ['line' => $lineIdx, 'character' => $endCol],
                ];
            }

            $diagnostics[] = [
                'range' => $range,
                'severity' => 1,
                'source' => 'tphp',
                'code' => $error->errorCode,
                'message' => $error->getMessage(),
            ];
        }

        return $diagnostics;
    }

    /**
     * @return array{line: int, column: int}
     */
    private static function byteOffsetToUtf16Position(string $source, int $byteOffset): array
    {
        $clamped = max(0, min($byteOffset, \strlen($source)));
        $prefix = substr($source, 0, $clamped);
        $line = substr_count($prefix, "\n");
        $lastNl = strrpos($prefix, "\n");
        $lineStart = $lastNl !== false ? $lastNl + 1 : 0;

        $pos = $lineStart;
        $units = 0;

        while ($pos < $clamped) {
            $byte = \ord($source[$pos]);
            if ($byte < 0x80) {
                $pos += 1;
                $units += 1;
            } elseif (($byte & 0xE0) === 0xC0) {
                $pos += 2;
                $units += 1;
            } elseif (($byte & 0xF0) === 0xE0) {
                $pos += 3;
                $units += 1;
            } elseif (($byte & 0xF8) === 0xF0) {
                $pos += 4;
                $units += 2;
            } else {
                $pos += 1;
                $units += 1;
            }
        }

        return ['line' => $line, 'column' => $units];
    }

    /**
     * Filters upstream LSP diagnostics down to pure PHP syntax errors (red) and undefined
     * symbols (variables, classes, functions, methods/properties — yellow), remaps their ranges
     * back into `.tphp` UTF-16 coordinates, and merges them with `.tphp` structural errors
     * and Tier A generic arity warnings.
     *
     * @param list<TranspileError> $tphpErrors
     * @param list<array<string, mixed>> $upstreamDiagnostics
     * @param array<string, string> $openBuffers
     *
     * @return list<array<string, mixed>>
     */
    public static function merge(
        array $tphpErrors,
        string $source,
        SourceMap $sourceMap,
        array $upstreamDiagnostics,
        string $filePath = '',
        ?string $projectRoot = null,
        array $openBuffers = [],
    ): array {
        $merged = self::fromTranspileErrors($tphpErrors, $source);

        if ($tphpErrors !== []) {
            return $merged;
        }

        foreach (GenericArityChecker::check($source, $filePath, $projectRoot, $openBuffers) as $arityWarning) {
            $merged[] = $arityWarning;
        }

        foreach (UnusedTemplateChecker::check($source) as $unusedWarning) {
            $merged[] = $unusedWarning;
        }

        foreach (TphpStructureChecker::check($source, $filePath, $projectRoot, $openBuffers) as $structureDiag) {
            $merged[] = $structureDiag;
        }

        foreach ($upstreamDiagnostics as $diag) {
            $kind = self::classifyUpstreamDiagnostic($diag);
            if ($kind === null) {
                continue;
            }

            $message = \is_string($diag['message'] ?? null) ? $diag['message'] : '';
            if (self::isSyntheticOrTphpKeywordFalsePositive($kind, $message)) {
                continue;
            }

            $mappedRange = self::mapRangeToSource($diag['range'] ?? null, $sourceMap);
            if ($mappedRange === null) {
                continue;
            }

            if ($kind === 'structural_error') {
                $code = \is_string($diag['code'] ?? null) ? $diag['code'] : 'argument_count';
                $merged[] = [
                    'range' => $mappedRange,
                    'severity' => 1,
                    'source' => 'tphp-php',
                    'code' => $code,
                    'message' => $message !== '' ? $message : 'Structural PHP error',
                ];

                continue;
            }

            if ($kind === 'undefined_symbol') {
                $code = \is_string($diag['code'] ?? null) ? $diag['code'] : 'undefined_symbol';
                if (self::isInScopeTypeAliasFalsePositive($source, $mappedRange, $code, $message)) {
                    continue;
                }
                $merged[] = [
                    'range' => $mappedRange,
                    'severity' => 2,
                    'source' => 'tphp-php',
                    'code' => $code,
                    'message' => $message !== '' ? $message : 'Undefined symbol',
                ];

                continue;
            }

            $merged[] = [
                'range' => $mappedRange,
                'severity' => 1,
                'source' => 'tphp-php-syntax',
                'code' => 'syntax_error',
                'message' => $message !== '' ? $message : 'PHP syntax error',
            ];
        }

        return $merged;
    }

    /**
     * Suppresses upstream `unknown_class` false positives when `phpantom_lsp` flags an in-scope
     * `.tphp` `type` / `import type` alias or template (e.g. on standalone functions or `from function`
     * imports), while keeping warnings for out-of-scope aliases, missing classes, and `new Alias()`.
     *
     * @param array{start: array{line: int, character: int}, end: array{line: int, character: int}} $mappedRange
     */
    private static function isInScopeTypeAliasFalsePositive(
        string $source,
        array $mappedRange,
        string $code,
        string $message,
    ): bool {
        if (! isset(self::UNKNOWN_CLASS_CODES[strtolower($code)])) {
            return false;
        }

        $mentioned = self::extractMentionedTypeSymbols($message);
        if ($mentioned === []) {
            return false;
        }

        $srcStartOffset = CompletionEnricher::utf16PositionToByteOffset(
            $source,
            $mappedRange['start']['line'],
            $mappedRange['start']['character'],
        );

        if (($source[$srcStartOffset] ?? '') === '\\') {
            return false;
        }

        if (self::isPrecededByClassOnlyToken($source, $srcStartOffset)) {
            return false;
        }

        /** @var array<string, true> $inScope */
        $inScope = [];
        foreach (CompletionEnricher::localTypeSymbolCompletions($source, $srcStartOffset) as $item) {
            $label = $item['label'] ?? null;
            if (\is_string($label) && $label !== '') {
                $inScope[strtolower($label)] = true;
            }
        }

        if ($inScope === []) {
            return false;
        }

        $activeNs = self::extractActiveNamespaceAt($source, $srcStartOffset);
        $nsPrefixLower = $activeNs !== '' ? (strtolower($activeNs) . '\\') : '';

        foreach ($mentioned as $sym) {
            $clean = ltrim($sym, '\\');
            $lowerClean = strtolower($clean);
            if ($clean === '') {
                continue;
            }
            if (isset($inScope[$lowerClean])) {
                return true;
            }
            if ($nsPrefixLower !== '' && str_starts_with($lowerClean, $nsPrefixLower)) {
                $short = substr($clean, \strlen($nsPrefixLower));
                if (! str_contains($short, '\\') && isset($inScope[strtolower($short)])) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isPrecededByClassOnlyToken(string $source, int $offset): bool
    {
        if ($offset <= 0) {
            return false;
        }

        /** @var list<PhpToken> $tokens */
        $tokens = PhpToken::tokenize(substr($source, 0, $offset));
        for ($i = \count($tokens) - 1; $i >= 0; $i--) {
            $tok = $tokens[$i];
            if (TokenStream::isTrivia($tok)) {
                continue;
            }

            return isset(self::CLASS_ONLY_PRECEDING_TOKENS[$tok->id]);
        }

        return false;
    }

    private static function extractActiveNamespaceAt(string $source, int $offset): string
    {
        if ($offset <= 0) {
            return '';
        }

        /** @var list<PhpToken> $tokens */
        $tokens = PhpToken::tokenize(substr($source, 0, $offset));
        $count = \count($tokens);
        $namespace = '';
        $isBracedNamespace = false;
        $depth = 0;

        for ($i = 0; $i < $count; $i++) {
            $tok = $tokens[$i];
            if (TokenStream::isTrivia($tok)) {
                continue;
            }
            if (TokenStream::isOpenBrace($tok)) {
                $depth++;

                continue;
            }
            if (TokenStream::isCloseBrace($tok)) {
                if ($depth > 0) {
                    $depth--;
                }
                if ($isBracedNamespace && $depth === 0) {
                    $namespace = '';
                    $isBracedNamespace = false;
                }

                continue;
            }

            if ($depth === 0 && $tok->id === \T_NAMESPACE) {
                $nextIdx = null;
                for ($j = $i + 1; $j < $count; $j++) {
                    if (! TokenStream::isTrivia($tokens[$j])) {
                        $nextIdx = $j;

                        break;
                    }
                }
                if ($nextIdx === null) {
                    continue;
                }
                if ($tokens[$nextIdx]->text === '{') {
                    $namespace = '';
                    $isBracedNamespace = true;

                    continue;
                }
                if ($tokens[$nextIdx]->id === \T_STRING || $tokens[$nextIdx]->id === \T_NAME_QUALIFIED) {
                    $afterIdx = null;
                    for ($j = $nextIdx + 1; $j < $count; $j++) {
                        if (! TokenStream::isTrivia($tokens[$j])) {
                            $afterIdx = $j;

                            break;
                        }
                    }
                    if ($afterIdx !== null && ($tokens[$afterIdx]->text === ';' || $tokens[$afterIdx]->text === '{')) {
                        $namespace = trim($tokens[$nextIdx]->text, '\\');
                        $isBracedNamespace = $tokens[$afterIdx]->text === '{';
                        if ($tokens[$afterIdx]->text === ';') {
                            $i = $afterIdx;
                        }
                    }
                }
            }
        }

        return $namespace;
    }

    /**
     * @param array<string, mixed> $diag
     *
     * @return 'syntax'|'structural_error'|'undefined_symbol'|null
     */
    public static function classifyUpstreamDiagnostic(array $diag): ?string
    {
        $code = $diag['code'] ?? null;
        $lowerCode = \is_string($code) ? strtolower($code) : null;
        $message = $diag['message'] ?? null;
        $lowerMsg = \is_string($message) ? strtolower($message) : '';

        if (
            ($lowerCode !== null && isset(self::ALLOWED_UNDEFINED_SYMBOL_CODES[$lowerCode]))
            || str_contains($lowerMsg, 'undefined variable')
        ) {
            return 'undefined_symbol';
        }

        if (
            ($lowerCode !== null && isset(self::ALLOWED_STRUCTURAL_ERROR_CODES[$lowerCode]))
            || str_contains($lowerMsg, 'too few arguments')
            || str_contains($lowerMsg, 'expects at least')
            || str_contains($lowerMsg, 'missing required argument')
            || str_contains($lowerMsg, 'unknown named parameter')
            || str_contains($lowerMsg, 'unknown named argument')
        ) {
            return 'structural_error';
        }

        $severity = $diag['severity'] ?? 1;
        if (\is_int($severity) && $severity !== 1) {
            return null;
        }

        if ($lowerCode !== null && isset(self::ALLOWED_UPSTREAM_SYNTAX_CODES[$lowerCode])) {
            return 'syntax';
        }

        $source = $diag['source'] ?? null;
        if (\is_string($source) && (stripos($source, 'syntax') !== false || stripos($source, 'parser') !== false)) {
            return 'syntax';
        }

        if ($code === null && $lowerMsg !== '') {
            if (
                str_contains($lowerMsg, 'syntax error')
                || str_contains($lowerMsg, 'parse error')
                || str_contains($lowerMsg, 'unexpected token')
                || str_contains($lowerMsg, 'unexpected end of file')
                || str_contains($lowerMsg, 'expected `;`')
                || str_contains($lowerMsg, "expected ';'")
            ) {
                return 'syntax';
            }
        }

        return null;
    }

    private static function isSyntheticOrTphpKeywordFalsePositive(string $kind, string $message): bool
    {
        if (str_contains($message, '$__tphp') || str_contains($message, '__tphp_type_probe')) {
            return true;
        }

        if ($kind !== 'undefined_symbol') {
            return false;
        }

        foreach (self::extractMentionedTypeSymbols($message) as $symbol) {
            $clean = ltrim($symbol, '\\');
            $lower = strtolower($clean);
            if ($clean !== '' && (NativeTypeLowerer::isKnownHyphenatedType($clean) || isset(self::EXTRA_TPHP_KEYWORDS[$lower]))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extracts quoted (`'foo'` / `` `foo` ``) or keyword-introduced (`Class Foo`, `Type foo`)
     * symbol names from an upstream diagnostic message without regex.
     *
     * @return list<string>
     */
    private static function extractMentionedTypeSymbols(string $message): array
    {
        /** @var list<string> $symbols */
        $symbols = [];
        $len = \strlen($message);

        for ($i = 0; $i < $len; $i++) {
            $ch = $message[$i];
            if ($ch !== '\'' && $ch !== '`') {
                continue;
            }
            $end = strpos($message, $ch, $i + 1);
            if ($end === false) {
                break;
            }
            $candidate = substr($message, $i + 1, $end - $i - 1);
            if ($candidate !== '' && self::isTypeSymbolChars($candidate)) {
                $symbols[] = $candidate;
            }
            $i = $end;
        }

        $words = explode(' ', str_replace(["\t", "\r", "\n"], ' ', $message));
        $wordCount = \count($words);
        for ($i = 0; $i < $wordCount - 1; $i++) {
            $lower = strtolower(trim($words[$i], ".,:;()'\"`"));
            if (! isset(self::SYMBOL_INTRO_WORDS[$lower])) {
                continue;
            }
            $next = trim($words[$i + 1], ".,:;()'\"`");
            if ($next !== '' && self::isTypeSymbolChars($next)) {
                $symbols[] = $next;
            }
        }

        return $symbols;
    }

    private static function isTypeSymbolChars(string $text): bool
    {
        $len = \strlen($text);
        if ($len === 0) {
            return false;
        }

        for ($i = 0; $i < $len; $i++) {
            $ch = $text[$i];
            if (! (ctype_alnum($ch) || $ch === '_' || $ch === '\\' || $ch === '-')) {
                return false;
            }
        }

        return true;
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

        $isNonEmpty = $eLine > $sLine || ($eLine === $sLine && $eChar > $sChar);
        $mappedStart = $sourceMap->toSourcePosition($sLine, $sChar, utf16: true);
        $mappedEnd = $sourceMap->toSourcePosition($eLine, $eChar, utf16: true, isRangeEnd: $isNonEmpty);

        return [
            'start' => ['line' => $mappedStart['line'], 'character' => $mappedStart['column']],
            'end' => ['line' => $mappedEnd['line'], 'character' => $mappedEnd['column']],
        ];
    }
}
