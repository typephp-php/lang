<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Formatter;

use TypePHP\Lang\Internal\Transpiler\PatchSet;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TphpSyntax;

/**
 * Pure `\PhpToken` post-emit line wrapper splitting single-line parameter lists and
 * call/`new` argument lists that exceed `max_line_length` (PER-CS 3.1 §4.5 / §4.7).
 *
 * @phpstan-type SplittableList array{
 *     line: int,
 *     openPos: int,
 *     closePos: int,
 *     spanLen: int,
 *     isParamList: bool,
 *     closeTokenIdx: int
 * }
 *
 * @internal
 */
final class LineWrapper
{
    private const MAX_PASSES = 6;

    private const NON_CALL_KEYWORDS = [
        \T_IF => true,
        \T_ELSEIF => true,
        \T_WHILE => true,
        \T_FOR => true,
        \T_FOREACH => true,
        \T_SWITCH => true,
        \T_MATCH => true,
        \T_CATCH => true,
        \T_DECLARE => true,
        \T_EMPTY => true,
        \T_LIST => true,
        \T_ARRAY => true,
        \T_EVAL => true,
        \T_EXIT => true,
        \T_INCLUDE => true,
        \T_INCLUDE_ONCE => true,
        \T_REQUIRE => true,
        \T_REQUIRE_ONCE => true,
        \T_ECHO => true,
        \T_PRINT => true,
        \T_RETURN => true,
        \T_THROW => true,
        \T_YIELD => true,
        \T_YIELD_FROM => true,
        \T_CLONE => true,
        \T_CASE => true,
        \T_USE => true,
        \T_LOGICAL_AND => true,
        \T_LOGICAL_OR => true,
        \T_LOGICAL_XOR => true,
        \T_INSTANCEOF => true,
        \T_NEW => true,
        \T_CLASS => true,
    ];

    public static function wrap(string $source, int $maxLineLength, string $indentUnit): string
    {
        if ($source === '' || $maxLineLength < 1 || ! str_contains($source, '(')) {
            return $source;
        }

        $current = $source;

        for ($pass = 0; $pass < self::MAX_PASSES; $pass++) {
            $next = self::wrapSinglePass($current, $maxLineLength, $indentUnit);
            if ($next === $current) {
                break;
            }
            $current = $next;
        }

        return $current;
    }

    private static function wrapSinglePass(string $source, int $maxLineLength, string $indentUnit): string
    {
        $lines = explode("\n", $source);
        /** @var array<int, true> $longLines 1-based line numbers exceeding $maxLineLength */
        $longLines = [];

        foreach ($lines as $idx => $lineText) {
            if (self::utf8Length($lineText) > $maxLineLength && str_contains($lineText, '(')) {
                $longLines[$idx + 1] = true;
            }
        }

        if ($longLines === []) {
            return $source;
        }

        $stream = TokenStream::fromSource($source);
        $count = $stream->count();

        /** @var array<int, SplittableList> $bestByLine */
        $bestByLine = [];

        for ($i = 0; $i < $count; $i++) {
            $tok = $stream->tokenAt($i);
            if ($tok === null || $tok->text !== '(' || ! isset($longLines[$tok->line])) {
                continue;
            }

            $candidate = self::inspectParenCandidate($stream, $i);
            if ($candidate === null) {
                continue;
            }

            $lineNo = $candidate['line'];
            if (! isset($bestByLine[$lineNo]) || $candidate['spanLen'] > $bestByLine[$lineNo]['spanLen']) {
                $bestByLine[$lineNo] = $candidate;
            }
        }

        if ($bestByLine === []) {
            return $source;
        }

        ksort($bestByLine);
        $patches = new PatchSet();

        foreach ($bestByLine as $lineNo => $list) {
            $lineText = $lines[$lineNo - 1] ?? '';
            $baseIndent = substr($lineText, 0, \strlen($lineText) - \strlen(ltrim($lineText, " \t")));
            $itemIndent = $baseIndent . $indentUnit;

            $items = self::splitTopLevelItems($source, $list['openPos'] + 1, $list['closePos'], $list['isParamList']);
            if ($items === null || $items === []) {
                continue;
            }

            $replacement = "\n" . $itemIndent . implode(",\n" . $itemIndent, $items) . ",\n" . $baseIndent;
            $patches->add($list['openPos'] + 1, $list['closePos'], $replacement);

            if ($list['isParamList']) {
                $bodyBracePull = self::findMethodHeaderNewlineBeforeBrace($stream, $list['closeTokenIdx']);
                if ($bodyBracePull !== null) {
                    $patches->add($bodyBracePull['start'], $bodyBracePull['end'], ' ');
                }
            }
        }

        return $patches->apply($source);
    }

