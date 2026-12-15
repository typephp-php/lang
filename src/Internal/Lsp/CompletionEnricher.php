<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Lsp;

use PhpToken;
use TypePHP\Lang\Internal\Transpiler\TokenStream;

/**
 * Provides `.tphp`-specific completion ergonomics using manual lexing and `\PhpToken::tokenize()`:
 * - Virtual closing of unclosed `<...` generic arguments at the cursor.
 * - Synthetic PHP parameter type-hint probes inside the active namespace/use scope.
 * - In-scope generic template (`<T>`), `type` / `import type` alias, and built-in `.tphp` keyword completions.
 *
 * @internal
 */
final class CompletionEnricher
{
    private const TYPE_KEYWORDS = [
        'positive-int',
        'negative-int',
        'non-negative-int',
        'non-positive-int',
        'non-zero-int',
        'unsigned-int',
        'int-mask',
        'int-mask-of',
        'non-empty-string',
        'numeric-string',
        'lowercase-string',
        'non-empty-lowercase-string',
        'uppercase-string',
        'non-empty-uppercase-string',
        'literal-string',
        'truthy-string',
        'non-falsy-string',
        'class-string',
        'interface-string',
        'trait-string',
        'enum-string',
        'callable-string',
        'positive-float',
        'negative-float',
        'non-negative-float',
        'non-positive-float',
        'non-zero-float',
        'finite-float',
        'list',
        'non-empty-list',
        'non-empty-array',
        'array-key',
        'scalar',
        'number',
        'numeric',
        'class-string-map',
        'key-of',
        'value-of',
        'pure-callable',
        'static-closure',
        'static-pure-closure',
        'open-resource',
        'closed-resource',
        'covariant',
        'contravariant',
        'of',
        'out',
        'mutates',
    ];

    private const TYPE_LEADING_KEYWORDS = [
        'public' => true,
        'protected' => true,
        'private' => true,
        'readonly' => true,
        'static' => true,
        'var' => true,
        'const' => true,
        'mutates' => true,
        'out' => true,
        'of' => true,
    ];

    private const TEMPLATE_OWNER_TOKENS = [
        \T_CLASS => true,
        \T_INTERFACE => true,
        \T_TRAIT => true,
        \T_ENUM => true,
        \T_FUNCTION => true,
        \T_FN => true,
    ];

    /**
     * Inspects the cursor position in `$source` (0-based line, 0-based UTF-16 column).
     * If the cursor sits inside an unclosed generic `<...`, returns a virtual patched buffer
     * closing the angle bracket cleanly (and inserting `mixed` if the argument slot is empty).
     *
     * @return array{
     *     source: string,
     *     cursorOffset: int,
     *     insertedLength: int,
     *     inTypePosition: bool
     * }
     */
    public static function prepareForCompletion(string $source, int $line, int $utf16Column): array
    {
        $cursorOffset = self::utf16PositionToByteOffset($source, $line, $utf16Column);
        [$lineStart, $lineEnd] = self::findLineBounds($source, $cursorOffset);

        $linePrefix = substr($source, $lineStart, $cursorOffset - $lineStart);
        $lineSuffix = substr($source, $cursorOffset, $lineEnd - $cursorOffset);

        $openAnglePos = self::findUnclosedGenericAngle($linePrefix);
        $hasClosingAhead = $openAnglePos !== null && self::hasClosingAngleAhead($lineSuffix);

        if ($openAnglePos !== null && ! $hasClosingAhead) {
            $inside = rtrim(substr($linePrefix, $openAnglePos + 1), " \t");
            $needsPlaceholder = $inside === ''
                || str_ends_with($inside, ',')
                || str_ends_with($inside, '|')
                || str_ends_with($inside, '&')
                || str_ends_with($inside, '?')
                || str_ends_with($inside, '=')
                || self::endsWithWord($inside, 'of');

            $insertion = $needsPlaceholder ? 'mixed>' : '>';
            $virtualSource = substr($source, 0, $cursorOffset) . $insertion . substr($source, $cursorOffset);

            return [
                'source' => $virtualSource,
                'cursorOffset' => $cursorOffset,
                'insertedLength' => \strlen($insertion),
                'inTypePosition' => true,
            ];
        }

        $inTypePos = $openAnglePos !== null || self::isInTypePosition($linePrefix);

        return [
            'source' => $source,
            'cursorOffset' => $cursorOffset,
            'insertedLength' => 0,
            'inTypePosition' => $inTypePos,
        ];
    }

