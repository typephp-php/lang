<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Lsp;

/**
 * Provides `.tphp`-specific completion ergonomics:
 * - Virtual closing of unclosed `<...` generic arguments at the cursor so upstream PHP LSPs
 *   still trigger class/interface/template autocompletion inside `new Box<Do|` and `Box<|`.
 * - Built-in `.tphp` type keyword completions (`positive-int`, `non-empty-string`, `covariant`, etc.)
 *   when the cursor is in a type position.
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
            $inside = rtrim(substr($linePrefix, $openAnglePos + 1));
            $needsPlaceholder = $inside === ''
                || str_ends_with($inside, ',')
                || str_ends_with($inside, '|')
                || str_ends_with($inside, '&')
                || str_ends_with($inside, '?')
                || str_ends_with($inside, '=')
                || preg_match('/\bof$/i', $inside) === 1;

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
                // Ignore PHP open tags `<?`, heredoc `<<<`, bitshift `<<`, `<=`
                $next = $i + 1 < $len ? $linePrefix[$i + 1] : '';
                if ($next === '?' || $next === '<' || $next === '=') {
                    continue;
                }

                // Generic `<` either directly follows an identifier/variable/keyword (zero whitespace)
                // or follows `mutates ` / start of shorthand `<T>(...) => ...`
                $prev = $i > 0 ? $linePrefix[$i - 1] : '';
                $looksGeneric = ($prev !== '' && (ctype_alnum($prev) || $prev === '_'))
                    || preg_match('/\bmutates\s*$/i', substr($linePrefix, 0, $i)) === 1;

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

    private static function isInTypePosition(string $linePrefix): bool
    {
        // Return type `): |`, property modifiers `public readonly |`, `type X = |`, `mutates |`, `of |`
        return preg_match('/\)\s*:\s*[a-zA-Z0-9_?\\\\-]*$/', $linePrefix) === 1
            || preg_match('/\b(?:public|protected|private|readonly|static|var|const)\s+[a-zA-Z0-9_?\\\\-]*$/i', $linePrefix) === 1
            || preg_match('/\btype\s+[a-zA-Z_][a-zA-Z0-9_]*\s*=\s*[a-zA-Z0-9_?\\\\-]*$/i', $linePrefix) === 1
            || preg_match('/\b(?:mutates|out)\s+[a-zA-Z0-9_?\\\\-]*$/i', $linePrefix) === 1;
    }
}