    /**
     * @return SplittableList|null
     */
    private static function inspectParenCandidate(TokenStream $stream, int $openIdx): ?array
    {
        $openTok = $stream->tokenAt($openIdx);
        if ($openTok === null || $openTok->text !== '(') {
            return null;
        }

        $classification = self::classifyParen($stream, $openIdx);
        if ($classification === null) {
            return null;
        }

        $count = $stream->count();
        $depth = 1;
        $closeIdx = null;
        $hasSignificantInside = false;
        $isEllipsisOnly = true;

        for ($i = $openIdx + 1; $i < $count; $i++) {
            $t = $stream->tokenAt($i);
            if ($t === null) {
                return null;
            }

            if ($t->line !== $openTok->line) {
                return null;
            }

            if ($t->id === \T_COMMENT || $t->id === \T_DOC_COMMENT) {
                return null;
            }

            if ($t->text === '(') {
                $depth++;
                $hasSignificantInside = true;
                $isEllipsisOnly = false;

                continue;
            }

            if ($t->text === ')') {
                $depth--;
                if ($depth === 0) {
                    $closeIdx = $i;

                    break;
                }

                continue;
            }

            if ($t->id !== \T_WHITESPACE) {
                $hasSignificantInside = true;
                if ($depth !== 1 || $t->id !== \T_ELLIPSIS) {
                    $isEllipsisOnly = false;
                }
            }
        }

        if ($closeIdx === null || ! $hasSignificantInside || $isEllipsisOnly) {
            return null;
        }

        $closeTok = $stream->tokenAt($closeIdx);
        if ($closeTok === null || $closeTok->line !== $openTok->line) {
            return null;
        }

        return [
            'line' => $openTok->line,
            'openPos' => $openTok->pos,
            'closePos' => $closeTok->pos,
            'spanLen' => $closeTok->pos - $openTok->pos,
            'isParamList' => $classification === 'param',
            'closeTokenIdx' => $closeIdx,
        ];
    }