    /**
     * Replaces a single 0-based line with an empty comment so an unfinished mid-typing line
     * (e.g. `$b = new Box<D`) never breaks the PHP AST above a synthetic type probe.
     */
    public static function neutralizeLine(string $source, int $line): string
    {
        $lines = explode("\n", $source);
        if (! isset($lines[$line])) {
            return $source;
        }

        $hasCr = str_ends_with($lines[$line], "\r");
        $lines[$line] = '//' . ($hasCr ? "\r" : '');

        return implode("\n", $lines);
    }

    /**
     * Appends a synthetic PHP parameter type-hint probe inside the active namespace/use scope
     * so the upstream PHP LSP reliably completes all classes, interfaces, enums, and auto-imports
     * for any `.tphp` generic/type position.
     *
     * @return array{code: string, line: int, prefixStartCol: int, prefixEndCol: int}
     */
    public static function buildTypeProbe(string $transpiledPhp, string $prefix): array
    {
        $probeHeader = 'function __tphp_type_probe(';
        $probeLineText = $probeHeader . $prefix . ' $__tphp): void {}';

        if (self::hasBracedNamespace($transpiledPhp)) {
            $lastBrace = strrpos($transpiledPhp, '}');
            if ($lastBrace !== false) {
                $before = rtrim(substr($transpiledPhp, 0, $lastBrace), "\r\n");
                $after = substr($transpiledPhp, $lastBrace);
                $probeCode = $before . "\n" . $probeLineText . "\n" . $after;
                $probeLine = substr_count($before, "\n") + 1;

                return [
                    'code' => $probeCode,
                    'line' => $probeLine,
                    'prefixStartCol' => \strlen($probeHeader),
                    'prefixEndCol' => \strlen($probeHeader) + \strlen($prefix),
                ];
            }
        }

        $trimmed = rtrim($transpiledPhp, "\r\n");
        $probeCode = $trimmed . "\n" . $probeLineText . "\n";
        $probeLine = substr_count($trimmed, "\n") + 1;

        return [
            'code' => $probeCode,
            'line' => $probeLine,
            'prefixStartCol' => \strlen($probeHeader),
            'prefixEndCol' => \strlen($probeHeader) + \strlen($prefix),
        ];
    }