    /**
     * Returns `'param'`, `'arg'`, or `null` for non-splittable `(` expressions.
     *
     * @return 'param'|'arg'|null
     */
    private static function classifyParen(TokenStream $stream, int $openIdx): ?string
    {
        $prevIdx = TphpSyntax::previousSignificantIndex($stream, $openIdx);
        if ($prevIdx === null) {
            return null;
        }

        $prev = $stream->tokenAt($prevIdx);
        if ($prev === null) {
            return null;
        }

        if ($prev->text === '>' || $prev->id === \T_SR) {
            $openAngleIdx = self::findMatchingOpenAngleBackwards($stream, $prevIdx);
            if ($openAngleIdx === null) {
                return null;
            }

            $beforeAngleIdx = TphpSyntax::previousSignificantIndex($stream, $openAngleIdx);
            $beforeAngle = $beforeAngleIdx !== null ? $stream->tokenAt($beforeAngleIdx) : null;
            if ($beforeAngle === null) {
                return null;
            }

            if ($beforeAngle->id === \T_FN || $beforeAngle->id === \T_FUNCTION || $beforeAngle->text === '&') {
                return 'param';
            }

            $beforeTargetIdx = $beforeAngleIdx !== null ? TphpSyntax::previousSignificantIndex($stream, $beforeAngleIdx) : null;
            $beforeTarget = $beforeTargetIdx !== null ? $stream->tokenAt($beforeTargetIdx) : null;

            if ($beforeTarget?->id === \T_FUNCTION || ($beforeTarget?->text === '&' && $beforeTargetIdx !== null && TphpSyntax::previousSignificantToken($stream, $beforeTargetIdx)?->id === \T_FUNCTION)) {
                return 'param';
            }

            if (self::isInsideAttributeGroup($stream, $openIdx)) {
                return null;
            }

            if ($beforeTarget?->id === \T_NEW) {
                return 'arg';
            }

            if (
                $beforeTarget?->id === \T_OBJECT_OPERATOR
                || $beforeTarget?->id === \T_NULLSAFE_OBJECT_OPERATOR
                || $beforeTarget?->id === \T_DOUBLE_COLON
                || TokenStream::isNameToken($beforeAngle)
                || $beforeAngle->id === \T_VARIABLE
            ) {
                return 'arg';
            }

            return null;
        }

        if ($prev->id === \T_FN || $prev->id === \T_FUNCTION) {
            return 'param';
        }

        if ($prev->text === '&') {
            $beforeAmp = TphpSyntax::previousSignificantToken($stream, $prevIdx);

            return ($beforeAmp?->id === \T_FN || $beforeAmp?->id === \T_FUNCTION) ? 'param' : null;
        }

        $prev2Idx = TphpSyntax::previousSignificantIndex($stream, $prevIdx);
        $prev2 = $prev2Idx !== null ? $stream->tokenAt($prev2Idx) : null;

        if ($prev2?->id === \T_FUNCTION) {
            return 'param';
        }

        if ($prev2?->text === '&' && $prev2Idx !== null && TphpSyntax::previousSignificantToken($stream, $prev2Idx)?->id === \T_FUNCTION) {
            return 'param';
        }

        if (
            TokenStream::isIdentifierLike($prev)
            && strtolower($prev->text) === 'set'
            && $prev2 !== null
            && ($prev2->text === '{' || $prev2->text === ';' || $prev2->text === '}' || $prev2->text === ']' || $prev2->id === \T_FINAL || $prev2->text === '&')
        ) {
            return 'param';
        }

        if (self::isInsideAttributeGroup($stream, $openIdx)) {
            return null;
        }

        $isMemberName = $prev2 !== null && (
            $prev2->id === \T_OBJECT_OPERATOR
            || $prev2->id === \T_NULLSAFE_OBJECT_OPERATOR
            || $prev2->id === \T_DOUBLE_COLON
        );

        if ($isMemberName && TokenStream::isIdentifierLike($prev)) {
            return 'arg';
        }

        if (isset(self::NON_CALL_KEYWORDS[$prev->id])) {
            return null;
        }

        if ($prev2?->id === \T_NEW) {
            return (TokenStream::isNameToken($prev) || $prev->id === \T_STATIC || $prev->id === \T_VARIABLE) ? 'arg' : null;
        }

        if (TokenStream::isNameToken($prev) || $prev->id === \T_VARIABLE || $prev->text === ')') {
            return 'arg';
        }

        return null;
    }

    /**
     * Splits the inner slice of a single-line parameter or argument list on top-level commas,
     * protecting nested `(...)`, `[...]`, `{...}`, and generic `<...>` spans.
     *
     * @return list<string>|null
     */
    private static function splitTopLevelItems(string $source, int $startOffset, int $endOffset, bool $isParamList): ?array
    {
        $inner = substr($source, $startOffset, max(0, $endOffset - $startOffset));
        $sub = TokenStream::fromSource('<?php ' . $inner);
        $sub->advance();

        /** @var list<string> $items */
        $items = [];
        $itemStart = 6;
        $paren = 0;
        $bracket = 0;
        $brace = 0;
        $angle = 0;
        $inDefault = false;

        while (! $sub->eof()) {
            $tok = $sub->current();
            if ($tok === null) {
                break;
            }

            if ($tok->id === \T_COMMENT || $tok->id === \T_DOC_COMMENT) {
                return null;
            }

            if ($tok->text === '(') {
                $paren++;
                $sub->advance();

                continue;
            }
            if ($tok->text === ')') {
                if ($paren > 0) {
                    $paren--;
                }
                $sub->advance();

                continue;
            }
            if ($tok->text === '[' || $tok->id === \T_ATTRIBUTE) {
                $bracket++;
                $sub->advance();

                continue;
            }
            if ($tok->text === ']') {
                if ($bracket > 0) {
                    $bracket--;
                }
                $sub->advance();

                continue;
            }
            if (TokenStream::isOpenBrace($tok)) {
                $brace++;
                $sub->advance();

                continue;
            }
            if (TokenStream::isCloseBrace($tok)) {
                if ($brace > 0) {
                    $brace--;
                }
                $sub->advance();

                continue;
            }

            if ($paren === 0 && $bracket === 0 && $brace === 0) {
                if ($isParamList && ! $inDefault) {
                    if ($tok->text === '<') {
                        $angle++;
                        $sub->advance();

                        continue;
                    }
                    if ($angle > 0 && $sub->isClosingAngle()) {
                        $sub->consumeClosingAngle();
                        $angle--;

                        continue;
                    }
                    if ($angle === 0 && $tok->text === '=') {
                        $inDefault = true;
                        $sub->advance();

                        continue;
                    }
                } elseif (! $isParamList && $tok->text === '<' && self::trySkipCallGenericAngles($sub)) {
                    continue;
                }

                if ($angle === 0 && $tok->text === ',') {
                    $piece = trim(substr($sub->source(), $itemStart, $tok->pos - $itemStart));
                    if ($piece !== '') {
                        $items[] = $piece;
                    }
                    $sub->advance();
                    $itemStart = $sub->currentOffset();
                    $inDefault = false;

                    continue;
                }
            }

            $sub->advance();
        }

        $tail = trim(substr($sub->source(), $itemStart));
        if ($tail !== '') {
            $items[] = $tail;
        }

        return $items;
    }

    /**
     * Skips `<...>` generic arguments inside a call expression only when immediately followed by `(`.
     */
    private static function trySkipCallGenericAngles(TokenStream $stream): bool
    {
        $prev = TphpSyntax::previousSignificantToken($stream, $stream->index());
        if ($prev === null || (! TokenStream::isNameToken($prev) && ! TokenStream::isIdentifierLike($prev) && $prev->id !== \T_VARIABLE)) {
            return false;
        }

        $cp = $stream->checkpoint();
        $stream->advance();
        $depth = 1;

        while (! $stream->eof() && $depth > 0) {
            $t = $stream->current();
            if ($t === null || $t->text === ';' || $t->id === \T_VARIABLE || $t->id === \T_BOOLEAN_AND || $t->id === \T_BOOLEAN_OR) {
                $stream->rollback($cp);

                return false;
            }
            if ($t->text === '<') {
                $depth++;
                $stream->advance();

                continue;
            }
            if ($stream->isClosingAngle()) {
                $stream->consumeClosingAngle();
                $depth--;

                continue;
            }
            $stream->advance();
        }

        if ($depth !== 0) {
            $stream->rollback($cp);

            return false;
        }

        $afterCp = $stream->checkpoint();
        $stream->skipTrivia();
        $isCall = $stream->currentText() === '(';
        $stream->rollback($afterCp);

        if (! $isCall) {
            $stream->rollback($cp);

            return false;
        }

        return true;
    }