    /**
     * Collects in-scope `.tphp` template parameters (`<T>`, `<R>`) and scoped `type` / `import type`
     * aliases declared above `$cursorOffset` using `\PhpToken::tokenize()`.
     *
     * @return list<array<string, mixed>>
     */
    public static function localTypeSymbolCompletions(string $source, int $cursorOffset, string $prefix = ''): array
    {
        $before = substr($source, 0, max(0, min($cursorOffset, \strlen($source))));
        /** @var list<PhpToken> $tokens */
        $tokens = PhpToken::tokenize($before);
        $count = \count($tokens);

        /** @var array<string, 'template'|'alias'> $found */
        $found = [];
        $atStatementStart = true;

        for ($i = 0; $i < $count; $i++) {
            $tok = $tokens[$i];
            if (TokenStream::isTrivia($tok)) {
                continue;
            }

            if ($tok->text === ';' || TokenStream::isOpenBrace($tok) || TokenStream::isCloseBrace($tok) || $tok->id === \T_OPEN_TAG) {
                $atStatementStart = true;

                continue;
            }

            // Template declarations on class/interface/trait/enum/function/fn
            if (isset(self::TEMPLATE_OWNER_TOKENS[$tok->id])) {
                $j = self::nextSignificantIndex($tokens, $i + 1, $count);
                if ($j !== null && $tokens[$j]->text === '&') {
                    $j = self::nextSignificantIndex($tokens, $j + 1, $count);
                }
                if ($j !== null && TokenStream::isIdentifierLike($tokens[$j])) {
                    $j = self::nextSignificantIndex($tokens, $j + 1, $count);
                }
                if ($j !== null && $tokens[$j]->text === '<') {
                    $i = self::collectTemplateParamsFromTokens($tokens, $j, $count, $found);
                }
                $atStatementStart = false;

                continue;
            }

            // Scoped `type AliasName` or `import type ...`
            if ($atStatementStart && $tok->id === \T_STRING) {
                $lower = strtolower($tok->text);
                if ($lower === 'type') {
                    $nameIdx = self::nextSignificantIndex($tokens, $i + 1, $count);
                    if ($nameIdx !== null && TokenStream::isIdentifierLike($tokens[$nameIdx])) {
                        $afterIdx = self::nextSignificantIndex($tokens, $nameIdx + 1, $count);
                        if ($afterIdx !== null && ($tokens[$afterIdx]->text === '=' || $tokens[$afterIdx]->text === '<')) {
                            $found[$tokens[$nameIdx]->text] = 'alias';
                        }
                    }
                } elseif ($lower === 'import') {
                    $typeIdx = self::nextSignificantIndex($tokens, $i + 1, $count);
                    if ($typeIdx !== null && strtolower($tokens[$typeIdx]->text) === 'type') {
                        $i = self::collectImportedAliasesFromTokens($tokens, $typeIdx + 1, $count, $found);
                    }
                }
            }

            $atStatementStart = false;
        }

        $lowerPrefix = strtolower($prefix);
        /** @var list<array<string, mixed>> $items */
        $items = [];

        foreach ($found as $name => $kind) {
            if ($lowerPrefix !== '' && ! str_starts_with(strtolower($name), $lowerPrefix)) {
                continue;
            }

            $items[] = [
                'label' => $name,
                'kind' => 25, // CompletionItemKind::TypeParameter
                'detail' => $kind === 'template' ? 'TypePHP generic template' : 'TypePHP type alias',
                'insertText' => $name,
            ];
        }

        return $items;
    }

    /**
     * Returns LSP `CompletionItem`s for `.tphp` built-in type keywords matching `$prefix`.
     *
     * @return list<array<string, mixed>>
     */
    public static function builtinTypeCompletionItems(string $prefix = ''): array
    {
        $lowerPrefix = strtolower($prefix);
        /** @var list<array<string, mixed>> $items */
        $items = [];

        foreach (self::TYPE_KEYWORDS as $kw) {
            if ($lowerPrefix !== '' && ! str_starts_with($kw, $lowerPrefix)) {
                continue;
            }

            $items[] = [
                'label' => $kw,
                'kind' => 14, // CompletionItemKind::Keyword
                'detail' => 'TypePHP built-in type',
                'insertText' => $kw,
            ];
        }

        return $items;
    }

    /**
     * Extracts the partial type identifier word immediately preceding `$byteOffset` (including hyphens).
     */
    public static function extractTypePrefix(string $source, int $byteOffset): string
    {
        $start = $byteOffset;
        while ($start > 0) {
            $ch = $source[$start - 1];
            if (ctype_alnum($ch) || $ch === '_' || $ch === '-') {
                $start--;
            } else {
                break;
            }
        }

        return substr($source, $start, $byteOffset - $start);
    }