    /**
     * Finds `\n    ` before a non-empty method/function body `{` after a wrapped parameter list
     * so `LineWrapper` emits PER-CS 3.1 `): ReturnType {` directly on the first pass.
     *
     * @return array{start: int, end: int}|null
     */
    private static function findMethodHeaderNewlineBeforeBrace(TokenStream $stream, int $closeParenIdx): ?array
    {
        $count = $stream->count();
        $paren = 0;
        $brace = 0;
        $bracket = 0;
        $angle = 0;
        $prevSig = null;

        for ($i = $closeParenIdx + 1; $i < $count; $i++) {
            $tok = $stream->tokenAt($i);
            if ($tok === null) {
                return null;
            }
            if (TokenStream::isTrivia($tok)) {
                continue;
            }

            if ($paren === 0 && $brace === 0 && $bracket === 0 && $angle === 0) {
                if ($tok->text === ';' || $tok->id === \T_DOUBLE_ARROW) {
                    return null;
                }

                if ($tok->text === '{') {
                    $isShape = $prevSig !== null
                        && $prevSig->pos + \strlen($prevSig->text) === $tok->pos
                        && (isset(TphpSyntax::SHAPE_BASE_WORDS[strtolower($prevSig->text)]) || TokenStream::isNameToken($prevSig));

                    if ($isShape) {
                        $brace++;
                        $prevSig = $tok;

                        continue;
                    }

                    $wsTok = $stream->tokenAt($i - 1);
                    if ($wsTok !== null && $wsTok->id === \T_WHITESPACE && str_contains($wsTok->text, "\n")) {
                        return [
                            'start' => $wsTok->pos,
                            'end' => $tok->pos,
                        ];
                    }

                    return null;
                }
            }

            if ($tok->text === '(') {
                $paren++;
            } elseif ($tok->text === ')' && $paren > 0) {
                $paren--;
            } elseif (TokenStream::isOpenBrace($tok)) {
                $brace++;
            } elseif (TokenStream::isCloseBrace($tok) && $brace > 0) {
                $brace--;
            } elseif ($tok->text === '[') {
                $bracket++;
            } elseif ($tok->text === ']' && $bracket > 0) {
                $bracket--;
            } elseif ($tok->text === '<') {
                $angle++;
            } elseif (($tok->text === '>' || $tok->id === \T_SR) && $angle > 0) {
                $angle -= ($tok->id === \T_SR ? 2 : 1);
                if ($angle < 0) {
                    $angle = 0;
                }
            }

            $prevSig = $tok;
        }

        return null;
    }

    private static function findMatchingOpenAngleBackwards(TokenStream $stream, int $closeIdx): ?int
    {
        $closeTok = $stream->tokenAt($closeIdx);
        if ($closeTok === null) {
            return null;
        }

        $depth = $closeTok->id === \T_SR ? 2 : 1;
        for ($i = $closeIdx - 1; $i >= 0; $i--) {
            $t = $stream->tokenAt($i);
            if ($t === null) {
                return null;
            }
            if ($t->id === \T_SR) {
                $depth += 2;
            } elseif ($t->text === '>') {
                $depth++;
            } elseif ($t->text === '<') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    private static function isInsideAttributeGroup(TokenStream $stream, int $tokenIdx): bool
    {
        $bracketDepth = 0;

        for ($i = $tokenIdx - 1; $i >= 0; $i--) {
            $t = $stream->tokenAt($i);
            if ($t === null) {
                return false;
            }
            if ($t->text === ';') {
                return false;
            }
            if ($t->text === ']') {
                $bracketDepth++;
            } elseif ($t->id === \T_ATTRIBUTE) {
                if ($bracketDepth === 0) {
                    return true;
                }
                $bracketDepth--;
            } elseif ($t->text === '[') {
                if ($bracketDepth > 0) {
                    $bracketDepth--;
                }
            }
        }

        return false;
    }

    private static function utf8Length(string $line): int
    {
        $bytes = \strlen($line);
        $count = 0;

        for ($i = 0; $i < $bytes; $i++) {
            if ((\ord($line[$i]) & 0xC0) !== 0x80) {
                $count++;
            }
        }

        return $count;
    }
}