    /**
     * Converts a 0-based LSP `(line, utf16Column)` position into a byte offset in `$source`.
     */
    public static function utf16PositionToByteOffset(string $source, int $line, int $utf16Column): int
    {
        $len = \strlen($source);
        $curLine = 0;
        $lineStart = 0;

        while ($curLine < $line && $lineStart < $len) {
            $nl = strpos($source, "\n", $lineStart);
            if ($nl === false) {
                return $len;
            }
            $lineStart = $nl + 1;
            $curLine++;
        }

        $nextNl = strpos($source, "\n", $lineStart);
        $lineEnd = $nextNl !== false ? $nextNl : $len;
        if ($lineEnd > $lineStart && $source[$lineEnd - 1] === "\r") {
            $lineEnd--;
        }

        $pos = $lineStart;
        $units = 0;
        $target = max(0, $utf16Column);

        while ($pos < $lineEnd && $units < $target) {
            $byte = \ord($source[$pos]);
            if ($byte < 0x80) {
                $charBytes = 1;
                $charUnits = 1;
            } elseif (($byte & 0xE0) === 0xC0) {
                $charBytes = 2;
                $charUnits = 1;
            } elseif (($byte & 0xF0) === 0xE0) {
                $charBytes = 3;
                $charUnits = 1;
            } elseif (($byte & 0xF8) === 0xF0) {
                $charBytes = 4;
                $charUnits = 2;
            } else {
                $charBytes = 1;
                $charUnits = 1;
            }

            if ($units + $charUnits > $target) {
                break;
            }

            $pos = min($lineEnd, $pos + $charBytes);
            $units += $charUnits;
        }

        return $pos;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function findLineBounds(string $source, int $offset): array
    {
        $prefix = substr($source, 0, $offset);
        $lastNl = strrpos($prefix, "\n");
        $lineStart = $lastNl !== false ? $lastNl + 1 : 0;

        $nextNl = strpos($source, "\n", $offset);
        $lineEnd = $nextNl !== false ? $nextNl : \strlen($source);
        if ($lineEnd > $lineStart && $source[$lineEnd - 1] === "\r") {
            $lineEnd--;
        }

        return [$lineStart, $lineEnd];
    }

    /**
     * Returns the index within `$linePrefix` of the innermost unclosed generic `<`, or `null`.
     */
    private static function findUnclosedGenericAngle(string $linePrefix): ?int
    {
        $len = \strlen($linePrefix);
        $inQuote = null;
        /** @var list<int> $stack */
        $stack = [];

        for ($i = 0; $i < $len; $i++) {
            $ch = $linePrefix[$i];

            if ($inQuote !== null) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;

                    continue;
                }
                if ($ch === $inQuote) {
                    $inQuote = null;
                }

                continue;
            }

            if ($ch === '\'' || $ch === '"') {
                $inQuote = $ch;

                continue;
            }

            if ($ch === '/' && $i + 1 < $len && $linePrefix[$i + 1] === '/') {
                return null;
            }

            if ($ch === '<') {
                $next = $i + 1 < $len ? $linePrefix[$i + 1] : '';
                if ($next === '?' || $next === '<' || $next === '=') {
                    continue;
                }

                $prev = $i > 0 ? $linePrefix[$i - 1] : '';
                $looksGeneric = ($prev !== '' && (ctype_alnum($prev) || $prev === '_'))
                    || self::endsWithWord(rtrim(substr($linePrefix, 0, $i), " \t"), 'mutates');

                if ($looksGeneric) {
                    $stack[] = $i;
                }
            } elseif ($ch === '>') {
                if ($i > 0 && ($linePrefix[$i - 1] === '-' || $linePrefix[$i - 1] === '=' || $linePrefix[$i - 1] === '|')) {
                    continue;
                }
                if ($stack !== []) {
                    array_pop($stack);
                }
            }
        }

        return $stack !== [] ? $stack[\count($stack) - 1] : null;
    }

    private static function hasClosingAngleAhead(string $lineSuffix): bool
    {
        $len = \strlen($lineSuffix);
        $inQuote = null;
        $depth = 0;

        for ($i = 0; $i < $len; $i++) {
            $ch = $lineSuffix[$i];

            if ($inQuote !== null) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;

                    continue;
                }
                if ($ch === $inQuote) {
                    $inQuote = null;
                }

                continue;
            }

            if ($ch === '\'' || $ch === '"') {
                $inQuote = $ch;

                continue;
            }

            if ($ch === '<') {
                $depth++;
            } elseif ($ch === '>') {
                if ($depth === 0) {
                    return true;
                }
                $depth--;
            } elseif ($depth === 0 && ($ch === ';' || $ch === '{' || $ch === '}' || $ch === '(' || $ch === ')')) {
                return false;
            }
        }

        return false;
    }

    /**
     * Detects non-generic type positions (return type `): |`, property/const modifier `public |`,
     * `type Alias = |`, `mutates |`, `out |`) using pure backward character scanning.
     */
    private static function isInTypePosition(string $linePrefix): bool
    {
        $end = \strlen($linePrefix);
        $prefixStart = $end;

        while ($prefixStart > 0) {
            $ch = $linePrefix[$prefixStart - 1];
            if (ctype_alnum($ch) || $ch === '_' || $ch === '?' || $ch === '\\' || $ch === '-') {
                $prefixStart--;
            } else {
                break;
            }
        }

        $beforeRaw = substr($linePrefix, 0, $prefixStart);
        $hadSpace = $beforeRaw !== '' && ($beforeRaw[\strlen($beforeRaw) - 1] === ' ' || $beforeRaw[\strlen($beforeRaw) - 1] === "\t");
        $before = rtrim($beforeRaw, " \t");

        if ($before === '') {
            return false;
        }

        // 1. Return type: `): |`
        if (str_ends_with($before, ':') && ! str_ends_with($before, '::')) {
            $beforeColon = rtrim(substr($before, 0, -1), " \t");
            if (str_ends_with($beforeColon, ')')) {
                return true;
            }
        }

        // 2. Scoped type alias RHS: `type Name = |`
        if (str_ends_with($before, '=') && ! str_ends_with($before, '==') && ! str_ends_with($before, '=>') && ! str_ends_with($before, '!=')) {
            $beforeEq = rtrim(substr($before, 0, -1), " \t");
            $nameStart = \strlen($beforeEq);
            while ($nameStart > 0 && (ctype_alnum($beforeEq[$nameStart - 1]) || $beforeEq[$nameStart - 1] === '_')) {
                $nameStart--;
            }
            if ($nameStart < \strlen($beforeEq)) {
                $beforeName = rtrim(substr($beforeEq, 0, $nameStart), " \t");
                if (self::endsWithWord($beforeName, 'type')) {
                    return true;
                }
            }
        }

        if (! $hadSpace) {
            return false;
        }

        // 3. Asymmetric visibility modifier `public(set) |` / `private(set) |`
        if (str_ends_with($before, ')')) {
            $openParen = strrpos($before, '(');
            if ($openParen !== false && strtolower(trim(substr($before, $openParen + 1, -1))) === 'set') {
                $beforeParen = rtrim(substr($before, 0, $openParen), " \t");
                if (
                    self::endsWithWord($beforeParen, 'public')
                    || self::endsWithWord($beforeParen, 'protected')
                    || self::endsWithWord($beforeParen, 'private')
                ) {
                    return true;
                }
            }
        }

        // 4. Keyword directly preceding the type (`public |`, `readonly |`, `mutates |`, `out |`, `of |`)
        $wordStart = \strlen($before);
        while ($wordStart > 0 && (ctype_alnum($before[$wordStart - 1]) || $before[$wordStart - 1] === '_')) {
            $wordStart--;
        }

        if ($wordStart < \strlen($before)) {
            $word = strtolower(substr($before, $wordStart));
            if (isset(self::TYPE_LEADING_KEYWORDS[$word])) {
                $beforeWord = rtrim(substr($before, 0, $wordStart), " \t");
                if (! str_ends_with($beforeWord, '->') && ! str_ends_with($beforeWord, '::')) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function endsWithWord(string $text, string $word): bool
    {
        $len = \strlen($text);
        $wLen = \strlen($word);
        if ($len < $wLen) {
            return false;
        }
        if (strcasecmp(substr($text, $len - $wLen), $word) !== 0) {
            return false;
        }
        if ($len === $wLen) {
            return true;
        }
        $before = $text[$len - $wLen - 1];

        return ! (ctype_alnum($before) || $before === '_');
    }

    private static function hasBracedNamespace(string $php): bool
    {
        /** @var list<PhpToken> $tokens */
        $tokens = PhpToken::tokenize($php);
        $count = \count($tokens);

        for ($i = 0; $i < $count; $i++) {
            if ($tokens[$i]->id !== \T_NAMESPACE) {
                continue;
            }

            for ($j = $i + 1; $j < $count; $j++) {
                $t = $tokens[$j];
                if (TokenStream::isTrivia($t) || $t->id === \T_STRING || $t->id === \T_NAME_QUALIFIED) {
                    continue;
                }
                if ($t->text === '{') {
                    return true;
                }

                break;
            }
        }

        return false;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private static function nextSignificantIndex(array $tokens, int $from, int $count): ?int
    {
        for ($i = $from; $i < $count; $i++) {
            if (! TokenStream::isTrivia($tokens[$i])) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @param list<PhpToken> $tokens
     * @param array<string, 'template'|'alias'> $found
     */
    private static function collectTemplateParamsFromTokens(
        array $tokens,
        int $openIdx,
        int $count,
        array &$found,
    ): int {
        $depth = 1;
        $expectName = true;

        for ($i = $openIdx + 1; $i < $count; $i++) {
            $t = $tokens[$i];
            if (TokenStream::isTrivia($t)) {
                continue;
            }
            if ($t->text === ';' || TokenStream::isOpenBrace($t) || TokenStream::isCloseBrace($t)) {
                return $i;
            }
            if ($t->text === '<') {
                $depth++;

                continue;
            }
            if ($t->id === \T_SR) {
                $depth -= 2;
                if ($depth <= 0) {
                    return $i;
                }

                continue;
            }
            if ($t->text === '>') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }

                continue;
            }
            if ($depth === 1) {
                if ($t->text === ',') {
                    $expectName = true;

                    continue;
                }
                if ($expectName && TokenStream::isIdentifierLike($t)) {
                    $lower = strtolower($t->text);
                    if ($lower !== 'covariant' && $lower !== 'contravariant') {
                        $found[$t->text] = 'template';
                        $expectName = false;
                    }
                }
            }
        }

        return $openIdx;
    }

    /**
     * @param list<PhpToken> $tokens
     * @param array<string, 'template'|'alias'> $found
     */
    private static function collectImportedAliasesFromTokens(
        array $tokens,
        int $from,
        int $count,
        array &$found,
    ): int {
        $idx = self::nextSignificantIndex($tokens, $from, $count);
        if ($idx === null) {
            return $from;
        }

        if ($tokens[$idx]->text === '{') {
            $i = $idx + 1;
            while ($i < $count) {
                $t = $tokens[$i];
                if (TokenStream::isTrivia($t)) {
                    $i++;

                    continue;
                }
                if ($t->text === '}' || $t->text === ';') {
                    return $i;
                }
                if (TokenStream::isIdentifierLike($t)) {
                    $localName = $t->text;
                    $next = self::nextSignificantIndex($tokens, $i + 1, $count);
                    if ($next !== null && $tokens[$next]->id === \T_AS) {
                        $asIdx = self::nextSignificantIndex($tokens, $next + 1, $count);
                        if ($asIdx !== null && TokenStream::isIdentifierLike($tokens[$asIdx])) {
                            $localName = $tokens[$asIdx]->text;
                            $i = $asIdx + 1;
                            $found[$localName] = 'alias';

                            continue;
                        }
                    }
                    $found[$localName] = 'alias';
                }
                $i++;
            }

            return $idx;
        }

        if (TokenStream::isIdentifierLike($tokens[$idx])) {
            $localName = $tokens[$idx]->text;
            $next = self::nextSignificantIndex($tokens, $idx + 1, $count);
            if ($next !== null && $tokens[$next]->id === \T_AS) {
                $asIdx = self::nextSignificantIndex($tokens, $next + 1, $count);
                if ($asIdx !== null && TokenStream::isIdentifierLike($tokens[$asIdx])) {
                    $found[$tokens[$asIdx]->text] = 'alias';

                    return $asIdx;
                }
            }
            $found[$localName] = 'alias';
        }

        return $idx;
    }
}
